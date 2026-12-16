<?php
declare(strict_types=1);

require_once __DIR__ . "/Reports.php";
require_once __DIR__ . "/Products.php";
require_once __DIR__ . "/Inventory.php";
require_once __DIR__ . "/StoreSettings.php";

final class Admin
{
    use Reports;
    use Products;
    use Inventory;
    use StoreSettings;

    public Shop $shop;
    public DB $db;
    public function __construct(Shop $shop)
    {
        $this->shop = $shop;
        $this->db = $shop->db;
    }
    public function revokeSessions(string $id, array $s): array
    {
        $actor = $this->shop->admin($s, true);
        need($actor["id"] !== $id, "برای پایان نشست خود از خروج یا تغییر رمز استفاده کنید.", 409);
        return $this->db->tx(function () use ($id, $actor) {
            need($this->db->lock("SELECT id FROM users WHERE id=?", [$id]), "کاربر پیدا نشد.", 404);
            $count = $this->db->run("DELETE FROM sessions WHERE user_id=?", [$id]);
            if ($count) {
                $this->shop->audit($actor, "user.sessions_revoked", $id, ["count" => $count]);
            }
            return ["revoked" => $count];
        });
    }
    public function save(
        string $kind,
        array $d,
        array $s,
        ?string $key = null,
    ): array {
        $actor = $this->shop->admin(
            $s,
            in_array(
                $kind,
                ["users", "coupons", "warranties", "services"],
                true,
            ),
        );
        return $this->db->tx(function () use ($kind, $d, $key, $actor) {
            $allowed = [
                "products",
                "categories",
                "brands",
                "vehicles",
                "bundles",
                "coupons",
                "articles",
                "services",
                "warranties",
                "reviews",
                "contacts",
                "users",
            ];
            need(
                in_array($kind, $allowed, true),
                "عملیات پشتیبانی نمی‌شود.",
                404,
            );
            if ($kind === "products") {
                $this->db->lock("SELECT id FROM settings WHERE id=?", ["store"]);
            }
            if ($key) {
                need(
                    $this->db->get("SELECT id FROM " . $kind . " WHERE id=?", [
                        $key,
                    ]),
                    "رکورد پیدا نشد.",
                    404,
                );
            }
            $id = $key ?? uid(substr($kind, 0, 3) . "-");
            if ($kind === "products") {
                return $this->saveProduct($d, $key, $actor);
            }
            if (in_array($kind, ["categories", "brands", "vehicles"], true)) {
                $slug = txt($d["slug"] ?? "", 1, 180);
                need(
                    !preg_match("#[\s/?<>\#]#", $slug),
                    "نشانی کوتاه معتبر نیست.",
                );
                $v = [
                    txt($d["title"] ?? "", 2, 160),
                    $slug,
                    encode_json($d["meta"] ?? new stdClass()),
                ];
                if ($key) {
                    $this->db->run(
                        "UPDATE " .
                            $kind .
                            " SET title=?,slug=?,meta_json=? WHERE id=?",
                        [...$v, $id],
                    );
                } else {
                    $this->db->run(
                        "INSERT INTO " .
                            $kind .
                            "(title,slug,meta_json,id) VALUES(?,?,?,?)",
                        [...$v, $id],
                    );
                }
            } elseif ($kind === "bundles") {
                $items = $d["items"] ?? null;
                need(
                    is_array($items) && count($items) <= 20,
                    "قطعات پکیج معتبر نیست.",
                );
                need(
                    empty($d["active"]) || count($items) > 0,
                    "قطعات پکیج را مشخص کنید.",
                );
                $v = [
                    txt($d["title"] ?? "", 2, 255),
                    txt($d["slug"] ?? $id, 1, 180),
                    txt($d["description"] ?? "", 0, 10000),
                    integer_value($d["discount_bps"] ?? 0, 0, 5000),
                    !empty($d["active"]) ? 1 : 0,
                    encode_json($d["meta"] ?? new stdClass()),
                ];
                if ($key) {
                    $this->db->run(
                        "UPDATE bundles SET title=?,slug=?,description=?,discount_bps=?,active=?,meta_json=? WHERE id=?",
                        [...$v, $id],
                    );
                } else {
                    $this->db->run(
                        "INSERT INTO bundles(title,slug,description,discount_bps,active,meta_json,id) VALUES(?,?,?,?,?,?,?)",
                        [...$v, $id],
                    );
                }
                $this->db->run("DELETE FROM bundle_items WHERE bundle_id=?", [
                    $id,
                ]);
                foreach ($items as $part) {
                    $this->db->run(
                        "INSERT INTO bundle_items(id,bundle_id,product_id,qty) VALUES(?,?,?,?)",
                        [
                            $id . ":" . $part["product_id"],
                            $id,
                            $part["product_id"],
                            integer_value($part["qty"] ?? null, 1, 99),
                        ],
                    );
                }
            } elseif ($kind === "coupons") {
                $code = strtoupper(txt($d["code"] ?? "", 3, 64));
                need(preg_match('/^[A-Z0-9_-]+$/', $code));
                need(in_array($d["type"] ?? "", ["percentage", "fixed"], true));
                $old = $key
                    ? $this->db->lock("SELECT * FROM coupons WHERE id=?", [
                        $key,
                    ])
                    : null;
                $limit = integer_value($d["usage_limit"] ?? 100, 1, 100000000);
                need(
                    !$old || $limit >= (int) $old["used_count"],
                    "سقف مصرف کمتر از مصرف فعلی است.",
                );
                $starts = !empty($d["starts_at"])
                    ? calendar_stamp($d["starts_at"])
                    : null;
                $expires = !empty($d["expires_at"])
                    ? calendar_stamp($d["expires_at"], true)
                    : null;
                need(
                    !$starts || !$expires || $starts < $expires,
                    "پایان اعتبار باید بعد از شروع آن باشد.",
                );
                $v = [
                    $code,
                    txt($d["title"] ?? "", 2, 160),
                    $d["type"],
                    integer_value(
                        $d["value"] ?? null,
                        0,
                        $d["type"] === "percentage" ? 100 : 1000000000000,
                    ),
                    integer_value($d["min_purchase"] ?? 0),
                    isset($d["max_discount"]) && $d["max_discount"] !== ""
                        ? integer_value($d["max_discount"])
                        : null,
                    $limit,
                    !empty($d["active"]) ? 1 : 0,
                    $starts,
                    $expires,
                ];
                if ($key) {
                    $this->db->run(
                        "UPDATE coupons SET code=?,title=?,type=?,value=?,min_purchase=?,max_discount=?,usage_limit=?,active=?,starts_at=?,expires_at=? WHERE id=?",
                        [...$v, $id],
                    );
                } else {
                    $this->db->run(
                        "INSERT INTO coupons(code,title,type,value,min_purchase,max_discount,usage_limit,active,starts_at,expires_at,id,used_count) VALUES(?,?,?,?,?,?,?,?,?,?,?,0)",
                        [...$v, $id],
                    );
                }
            } elseif ($kind === "articles") {
                $v = [
                    txt($d["title"] ?? "", 3, 255),
                    txt($d["slug"] ?? $id, 1, 180),
                    txt($d["summary"] ?? "", 0, 1000),
                    txt($d["body"] ?? "", 10, 50000),
                    txt($d["category"] ?? "راهنما", 1, 80),
                    !empty($d["published"]) ? 1 : 0,
                ];
                if ($key) {
                    $this->db->run(
                        "UPDATE articles SET title=?,slug=?,summary=?,body=?,category=?,published=? WHERE id=?",
                        [...$v, $id],
                    );
                } else {
                    $this->db->run(
                        "INSERT INTO articles(title,slug,summary,body,category,published,id,created_at) VALUES(?,?,?,?,?,?,?,?)",
                        [...$v, $id, dt()],
                    );
                }
            } elseif ($kind === "services") {
                $v = [
                    txt($d["title"] ?? "", 2, 160),
                    integer_value($d["price_toman"] ?? null),
                    !empty($d["active"]) ? 1 : 0,
                    encode_json($d["meta"] ?? new stdClass()),
                ];
                if ($key) {
                    $this->db->run(
                        "UPDATE services SET title=?,price_toman=?,active=?,meta_json=? WHERE id=?",
                        [...$v, $id],
                    );
                } else {
                    $this->db->run(
                        "INSERT INTO services(title,price_toman,active,meta_json,id) VALUES(?,?,?,?,?)",
                        [...$v, $id],
                    );
                }
            } elseif ($kind === "warranties") {
                need(
                    calendar_stamp($d["starts_at"] ?? null) <
                        calendar_stamp($d["expires_at"] ?? null, true),
                    "تاریخ‌ها معتبر نیست.",
                );
                $v = [
                    strtoupper(txt($d["serial"] ?? "", 6, 100)),
                    $d["product_id"],
                    $d["order_id"] ?? "" ?: null,
                    $d["starts_at"],
                    $d["expires_at"],
                    in_array($d["status"] ?? "", ["active", "void"], true)
                        ? $d["status"]
                        : "active",
                ];
                if ($key) {
                    $this->db->run(
                        "UPDATE warranties SET serial=?,product_id=?,order_id=?,starts_at=?,expires_at=?,status=? WHERE id=?",
                        [...$v, $id],
                    );
                } else {
                    $this->db->run(
                        "INSERT INTO warranties(serial,product_id,order_id,starts_at,expires_at,status,id) VALUES(?,?,?,?,?,?,?)",
                        [...$v, $id],
                    );
                }
            } elseif ($kind === "reviews") {
                need(
                    $key &&
                        in_array(
                            $d["status"] ?? "",
                            ["approved", "rejected"],
                            true,
                        ),
                );
                $this->db->run("UPDATE reviews SET status=? WHERE id=?", [
                    $d["status"],
                    $id,
                ]);
            } elseif ($kind === "contacts") {
                need(
                    $key &&
                        in_array(
                            $d["status"] ?? "",
                            ["new", "read", "answered"],
                            true,
                        ),
                );
                $this->db->run("UPDATE contacts SET status=? WHERE id=?", [
                    $d["status"],
                    $id,
                ]);
            } elseif ($kind === "users") {
                $this->db->lock("SELECT id FROM settings WHERE id=?", [
                    "schema_version",
                ]);
                need($key, "ساخت حساب از مسیر ثبت‌نام است.");
                $old = $this->db->lock("SELECT * FROM users WHERE id=?", [$id]);
                need($old, "کاربر پیدا نشد.", 404);
                $role = $d["role"] ?? $old["role"];
                need(in_array($role, ["admin", "manager", "customer"], true));
                need(!array_key_exists("active", $d) || is_bool($d["active"]), "وضعیت حساب معتبر نیست.");
                $active = isset($d["active"])
                    ? (int) (bool) $d["active"]
                    : (int) $old["active"];
                if (
                    $old["role"] === "admin" && (int) $old["active"] === 1 &&
                    (!$active || $role !== "admin")
                ) {
                    need(
                        (int) $this->db->get(
                            "SELECT COUNT(*) n FROM users WHERE role='admin' AND active=1",
                        )["n"] > 1,
                        "آخرین مدیر اصلی قابل غیرفعال‌کردن نیست.",
                    );
                }
                need($actor["id"] !== $id || ($role === "admin" && $active),
                    "برای تغییر دسترسی حساب مدیر فعلی از یک مدیر اصلی دیگر استفاده کنید.", 409);
                $this->db->run(
                    "UPDATE users SET name=?,role=?,active=?,updated_at=? WHERE id=?",
                    [
                        txt($d["name"] ?? $old["name"], 2, 120),
                        $role,
                        $active,
                        dt(),
                        $id,
                    ],
                );
                if (
                    $role !== $old["role"] ||
                    $active !== (int) $old["active"]
                ) {
                    $this->db->run("DELETE FROM sessions WHERE user_id=?", [$id]);
                    $this->shop->audit($actor, "user.access_changed", $id, [
                        "old_role" => $old["role"], "role" => $role, "old_active" => (int) $old["active"], "active" => $active,
                    ]);
                }
            }
            $this->shop->audit($actor, $kind . ".saved", $id);
            return ["id" => $id];
        });
    }
}
