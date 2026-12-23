<?php
declare(strict_types=1);

trait QuotesCart
{
    public function quote(array $d, bool $locked = false): array
    {
        $items = $d["items"] ?? null;
        need(
            is_array($items) && count($items) > 0 && count($items) <= 60,
            "سبد خرید خالی یا نامعتبر است.",
        );
        foreach ($items as $item) {
            need(is_array($item) && !array_is_list($item) && is_string($item["id"] ?? null) &&
                in_array($item["kind"] ?? "product", ["product", "bundle"], true), "اقلام سبد معتبر نیستند.");
        }
        usort(
            $items,
            fn($a, $b) => strcmp(
                (string) ($a["id"] ?? ""),
                (string) ($b["id"] ?? ""),
            ),
        );
        $required = [];
        $display = [];
        $lines = [];
        $subtotal = 0;
        $products = [];
        $bundles = [];
        foreach ($items as $item) {
            $qty = integer_value(
                $item["qty"] ?? ($item["quantity"] ?? null),
                1,
                99,
            );
            $key = txt($item["id"] ?? "", 1, 64);
            if (($item["kind"] ?? "") === "bundle") {
                $b = $bundles[$key] ??= $locked
                    ? $this->db->lock(
                        "SELECT * FROM bundles WHERE id=? AND active=1",
                        [$key],
                    )
                    : $this->db->get(
                        "SELECT * FROM bundles WHERE id=? AND active=1",
                        [$key],
                    );
                need($b, "این پکیج برای خرید فعال نیست.", 409);
                $parts = $this->db->all(
                    "SELECT * FROM bundle_items WHERE bundle_id=? ORDER BY product_id" .
                        ($locked && $this->db->driver === "mysql" ? " FOR UPDATE" : ""),
                    [$key],
                );
                need(count($parts) > 0, "قطعات پکیج هنوز مشخص نشده‌اند.", 409);
                $raw = 0;
                $partLines = [];
                foreach ($parts as $c) {
                    $p = $products[$c["product_id"]] ??= $this->product($c["product_id"]);
                    need($p["price"] > 0, "قیمت یکی از قطعات پکیج مشخص نشده است.", 409);
                    $n = (int) $c["qty"] * $qty;
                    $raw += $p["price"] * $n;
                    $partLines[] = [
                        "id" => $p["id"],
                        "title" => $p["title"],
                        "qty" => $n,
                        "unit_price" => $p["price"],
                        "line_total" => $p["price"] * $n,
                    ];
                    $required[$p["id"]] = ($required[$p["id"]] ?? 0) + $n;
                }
                need($raw > 0, "قیمت قطعات پکیج مشخص نشده است.", 409);
                need($raw <= 1000000000000, "مبلغ پکیج از سقف سفارش بیشتر است.");
                $discountFactor = 10000 - (int) $b["discount_bps"];
                $total = intdiv($raw * $discountFactor, 10000);
                $cumulative = 0;
                $allocated = 0;
                foreach ($partLines as $line) {
                    $cumulative += $line["line_total"];
                    $nextAllocation = intdiv($cumulative * $discountFactor, 10000);
                    $line["line_total"] = $nextAllocation - $allocated;
                    $allocated = $nextAllocation;
                    $lines[] = $line;
                }
                $display[] = [
                    "id" => $key,
                    "kind" => "bundle",
                    "title" => $b["title"],
                    "qty" => $qty,
                    "unit_price" => (int) floor($total / $qty),
                    "line_total" => $total,
                ];
                $subtotal += $total;
            } else {
                $p = $products[$key] ??= $this->product($key);
                need($p["price"] > 0, "قیمت کالا مشخص نشده است.", 409);
                $required[$p["id"]] = ($required[$p["id"]] ?? 0) + $qty;
                $line = [
                    "id" => $p["id"],
                    "title" => $p["title"],
                    "qty" => $qty,
                    "unit_price" => $p["price"],
                    "line_total" => $p["price"] * $qty,
                ];
                $lines[] = $line;
                $display[] = array_merge($line, [
                    "kind" => "product",
                    "image" => $p["image"],
                ]);
                $subtotal += $line["line_total"];
            }
        }
        $prices = array_column($products, "price", "id");
        need($subtotal <= 1000000000000, "مبلغ کالاها از سقف سفارش بیشتر است.");
        ksort($required);
        foreach ($required as $pid => $qty) {
            $p = $locked
                ? $this->db->lock("SELECT * FROM products WHERE id=?", [$pid])
                : $this->db->get("SELECT * FROM products WHERE id=?", [$pid]);
            need(
                $p && (int) $p["active"] === 1 && (int) $p["stock"] >= $qty,
                $p ? "موجودی «" . $p["title"] . "» کافی نیست." : "یکی از کالاهای سبد دیگر در دسترس نیست.",
                409,
            );
            need(
                (int) $p["price_toman"] === $prices[$pid],
                "قیمت «" . $p["title"] . "» تغییر کرده است؛ سبد را بررسی کنید.",
                409,
            );
        }
        $coupon = null;
        $discount = 0;
        if (!empty($d["coupon"])) {
            $code = strtoupper(txt($d["coupon"], 1, 64));
            $coupon = $locked
                ? $this->db->lock("SELECT * FROM coupons WHERE code=?", [$code])
                : $this->db->get("SELECT * FROM coupons WHERE code=?", [$code]);
            need(
                $coupon && (int) $coupon["active"] === 1,
                "کد تخفیف معتبر یا فعال نیست.",
            );
            need(
                (!$coupon["starts_at"] ||
                    calendar_stamp($coupon["starts_at"]) <= dt()) &&
                    (!$coupon["expires_at"] ||
                        calendar_stamp($coupon["expires_at"], true) >= dt()),
                "این کد در این زمان معتبر نیست.",
            );
            need(
                (int) $coupon["used_count"] < (int) $coupon["usage_limit"],
                "ظرفیت استفاده از کد تخفیف تکمیل شده است.",
            );
            need(
                $subtotal >= (int) $coupon["min_purchase"],
                "حداقل مبلغ این کد تخفیف رعایت نشده است.",
            );
            $discount =
                $coupon["type"] === "percentage"
                    ? intdiv($subtotal * (int) $coupon["value"], 100)
                    : (int) $coupon["value"];
            if ($coupon["max_discount"] !== null) {
                $discount = min($discount, (int) $coupon["max_discount"]);
            }
            $discount = min($subtotal, $discount);
        }
        $settings = $this->setting("store");
        $delivery = ($settings["shipping_mode"] ?? "") === "weight"
            ? Freight::quote($this, $required, $d, $locked)
            : CheckoutPolicy::shipping($settings, $subtotal);
        $shipping = $delivery["amount"];
        $service = null;
        $serviceAmount = 0;
        if (!empty($d["service_id"])) {
            $serviceId = txt($d["service_id"], 1, 64);
            $sql = "SELECT * FROM services WHERE id=? AND active=1";
            $service = $locked ? $this->db->lock($sql, [$serviceId]) : $this->db->get($sql, [$serviceId]);
            need($service, "خدمت انتخاب‌شده معتبر نیست.");
            $serviceAmount =
                $subtotal >= (int) $settings["installation_free_from"]
                    ? 0
                    : (int) $service["price_toman"];
        }
        $total = $subtotal - $discount + $shipping + $serviceAmount;
        need($total > 0 && $total <= 1000000000000, "مبلغ سفارش معتبر نیست.");
        return [
            "items" => $display,
            "expanded_items" => $lines,
            "required_stock" => $required,
            "subtotal" => $subtotal,
            "coupon_amount" => $discount,
            "shipping_amount" => $shipping,
            "shipping" => $delivery,
            "checkout_paused" => !empty($settings["checkout_paused"]),
            "payment" => !empty($delivery["needs_province"])
                ? ["cod" => false, "online" => false, "transfer" => false]
                : CheckoutPolicy::methods($settings, $this->cfg, $total),
            "cod_max_total" => $settings["cod_enabled"] ? (int) ($settings["cod_max_total"] ?? 0) : 0,
            "service_amount" => $serviceAmount,
            "total_amount" => $total,
            "coupon_id" => $coupon["id"] ?? null,
            "coupon_code" => $coupon["code"] ?? null,
            "service" => $service
                ? [
                    "id" => $service["id"],
                    "title" => $service["title"],
                    "amount" => $serviceAmount,
                ]
                : null,
            "currency" => "تومان",
        ];
    }
}
