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

    private const DESCRIPTIONS = [
        "/category" => "قیمت و مشخصات بلندگو، میدرنج، ساب‌ووفر، آمپلی‌فایر و پخش خودرو را در فروشگاه امیر سیستم کرمان مقایسه کنید.",
        "/blog" => "راهنمای انتخاب و نصب سیستم صوتی خودرو را بخوانید و با تفاوت قطعات و روش‌های هماهنگ کردن آن‌ها آشنا شوید.",
        "/configurator" => "با توجه به بودجه، خودرو و سلیقهٔ شنیداری خود، قطعات مناسب سیستم صوتی را در سیستم‌یاب امیر سیستم بررسی کنید.",
        "/warranty" => "برای بررسی شرایط گارانتی کالای خریداری‌شده از امیر سیستم، شماره سریال روی کارت گارانتی را وارد کنید.",
    ];

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
    }

    private static function links(array $items, string $prefix): string
    {
        if (!$items) return "";
        $list = "";
        foreach ($items as $item) {
            $href = $prefix . rawurlencode($item["slug"]);
            $list .= '<li><a class="text-link" href="' . $href . '">' . self::escape($item["title"]) . '</a></li>';
        }
        return "<ul>$list</ul>";
    }

    private static function schema(array $node): string
    {
        return '<script type="application/ld+json">' . json_encode($node,
            JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . '</script>';
    }

    public static function render(Shop $shop, string $path, string $html): string
    {
        $store = $shop->setting("store");
        $name = $store["name"] ?: "امیر سیستم";
        $origin = $shop->cfg["origin"];
        $title = self::LABELS[$path] ?? "";
        $description = self::DESCRIPTIONS[$path] ?? $store["tagline"] ?? "";
        $extra = "";
        $emptyCategory = false;
        $parents = ["/" => $name];
        if ($path === "/" || $path === "/category") {
            $categories = $shop->db->all("SELECT c.slug,c.title FROM categories c
                WHERE EXISTS (SELECT 1 FROM products p WHERE p.category_id=c.id AND p.active=1) ORDER BY c.title");
            if ($categories) $extra = "<h2>دسته‌بندی محصولات</h2>" . self::links($categories, "/category/");
        }
        if ($path === "/" || $path === "/blog") {
            $articles = $shop->db->all("SELECT slug,title FROM articles WHERE published=1 ORDER BY created_at DESC,id LIMIT 30");
            if ($articles) $extra .= "<h2>راهنمای خرید و نصب</h2>" . self::links($articles, "/article/");
        }
        $image = "/images/sound-stage-1440.jpg";
        $node = ["@type" => "WebPage"];
        $slug = ltrim($path, "/");
        if ($path === "/category") {
            $node["@type"] = "CollectionPage";
        } elseif ($path === "/blog") {
            $node["@type"] = "Blog";
        } elseif (isset(Guides::TITLES[$slug])) {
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
                $parents["/category"] = "محصولات";
                $cat = $shop->db->get("SELECT slug FROM categories WHERE id=?", [$row["category_id"]]);
                $parents["/category/" . rawurlencode($cat["slug"])] = $row["category_name"];
                $extra = isset($row["price_message"]) ? "<p><strong>" . self::escape($row["price_message"]) . "</strong></p>" : "<p><strong>" . number_format((int)$row["price_toman"]) . " تومان</strong></p>";
                if ($row["stock"] < 1) $extra .= "<p>ناموجود</p>";
                if (!empty($store["checkout_paused"])) $extra .= "<p>ثبت سفارش آنلاین فعلاً متوقف است.</p>";
                $node = ["@type" => "Product", "brand" => ["@type" => "Brand", "name" => $row["brand_name"]],
                    "offers" => ["@type" => "Offer", "priceCurrency" => "IRR",
                        "price" => $row["price_toman"] * 10,
                        "availability" => "https://schema.org/" . ($row["stock"] > 0 ? "InStock" : "OutOfStock")]];
                if (isset($row["price_message"])) unset($node["offers"]);
            } elseif ($match[1] === "article") {
                $row = $shop->db->get("SELECT slug,title,summary,body,created_at FROM articles WHERE published=1 AND (slug=? OR id=?)", [$key, $key]);
                need($row, "مقاله پیدا نشد.", 404);
                $description = $row["summary"];
                $parents["/blog"] = "مجله";
                $extra = "<article><p>" . nl2br(self::escape($row["body"])) . "</p></article>";
                $node = ["@type" => "Article", "headline" => $row["title"], "datePublished" => str_replace(" ", "T", $row["created_at"]) . "Z"];
            } else {
                $row = $shop->db->get("SELECT id,slug,title FROM categories WHERE slug=? OR id=?", [$key, $key]);
                need($row, "دسته پیدا نشد.", 404);
                $parents["/category"] = "محصولات";
                $products = $shop->db->all("SELECT slug,title FROM products WHERE active=1 AND category_id=? ORDER BY title,id LIMIT 200", [$row["id"]]);
                $emptyCategory = !$products;
                $extra = $emptyCategory ? "<p>در حال حاضر محصولی در این دسته موجود نیست.</p>"
                    : self::links($products, "/product/");
                $description = "قیمت و مشخصات " . $row["title"] . " را در " . $name . " کرمان مقایسه کنید.";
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
        $intro = trim($description ?: $title);
        $description = preg_replace('/\s+/u', ' ', $intro);
        if (mb_strlen($description) > 165) {
            $description = preg_replace('/\s+\S*$/u', '', mb_substr($description, 0, 164)) . "…";
        }
        $url = $origin . $path;
        $image = str_starts_with($image, "/") ? $origin . $image : $image;
        $node += ["@context" => "https://schema.org", "name" => $path === "/" ? $name : $title,
            "description" => $description, "url" => $url, "image" => $image];
        $esc = self::escape(...);
        if ($node["@type"] === "Product") {
            if (isset($node["offers"])) {
                $node["offers"]["url"] = $url;
                $node["offers"]["seller"] = ["@type" => "Organization", "name" => $name];
            }
            $sku = $row["specs"]["کد کالا در انبار"] ?? null;
            if (is_string($sku) && trim($sku) !== "") $node["sku"] = trim($sku);
        }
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
            . '<meta property="og:locale" content="fa_IR"><meta property="og:site_name" content="' . $esc($name) . '">'
            . '<meta name="twitter:card" content="summary_large_image">'
            . self::schema($node);
        if ($emptyCategory) $tags .= '<meta name="robots" content="noindex,follow">';
        $nav = [];
        $crumbs = [];
        if ($path !== "/") {
            foreach ($parents as $link => $label) {
                $nav[] = '<a class="text-link" href="' . $esc($link) . '">' . $esc($label) . '</a>';
                $crumbs[] = ["@type" => "ListItem", "position" => count($crumbs) + 1,
                    "name" => $label, "item" => $origin . $link];
            }
            $crumbs[] = ["@type" => "ListItem", "position" => count($crumbs) + 1, "name" => $title];
            $tags .= self::schema(["@context" => "https://schema.org", "@type" => "BreadcrumbList", "itemListElement" => $crumbs]);
        }
        // The interactive storefront replaces this public content once its API calls finish.
        $body = '<main id="main" class="container section">'
            . ($nav ? '<nav aria-label="مسیر صفحه">' . implode(" / ", $nav) . '</nav>' : "")
            . '<h1>' . $esc($title) . '</h1><p>' . nl2br($esc($intro)) . '</p>' . $extra
            . '<footer class="links"><a href="/category">همه محصولات</a><a href="/blog">مجله</a>'
            . '<a href="/about">درباره ما</a><a href="/contact">تماس با ما</a></footer></main>';
        $html = preg_replace_callback('~<div class="boot">.*?</div>~s', fn() => $body, $html, 1);
        if ($path === "/") {
            $tags .= '<link rel="preload" as="image" type="image/webp" imagesrcset="/images/sound-stage-480.webp 480w, /images/sound-stage-720.webp 720w, /images/sound-stage-1440.webp 1440w" imagesizes="(max-width: 700px) calc(100vw - 32px), 60vw" fetchpriority="high">';
        }
        return str_replace("</head>", $tags . "</head>", $html);
    }
}
