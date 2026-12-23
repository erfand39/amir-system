<?php
declare(strict_types=1);

final class Operations
{
    public static function directory(string $path): ?string
    {
        if ($path === "" || !str_starts_with($path, "/")) return null;
        $dir = realpath($path);
        $root = dirname(__DIR__, 2);
        if (!empty($_SERVER["DOCUMENT_ROOT"])) {
            $public = realpath($_SERVER["DOCUMENT_ROOT"]);
            if (!$public || str_starts_with($dir . "/", rtrim($public, "/") . "/")) return null;
        }
        if (!$dir || !is_dir($dir) || str_starts_with($dir . "/", $root . "/")
            || !is_readable($dir) || (fileperms($dir) & 0777) !== 0700) return null;
        return $dir;
    }

    public static function summary(string $path, string $db, string $origin): array
    {
        $dir = self::directory($path);
        $backup = $check = null;
        $online = false;
        if ($dir) {
            $monitor = $dir . "/monitor.json";
            if (is_readable($monitor)) {
                $state = json_decode((string) file_get_contents($monitor, false, null, 0, 2048), true);
                if (($state["origin"] ?? null) === $origin && is_int($state["time"] ?? null)) {
                    $check = $state["time"];
                    $online = ($state["ok"] ?? false) === true;
                }
            }
            if (preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]*$/D', $db) && is_readable("$dir/$db.latest")) {
                $file = trim((string) file_get_contents("$dir/$db.latest", false, null, 0, 250));
                if (preg_match('/^amir-' . preg_quote($db, '/') . '-\d{8}T\d{6}Z\.sql\.gz$/D', $file)
                    && is_file("$dir/$file") && is_file("$dir/$file.sha256") && filesize("$dir/$file") > 0) {
                    $backup = filemtime("$dir/$file");
                }
            }
        }
        $recent = fn($time, $age) => is_int($time) && $time <= time() && $time >= time() - $age;
        $stamp = fn($time) => is_int($time) ? gmdate("Y-m-d H:i:s", $time) : null;
        return [
            "configured" => $dir !== null,
            "backup_at" => $stamp($backup), "backup_recent" => $recent($backup, 30 * 3600),
            "checked_at" => $stamp($check), "monitor_ok" => $online && $recent($check, 900),
        ];
    }
}
