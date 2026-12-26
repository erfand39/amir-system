<?php
declare(strict_types=1);

final class Freight
{
    public const PROVINCES = [
        "آذربایجان شرقی", "آذربایجان غربی", "اردبیل", "اصفهان", "البرز", "ایلام", "بوشهر",
        "تهران", "چهارمحال و بختیاری", "خراسان جنوبی", "خراسان رضوی", "خراسان شمالی",
        "خوزستان", "زنجان", "سمنان", "سیستان و بلوچستان", "فارس", "قزوین", "قم", "کردستان",
        "کرمان", "کرمانشاه", "کهگیلویه و بویراحمد", "گلستان", "گیلان", "لرستان", "مازندران",
        "مرکزی", "هرمزگان", "همدان", "یزد",
    ];

    // Normalize spelling only. Never infer a shipping zone from a city or a partial name.
    public static function province(string $value): ?string
    {
        $normalize = static function (string $text): string {
            $text = strtr(trim($text), ["ي" => "ی", "ى" => "ی", "ك" => "ک", "آ" => "ا"]);
            $text = preg_replace('/^استان[\s\x{200C}]+/u', '', $text);
            return preg_replace('/[\s\p{Mn}\x{200C}\x{200D}\x{0640}]+/u', '', $text);
        };
        static $names;
        if ($names === null) $names = array_combine(array_map($normalize, self::PROVINCES), self::PROVINCES);
        return $names[$normalize($value)] ?? null;
    }

    public static function editor(Shop $shop): array
    {
        try {
            $items = $shop->db->all("SELECT p.id,p.title,w.grams FROM products p
                LEFT JOIN shipping_weights w ON p.id=w.product_id ORDER BY p.title,p.id");
        } catch (PDOException $error) {
            if (($error->errorInfo[1] ?? null) == 1146 || str_contains($error->getMessage(), "no such table")) {
                return ["migration_required" => true];
            }
            throw $error;
        }
        return ["provinces" => self::PROVINCES, "items" => $items, "config" => $shop->setting("freight", null)];
    }

    public static function save(Shop $shop, array $actor, array $data): array
    {
        $pair = function ($row) {
            need(is_array($row), "تعرفه معتبر نیست.");
            return ["first" => integer_value($row["first"] ?? null, 0, 100000000),
                "extra" => integer_value($row["extra"] ?? null, 0, 100000000)];
        };
        $config = [
            "default_grams" => integer_value($data["default_grams"] ?? null, 1, 1000000),
            "base" => $pair($data["base"] ?? null), "rates" => [],
        ];
        need(is_array($data["rates"] ?? null) && is_array($data["weights"] ?? null), "اطلاعات ارسال ناقص است.");
        foreach ($data["rates"] as $province => $row) {
            need(in_array($province, self::PROVINCES, true), "استان معتبر نیست.");
            $config["rates"][$province] = $pair($row);
        }
        $db = $shop->db;
        return $db->tx(function () use ($shop, $db, $actor, $data, $config) {
            $db->lock("SELECT id FROM settings WHERE id='store'");
            foreach ($data["weights"] as $row) {
                need(is_array($row) && array_key_exists("grams", $row), "وزن نامعتبر است.");
                $id = txt($row["id"] ?? "", 1, 64);
                need($db->get("SELECT id FROM products WHERE id=?", [$id]), "شناسه کالا معتبر نیست.");
                $db->run("DELETE FROM shipping_weights WHERE product_id=?", [$id]);
                if ($row["grams"] !== null) {
                    $db->run("INSERT INTO shipping_weights(product_id,grams) VALUES(?,?)",
                        [$id, integer_value($row["grams"], 1, 1000000)]);
                }
            }
            $shop->settingSave("freight", $config);
            $shop->audit($actor, "shipping.updated", "store", ["weights_changed" => count($data["weights"])]);
            return ["saved" => true];
        });
    }

    public static function localCity(string $province, string $city): bool
    {
        return $province === "کرمان" && in_array(strtr(trim($city), ["ك" => "ک"]), ["کرمان", "شهر کرمان"], true);
    }

    public static function kerman(Shop $shop, array $required, array $data, bool $final): array
    {
        $province = txt($data["province"] ?? "", 0, 80);
        if ($province !== "") $province = self::province($province);
        need($province !== null, "استان معتبر نیست.");
        $city = txt($data["city"] ?? "", 0, 80);
        $local = self::localCity($province, $city);
        $carrier = txt($data["carrier"] ?? "", 0, 20);
        $ready = $province !== "" && mb_strlen($city) >= 2;
        $choices = [];
        $post = null;
        if ($ready && $local) {
            $choices = ["local" => "ارسال رایگان در شهر کرمان"];
            if (!$final && $carrier === "") $carrier = "local";
        } elseif ($ready) {
            $choices = ["tipax" => "تیپاکس (پس‌کرایه)", "mahex" => "ماهکس (پس‌کرایه)"];
            if ($shop->setting("freight", null)) {
                $post = self::quote($shop, $required, $data, false);
                if ($post["amount"] > 0) $choices["post"] = "پست";
            }
        }
        if ($final) {
            need(isset($data["expected_total"]), "مبلغ نهایی را دوباره بررسی کنید.", 409);
            need(isset($choices[$carrier]), "روش ارسال برای این مقصد معتبر نیست.", 409);
        }
        if (!isset($choices[$carrier])) $carrier = "";
        return [
            "mode" => "kerman", "province" => $province, "city" => $city,
            "carrier" => $carrier, "choices" => $choices, "label" => $choices[$carrier] ?? "",
            "pending" => $carrier === "", "collect" => in_array($carrier, ["tipax", "mahex"], true),
            "amount" => $carrier === "post" ? $post["amount"] : 0,
        ] + ($carrier === "post" ? $post : []);
    }

    public static function quote(Shop $shop, array $required, array $data, bool $final): array
    {
        $config = $shop->setting("freight", null);
        need($config, "تعرفه ارسال وزنی هنوز تنظیم نشده است.", 409);
        $province = txt($data["province"] ?? "", 0, 80);
        if ($province !== "") $province = self::province($province);
        need($province !== null && (!$final || $province !== ""), "استان مقصد را انتخاب کنید.");
        if ($final) need(isset($data["expected_total"]), "هزینه ارسال را دوباره بررسی کنید.", 409);
        $slots = implode(",", array_fill(0, count($required), "?"));
        $weights = array_column($shop->db->all(
            "SELECT product_id,grams FROM shipping_weights WHERE product_id IN ($slots)", array_keys($required)
        ), "grams", "product_id");
        return self::calculate($required, $province, $config, $weights);
    }

    public static function calculate(array $required, string $province, ?array $config, array $weights): array
    {
        need($config, "تعرفه ارسال وزنی هنوز تنظیم نشده است.", 409);
        $grams = 0;
        foreach ($required as $id => $qty) {
            $grams += ($weights[$id] ?? $config["default_grams"]) * $qty;
        }
        need($grams > 0 && $grams <= 1000000000, "وزن مرسوله خارج از محدوده ارسال است.", 409);
        $kg = intdiv($grams + 999, 1000);
        $rate = $config["rates"][$province] ?? $config["base"];
        return ["mode" => "weight", "grams" => $grams, "kg" => $kg, "province" => $province,
            "amount" => $province === "" ? 0 : $rate["first"] + ($kg - 1) * $rate["extra"],
            "needs_province" => $province === "", "threshold" => null, "remaining" => 0];
    }
}
