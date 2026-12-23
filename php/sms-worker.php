<?php
declare(strict_types=1);

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit(1);
}
require __DIR__ . "/core.php";
require_once __DIR__ . "/Operations/Jobs.php";
try {
    $cfg = read_config();
    if (!$cfg["sms"]["orders"] && !$cfg["sms"]["auth"]) {
        exit(0);
    }
    $shop = new Shop(new DB($cfg), $cfg);
    $shop->init();
    $count = StoreJobs::sms($shop);
    printf("SMS accepted this run: %d\n", $count);
} catch (Throwable $error) {
    error_log("SMS worker failed: " . get_class($error));
    exit(1);
}
