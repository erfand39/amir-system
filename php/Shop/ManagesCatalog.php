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
    public const CONTACT_BRAND = "brand-tttechnology";
    public const CONTACT_PRICE = "برای اطلاع از قیمت تماس حاصل فرمایید";

    public function publicProduct(array $p, bool $admin = false): array
    {
        $p["price"] = (int) $p["price_toman"];
        if (!$admin && ($p["brand_id"] ?? null) === self::CONTACT_BRAND) {
            $p["price_message"] = self::CONTACT_PRICE;
            $p["price"] = $p["price_toman"] = $p["price_usd"] = $p["discount_usd"] = null;
        }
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
    private function productQuery(bool $admin, bool $count = false): string
    {
        $fields = $count ? "SELECT COUNT(*) n" : "SELECT p.*, c.title category_name, b.title brand_name,
                (SELECT AVG(rating) FROM reviews WHERE product_id=p.id AND status='approved') rating,
                (SELECT COUNT(*) FROM reviews WHERE product_id=p.id AND status='approved') reviews_count" .
            ($admin ? ", m.sku, m.shelf, COALESCE(m.reorder_level,3) reorder_level" : "");
        return $fields . " FROM products p JOIN categories c ON c.id=p.category_id JOIN brands b ON b.id=p.brand_id " .
            ($admin ? "LEFT JOIN product_inventory m ON m.product_id=p.id WHERE 1=1" : "WHERE p.active=1");
    }

    public function product(string $key, bool $admin = false): array
    {
        $p = $this->db->get(
            $this->productQuery($admin) . " AND (p.id=? OR p.slug=?)",
            [$key, $key],
        );
        need($p, "محصول پیدا نشد.", 404);
        $out = $this->publicProduct($p, $admin);
        if ($admin) {
            $out["vehicle_fits"] = $this->db->all(
                "SELECT vehicle_id,verified,notes FROM product_vehicles WHERE product_id=?",
                [$p["id"]],
            );
        }
        return $out;
    }
    private static function registerCatalogFunctions(PDO $pdo): void
    {
        $pdo->sqliteCreateFunction("catalog_norm", self::normalizeCatalog(...), 1);
        $pdo->sqliteCreateFunction("catalog_fold", self::foldCatalog(...), 1);
        $pdo->sqliteCreateFunction("catalog_number", static fn($s) =>
            preg_match('/[0-9]+[.]?[0-9]*/', $s, $m) ? (float)$m[0] : null, 1);
    }

    private static function normalizeCatalog(string $text): string
    {
        return strtolower(str_replace(["ي", "ك", "٫"], ["ی", "ک", "."], en($text)));
    }

    private static function foldCatalog(string $text): string
    {
        return preg_replace('/[\s\p{Pd}\x{200C}\x{200D}\x{0640}\p{Mn}]+/u', '', self::normalizeCatalog($text));
    }

    // Expressions and JSON keys come only from the fixed column list below.
    private function normalizedSql(string $expression, bool $fold = false): string
    {
        if ($this->db->driver === "sqlite") {
            return ($fold ? "catalog_fold" : "catalog_norm") . "(COALESCE($expression,''))";
        }
        $sql = "LOWER(COALESCE($expression,''))";
        foreach (preg_split('//u', '۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩يك٫', -1, PREG_SPLIT_NO_EMPTY) as $char) {
            $replacement = self::normalizeCatalog($char);
            $sql = "REPLACE($sql,'$char','$replacement')";
        }
        return $fold ? "REGEXP_REPLACE($sql,'[[:space:]\\\\p{Pd}\\\\p{Mn}‌‍ـ]+','')" : $sql;
    }

    private function catalogFilters(array $q, bool $admin): array
    {
        $sql = "";
        $args = [];
        foreach (["min" => ">=", "max" => "<="] as $key => $operator) {
            if (($q[$key] ?? "") !== "") {
                if (!$admin) {
                    $sql .= " AND p.brand_id <> ?";
                    $args[] = self::CONTACT_BRAND;
                }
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

        $mysql = $this->db->driver === "mysql";
        $terms = preg_split('/\s+/u', txt($q["q"] ?? "", 0, 180), -1, PREG_SPLIT_NO_EMPTY);
        $terms = array_unique(array_filter(array_map(self::foldCatalog(...), $terms), fn($term) => $term !== ""));
        if ($terms) {
            $columns = ["p.title", "p.description", "b.title", "c.title"];
            if ($admin) array_splice($columns, 3, 0, ["m.sku", "m.shelf"]);
            $text = $mysql ? "CONCAT_WS(''," . implode(",", $columns) . ")"
                : implode(" || ", array_map(fn($col) => "COALESCE($col,'')", $columns));
            $index = $this->normalizedSql($text, true);
            foreach ($terms as $term) {
                $sql .= " AND INSTR($index,?)>0";
                $args[] = $term;
            }
        }
        $spec = function (string $label) use ($mysql) {
            $expr = "JSON_EXTRACT(p.specs_json, '$.\"$label\"')";
            return $this->normalizedSql($mysql ? "JSON_UNQUOTE($expr)" : $expr);
        };
        foreach (["size" => "سایز", "ohm" => "امپدانس"] as $key => $label) {
            if (empty($q[$key])) continue;
            $options = array_unique(array_filter(array_map("trim", explode(",", self::normalizeCatalog($q[$key]))), fn($v) => $v !== ""));
            need(count($options) <= 40, "تعداد گزینه‌های فیلتر زیاد است.");
            $match = "INSTR(" . $spec($label) . ",?)>0";
            $sql .= $options ? " AND (" . implode(" OR ", array_fill(0, count($options), $match)) . ")" : " AND 1=0";
            array_push($args, ...array_values($options));
        }
        if (($q["rms"] ?? "") !== "") {
            $rms = self::normalizeCatalog($q["rms"]);
            need(preg_match('/^\d+(?:\.\d+)?(?:-\d+(?:\.\d+)?)?$/D', $rms), "محدوده توان معتبر نیست.");
            $range = explode("-", $rms);
            $power = $spec("توان اسمی (RMS)");
            // MySQL 8 can truncate the fraction on a direct REGEXP_SUBSTR to DECIMAL cast.
            $value = $mysql ? "NULLIF(CAST(REGEXP_SUBSTR($power,'[0-9]+[.]?[0-9]*') AS CHAR),'')" : "catalog_number($power)";
            $sql .= " AND CAST($value AS DECIMAL(20,6)) BETWEEN ? AND ?";
            $args[] = $range[0];
            $args[] = $range[1] ?? 100000;
        }
        return [$sql, $args];
    }

    public function products(array $q = [], bool $admin = false): array
    {
        foreach ($q as $value) {
            need(is_scalar($value) || $value === null, "مقدار فیلتر معتبر نیست.");
        }
        [$where, $args] = $this->catalogFilters($q, $admin);
        $total = (int)$this->db->get($this->productQuery($admin, true) . $where, $args)["n"];
        $limit = min(60, max(1, (int) ($q["limit"] ?? 12)));
        $pages = (int)ceil($total / $limit);
        $page = max(1, min($pages, (int)($q["page"] ?? 1)));
        $offset = ($page - 1) * $limit;
        $sort = match ($q["sort"] ?? "") {
            "price_asc" => "p.price_toman ASC",
            "price_desc" => "p.price_toman DESC",
            "rating" => "rating DESC",
            default => "p.created_at DESC",
        };
        $rows = $total ? $this->db->all(
            $this->productQuery($admin) . $where . " ORDER BY $sort,p.id ASC LIMIT $limit OFFSET $offset", $args,
        ) : [];
        return ["items" => array_map(fn($p) => $this->publicProduct($p, $admin), $rows), "total" => $total,
            "page" => $page, "limit" => $limit, "pages" => $pages];
    }
}
