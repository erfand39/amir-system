<?php
declare(strict_types=1);

final class Metadata
{
    private const LABELS = [
        "/" => "فروشگاه تجهیزات صوتی خودرو در کرمان",
        "/category" => "خرید و مقایسه تجهیزات صوتی خودرو",
        "/blog" => "راهنماهای سیستم صوتی خودرو",
        "/configurator" => "سیستم‌یاب خودرو",
        "/contact" => "تماس و پشتیبانی",
        "/about" => "درباره فروشگاه",
        "/warranty" => "استعلام گارانتی",
    ];

    public static function render(Shop $shop, string $path, string $html): string
    {
        $store = $shop->setting("store");
        $name = $store["name"] ?: "امیر سیستم";
        $origin = $shop->cfg["origin"];
        $title = self::LABELS[$path] ?? "";
        $description = $store["tagline"] ?? "";
        $image = "/images/sound-stage-1440.jpg";
        $node = ["@type" => "WebPage"];
        $slug = ltrim($path, "/");
        if (isset(Guides::TITLES[$slug])) {
            $page = Guides::page($slug, $store);
            $title = $page["title"];
            $description = $page["intro"];
        } elseif ($path === "/") {
            $description = $store["about"] ?: $description;
            $node = ["@type" => "WebSite", "publisher" => Brand::organization($store, $origin)];
        } elseif ($path === "/about") {
            $node["@type"] = "AboutPage";
            $description = $store["about"] ?? $description;
        } elseif ($path === "/contact") {
            $node["@type"] = "ContactPage";
            $description = implode(" • ", array_filter([$store["phone"] ?? "", $store["address"] ?? "", $store["hours"] ?? ""]));
        } elseif (preg_match('#^/(product|category|article)/([^/]+)$#', $path, $match)) {
            $key = rawurldecode($match[2]);
            if ($match[1] === "product") {
                $row = $shop->product($key);
                $description = $row["description"];
                $image = $row["image"];
                $node = ["@type" => "Product", "brand" => ["@type" => "Brand", "name" => $row["brand_name"]],
                    "offers" => ["@type" => "Offer", "priceCurrency" => "IRR",
                        "price" => $row["price_toman"] * 10,
                        "availability" => "https://schema.org/" . ($row["stock"] > 0 ? "InStock" : "OutOfStock")]];
            } elseif ($match[1] === "article") {
                $row = $shop->db->get("SELECT slug,title,summary,created_at FROM articles WHERE published=1 AND (slug=? OR id=?)", [$key, $key]);
                need($row, "مقاله پیدا نشد.", 404);
                $description = $row["summary"];
                $node = ["@type" => "Article", "headline" => $row["title"], "datePublished" => str_replace(" ", "T", $row["created_at"]) . "Z"];
            } else {
                $row = $shop->db->get("SELECT slug,title FROM categories WHERE slug=? OR id=?", [$key, $key]);
                need($row, "دسته پیدا نشد.", 404);
                $description = "بررسی و مقایسهٔ " . $row["title"] . " در " . $name;
                $node["@type"] = "CollectionPage";
            }
            $title = $row["title"];
            $path = "/" . $match[1] . "/" . rawurlencode($row["slug"]);
        }
        if (in_array($path, ["/", "/about", "/contact"], true)) {
            $business = Brand::localStore($store, $origin);
            if ($business !== null) $node["about"] = $business;
        }
        if (in_array($path, ["/about", "/contact"], true)) {
            $node["about"] ??= Brand::organization($store, $origin);
            $image = ($store["shop_photo"] ?? "") ?: $image;
        }
        $title = $title ?: $name;
        $description = mb_substr(trim(preg_replace('/\s+/u', ' ', $description ?: $title)), 0, 165);
        $url = $origin . $path;
        $image = str_starts_with($image, "/") ? $origin . $image : $image;
        $node += ["@context" => "https://schema.org", "name" => $path === "/" ? $name : $title,
            "description" => $description, "url" => $url, "image" => $image];
        $esc = fn($value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
        $full = $esc($title . " | " . $name);
        $html = preg_replace_callback("#<title>.*?</title>#s", fn() => "<title>$full</title>", $html);
        $html = preg_replace_callback('#<meta\s+name="description"\s+content="[^"]*"\s*/?>#',
            fn() => '<meta name="description" content="' . $esc($description) . '">', $html);
        $tags = '<link rel="canonical" href="' . $esc($url) . '">'
            . '<meta property="og:title" content="' . $full . '">'
            . '<meta property="og:description" content="' . $esc($description) . '">'
            . '<meta property="og:url" content="' . $esc($url) . '">'
            . '<meta property="og:image" content="' . $esc($image) . '">'
            . '<meta property="og:type" content="' . ($node["@type"] === "Article" ? "article" : "website") . '">'
            . '<script type="application/ld+json">' . json_encode($node, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . '</script>';
        if ($path === "/") {
            $tags .= '<link rel="preload" as="image" type="image/webp" imagesrcset="/images/sound-stage-480.webp 480w, /images/sound-stage-720.webp 720w, /images/sound-stage-1440.webp 1440w" imagesizes="(max-width: 700px) calc(100vw - 32px), 60vw" fetchpriority="high">';
        }
        return str_replace("</head>", $tags . "</head>", $html);
    }
}
