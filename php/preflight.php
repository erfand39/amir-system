<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") { http_response_code(404); exit(1); }
require __DIR__ . "/api.php";
$issues = [];
try {
    $cfg = read_config();
    if (!AdminFactor::ready()) $issues[] = "mfa_key";
    if (($argv[1] ?? "") === "--config-only") {
        echo encode_json(["mfa_key_ready" => !$issues]) . PHP_EOL;
        exit($issues ? 1 : 0);
    }
    foreach (["curl", "mbstring", "pdo_mysql", "openssl"] as $module) {
        if (!extension_loaded($module)) $issues[] = "extension." . $module;
    }
    if (PHP_VERSION_ID < 80200) $issues[] = "php_version";
    if (!Operations::validOrigin($cfg["origin"])) $issues[] = "production_origin";
    if (amir_env("AMIR_ALLOW_BOOTSTRAP") === "true") $issues[] = "disable_test_bootstrap";
    if (!$cfg["maintenance_cron"]) $issues[] = "maintenance_schedule";
    if (is_file($cfg["root"] . "/.env") && (fileperms($cfg["root"] . "/.env") & 0077)) $issues[] = "env_permissions";
    $public = $cfg["root"] . "/public";
    $expected = [];
    $pages = ["index.html", "offline.html", "404.html", "sw.js"];
    foreach ($pages as $page) {
        $content = file_get_contents("$public/$page");
        if (!preg_match_all('~/assets/(app|style)\.[\d.]+\.([a-f0-9]{8})\.min\.(js|css)~', $content, $matches, PREG_SET_ORDER)) {
            $issues[] = "build." . $page;
        }
        $found = array_column($matches, 1);
        if (!in_array("style", $found, true)
            || (in_array($page, ["index.html", "sw.js"], true) && !in_array("app", $found, true))) {
            $issues[] = "references." . $page;
        }
        foreach ($matches as [$file, $type, $hash]) {
            $expected[$type] ??= $file;
            if ($expected[$type] !== $file) $issues[] = "mixed_build." . $type;
            if (!is_file($public . $file) || substr(hash_file("sha256", $public . $file), 0, 8) !== $hash) {
                $issues[] = "asset." . $type;
            } elseif ($type === "app") {
                if (!preg_match('~/assets/reports\.[\d.]+\.([a-f0-9]{8})\.min\.js~', file_get_contents($public . $file), $chunk)
                    || !is_file($public . $chunk[0]) || substr(hash_file("sha256", $public . $chunk[0]), 0, 8) !== $chunk[1]) {
                    $issues[] = "asset.reports";
                }
            }
        }
    }
    // Readiness must never seed or migrate the target database.
    putenv("AMIR_ALLOW_BOOTSTRAP=false");
    $shop = new Shop(new DB($cfg), $cfg);
    $shop->init();
    $health = health_report($shop);
    foreach (array_merge($health["checks"], $health["deployment_checks"]) as $check) {
        if ($check["status"] !== "pass" && $check["id"] !== "orders_open") $issues[] = $check["id"];
    }
    if ($health["pending_payment_reviews"] || $health["unknown_payments"]) $issues[] = "payment_review";
    $paused = !empty($shop->setting("store")["checkout_paused"]);
    echo encode_json(["ready" => !$issues, "checkout_paused" => $paused, "issues" => array_values(array_unique($issues))]) . PHP_EOL;
    exit($issues ? 1 : 0);
} catch (Throwable) {
    fwrite(STDERR, "Preflight failed. Check installation, database connectivity and schema.\n");
    exit(2);
}
