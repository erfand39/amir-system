<?php
// Apache public DocumentRoot entry. Also apply headers without mod_headers.
ini_set('display_errors', '0');
$appRoot = dirname(__DIR__);
require_once $appRoot . '/php/core.php';
$pageConfig = read_config();
// The cPanel release terminates TLS directly. Never redirect a job or a POST with secrets.
if (defined('AMIR_CPANEL_RELEASE') && $pageConfig['production']
    && Operations::validOrigin($pageConfig['origin'])
    && (!in_array($_SERVER['HTTPS'] ?? '', ['on', '1'], true)
        || strcasecmp($pageConfig['origin'], 'https://' . ($_SERVER['HTTP_HOST'] ?? '')) !== 0)) {
    $uri = $_SERVER['REQUEST_URI'] ?? '/';
    if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true) || str_starts_with($uri, '/ops/')) {
        http_response_code(404);
        return;
    }
    header('Location: ' . $pageConfig['origin'] . '/' . ltrim($uri, '/'), true, 302);
    return;
}
header("X-Content-Type-Options: nosniff");
header("X-Frame-Options: DENY");
header("Referrer-Policy: strict-origin-when-cross-origin");
header("Permissions-Policy: camera=(), microphone=(), geolocation=()");
header("Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self'; img-src 'self' https: data:; font-src 'self'; connect-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'; object-src 'none'");
if ($pageConfig['secure']) header("Strict-Transport-Security: max-age=31536000; includeSubDomains");
$path = parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH) ?: "/";
if (str_starts_with($path, "/ops/run/")) {
    require_once $appRoot . "/php/Operations/WebJobs.php";
    WebJobs::handle($pageConfig, substr($path, strlen("/ops/run/")));
    return;
}
if (
    str_starts_with($path, "/api/") ||
    in_array(
        $path,
        ["/payment/callback", "/payment/sep/callback", "/healthz", "/sitemap.xml", "/robots.txt"],
        true,
    )
) {
    require $appRoot . "/php/Http/Kernel.php";
    run_http();
    return;
}
$routes = [
    "/",
    "/category",
    "/product",
    "/cart",
    "/configurator",
    "/admin",
    "/profile",
    "/login",
    "/register",
    "/about",
    "/contact",
    "/blog",
    "/warranty",
    "/setup",
    ...array_map(fn($key) => "/" . $key, array_keys(Guides::TITLES)),
];
$known =
    in_array(rtrim($path, "/") ?: "/", $routes, true) ||
    preg_match('#^/(product|category|order|article|invoice)/[^/]+/?$#', $path);
if (!$known) {
    http_response_code(404);
}
header("Content-Type: text/html; charset=utf-8");
header("Cache-Control: no-cache");
$html = file_get_contents(__DIR__ . ($known ? "/index.html" : "/404.html"));
if (preg_match('#^/(admin|profile|cart|order|invoice|setup|login|register)(/|$)#', $path)) {
    header("Cache-Control: private, no-store");
    header("X-Robots-Tag: noindex, nofollow");
    $html = str_replace("</head>", '<meta name="robots" content="noindex,nofollow"></head>', $html);
} elseif ($known) {
    try {
        require_once $appRoot . "/php/Storefront/Metadata.php";
        $shop = new Shop(new DB($pageConfig), $pageConfig);
        $shop->init();
        $html = Metadata::render($shop, rtrim($path, "/") ?: "/", $html);
    } catch (Throwable $e) {
        if ($e instanceof HttpError && $e->status === 404) {
            http_response_code(404);
            $html = file_get_contents(__DIR__ . "/404.html");
        } else {
            error_log("Metadata unavailable: " . get_class($e));
            http_response_code(503);
            header("Retry-After: 60");
        }
    }
}
echo $html;
