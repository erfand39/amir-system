<?php
declare(strict_types=1);
if (PHP_SAPI !== "cli") { http_response_code(404); exit(1); }
require __DIR__ . "/core.php";
require __DIR__ . "/Operations/FileBackup.php";
umask(0077);
try {
    $cfg = read_config();
    $dir = Operations::directory($cfg["ops_dir"]);
    if (!$dir || !($lock = fopen("$dir/files.lock", "c")) || !flock($lock, LOCK_EX | LOCK_NB)) {
        throw new RuntimeException("Cannot lock");
    }
    FileBackup::create($cfg);
    echo "File backup verified.\n";
} catch (Throwable $e) {
    fwrite(STDERR, "File backup failed at " . basename($e->getFile()) . ":" . $e->getLine() . "\n");
    exit(1);
}
