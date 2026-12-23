<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") { http_response_code(404); exit(1); }

require __DIR__ . "/Config/environment.php";
require __DIR__ . "/Operations/Status.php";
umask(0077);
require_once __DIR__ . "/Operations/Jobs.php";
try {
    $config = read_config();
    $origin = $argv[1] ?? $config["origin"];
    $dir = Operations::directory($argv[2] ?? $config["ops_dir"]);
    if (!$dir || !is_writable($dir)) throw new RuntimeException();
    $lock = fopen($dir . "/monitor.lock", "c");
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException();
    [$ok, $notify, $recovered, $failed] = StoreJobs::monitor($origin, $dir);
    if ($notify) {
        fwrite(STDERR, "Amir store check FAILED for $origin (" . implode(", ", $failed) . ") at " . gmdate("c") . "\n");
    } elseif ($recovered) {
        echo "Amir store recovered at " . gmdate("c") . "\n";
    }
    exit($ok ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, "Monitor setup failed. Check HTTPS origin, cURL and private state directory.\n");
    exit(2);
}
