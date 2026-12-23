<?php
declare(strict_types=1);

trait ManagesAccounts
{
    public function rate(string $key, int $limit = 8, int $minutes = 15): void
    {
        $this->db->tx(function () use ($key, $limit, $minutes) {
            $k = hash("sha256", $key);
            $r = $this->db->lock("SELECT * FROM rate_limits WHERE id=?", [$k]);
            if (!$r || $r["window_end"] < dt()) {
                if ($r) {
                    $this->db->run("DELETE FROM rate_limits WHERE id=?", [$k]);
                }
                $this->db->run(
                    "INSERT INTO rate_limits(id,hits,window_end) VALUES(?,?,?)",
                    [$k, 1, later($minutes * 60)],
                );
            } else {
                need(
                    (int) $r["hits"] < $limit,
                    "تعداد تلاش‌ها بیش از حد مجاز است. کمی بعد دوباره تلاش کنید.",
                    429,
                );
                $this->db->run(
                    "UPDATE rate_limits SET hits=hits+1 WHERE id=?",
                    [$k],
                );
            }
        });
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
        if ($touch) {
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
    public function admin($s, bool $owner = false): array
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
    public function register(array $d, string $role = "customer"): array
    {
        $name = txt($d["name"] ?? "", 2, 120);
        $phone = mobile($d["phone"] ?? "");
        need(
            preg_match('/^09\d{9}$/', $phone),
            "شماره همراه را به‌صورت ۱۱ رقمی وارد کنید.",
        );
        $password = pw_hash($d["password"] ?? null);
        return $this->db->tx(function () use ($name, $phone, $password, $role) {
            need(
                !$this->db->get("SELECT id FROM users WHERE phone=?", [$phone]),
                "این شماره همراه قبلاً ثبت شده است.",
                409,
            );
            $id = uid("usr-");
            $this->db->run(
                "INSERT INTO users(id,name,phone,password_hash,role,active,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?)",
                [$id, $name, $phone, $password, $role, 1, dt(), dt()],
            );
            return public_user(
                $this->db->get("SELECT * FROM users WHERE id=?", [$id]),
            );
        });
    }
    public function login(array $d, string $ip): array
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
        (new AdminFactor($this))->verifyLogin($u, $d["factor_code"] ?? null);
        return public_user($u);
    }
}
