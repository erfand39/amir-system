<?php
declare(strict_types=1);

trait PlacesOrders
{
    public function address(array $d): array
    {
        $m = mobile($d["mobile"] ?? ($d["phone"] ?? ""));
        need(preg_match('/^09\d{9}$/', $m), "شماره همراه معتبر نیست.");
        $postal = en($d["postal_code"] ?? "");
        need(preg_match('/^\d{10}$/', $postal), "کد پستی باید ۱۰ رقم باشد.");
        $province = Freight::province(txt($d["province"] ?? "", 2, 80));
        need($province !== null, "استان مقصد را انتخاب کنید.");
        return [
            "customer_name" => txt(
                $d["customer_name"] ?? ($d["name"] ?? ""),
                2,
                120,
            ),
            "mobile" => $m,
            "province" => $province,
            "city" => txt($d["city"] ?? "", 2, 80),
            "address" => txt($d["address"] ?? "", 10, 1000),
            "postal_code" => $postal,
        ];
    }
    // A previous guest cookie is proof for one specific receipt only. It never
    // becomes an authenticated session and never links unrelated orders.
    public function restoreGuestOrder(array $session, mixed $token, array $data): array
    {
        $message = "بازیابی سفارش ممکن نشد. شماره پیگیری و مرورگر خرید را بررسی کنید.";
        $oid = txt($data["id"] ?? "", 1, 64);
        $tracking = strtoupper(txt($data["tracking_code"] ?? "", 1, 64));
        need($this->cfg["secure"] && empty($session["user"]) && !empty($session["id"])
            && is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)
            && preg_match('/^ord-[a-f0-9]{32}$/D', $oid)
            && preg_match('/^AS-[A-F0-9]{32}$/D', $tracking), $message, 403);
        $old = hash("sha256", $token);
        $new = $session["id"];
        need($old !== $new, $message, 403);
        return $this->db->tx(function () use ($oid, $tracking, $old, $new, $message) {
            foreach ([$old, $new] as $id) {
                need($this->db->lock(
                    "SELECT id FROM sessions WHERE id=? AND user_id IS NULL AND expires_at>? AND last_seen>?",
                    [$id, dt(), later(-$this->cfg["idle_minutes"] * 60)],
                ), $message, 403);
            }
            $order = $this->db->lock(
                "SELECT tracking_code FROM orders WHERE id=? AND user_id IS NULL AND guest_session_id=?", [$oid, $old],
            );
            need($order && hash_equals($order["tracking_code"], $tracking), $message, 403);
            $this->db->run("UPDATE orders SET guest_session_id=? WHERE id=?", [$new, $oid]);
            foreach ($this->db->all("SELECT id FROM idempotency_keys WHERE order_id=?", [$oid]) as $row) {
                if (str_starts_with($row["id"], $old . ":")) {
                    $this->db->run("UPDATE idempotency_keys SET id=? WHERE id=?", [$new . substr($row["id"], 64), $row["id"]]);
                }
            }
            return ["id" => $oid];
        });
    }

    private function requireOrderAccess(?array $o, array $s): void
    {
        need($o, "سفارش پیدا نشد.", 404);
        need(
            ($o["user_id"] !== null && $o["user_id"] === ($s["user"]["id"] ?? null)) ||
                ($o["user_id"] === null && !empty($s["id"]) && $o["guest_session_id"] === $s["id"]),
            "اجازه دسترسی به این سفارش را ندارید.",
            403,
        );
    }
    public function order(string $oid, array $s, bool $admin = false): array
    {
        $o = $this->db->get("SELECT * FROM orders WHERE id=?", [$oid]);
        if ($admin) {
            $this->admin($s);
            need($o, "سفارش پیدا نشد.", 404);
        } else {
            $this->requireOrderAccess($o, $s);
        }
        $o["can_cancel"] = $o["payment_status"] === "unpaid" &&
            in_array($o["status"], ["pending_payment", "confirmed"], true);
        $o["items"] = $this->db->all(
            "SELECT i.*" . ($admin ? ",m.sku,m.shelf" : "") .
                " FROM order_items i " .
                ($admin ? "LEFT JOIN product_inventory m ON m.product_id=i.product_id " : "") .
                "WHERE i.order_id=? ORDER BY LENGTH(i.id),i.id",
            [$oid],
        );
        $o["quote"] = decode_json($o["quote_json"]);
        $o["shipment"] = $this->db->get("SELECT * FROM order_shipments WHERE order_id=?", [$oid]);
        $o["shipment_exception"] = $o["shipment"] ? $this->db->get(
            "SELECT state,updated_at" . ($admin ? ",notes" : "") . " FROM shipment_exceptions WHERE order_id=?",
            [$oid],
        ) : null;
        $o["transfer_receipt"] = $this->db->get("SELECT reference,submitted_at FROM order_transfer_receipts WHERE order_id=?", [$oid]);
        $o["can_cancel"] = $o["can_cancel"] && !$o["transfer_receipt"];
        $o["can_recheck_online"] = $o["payment_method"] === "online" && $o["payment_status"] === "unpaid" &&
            (bool) $this->db->get("SELECT id FROM payments WHERE order_id=? AND status='pending' AND authority IS NOT NULL LIMIT 1", [$oid]);
        $o["payment_uncertain"] = $o["payment_method"] === "online" && $o["payment_status"] === "unpaid" &&
            (bool) $this->db->get("SELECT id FROM payments WHERE order_id=? AND status IN ('requesting','unknown') LIMIT 1", [$oid]);
        unset($o["quote_json"], $o["guest_session_id"]);
        if ($admin) {
            $o["refund_balance"] = (int)$o["total_amount"] - $this->refundedAmount($oid);
            $o["item_returns"] = $this->db->all(
                "SELECT r.*,i.title,p.amount refund_amount,p.reference refund_reference
                 FROM order_item_returns r JOIN order_items i ON i.id=r.order_item_id
                 LEFT JOIN payments p ON p.id=r.refund_payment_id WHERE i.order_id=? ORDER BY r.created_at,r.id",
                [$oid],
            );
            $o["next_statuses"] = $this->nextOrderStatuses($o);
            if (in_array($o["shipment_exception"]["state"] ?? "", ["failed", "returned"], true)) {
                $o["next_statuses"] = array_values(array_diff($o["next_statuses"], ["delivered"]));
            }
            $o["unresolved_payments"] = $o["payment_method"] === "online" && $o["payment_status"] === "unpaid"
                ? $this->db->all(
                    "SELECT id,status,updated_at FROM payments WHERE order_id=? AND authority IS NULL
                     AND (status='unknown' OR (status='requesting' AND updated_at<=?)) ORDER BY updated_at,id",
                    [$oid, later(-120)],
                )
                : [];
            $o["events"] = $this->db->all(
                "SELECT a.action,a.details_json,a.created_at,u.name actor FROM audit_logs a LEFT JOIN users u ON u.id=a.actor_id WHERE a.entity_id=? ORDER BY a.created_at,a.id",
                [$oid],
            );
        }
        foreach (
            [
                "subtotal",
                "coupon_amount",
                "shipping_amount",
                "service_amount",
                "total_amount",
            ]
            as $key
        ) {
            $o[$key] = (int) $o[$key];
        }
        return $o;
    }
    public function movement(
        string $pid,
        int $delta,
        int $balance,
        string $reason,
        string $event,
        ?string $oid = null,
        $actor = null,
    ): void {
        $this->db->run(
            "INSERT INTO stock_movements(id,product_id,order_id,delta,balance,reason,event_key,actor_id,created_at) VALUES(?,?,?,?,?,?,?,?,?)",
            [
                uid("stock-"),
                $pid,
                $oid,
                $delta,
                $balance,
                $reason,
                $event,
                $actor["id"] ?? null,
                dt(),
            ],
        );
    }
    // The primary key remains a replay guard after maintenance drops the short-lived response cache.
    public static function scopedOrderId(string $scope): string
    {
        return "ord-k" . substr(hash("sha256", $scope), 0, 32);
    }

    public function createOrder(array $d, array $s, string $key): array
    {
        need(
            preg_match('/^[a-zA-Z0-9_-]{16,100}$/', $key),
            "شناسه عملیات معتبر نیست.",
        );
        $scope = ($s["user"]["id"] ?? $s["id"]) . ":" . $key;
        $requestHash = hash("sha256", encode_json($d));
        $previous = function () use ($scope, $requestHash, $s) {
            $p = $this->db->get("SELECT * FROM idempotency_keys WHERE id=?", [
                $scope,
            ]);
            if ($p) {
                need(
                    hash_equals($p["request_hash"], $requestHash),
                    "این شناسه قبلاً برای سفارش دیگری استفاده شده است.",
                    409,
                );
                return $this->order($p["order_id"], $s);
            }
            need(!$this->db->get("SELECT id FROM orders WHERE id=?", [self::scopedOrderId($scope)]),
                "مهلت تکرار این سفارش گذشته است. سفارش قبلی را پیگیری کنید.", 409);
            return null;
        };
        if ($old = $previous()) {
            return $old;
        }
        try {
            return $this->db->tx(function () use (
                $d,
                $s,
                $scope,
                $requestHash,
                $previous,
            ) {
                if (empty($s["user"])) {
                    need($this->db->lock("SELECT id FROM sessions WHERE id=?", [$s["id"]]),
                        "نشست شما تغییر کرده است؛ صفحه را تازه کنید.", 419);
                }
                // Take a shared read before the first snapshot so a concurrent
                // pause or tariff edit cannot be missed during checkout.
                if ($this->db->driver === "mysql") {
                    $this->db->get("SELECT id FROM settings WHERE id='store' LOCK IN SHARE MODE");
                }
                if ($old = $previous()) {
                    return $old;
                }
                $a = $this->address($d);
                $method = $d["payment_method"] ?? "";
                need(
                    in_array($method, ["online", "cod", "transfer"], true),
                    "روش پرداخت معتبر نیست.",
                );
                $settings = $this->setting("store");
                need(empty($settings["checkout_paused"]), "ثبت سفارش جدید موقتاً متوقف است.", 409);
                $q = $this->quote($d, true);
                need(
                    $q["payment"][$method],
                    "روش پرداخت انتخابی برای این سفارش در دسترس نیست. روش دیگری انتخاب کنید.",
                    409,
                );
                if ($method === "transfer") {
                    $q["transfer_instructions"] = $settings["transfer_instructions"] ?? "";
                }
                if (isset($d["expected_total"])) {
                    need(
                        integer_value($d["expected_total"]) ===
                            $q["total_amount"],
                        "مبلغ سفارش تغییر کرده است؛ سبد را دوباره بررسی کنید.",
                        409,
                    );
                }
                $oid = self::scopedOrderId($scope);
                $tracking = strtoupper(uid("AS-"));
                $this->db->run(
                    "INSERT INTO orders(id,tracking_code,user_id,guest_session_id,customer_name,mobile,province,city,address,postal_code,status,payment_method,payment_status,subtotal,coupon_amount,shipping_amount,service_amount,total_amount,coupon_id,stock_released,quote_json,created_at,updated_at,expires_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
                    [
                        $oid,
                        $tracking,
                        $s["user"]["id"] ?? null,
                        $s["id"],
                        $a["customer_name"],
                        $a["mobile"],
                        $a["province"],
                        $a["city"],
                        $a["address"],
                        $a["postal_code"],
                        $method === "cod" ? "confirmed" : "pending_payment",
                        $method,
                        "unpaid",
                        $q["subtotal"],
                        $q["coupon_amount"],
                        $q["shipping_amount"],
                        $q["service_amount"],
                        $q["total_amount"],
                        $q["coupon_id"],
                        0,
                        encode_json($q),
                        dt(),
                        dt(),
                        match ($method) {
                            "online" => later(1800),
                            "transfer" => later(86400),
                            "cod" => later((int) ($settings["cod_reservation_hours"] ?? 24) * 3600),
                        },
                    ],
                );
                foreach ($q["expanded_items"] as $i => $line) {
                    $this->db->run(
                        "INSERT INTO order_items(id,order_id,product_id,title,qty,unit_price,line_total) VALUES(?,?,?,?,?,?,?)",
                        [
                            $oid . "-" . $i,
                            $oid,
                            $line["id"],
                            $line["title"],
                            $line["qty"],
                            $line["unit_price"],
                            $line["line_total"],
                        ],
                    );
                }
                foreach ($q["required_stock"] as $pid => $qty) {
                    $p = $this->db->lock(
                        "SELECT stock FROM products WHERE id=?",
                        [$pid],
                    );
                    $balance = (int) $p["stock"] - $qty;
                    need($balance >= 0, "موجودی تغییر کرده است.", 409);
                    $this->db->run(
                        "UPDATE products SET stock=?,version=version+1,updated_at=? WHERE id=?",
                        [$balance, dt(), $pid],
                    );
                    $this->movement(
                        $pid,
                        -$qty,
                        $balance,
                        "order_reserved",
                        $oid . ":reserve:" . $pid,
                        $oid,
                        $s["user"] ?? null,
                    );
                }
                if ($q["coupon_id"]) {
                    $this->db->run(
                        "UPDATE coupons SET used_count=used_count+1 WHERE id=?",
                        [$q["coupon_id"]],
                    );
                }
                $this->db->run(
                    "INSERT INTO idempotency_keys(id,request_hash,order_id,created_at) VALUES(?,?,?,?)",
                    [$scope, $requestHash, $oid, dt()],
                );
                $this->audit($s["user"] ?? null, "order.created", $oid, [
                    "method" => $method,
                    "total" => $q["total_amount"],
                ]);
                return $this->order($oid, $s);
            });
        } catch (Throwable $e) {
            if ($old = $previous()) {
                return $old;
            }
            throw $e;
        }
    }
}
