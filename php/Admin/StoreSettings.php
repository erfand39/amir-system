<?php
declare(strict_types=1);

trait StoreSettings
{
    public function settings(array $d, array $s): array
    {
        $actor = $this->shop->admin($s, true);
        return $this->db->tx(function () use ($d, $actor) {
            $row = $this->db->lock("SELECT value FROM settings WHERE id=?", ["store"]);
            $old = decode_json($row["value"]);
            $out = Brand::update(Guides::update($old, $d), $d);
            foreach (
                ["name", "tagline", "phone", "email", "address", "hours", "about"]
                as $k
            ) {
                if (isset($d[$k])) {
                    $out[$k] = txt($d[$k], 0, $k === "about" ? 5000 : 500);
                }
            }
            foreach (
                ["shipping_fee", "free_shipping_from", "installation_free_from", "cod_max_total"]
                as $k
            ) {
                if (isset($d[$k])) {
                    $out[$k] = integer_value($d[$k]);
                }
            }
            if (array_key_exists("shipping_mode", $d)) {
                need(in_array($d["shipping_mode"], CheckoutPolicy::SHIPPING_MODES, true), "روش محاسبه ارسال معتبر نیست.");
                if ($d["shipping_mode"] === "weight") {
                    need($this->shop->setting("freight", null), "ابتدا تعرفه و وزن پیش‌فرض ارسال را ذخیره کنید.", 409);
                }
                $out["shipping_mode"] = $d["shipping_mode"];
            }
            foreach (["cod_enabled", "transfer_enabled"] as $k) {
                if (isset($d[$k])) {
                    need(is_bool($d[$k]), "وضعیت روش پرداخت معتبر نیست.");
                    $out[$k] = $d[$k];
                }
            }
            if (array_key_exists("checkout_paused", $d)) {
                need(is_bool($d["checkout_paused"]), "وضعیت ثبت سفارش معتبر نیست.");
                $out["checkout_paused"] = $d["checkout_paused"];
            }
            if (isset($d["cod_reservation_hours"])) {
                $out["cod_reservation_hours"] = integer_value($d["cod_reservation_hours"], 1, 168);
            }
            if (isset($d["transfer_instructions"])) {
                $out["transfer_instructions"] = txt($d["transfer_instructions"], 0, 1000);
            }
            if ($out["transfer_enabled"] && (isset($d["transfer_enabled"]) || isset($d["transfer_instructions"]))) {
                need(!empty($out["transfer_instructions"]), "برای فعال‌سازی واریز بانکی، راهنمای واریز را ثبت کنید.");
            }
            if (isset($d["currency_rate"])) {
                $out["currency_rate"] = integer_value(
                    $d["currency_rate"],
                    1000,
                    100000000,
                );
            }
            foreach (["latitude", "longitude"] as $k) {
                if (array_key_exists($k, $d)) {
                    need(
                        $d[$k] === null ||
                            (is_numeric($d[$k]) &&
                                abs((float) $d[$k]) <=
                                    ($k === "latitude" ? 90 : 180)),
                        "مختصات معتبر نیست.",
                    );
                    $out[$k] = $d[$k] === null ? null : (float) $d[$k];
                }
            }
            if (array_key_exists("latitude", $d) || array_key_exists("longitude", $d)) {
                need(isset($out["latitude"]) === isset($out["longitude"]), "عرض و طول جغرافیایی را با هم وارد کنید.");
            }
            $checkoutEdit = array_intersect(array_keys($d), [
                "checkout_paused", "cod_enabled", "cod_max_total", "transfer_enabled", "transfer_instructions",
            ]);
            if ($checkoutEdit && !empty($this->shop->cfg["production"]) && empty($out["checkout_paused"])) {
                $methods = CheckoutPolicy::methods($out, $this->shop->cfg);
                need(in_array(true, $methods, true),
                    "پیش از باز کردن سفارش‌گیری یک روش پرداخت فعال کنید یا ثبت سفارش را متوقف نگه دارید.", 409);
                need(!$methods["cod"] || empty($out["cod_max_total"]) || $methods["transfer"] || $methods["online"],
                    "برای مبلغ بالاتر از سقف پرداخت در محل، روش پرداخت دیگری فعال کنید یا سقف را بردارید.", 409);
            }
            $this->shop->settingSave("store", $out);
            if ($out["currency_rate"] !== $old["currency_rate"]) {
                foreach (
                    $this->db->all(
                        "SELECT * FROM products WHERE pricing_mode='usd' ORDER BY id",
                    )
                    as $p
                ) {
                    $this->db->run(
                        "UPDATE products SET price_toman=?,version=version+1,updated_at=? WHERE id=?",
                        [
                            (int) round(
                                ((float) $p["price_usd"] -
                                    (float) $p["discount_usd"]) *
                                    $out["currency_rate"],
                            ),
                            dt(),
                            $p["id"],
                        ],
                    );
                }
            }
            $this->shop->audit($actor, "settings.updated", "store", [
                "keys" => array_keys($d),
            ]);
            return $out;
        });
    }
}
