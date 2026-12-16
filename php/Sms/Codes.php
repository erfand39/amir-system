<?php
declare(strict_types=1);

final class SmsCodes
{
    private const LABELS = ["login" => "ورود", "register" => "ثبت‌نام", "reset" => "بازیابی رمز"];

    public function __construct(private Shop $shop) {}

    private function target(array $data, array $session): array
    {
        need($this->shop->sms->authReady(), "ورود پیامکی در دسترس نیست.", 503);
        need(empty($session["user"]), "ابتدا از حساب فعلی خارج شوید.", 409);
        $purpose = $data["purpose"] ?? "";
        $phone = mobile($data["phone"] ?? "");
        need(is_string($purpose) && isset(self::LABELS[$purpose]), "هدف ارسال کد معتبر نیست.");
        need(preg_match('/^09[0-9]{9}$/D', $phone), "شماره همراه معتبر نیست.");
        return [$phone, $purpose, hash("sha256", "$phone:$purpose")];
    }

    private function digest(string $id, string $session, string $nonce, string $code): string
    {
        return hash_hmac("sha256", "$id:$session:$nonce:$code", $this->shop->cfg["sms"]["secret"]);
    }

    public function request(array $data, array $session, string $ip): array
    {
        [$phone, $purpose, $id] = $this->target($data, $session);
        $this->shop->rate("sms-ip:$ip", 12, 15);
        $this->shop->rate("sms-phone:$phone", 1, 1);
        $this->shop->rate("sms-hour:$phone", 5, 60);
        $code = (string) random_int(100000, 999999);
        $nonce = uid();
        $digest = $this->digest($id, $session["id"], $nonce, $code);
        $db = $this->shop->db;
        $db->tx(function () use ($db, $id, $digest, $nonce) {
            $db->run("DELETE FROM sms_codes WHERE id=?", [$id]);
            $db->run("INSERT INTO sms_codes(id,digest,nonce,expires_at) VALUES(?,?,?,?)",
                [$id, $digest, $nonce, later(180)]);
        });
        $label = self::LABELS[$purpose];
        $ok = $this->shop->sms->gateway->send($nonce, "otp.$purpose", $phone, ["code" => $code],
            "امیر سیستم\nکد $label شما $code است. اعتبار ۳ دقیقه. این کد را در اختیار دیگران نگذارید.");
        if (!$ok) {
            $db->run("DELETE FROM sms_codes WHERE id=? AND nonce=?", [$id, $nonce]);
            throw new HttpError("ارسال کد ممکن نشد. یک دقیقه دیگر دوباره تلاش کنید.", 503);
        }
        return ["expires_in" => 180, "resend_after" => 61];
    }

    public function confirm(array $data, array $session, string $ip): array
    {
        [$phone, $purpose, $id] = $this->target($data, $session);
        $this->shop->rate("sms-check:$ip", 30, 15);
        $code = trim(en($data["code"] ?? ""));
        need(preg_match('/^[0-9]{6}$/D', $code), "کد شش‌رقمی را وارد کنید.");
        if ($purpose !== "login") {
            validate_password($data["password"] ?? null);
        }
        if ($purpose === "register") {
            txt($data["name"] ?? "", 2, 120);
        }
        $db = $this->shop->db;
        // Commit the attempt before reporting a failure. A code is consumed exactly once.
        $valid = $db->tx(function () use ($db, $id, $session, $code) {
            $row = $db->lock("SELECT * FROM sms_codes WHERE id=?", [$id]);
            if (!$row || $row["expires_at"] <= dt() || $row["attempts"] >= 5) {
                return false;
            }
            if (!hash_equals($row["digest"], $this->digest($id, $session["id"], $row["nonce"], $code))) {
                $db->run("UPDATE sms_codes SET attempts=attempts+1 WHERE id=?", [$id]);
                return false;
            }
            $db->run("DELETE FROM sms_codes WHERE id=?", [$id]);
            return true;
        });
        need($valid, "کد نادرست یا منقضی است. در صورت نیاز کد جدید بگیرید.", 400);
        if ($purpose === "register") {
            return $this->shop->register($data);
        }
        return $db->tx(function () use ($db, $phone, $purpose, $data) {
            $user = $db->lock("SELECT * FROM users WHERE phone=? AND active=1 AND role='customer'", [$phone]);
            need($user, "حساب مشتری فعالی برای این شماره پیدا نشد.", 404);
            if ($purpose === "reset") {
                $db->run("UPDATE users SET password_hash=?,updated_at=? WHERE id=?",
                    [pw_hash($data["password"]), dt(), $user["id"]]);
                $db->run("DELETE FROM sessions WHERE user_id=?", [$user["id"]]);
                $this->shop->sms->revokeCodes($phone);
                $this->shop->audit($user, "user.password_reset", $user["id"]);
            }
            return public_user($user);
        });
    }
}
