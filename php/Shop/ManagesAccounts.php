<?php
declare(strict_types=1);

trait ManagesAccounts
{
    public function rate(string $key, int $limit = 8, int $minutes = 15): void
    {
        $id = hash("sha256", $key);
        $now = dt();
        $insert = "INSERT INTO rate_limits(id,hits,window_end) VALUES(?,1,?) ";
        // A saturated window changes no rows. PDO uses affected rows (not FOUND_ROWS).
        if ($this->db->driver === "mysql") {
            $changed = $this->db->run($insert . "ON DUPLICATE KEY UPDATE
                hits=CASE WHEN window_end<? THEN 1 WHEN hits<? THEN hits+1 ELSE hits END,
                window_end=IF(window_end<?,VALUES(window_end),window_end)",
                [$id, later($minutes * 60), $now, $limit, $now]);
        } else {
            $changed = $this->db->run($insert . "ON CONFLICT(id) DO UPDATE SET
                hits=CASE WHEN window_end<? THEN 1 ELSE hits+1 END,
                window_end=CASE WHEN window_end<? THEN excluded.window_end ELSE window_end END
                WHERE window_end<? OR hits<CAST(? AS INTEGER)",
                [$id, later($minutes * 60), $now, $now, $now, $limit]);
        }
        need($changed > 0, "تعداد تلاش‌ها بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.", 429);
    }

    public function limitTraffic(string $ip): void
    {
        // Only the site-wide quota may be delegated to an explicitly configured edge.
        if (amir_env("AMIR_EDGE_RATE_LIMIT") === "true") return;
        $key = "http-ip:" . $ip;
        if (function_exists("apcu_enabled") && apcu_enabled()) {
            $bucket = hash("sha256", __DIR__ . $key . ":" . intdiv(time(), 60));
            $count = apcu_inc($bucket, 1, $ok, 65);
            if ($ok) {
                need($count <= 600, "تعداد درخواست‌ها زیاد است. کمی بعد دوباره تلاش کنید.", 429);
                return;
            }
        }
        $this->rate($key, 600, 1);
    }

    public function session($token, bool $touch = true)
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }
        $s = $this->db->get("SELECT * FROM sessions WHERE id=?", [
            hash("sha256", $token),
        ]);
        if (!$s) {
            return null;
        }
        if (
            $s["expires_at"] < dt() ||
            $s["last_seen"] < later(-$this->cfg["idle_minutes"] * 60)
        ) {
            $this->db->run("DELETE FROM sessions WHERE id=?", [$s["id"]]);
            return null;
        }
        $u = $s["user_id"]
            ? $this->db->get("SELECT * FROM users WHERE id=? AND active=1", [
                $s["user_id"],
            ])
            : null;
        if ($s["user_id"] && !$u) {
            return null;
        }
        if ($touch && $s["last_seen"] < later(-min(300, $this->cfg["idle_minutes"] * 10))) {
            $this->db->run("UPDATE sessions SET last_seen=? WHERE id=?", [dt(), $s["id"]]);
        }
        $s["user"] = public_user($u);
        return $s;
    }
    public function newSession($userId = null): array
    {
        $token = uid() . uid();
        $s = [
            "id" => hash("sha256", $token),
            "user_id" => $userId,
            "csrf_token" => uid() . uid(),
            "expires_at" => later($this->cfg["session_hours"] * 3600),
            "last_seen" => dt(),
            "created_at" => dt(),
        ];
        $this->db->run(
            "INSERT INTO sessions(id,user_id,csrf_token,expires_at,last_seen,created_at) VALUES(?,?,?,?,?,?)",
            array_values($s),
        );
        $s["token"] = $token;
        $s["user"] = $userId
            ? public_user(
                $this->db->get("SELECT * FROM users WHERE id=?", [$userId]),
            )
            : null;
        return $s;
    }
    public function user($s): array
    {
        need(!empty($s["user"]), "برای ادامه وارد حساب شوید.", 401);
        return $s["user"];
    }
    public function staffAccount($s, bool $owner = false): array
    {
        $u = $this->user($s);
        need(
            $owner
                ? $u["role"] === "admin"
                : in_array($u["role"], ["admin", "manager"], true),
            "اجازه دسترسی ندارید.",
            403,
        );
        return $u;
    }
    public function admin($s, bool $owner = false): array
    {
        $user = $this->staffAccount($s, $owner);
        need($this->db->get(
            "SELECT s.id FROM sessions s JOIN settings f ON f.id=? WHERE s.id=? AND s.user_id=?",
            ["mfa:" . $user["id"], $s["id"], $user["id"]],
        ), "برای دسترسی به مدیریت، ورود دومرحله‌ای را در حساب خود فعال کنید.", 403);
        return $user;
    }
    public function register(array $d, string $role = "customer", bool $private = false): ?array
    {
        $name = txt($d["name"] ?? "", 2, 120);
        $phone = mobile($d["phone"] ?? "");
        need(
            preg_match('/^09\d{9}$/', $phone),
            "شماره همراه را به‌صورت ۱۱ رقمی وارد کنید.",
        );
        $password = pw_hash($d["password"] ?? null);
        return $this->db->tx(function () use ($name, $phone, $password, $role, $private) {
            if (!$private && $this->db->get("SELECT id FROM users WHERE phone=?", [$phone])) {
                throw new HttpError("امکان ساخت حساب با این مشخصات وجود ندارد.", 400);
            }
            $id = uid("usr-");
            // A racing signup gets the same public response and cannot modify an existing account.
            $conflict = !$private ? "" : ($this->db->driver === "mysql"
                ? " ON DUPLICATE KEY UPDATE id=id" : " ON CONFLICT(phone) DO NOTHING");
            $this->db->run(
                "INSERT INTO users(id,name,phone,password_hash,role,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)" . $conflict,
                [$id, $name, $phone, $password, $role, 1, dt(), dt()],
            );
            if ($private) return null;
            return public_user(
                $this->db->get("SELECT * FROM users WHERE id=?", [$id]),
            );
        });
    }
    public function login(array $d, string $ip, ?callable $rotate = null): array
    {
        $m = mobile($d["phone"] ?? "");
        $this->rate("login-ip:" . $ip, 25, 15);
        $this->rate("login:" . $ip . ":" . $m);
        $u = $this->db->get("SELECT * FROM users WHERE phone=? AND active=1", [
            $m,
        ]);
        $valid = pw_verify(
            $d["password"] ?? null,
            $u["password_hash"] ??
                'pbkdf2_sha256$600000$unmatched$' . str_repeat("0", 64),
        );
        need($u && $valid, "شماره همراه یا رمز عبور نادرست است.", 401);
        // Keep failed attempts counted, but serialize factor verification and session issuance.
        return $this->db->tx(function () use ($u, $d, $rotate) {
            (new AdminFactor($this))->verifyLogin($u, $d["factor_code"] ?? null);
            $user = public_user($u);
            return $rotate ? array_merge(["user" => $user], $rotate($u["id"])) : $user;
        });
    }
}
