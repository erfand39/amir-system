<?php
declare(strict_types=1);

// Per-account TOTP; only encrypted secrets and recovery code digests enter the DB.
final class AdminFactor
{
    private const ALPHABET = "ABCDEFGHIJKLMNOPQRSTUVWXYZ234567";
    public function __construct(private Shop $shop) {}

    public static function ready(): bool
    {
        $key = amir_env("AMIR_MFA_KEY") ?: "";
        if (!preg_match('/^[a-f0-9]{64}$/D', $key) || !extension_loaded("openssl")
            || !function_exists("openssl_encrypt") || !function_exists("openssl_decrypt")
            || !function_exists("openssl_get_cipher_methods")
            || !in_array("aes-256-gcm", openssl_get_cipher_methods(), true)) return false;
        foreach (["SETUP_TOKEN", "AMIR_JOB_KEY", "SMS_OTP_SECRET", "SMS_GATEWAY_TOKEN", "AMIR_BACKUP_PUT_TOKEN", "DB_PASSWORD"] as $name) {
            if ($key === amir_env($name)) return false;
        }
        return true;
    }

    // Run only during deployment checks. A valid format alone cannot detect a replaced key.
    public function keyMatchesStore(): bool
    {
        if (!self::ready()) return false;
        try {
            foreach ($this->shop->db->all("SELECT id,value FROM settings WHERE id LIKE 'mfa:%'") as $row) {
                $record = json_decode($row["value"], true, 32, JSON_THROW_ON_ERROR);
                self::open($record["secret"] ?? "", substr($row["id"], 4));
            }
            return true;
        } catch (HttpError | JsonException | TypeError) {
            return false;
        }
    }

    private static function key(): string
    {
        need(self::ready(), "کلید ورود دومرحله‌ای سرور تنظیم نشده است.", 503);
        return hex2bin(amir_env("AMIR_MFA_KEY"));
    }

    private static function seal(string $secret, string $id): string
    {
        $nonce = random_bytes(12);
        $body = openssl_encrypt($secret, "aes-256-gcm", self::key(), OPENSSL_RAW_DATA, $nonce, $tag, $id);
        need($body !== false, "خطا در ذخیره کلید.", 503);
        return base64_encode($nonce . $tag . $body);
    }

    private static function open(string $sealed, string $id): string
    {
        $data = base64_decode($sealed, true);
        need($data !== false && strlen($data) === 60, "اطلاعات ورود ناقص است.", 503);
        $secret = openssl_decrypt(substr($data, 28), "aes-256-gcm", self::key(), OPENSSL_RAW_DATA,
            substr($data, 0, 12), substr($data, 12, 16), $id);
        need($secret !== false, "کلید ورود دومرحله‌ای سرور را بررسی کنید.", 503);
        return $secret;
    }

    // RFC 6238 / 4226, 160-bit Base32 key, SHA-1, 30 seconds, six digits.
    public static function code(string $secret, int $step): string
    {
        $bits = "";
        foreach (str_split($secret) as $c) {
            $bits .= sprintf("%05b", strpos(self::ALPHABET, $c));
        }
        $key = "";
        foreach (str_split($bits, 8) as $byte) $key .= chr(bindec($byte));
        $mac = hash_hmac("sha1", pack("N2", $step >> 32, $step & 0xffffffff), $key, true);
        $offset = ord($mac[19]) & 15;
        $number = unpack("N", substr($mac, $offset, 4))[1] & 0x7fffffff;
        return sprintf("%06d", $number % 1000000);
    }

    private static function consume(array &$record, string $id, mixed $input): void
    {
        $text = strtolower(trim(en($input)));
        if (preg_match('/^[a-f0-9]{24}$/D', $text)) {
            foreach ($record["recovery"] ?? [] as $i => $digest) {
                if (hash_equals($digest, hash("sha256", $text))) {
                    array_splice($record["recovery"], $i, 1);
                    return;
                }
            }
        } elseif (preg_match('/^[0-9]{6}$/D', $text)) {
            $secret = self::open($record["secret"], $id);
            $now = intdiv(time(), 30);
            foreach ([$now, $now - 1, $now + 1] as $step) {
                if ($step > ($record["last"] ?? -1) && hash_equals(self::code($secret, $step), $text)) {
                    $record["last"] = $step;
                    return;
                }
            }
        }
        throw new HttpError("کد نادرست یا قبلاً استفاده شده است. کد جدید یا کد بازیابی را وارد کنید.", 401);
    }

    public function status(string $id): array
    {
        $record = $this->shop->setting("mfa:$id", null);
        return ["enabled" => $record !== null, "ready" => self::ready(),
            "remaining" => count($record["recovery"] ?? [])];
    }

    public function verifyLogin(array $user, mixed $input): void
    {
        if (!in_array($user["role"], ["admin", "manager"], true)) return;
        $id = $user["id"];
        $db = $this->shop->db;
        $db->tx(function () use ($db, $id, $input, $user) {
            $current = $db->lock("SELECT active,password_hash,role FROM users WHERE id=?", [$id]);
            need($current && $current["active"] && $current["role"] === $user["role"]
                && $current["password_hash"] === $user["password_hash"], "اطلاعات حساب تغییر کرده است.", 401);
            $row = $db->lock("SELECT value FROM settings WHERE id=?", ["mfa:$id"]);
            if (!$row) return;
            need($input !== null && $input !== "", "کد برنامه احراز هویت یا کد بازیابی را وارد کنید.", 428);
            $record = json_decode($row["value"], true, 32, JSON_THROW_ON_ERROR);
            self::consume($record, $id, $input);
            $this->shop->settingSave("mfa:$id", $record);
        });
    }

    public function manage(array $data, array $session): array
    {
        $user = $this->shop->staffAccount($session);
        $id = $user["id"];
        $db = $this->shop->db;
        $this->shop->rate("mfa:" . $id, 10, 15);
        return $db->tx(function () use ($db, $data, $session, $user, $id) {
            $account = $db->lock("SELECT * FROM users WHERE id=?", [$id]);
            need($account && $account["active"] && $account["role"] === $user["role"]
                && $db->lock("SELECT id FROM sessions WHERE id=? AND user_id=?", [$session["id"], $id]),
                "دوباره وارد حساب شوید.", 401);
            $action = $data["action"] ?? "";
            $record = $this->shop->setting("mfa:$id", null);
            $pending = "enroll:$id";
            if ($action !== "confirm") {
                need(pw_verify($data["password"] ?? null, $account["password_hash"]), "رمز فعلی درست نیست.", 403);
            }
            if ($action === "begin") {
                need(!$record, "ورود دومرحله‌ای قبلاً فعال شده است.", 409);
                $secret = "";
                for ($i = 0; $i < 32; ++$i) $secret .= self::ALPHABET[random_int(0, 31)];
                $this->shop->settingSave($pending, ["secret" => self::seal($secret, $id),
                    "session" => $session["id"], "expires" => time() + 600]);
                return ["secret" => $secret];
            }
            $codes = [];
            if ($action === "confirm") {
                $setup = $this->shop->setting($pending, null);
                need(!$record && $setup && $setup["session"] === $session["id"] && $setup["expires"] > time(),
                    "مهلت فعال‌سازی پایان یافته است. دوباره شروع کنید.", 409);
                $record = ["secret" => $setup["secret"]];
                self::consume($record, $id, $data["code"] ?? "");
                for ($i = 0; $i < 8; ++$i) $codes[] = bin2hex(random_bytes(12));
                $record["recovery"] = array_map(fn($code) => hash("sha256", $code), $codes);
                $this->shop->settingSave("mfa:$id", $record);
            } else {
                need($action === "disable" && $record, "درخواست معتبر نیست.");
                self::consume($record, $id, $data["code"] ?? "");
                $db->run("DELETE FROM settings WHERE id=?", ["mfa:$id"]);
            }
            $db->run("DELETE FROM settings WHERE id=?", [$pending]);
            $db->run("DELETE FROM sessions WHERE user_id=? AND id<>?", [$id, $session["id"]]);
            $this->shop->audit($user, "mfa." . $action, $id);
            return ["codes" => $codes];
        });
    }
}
