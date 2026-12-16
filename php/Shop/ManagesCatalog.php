<?php
declare(strict_types=1);

trait ManagesCatalog
{
    public function insertProduct(array $p): void
    {
        $this->db->run(
            "INSERT INTO products(id,slug,title,description,category_id,brand_id,price_toman,price_usd,discount_usd,pricing_mode,stock,featured,active,warranty_months,specs_json,images_json,tags_json,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
            [
                $p["id"],
                $p["slug"],
                $p["title"],
                $p["description"] ?? "",
                $p["category_id"],
                $p["brand_id"],
                $p["price_toman"],
                $p["price_usd"] ?? 0,
                $p["discount_usd"] ?? 0,
                $p["pricing_mode"] ?? "fixed",
                $p["stock"] ?? 0,
                empty($p["featured"]) ? 0 : 1,
                isset($p["active"]) && !$p["active"] ? 0 : 1,
                $p["warranty_months"] ?? null,
                encode_json($p["specs"] ?? []),
                encode_json($p["images"] ?? []),
                encode_json($p["tags"] ?? []),
                dt(),
                dt(),
            ],
        );
    }
    public function publicProduct(array $p): array
    {
        $p["price"] = (int) $p["price_toman"];
        $p["stock"] = (int) $p["stock"];
        $p["inventory"] = $p["stock"];
        $p["discount"] = 0;
        $p["featured"] = (bool) $p["featured"];
        $p["active"] = (bool) $p["active"];
        $p["specs"] = decode_json($p["specs_json"]);
        $p["images"] = decode_json($p["images_json"]);
        $p["image"] = $p["images"][0] ?? "/images/placeholder.svg";
        $p["tags"] = decode_json($p["tags_json"]);
        $p["rating"] = (float) ($p["rating"] ?? 0);
        $p["reviews_count"] = (int) ($p["reviews_count"] ?? 0);
        $p["version"] = (int) $p["version"];
        unset($p["specs_json"], $p["images_json"], $p["tags_json"]);
        return $p;
    }
    private function productQuery(bool $admin): string
    {
        return "SELECT p.*, c.title category_name, b.title brand_name,
                (SELECT AVG(rating) FROM reviews WHERE product_id=p.id AND status='approved') rating,
                (SELECT COUNT(*) FROM reviews WHERE product_id=p.id AND status='approved') reviews_count" .
            ($admin ? ", m.sku, m.shelf, COALESCE(m.reorder_level,3) reorder_level" : "") .
            " FROM products p JOIN categories c ON c.id=p.category_id JOIN brands b ON b.id=p.brand_id " .
            ($admin ? "LEFT JOIN product_inventory m ON m.product_id=p.id WHERE 1=1" : "WHERE p.active=1");
    }

    public function product(string $key, bool $admin = false): array
    {
        $p = $this->db->get(
            $this->productQuery($admin) . " AND (p.id=? OR p.slug=?)",
            [$key, $key],
        );
        need($p, "محصول پیدا نشد.", 404);
        $out = $this->publicProduct($p);
        if ($admin) {
            $out["vehicle_fits"] = $this->db->all(
                "SELECT vehicle_id,verified,notes FROM product_vehicles WHERE product_id=?",
                [$p["id"]],
            );
        }
        return $out;
    }
    private function catalogRows(array $q, bool $admin): array
    {
        $sql = $this->productQuery($admin);
        $args = [];
        foreach (["min" => ">=", "max" => "<="] as $key => $operator) {
            if (($q[$key] ?? "") !== "") {
                $sql .= " AND p.price_toman $operator ?";
                $args[] = integer_value($q[$key]);
            }
        }
        if (($q["instock"] ?? "") === "1") {
            $sql .= " AND p.stock > 0";
        }
        if ($admin) {
            $sql .= match ($q["stock"] ?? "") {
                "in" => " AND p.stock > 0",
                "out" => " AND p.stock = 0",
                "low" => " AND p.active=1 AND p.stock < COALESCE(m.reorder_level,3)",
                default => "",
            };
        }
        if (!empty($q["vehicle"])) {
            $sql .= " AND EXISTS (SELECT 1 FROM product_vehicles v WHERE v.product_id=p.id AND v.vehicle_id=?)";
            $args[] = $q["vehicle"];
        }
        foreach (["cat" => ["c", "cat-"], "brand" => ["b", "brand-"]] as $key => [$alias, $prefix]) {
            if (empty($q[$key])) {
                continue;
            }
            $values = array_unique(array_map("trim", explode(",", (string) $q[$key])));
            $slots = implode(",", array_fill(0, count($values), "?"));
            $sql .= " AND ($alias.id IN ($slots) OR $alias.slug IN ($slots) OR $alias.id IN ($slots))";
            $args = array_merge($args, $values, $values, array_map(fn($v) => $prefix . $v, $values));
        }

        return $this->db->all($sql, $args);
    }

    public function products(array $q = [], bool $admin = false): array
    {
        foreach ($q as $value) {
            need(is_scalar($value) || $value === null, "مقدار فیلتر معتبر نیست.");
        }
        // Normalize Persian text once per filter, independent of the database collation.
        $norm = fn($s) => strtolower(str_replace(["ي", "ك"], ["ی", "ک"], en($s)));
        $fold = static fn($s) => preg_replace('/[\s\p{Pd}\x{200C}\x{200D}\x{0640}\p{Mn}]+/u', '', $norm($s));
        $terms = preg_split('/\s+/u', txt($q["q"] ?? "", 0, 180), -1, PREG_SPLIT_NO_EMPTY);
        $terms = array_filter(array_map($fold, $terms), fn($term) => $term !== "");
        $specs = [];
        foreach (["size" => "سایز", "ohm" => "امپدانس"] as $key => $label) {
            if (!empty($q[$key])) {
                $values = array_map("trim", explode(",", $norm($q[$key])));
                $specs[$label] = array_filter($values, fn($v) => $v !== "");
            }
        }
        $range = null;
        if (($q["rms"] ?? "") !== "") {
            $rms = en($q["rms"]);
            need(preg_match('/^\d+(?:\.\d+)?(?:-\d+(?:\.\d+)?)?$/D', $rms), "محدوده توان معتبر نیست.");
            $range = explode("-", $rms);
        }

        $rows = [];
        foreach ($this->catalogRows($q, $admin) as $row) {
            if ($terms) {
                $text = implode(" ", [$row["title"], $row["description"], $row["brand_name"],
                    $row["sku"] ?? "", $row["shelf"] ?? ""]);
                $index = $fold($text . " " . $row["category_name"]);
                foreach ($terms as $term) {
                    if (!str_contains($index, $term)) {
                        continue 2;
                    }
                }
            }
            $p = $this->publicProduct($row);
            foreach ($specs as $label => $options) {
                $value = $norm($p["specs"][$label] ?? "");
                if (!array_filter($options, fn($option) => str_contains($value, $option))) {
                    continue 2;
                }
            }
            if ($range !== null) {
                preg_match("/[\d.]+/", $norm($p["specs"]["توان اسمی (RMS)"] ?? ""), $m);
                if (!$m || (float) $m[0] < (float) $range[0] || (float) $m[0] > (float) ($range[1] ?? 100000)) {
                    continue;
                }
            }
            $rows[] = $p;
        }
        $sort = $q["sort"] ?? "newest";
        usort($rows, function ($a, $b) use ($sort) {
            $order = match ($sort) {
                "price_asc" => $a["price"] <=> $b["price"],
                "price_desc" => $b["price"] <=> $a["price"],
                "rating" => $b["rating"] <=> $a["rating"],
                default => strcmp($b["created_at"], $a["created_at"]),
            };
            return $order ?: strcmp($a["id"], $b["id"]);
        });
        $total = count($rows);
        $limit = min(60, max(1, (int) ($q["limit"] ?? 12)));
        $page = max(
            1,
            min((int) ceil($total / $limit) ?: 1, (int) ($q["page"] ?? 1)),
        );
        return [
            "items" => array_slice($rows, ($page - 1) * $limit, $limit),
            "total" => $total,
            "page" => $page,
            "limit" => $limit,
            "pages" => (int) ceil($total / $limit),
        ];
    }
}
