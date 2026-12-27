<?php
declare(strict_types=1);

require_once dirname(__DIR__) . "/api.php";
function run_http(): void
{
    $requestId = uid("req-");
    header("X-Request-Id: " . $requestId);
    header("X-Content-Type-Options: nosniff");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("X-Frame-Options: DENY");
    header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
    header(
        "Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' https: data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'",
    );
    header("Cache-Control: no-store");
    try {
        $cfg = read_config();
        need(
            !$cfg["production"] || Operations::validOrigin($cfg["origin"]),
            "Production requires an HTTPS APP_URL.",
            503,
        );
        if ($cfg["secure"]) {
            header(
                "Strict-Transport-Security: max-age=31536000; includeSubDomains",
            );
        }
        $db = new DB($cfg);
        $shop = new Shop($db, $cfg);
        $shop->init();
        $shop->limitTraffic($_SERVER["REMOTE_ADDR"] ?? "unknown");
        // A missed scheduler must not strand expired reservations indefinitely.
        if (!$cfg["maintenance_cron"] || !$shop->maintenanceFresh()) {
            $shop->expire();
        }
        $api = new API($shop);
        $path = parse_url($_SERVER["REQUEST_URI"] ?? "/", PHP_URL_PATH) ?: "/";
        $method = $_SERVER["REQUEST_METHOD"] ?? "GET";
        need(in_array($method, ["GET", "HEAD", "POST", "PUT", "DELETE"], true), "روش درخواست مجاز نیست.", 405);
        need(!str_contains($path, "//") && !str_contains($path, "\\") && !preg_match('/[\x00-\x1f\x7f]/', $path), "نشانی درخواست معتبر نیست.", 400);
        if (str_starts_with($path, "/api/")) {
            header("X-Robots-Tag: noindex");
            need(rawurldecode($path) === $path || preg_match('#^/api/(products|articles)/[^/]+$#', $path), "از نشانی استاندارد درخواست استفاده کنید.", 400);
        }
        $bootstrap = rtrim($path, "/") === "/api/bootstrap" && ($_GET["view"] ?? "") !== "1";
        if ($path === "/robots.txt") {
            header("Content-Type: text/plain; charset=utf-8");
            // Allow rendering of public pages without opening session or admin routes to crawlers.
            echo "User-agent: *\nAllow: /\nDisallow: /api/\n";
            foreach ([
                "bootstrap?view=1$", "bootstrap?view=1&home=1$", "home$",
                "products$", "products?", "products/", "reviews?product_id=",
                "articles$", "articles/", "guides/",
            ] as $resource) {
                echo "Allow: /api/" . $resource . "\n";
            }
            echo "Disallow: /ops/\nDisallow: /payment/\nDisallow: /admin\nDisallow: /setup\nDisallow: /profile\nDisallow: /cart\nDisallow: /order/\nDisallow: /invoice/\nDisallow: /login\nDisallow: /register\n";
            if ($cfg["origin"]) {
                echo "Sitemap: " . $cfg["origin"] . "/sitemap.xml\n";
            }
            return;
        }
        if ($path === "/sitemap.xml") {
            header("Content-Type: application/xml; charset=utf-8");
            $paths = [
                "/",
                "/category",
                "/configurator",
                "/about",
                "/contact",
                "/blog",
                "/warranty",
            ];
            foreach (array_keys(Guides::TITLES) as $slug) {
                $paths[] = "/" . $slug;
            }
            foreach ($db->all("SELECT c.slug FROM categories c
                WHERE EXISTS (SELECT 1 FROM products p WHERE p.category_id=c.id AND p.active=1) ORDER BY c.slug") as $cat) {
                $paths[] = "/category/" . rawurlencode($cat["slug"]);
            }
            foreach (
                $db->all("SELECT slug FROM products WHERE active=1")
                as $p
            ) {
                $paths[] = "/product/" . rawurlencode($p["slug"]);
            }
            foreach (
                $db->all("SELECT slug FROM articles WHERE published=1")
                as $a
            ) {
                $paths[] = "/article/" . rawurlencode($a["slug"]);
            }
            echo '<?xml version="1.0" encoding="UTF-8"?><urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">';
            foreach ($paths as $p) {
                echo "<url><loc>" .
                    htmlspecialchars(
                        $cfg["origin"] . $p,
                        ENT_XML1 | ENT_QUOTES,
                        "UTF-8",
                    ) .
                    "</loc></url>";
            }
            echo "</urlset>";
            return;
        }
        if ($path === "/healthz") {
            $result = ["ok" => true];
        } elseif (in_array($path, ["/payment/callback", "/payment/sep/callback"], true)) {
            $sep = $path === "/payment/sep/callback";
            need($method === ($sep ? "POST" : "GET"), "روش درخواست مجاز نیست.", 405);
            header("Referrer-Policy: no-referrer");
            try {
                $result = $sep ? $api->payment->sepCallback($_POST) : $api->payment->callback(
                    is_string($_GET["Authority"] ?? null) ? $_GET["Authority"] : "",
                    is_string($_GET["Status"] ?? null) ? $_GET["Status"] : "",
                );
            } catch (HttpError $e) {
                if (!in_array($e->status, [400, 404], true)) throw $e;
                header("Content-Type: text/html; charset=utf-8");
                http_response_code($e->status);
                echo '<!doctype html><html lang="fa" dir="rtl"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>پیگیری پرداخت</title><main><h1>پرداخت قابل بررسی نیست</h1><p>اگر مبلغی از حسابتان کسر شده، پیش از پرداخت دوباره با فروشگاه تماس بگیرید.</p><a href="/profile">سفارش‌های من</a> · <a href="/contact">پشتیبانی</a></main></html>';
                return;
            }
            header(
                "Location: /order/" .
                    rawurlencode($result["order_id"]) .
                    "?payment=" .
                    (!empty($result["retry_check"]) ? "check" : ($result["paid"] ? "verified" : "unverified")),
                true,
                303,
            );
            return;
        } else {
            need(
                str_starts_with($path, "/api/"),
                "مسیر درخواست پیدا نشد.",
                404,
            );
            $poll = $path === "/api/admin/order-count";
            $cookie = $cfg["secure"] ? "__Host-as_session" : "as_session";
            $session = $shop->session($_COOKIE[$cookie] ?? "", !$poll);
            if ($poll) {
                need($session, "برای ادامه دوباره وارد شوید.", 401);
            }
            $setCookie = function (string $token) use ($cfg, $cookie) {
                setcookie($cookie, $token, [
                    "expires" => time() + $cfg["session_hours"] * 3600,
                    "path" => "/",
                    "secure" => $cfg["secure"],
                    "httponly" => true,
                    "samesite" => "Lax",
                ]);
            };
            if (!$session && $bootstrap && $method === "GET") {
                $session = $shop->newSession();
                $setCookie($session["token"]);
            }
            $session ??= ["user" => null, "id" => null, "csrf_token" => null];
            $body = [];
            if (!in_array($method, ["GET", "HEAD"], true)) {
                $origin = $_SERVER["HTTP_ORIGIN"] ?? "";
                $expected = $cfg["origin"];
                $originHost = parse_url($origin, PHP_URL_HOST);
                $originPort = parse_url($origin, PHP_URL_PORT);
                $host = $originHost . ($originPort ? ":" . $originPort : "");
                need(
                    !$origin ||
                        ($expected
                            ? $origin === $expected
                            : $host === ($_SERVER["HTTP_HOST"] ?? "")),
                    "مبدأ درخواست معتبر نیست.",
                    403,
                );
                need(
                    $session["csrf_token"] !== null && hash_equals(
                        $session["csrf_token"],
                        $_SERVER["HTTP_X_CSRF_TOKEN"] ?? "",
                    ),
                    "نشست شما تغییر کرده است؛ صفحه را تازه کنید.",
                    419,
                );
                need(
                    str_starts_with(
                        $_SERVER["CONTENT_TYPE"] ?? "",
                        "application/json",
                    ),
                    "نوع درخواست باید JSON باشد.",
                    415,
                );
                need(
                    (int) ($_SERVER["CONTENT_LENGTH"] ?? 0) <= 262144,
                    "حجم اطلاعات بیش از حد مجاز است.",
                    413,
                );
                $raw = file_get_contents("php://input", false, null, 0, 262145);
                need(
                    strlen($raw) <= 262144,
                    "حجم اطلاعات بیش از حد مجاز است.",
                    413,
                );
                try {
                    $object = json_decode(
                        $raw ?: "{}",
                        false,
                        512,
                        JSON_THROW_ON_ERROR,
                    );
                    need(is_object($object), "داده درخواست معتبر نیست.");
                    $body = json_decode(
                        $raw ?: "{}",
                        true,
                        512,
                        JSON_THROW_ON_ERROR,
                    );
                } catch (JsonException $e) {
                    throw new HttpError("قالب داده معتبر نیست.");
                }
            }
            $rotate = function (string $userId) use (
                $db,
                $shop,
                $session,
                $setCookie,
            ) {
                $next = $db->tx(function () use (
                    $db,
                    $shop,
                    $session,
                    $userId,
                ) {
                    $prior = $db->lock("SELECT user_id FROM sessions WHERE id=?", [$session["id"]]);
                    $next = $shop->newSession($userId);
                    if ($prior && $prior["user_id"] === null) {
                        $db->run(
                            "UPDATE orders SET user_id=? WHERE guest_session_id=? AND user_id IS NULL",
                            [$userId, $session["id"]],
                        );
                    }
                    $db->run("DELETE FROM sessions WHERE id=?", [
                        $session["id"],
                    ]);
                    return $next;
                });
                $setCookie($next["token"]);
                return ["csrf" => $next["csrf_token"]];
            };
            $result = $api->handle(
                $method,
                substr($path, 5),
                $body,
                $_GET,
                $session,
                [
                    "ip" => $_SERVER["REMOTE_ADDR"] ?? "unknown",
                    // Never authenticate a user from an unprefixed cookie.
                    "previous_cookie" => $cfg["secure"] ? ($_COOKIE["as_session"] ?? null) : null,
                    "idempotency_key" => $_SERVER["HTTP_IDEMPOTENCY_KEY"] ?? "",
                    "rotate" => $rotate,
                    "clear_cookie" => function () use ($cfg, $cookie) {
                        setcookie($cookie, "", [
                            "expires" => 1,
                            "path" => "/",
                            "secure" => $cfg["secure"],
                            "httponly" => true,
                            "samesite" => "Lax",
                        ]);
                    },
                ],
            );
        }
        header("Content-Type: application/json; charset=utf-8");
        echo encode_json([
            "status" => "success",
            "data" => $result,
            "request_id" => $requestId,
        ]);
    } catch (Throwable $e) {
        $status =
            $e instanceof HttpError
                ? $e->status
                : (preg_match(
                    "/constraint|duplicate|unique/i",
                    $e->getMessage(),
                )
                    ? 409
                    : 500);
        http_response_code($status);
        if ($status === 429) { header("Retry-After: 60"); }
        header("Content-Type: application/json; charset=utf-8");
        if ($status === 500) {
            error_log("[" . $requestId . "] " . get_class($e) . " in " . basename($e->getFile()) . " line " . $e->getLine());
            if (isset($shop)) {
                try {
                    $shop->recordServerError($requestId);
                } catch (Throwable) {
                    // The original error may be a database outage.
                }
            }
        }
        echo encode_json([
            "status" => "error",
            "message" =>
                $e instanceof HttpError
                    ? $e->getMessage()
                    : ($status === 409
                        ? "این اطلاعات قبلاً ثبت شده یا با رکورد دیگری در ارتباط است."
                        : "خطای موقت رخ داد؛ کد پیگیری را به پشتیبانی بدهید."),
            "request_id" => $requestId,
        ]);
    }
}
