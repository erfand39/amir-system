<?php
declare(strict_types=1);

final class Brand
{
    public static function update(array $store, array $input): array
    {
        foreach (["brand_logo", "shop_photo"] as $field) {
            if (isset($input[$field])) {
                $value = txt($input[$field], 0, 1000);
                $store[$field] = $value === "" ? "" : safe_url($value);
            }
        }
        if (isset($input["instagram"])) {
            $name = txt($input["instagram"], 0, 100);
            $name = trim(preg_replace('~^https://(?:www\.)?instagram\.com/~i', '', $name), '@/');
            need($name === "" || preg_match('/^(?!\.)(?!.*\.\.)(?!.*\.$)[A-Za-z0-9_.]{1,30}$/D', $name),
                "شناسهٔ اینستاگرام معتبر نیست.");
            $store["instagram"] = $name;
        }
        if (isset($input["whatsapp"])) {
            $number = en(txt($input["whatsapp"], 0, 40));
            $number = preg_replace('/[\s()\-]/u', '', $number);
            $number = preg_replace('/^(?:\+|00)/', '', $number);
            $number = preg_replace('/^0(9\d{9})$/D', '98$1', $number);
            need($number === "" || preg_match('/^[1-9][0-9]{7,14}$/D', $number), "شمارهٔ واتساپ را با کد کشور وارد کنید.");
            $store["whatsapp"] = $number;
        }
        foreach ([
            "map_url" => ["maps.app.goo.gl", "maps.google.com", "www.google.com", "google.com", "neshan.org", "nshn.ir", "balad.ir", "www.openstreetmap.org"],
            "enamad_url" => ["trustseal.enamad.ir"],
        ] as $field => $hosts) {
            if (!isset($input[$field])) continue;
            $value = txt($input[$field], 0, 1500);
            if ($value !== "") {
                $url = parse_url($value);
                $host = strtolower($url["host"] ?? "");
                need(filter_var($value, FILTER_VALIDATE_URL) && ($url["scheme"] ?? "") === "https"
                    && !isset($url["user"]) && !isset($url["pass"]) && !isset($url["port"])
                    && !str_contains($value, "\\") && in_array($host, $hosts, true),
                    $field === "map_url" ? "لینک نقشه معتبر نیست." : "لینک استعلام اینماد معتبر نیست.");
                if (in_array($host, ["google.com", "www.google.com"], true)) {
                    need(str_starts_with($url["path"] ?? "", "/maps/"), "لینک گوگل مپ را وارد کنید.");
                }
                if ($field === "enamad_url") {
                    need(preg_match('/(?:^|&)id=[0-9]+(?:&|$)/D', $url["query"] ?? ""), "لینک استعلام باید شناسهٔ نماد فروشگاه را داشته باشد.");
                }
            }
            $store[$field] = $value;
        }
        foreach (["warranty_terms", "installation_terms"] as $field) {
            if (isset($input[$field])) {
                $store[$field] = txt($input[$field], 0, 3000);
            }
        }
        return $store;
    }

    public static function organization(array $store, string $origin): array
    {
        $org = ["@type" => "Organization", "name" => $store["name"] ?: "امیر سیستم", "url" => $origin . "/"];
        foreach (["phone" => "telephone", "email" => "email", "address" => "address"] as $key => $property) {
            if (!empty($store[$key])) $org[$property] = $store[$key];
        }
        if (!empty($store["instagram"])) {
            $org["sameAs"] = ["https://www.instagram.com/" . $store["instagram"] . "/"];
        }
        foreach (["brand_logo" => "logo", "shop_photo" => "image"] as $field => $key) {
            if (!empty($store[$field])) {
                $org[$key] = str_starts_with($store[$field], "/") ? $origin . $store[$field] : $store[$field];
            }
        }
        return $org;
    }

    public static function localStore(array $store, string $origin): ?array
    {
        if (empty($store["map_url"]) || empty($store["address"])) return null;

        $business = self::organization($store, $origin);
        $business["@type"] = "Store";
        $business["@id"] = $origin . "/#store";
        $business["address"] = ["@type" => "PostalAddress", "streetAddress" => $store["address"], "addressCountry" => "IR"];
        $business["hasMap"] = $store["map_url"];
        if (isset($store["latitude"], $store["longitude"])) {
            $business["geo"] = ["@type" => "GeoCoordinates", "latitude" => $store["latitude"], "longitude" => $store["longitude"]];
        }
        return $business;
    }
}
