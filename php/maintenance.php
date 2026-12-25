<?php
declare(strict_types=1);

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit(1);
}

require __DIR__ . "/core.php";
require_once __DIR__ . "/Operations/Jobs.php";
try {
    $config = read_config();
    $shop = new Shop(new DB($config), $config);
    $shop->init();
    $pruned = StoreJobs::maintenance($shop);
    printf("Expired sessions removed: %d; expired rate limits removed: %d; order keys removed: %d\n",
        $pruned["sessions"], $pruned["rate_limits"], $pruned["idempotency_keys"]);
} catch (Throwable $error) {
    error_log("Amir System maintenance failed: " . get_class($error));
    exit(1);
}
