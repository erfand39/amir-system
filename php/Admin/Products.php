<?php
declare(strict_types=1);

trait Products
{
    public function productData(array $d, ?array $old): array
    {
        $images = $d["images"] ?? decode_json($old["images_json"] ?? "[]");
        need(
            is_array($images) && count($images) <= 12,
            "حداکثر ۱۲ تصویر مجاز است.",
        );
        foreach ($images as $url) {
            safe_url($url);
        }
        $specs = $d["specs"] ?? decode_json($old["specs_json"] ?? "{}");
        need(
            is_array($specs) && strlen(encode_json($specs)) < 15000,
            "مشخصات محصول معتبر نیست.",
        );
        $p = [
            "id" => $old["id"] ?? uid("prod-"),
            "slug" => txt(
                $d["slug"] ?? ($old["slug"] ?? uid("product-")),
                1,
                180,
            ),
            "title" => txt($d["title"] ?? ($old["title"] ?? ""), 2, 255),
            "description" => txt(
                $d["description"] ?? ($old["description"] ?? ""),
                0,
                20000,
            ),
            "category_id" => txt(
                $d["category_id"] ?? ($old["category_id"] ?? ""),
                1,
                64,
            ),
            "brand_id" => txt(
                $d["brand_id"] ?? ($old["brand_id"] ?? ""),
                1,
                64,
            ),
            "price_toman" => integer_value(
                $d["price_toman"] ?? ($old["price_toman"] ?? null),
            ),
            "stock" => $old
                ? (int) $old["stock"]
                : integer_value($d["stock"] ?? 0, 0, 1000000),
            "pricing_mode" =>
                $d["pricing_mode"] ?? ($old["pricing_mode"] ?? "fixed"),
            "price_usd" =>
                (float) ($d["price_usd"] ?? ($old["price_usd"] ?? 0)),
            "discount_usd" =>
                (float) ($d["discount_usd"] ?? ($old["discount_usd"] ?? 0)),
            "active" =>
                $d["active"] ??
                (isset($old["active"]) ? (bool) $old["active"] : true),
            "featured" => $d["featured"] ?? (bool) ($old["featured"] ?? false),
            "warranty_months" => isset($d["warranty_months"])
                ? integer_value($d["warranty_months"], 0, 120)
                : $old["warranty_months"] ?? null,
            "images" => $images,
            "specs" => $specs,
            "tags" => $d["tags"] ?? decode_json($old["tags_json"] ?? "[]"),
        ];
        need(
            in_array($p["pricing_mode"], ["fixed", "usd"], true) &&
                is_finite($p["price_usd"]) &&
                $p["price_usd"] >= 0 &&
                $p["price_usd"] <= 1e9 &&
                is_finite($p["discount_usd"]) &&
                $p["discount_usd"] >= 0 &&
                $p["discount_usd"] <= $p["price_usd"],
            "قیمت دلاری معتبر نیست.",
        );
        if ($p["pricing_mode"] === "usd") {
            $p["price_toman"] = (int) round(
                ($p["price_usd"] - $p["discount_usd"]) *
                    $this->shop->setting("store")["currency_rate"],
            );
        }
        return $p;
    }

    private function saveProduct(array $d, ?string $key, array $actor): array
    {
        $old = $key
            ? $this->db->lock("SELECT * FROM products WHERE id=?", [
                $key,
            ])
            : null;
        if ($old) {
            need(
                (int) ($d["version"] ?? 0) === (int) $old["version"],
                "این محصول تغییر کرده است؛ اطلاعات را تازه کنید.",
                409,
            );
        }
        $p = $this->productData($d, $old);
        $id = $p["id"];
        if ($old) {
            $this->db->run(
                "UPDATE products SET title=?,slug=?,description=?,category_id=?,brand_id=?,price_toman=?,price_usd=?,discount_usd=?,pricing_mode=?,active=?,featured=?,warranty_months=?,specs_json=?,images_json=?,tags_json=?,version=version+1,updated_at=? WHERE id=?",
                [
                    $p["title"],
                    $p["slug"],
                    $p["description"],
                    $p["category_id"],
                    $p["brand_id"],
                    $p["price_toman"],
                    $p["price_usd"],
                    $p["discount_usd"],
                    $p["pricing_mode"],
                    (int) $p["active"],
                    (int) $p["featured"],
                    $p["warranty_months"],
                    encode_json((object) $p["specs"]),
                    encode_json($p["images"]),
                    encode_json($p["tags"]),
                    dt(),
                    $id,
                ],
            );
        } else {
            $this->shop->insertProduct($p);
            if ($p["stock"]) {
                $this->shop->movement(
                    $id,
                    $p["stock"],
                    $p["stock"],
                    "initial",
                    "initial:" . $id,
                    null,
                    $actor,
                );
            }
        }
        $this->saveInventoryMetadata($id, $d);
        if (isset($d["vehicle_fits"])) {
            need(
                is_array($d["vehicle_fits"]) &&
                    count($d["vehicle_fits"]) <= 100,
            );
            $this->db->run(
                "DELETE FROM product_vehicles WHERE product_id=?",
                [$id],
            );
            foreach ($d["vehicle_fits"] as $fit) {
                $this->db->run(
                    "INSERT INTO product_vehicles(id,product_id,vehicle_id,verified,notes) VALUES(?,?,?,?,?)",
                    [
                        $id . ":" . $fit["vehicle_id"],
                        $id,
                        $fit["vehicle_id"],
                        !empty($fit["verified"]) ? 1 : 0,
                        txt($fit["notes"] ?? "", 0, 1000),
                    ],
                );
            }
        }
        $this->shop->audit(
            $actor,
            $old ? "product.updated" : "product.created",
            $id,
        );
        return $this->shop->product($id, true);
    }
}
