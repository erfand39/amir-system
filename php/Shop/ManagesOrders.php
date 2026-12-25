<?php
declare(strict_types=1);

trait ManagesOrders
{
    public function release(array $o, string $reason, $actor): void
    {
        if ($o["stock_released"]) {
            return;
        }
        $items = $this->db->all(
            "SELECT product_id,SUM(qty) qty FROM order_items WHERE order_id=? GROUP BY product_id ORDER BY product_id",
            [$o["id"]],
        );
        foreach ($items as $i) {
            $p = $this->db->lock("SELECT stock FROM products WHERE id=?", [
                $i["product_id"],
            ]);
            $balance = (int) $p["stock"] + (int) $i["qty"];
            $this->db->run(
                "UPDATE products SET stock=?,version=version+1,updated_at=? WHERE id=?",
                [$balance, dt(), $i["product_id"]],
            );
            $this->movement(
                $i["product_id"],
                (int) $i["qty"],
                $balance,
                $reason,
                $o["id"] . ":release:" . $i["product_id"],
                $o["id"],
                $actor,
            );
        }
        if ($o["coupon_id"]) {
            $this->db->run(
                "UPDATE coupons SET used_count=CASE WHEN used_count>0 THEN used_count-1 ELSE 0 END WHERE id=?",
                [$o["coupon_id"]],
            );
        }
        $this->db->run("UPDATE orders SET stock_released=1 WHERE id=?", [
            $o["id"],
        ]);
    }
    public function nextOrderStatuses(array $o): array
    {
        $unpaid = $o["payment_status"] === "unpaid";
        $canFulfill = !$o["stock_released"] &&
            ($o["payment_status"] === "paid" || ($unpaid && $o["payment_method"] === "cod"));
        $next = match ($o["status"]) {
            "confirmed" => $canFulfill && ($o["payment_method"] !== "cod" || !$unpaid ||
                $o["expires_at"] === null || $o["expires_at"] > dt()) ? ["processing"] : [],
            "processing" => $canFulfill ? ["shipped"] : [],
            "shipped" => $o["payment_status"] === "paid" ? ["delivered"] : [],
            default => [],
        };
        if ($unpaid && in_array($o["status"], ["pending_payment", "confirmed", "processing"], true)) {
            $next[] = "cancelled";
        }
        return $next;
    }
    private function cancelLockedOrder(array $o, string $status, $actor): void
    {
        $this->release($o, $status === "expired" ? "order_expired" : "order_cancelled", $actor);
        $this->db->run("UPDATE orders SET status=?,updated_at=? WHERE id=?", [$status, dt(), $o["id"]]);
        $this->audit($actor, "order.status", $o["id"], ["from" => $o["status"], "to" => $status]);
    }
    public function transition(string $oid, string $next, array $s, array $d = []): array
    {
        $actor = $this->admin($s);
        return $this->db->tx(function () use ($oid, $next, $s, $actor, $d) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            need($o, "سفارش پیدا نشد.", 404);
            if ($o["status"] === $next) {
                if ($next === "shipped") {
                    $ship = $this->db->get("SELECT carrier,tracking_code FROM order_shipments WHERE order_id=?", [$oid]);
                    [$carrier, $tracking] = $this->shipmentData($d);
                    need($ship && $ship["carrier"] === $carrier && $ship["tracking_code"] === $tracking,
                        "اطلاعات ارسال قبلاً ثبت شده است.", 409);
                }
                return $this->order($oid, $s, true);
            }
            need(in_array($next, $this->nextOrderStatuses($o), true),
                "این تغییر وضعیت با مرحله سفارش یا وضعیت پرداخت سازگار نیست.", 409);
            if ($next === "cancelled") {
                $this->cancelLockedOrder($o, $next, $actor);
                return $this->order($oid, $s, true);
            }
            $now = dt();
            if ($next === "shipped") {
                [$carrier, $tracking] = $this->shipmentData($d);
                $this->db->run(
                    "INSERT INTO order_shipments(order_id,carrier,tracking_code,shipped_at) VALUES(?,?,?,?)",
                    [$oid, $carrier, $tracking, $now],
                );
            }
            if ($next === "delivered") {
                need($this->db->get("SELECT order_id FROM order_shipments WHERE order_id=?", [$oid]),
                    "پیش از ثبت تحویل، اطلاعات رهگیری ارسال را تکمیل کنید.", 409);
                need(!$this->db->get("SELECT order_id FROM shipment_exceptions WHERE order_id=? AND state IN ('failed','returned')", [$oid]),
                    "پیش از ثبت تحویل، ارسال مجدد مرسوله را ثبت کنید.", 409);
                $this->db->run("UPDATE order_shipments SET delivered_at=? WHERE order_id=?", [$now, $oid]);
            }
            if ($next === "processing" && $o["payment_method"] === "cod") {
                $this->db->run("UPDATE orders SET expires_at=NULL WHERE id=?", [$oid]);
            }
            $this->db->run("UPDATE orders SET status=?,updated_at=? WHERE id=?", [$next, $now, $oid]);
            $this->audit($actor, "order.status", $oid, ["from" => $o["status"], "to" => $next]);
            return $this->order($oid, $s, true);
        });
    }
    public function cancelByCustomer(string $oid, array $s): array
    {
        return $this->db->tx(function () use ($oid, $s) {
            $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$oid]);
            $this->requireOrderAccess($o, $s);
            if ($o["status"] !== "cancelled") {
                need($o["payment_status"] === "unpaid" &&
                    in_array($o["status"], ["pending_payment", "confirmed"], true) &&
                    !$this->db->get("SELECT order_id FROM order_transfer_receipts WHERE order_id=?", [$oid]),
                    "در این مرحله برای لغو با فروشگاه تماس بگیرید.", 409);
                $this->cancelLockedOrder($o, "cancelled", $s["user"] ?? null);
            }
            return $this->order($oid, $s);
        });
    }
    public function maintenanceFresh(): bool
    {
        $last = $this->setting("maintenance_last_success", null);
        return is_string($last) && $last >= later(-900) && $last <= dt();
    }

    public function expire(): void
    {
        $rows = $this->db->all(
            "SELECT id FROM orders WHERE status IN ('pending_payment','confirmed') AND payment_status='unpaid' AND expires_at<=? ORDER BY expires_at,id LIMIT 50",
            [dt()],
        );
        foreach ($rows as $row) {
            $this->db->tx(function () use ($row) {
                $o = $this->db->lock("SELECT * FROM orders WHERE id=?", [$row["id"]]);
                if ($o && in_array($o["status"], ["pending_payment", "confirmed"], true) &&
                    $o["payment_status"] === "unpaid" && $o["expires_at"] !== null && $o["expires_at"] <= dt()) {
                    $this->cancelLockedOrder($o, "expired", null);
                }
            });
        }
    }
    public function pruneExpiredState(): array
    {
        $now = dt();
        $idle = later(-$this->cfg["idle_minutes"] * 60);
        $removed = [];
        foreach ([
            "sessions" => ["expires_at<? OR last_seen<?", [$now, $idle]],
            "rate_limits" => ["window_end<?", [$now]],
            // Older random order IDs have no independent replay guard. Keep their keys.
            "idempotency_keys" => ["created_at<? AND order_id LIKE 'ord-k%'", [later(-30 * 86400)]],
        ] as $table => [$condition, $args]) {
            $ids = array_column($this->db->all(
                "SELECT id FROM $table WHERE $condition ORDER BY id LIMIT 500",
                $args,
            ), "id");
            $removed[$table] = 0;
            if ($ids) {
                $slots = implode(",", array_fill(0, count($ids), "?"));
                $removed[$table] = $this->db->run(
                    "DELETE FROM $table WHERE id IN ($slots) AND ($condition)",
                    array_merge($ids, $args),
                );
            }
        }
        return $removed;
    }
}
