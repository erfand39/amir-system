<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") { http_response_code(404); exit(1); }

require __DIR__ . "/Config/environment.php";
require __DIR__ . "/Operations/Status.php";
require __DIR__ . "/Operations/Probe.php";
umask(0077);
try {
    $config = read_config();
    $origin = $argv[1] ?? $config["origin"];
    $dir = Operations::directory($argv[2] ?? $config["ops_dir"]);
    if (!$dir || !is_writable($dir)) throw new RuntimeException();
    $lock = fopen($dir . "/monitor.lock", "c");
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) throw new RuntimeException();
    $file = $dir . "/monitor.json";
    $last = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
    $failed = StoreProbe::check($origin);
    $ok = !$failed;
    $now = time();
    $same = ($last["origin"] ?? null) === $origin;
    $notify = !$ok && (!$same || ($last["ok"] ?? true) || ($last["alert"] ?? 0) <= $now - 3600);
    $state = ["origin" => $origin, "time" => $now, "ok" => $ok,
        "alert" => $notify ? $now : ($last["alert"] ?? 0)];
    $tmp = tempnam($dir, ".monitor-");
    if (!$tmp || !file_put_contents($tmp, json_encode($state, JSON_THROW_ON_ERROR)) || !rename($tmp, $file)) {
        throw new RuntimeException();
    }
    if ($notify) {
        fwrite(STDERR, "Amir store check FAILED for $origin (" . implode(", ", $failed) . ") at " . gmdate("c") . "\n");
    } elseif ($same && $ok && ($last["ok"] ?? null) === false) {
        echo "Amir store recovered at " . gmdate("c") . "\n";
    }
    exit($ok ? 0 : 1);
} catch (Throwable) {
    fwrite(STDERR, "Monitor setup failed. Check HTTPS origin, cURL and private state directory.\n");
    exit(2);
}
