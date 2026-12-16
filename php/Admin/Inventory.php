<?php
declare(strict_types=1);

trait Inventory
{
    public function stock(array $d, array $s): array
    {
        $actor = $this->shop->admin($s);
        $amount = integer_value($d["quantity"] ?? null, 0, 1000000);
        $type = $d["type"] ?? "";
        need(in_array($type, ["in", "out", "adjust"], true));
        need($type === "adjust" || $amount > 0);
        $key = txt($d["event_key"] ?? "", 16, 100);
        need(preg_match('/^[A-Za-z0-9_-]{16,100}$/D', $key), "شناسه رسید معتبر نیست.");
        $event = "manual:" . $key;
        $productId = txt($d["product_id"] ?? "", 1, 64);
        $notes = txt($d["notes"] ?? "", 0, 500);
        return $this->db->tx(function () use (
            $d,
            $actor,
            $amount,
            $type,
            $event,
            $productId,
            $notes,
        ) {
            $p = $this->db->lock("SELECT * FROM products WHERE id=?", [$productId]);
            need($p, "کالا پیدا نشد.", 404);
            $prev = $this->db->get(
                "SELECT m.*,d.notes FROM stock_movements m LEFT JOIN stock_receipt_details d ON d.event_key=m.event_key WHERE m.event_key=?",
                [$event],
            );
            if ($prev) {
                need(
                    $prev["product_id"] === $p["id"] &&
                        $prev["reason"] === "manual_" . $type &&
                        ($prev["notes"] === null || $prev["notes"] === $notes) &&
                        ($type === "adjust"
                            ? (int) $prev["balance"] === $amount
                            : (int) $prev["delta"] ===
                                ($type === "in" ? $amount : -$amount)),
                    "شناسه عملیات برای رسید دیگری استفاده شده است.",
                    409,
                );
                return ["stock" => (int) $prev["balance"]];
            }
            if ($type === "adjust") {
                need(integer_value($d["expected_stock"] ?? null, 0, 2147483647) === (int) $p["stock"],
                    "موجودی از زمان بازکردن رسید تغییر کرده است. مقدار فعلی را دوباره بررسی کنید.", 409);
            }
            $balance =
                $type === "adjust"
                    ? $amount
                    : (int) $p["stock"] + ($type === "in" ? $amount : -$amount);
            need($balance >= 0, "خروج بیشتر از موجودی قابل فروش است.", 409);
            need($balance <= 2147483647, "موجودی از سقف قابل ثبت بیشتر است.", 409);
            $this->db->run(
                "UPDATE products SET stock=?,version=version+1,updated_at=? WHERE id=?",
                [$balance, dt(), $p["id"]],
            );
            $this->shop->movement(
                $p["id"],
                $balance - (int) $p["stock"],
                $balance,
                "manual_" . $type,
                $event,
                null,
                $actor,
            );
            $this->db->run("INSERT INTO stock_receipt_details(event_key,notes) VALUES(?,?)", [$event, $notes]);
            $this->shop->audit($actor, "stock.adjusted", $p["id"], [
                "from" => $p["stock"],
                "to" => $balance,
                "event_key" => $event,
            ]);
            return ["stock" => $balance];
        });
    }
    private function saveInventoryMetadata(string $product, array $data): void
    {
        if (!array_intersect_key($data, array_flip(["sku", "shelf", "reorder_level"]))) {
            return;
        }
        $old = $this->db->get("SELECT * FROM product_inventory WHERE product_id=?", [$product]);
        $sku = strtoupper(en(txt($data["sku"] ?? $old["sku"] ?? "", 0, 64)));
        need($sku === "" || preg_match('/^[A-Z0-9][A-Z0-9._-]*$/D', $sku),
            "کد کالا باید با حرف انگلیسی یا عدد شروع شود و فقط از حروف، عدد، نقطه، خط تیره و زیرخط تشکیل شود.");
        $shelf = txt($data["shelf"] ?? $old["shelf"] ?? "", 0, 120);
        $level = integer_value($data["reorder_level"] ?? $old["reorder_level"] ?? 3, 0, 1000000);
        if ($sku !== "") {
            need(!$this->db->get("SELECT product_id FROM product_inventory WHERE sku=? AND product_id<>?", [$sku, $product]),
                "کد کالا قبلاً ثبت شده است.", 409);
        }
        $values = [$sku === "" ? null : $sku, $shelf, $level, $product];
        if ($old) {
            $this->db->run("UPDATE product_inventory SET sku=?,shelf=?,reorder_level=? WHERE product_id=?", $values);
        } else {
            $this->db->run("INSERT INTO product_inventory(sku,shelf,reorder_level,product_id) VALUES(?,?,?,?)", $values);
        }
    }
}
