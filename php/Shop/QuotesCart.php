<?php
declare(strict_types=1);

trait QuotesCart
{
    public function publicBundles(): array
    {
        $rows = $this->db->all("SELECT * FROM bundles WHERE active=1 ORDER BY title,id");
        if (!$rows) return [];
        $store = $this->setting("store");
        $freight = ($store["shipping_mode"] ?? "") === "weight" ? $this->setting("freight", null) : null;
        $grams = $freight ? "w.grams" : "NULL AS grams";
        $join = $freight ? "LEFT JOIN shipping_weights w ON w.product_id=p.id" : "";
        $parts = $products = $weights = [];
        foreach ($this->db->all(
            "SELECT i.bundle_id,i.product_id,i.qty,p.title,p.brand_id,p.price_toman,p.stock,p.active,$grams
             FROM bundle_items i JOIN bundles b ON b.id=i.bundle_id JOIN products p ON p.id=i.product_id
             $join WHERE b.active=1 ORDER BY i.bundle_id,i.product_id",
        ) as $line) {
            $pid = $line["product_id"];
            $parts[$line["bundle_id"]][] = ["product_id" => $pid, "qty" => $line["qty"]];
            $products[$pid] = ["id" => $pid, "price" => $line["brand_id"] === self::CONTACT_BRAND ? null : (int)$line["price_toman"]] + $line;
            $weights[$pid] = $line["grams"];
        }
        foreach ($rows as &$row) {
            $key = $row["id"];
            $row["items"] = $parts[$key] ?? [];
            $data = ["items" => [["kind" => "bundle", "id" => $key, "qty" => 1]]];
            try {
                $snapshot = compact("store", "freight", "weights", "products") + ["bundle" => $row];
                $row["price"] = $this->calculateQuote($data, false, $snapshot)["subtotal"];
                $row["available"] = true;
            } catch (HttpError $e) {
                $row["price"] = null;
                $row["available"] = false;
            }
        }
        return $rows;
    }

    public function quote(array $d, bool $locked = false): array
    {
        return $this->calculateQuote($d, $locked, null);
    }

    // Only publicBundles can supply a snapshot. Checkout always reads live inventory.
    private function calculateQuote(array $d, bool $locked, ?array $snapshot): array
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
        $products = $snapshot["products"] ?? [];
        $bundles = $snapshot ? [$snapshot["bundle"]["id"] => $snapshot["bundle"]] : [];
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
                $parts = $snapshot["bundle"]["items"] ?? $this->db->all(
                    "SELECT * FROM bundle_items WHERE bundle_id=? ORDER BY product_id" .
                        ($locked && $this->db->driver === "mysql" ? " FOR UPDATE" : ""),
                    [$key],
                );
                need(count($parts) > 0, "قطعات پکیج هنوز مشخص نشده‌اند.", 409);
                $raw = 0;
                $partLines = [];
                foreach ($parts as $c) {
                    $p = $products[$c["product_id"]] ??= $this->product($c["product_id"]);
                    need($p["price"] !== null, self::CONTACT_PRICE, 409);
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
                need($p["price"] !== null, self::CONTACT_PRICE, 409);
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
        $prices = $snapshot ? [] : array_column($products, "price", "id");
        need($subtotal <= 1000000000000, "مبلغ کالاها از سقف سفارش بیشتر است.");
        ksort($required);
        foreach ($required as $pid => $qty) {
            $p = $snapshot ? $products[$pid] : ($locked
                ? $this->db->lock("SELECT * FROM products WHERE id=?", [$pid])
                : $this->db->get("SELECT * FROM products WHERE id=?", [$pid]));
            need(
                $p && (int) $p["active"] === 1 && (int) $p["stock"] >= $qty,
                $p ? "موجودی «" . $p["title"] . "» کافی نیست." : "یکی از کالاهای سبد دیگر در دسترس نیست.",
                409,
            );
            need(
                $snapshot !== null || (int) $p["price_toman"] === $prices[$pid],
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
        $settings = $snapshot["store"] ?? $this->setting("store");
        $delivery = match ($settings["shipping_mode"] ?? "") {
            "kerman" => Freight::kerman($this, $required, $d, $locked),
            "weight" => ($snapshot ? Freight::calculate($required, "", $snapshot["freight"], $snapshot["weights"])
                : Freight::quote($this, $required, $d, $locked)),
            default => CheckoutPolicy::shipping($settings, $subtotal),
        };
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
        $payment = CheckoutPolicy::methods($settings, $this->cfg, $total);
        if (!empty($delivery["needs_province"]) || !empty($delivery["pending"])) {
            $payment = array_fill_keys(array_keys($payment), false);
        }
        if ($delivery["mode"] === "kerman" && $delivery["carrier"] !== "local") $payment["cod"] = false;
        return [
            "items" => $display,
            "expanded_items" => $lines,
            "required_stock" => $required,
            "subtotal" => $subtotal,
            "coupon_amount" => $discount,
            "shipping_amount" => $shipping,
            "shipping" => $delivery,
            "checkout_paused" => !empty($settings["checkout_paused"]),
            "payment" => $payment,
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
