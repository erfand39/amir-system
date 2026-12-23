<?php
declare(strict_types=1);

final class Operations
{
    public static function validOrigin(string $origin): bool
    {
        return filter_var($origin, FILTER_VALIDATE_URL) !== false
            && preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?$~iD', $origin)
            && !str_ends_with(strtolower((string) parse_url($origin, PHP_URL_HOST)), ".example");
    }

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

    public static function remoteConfigured(): bool
    {
        return (bool) (amir_env("AMIR_BACKUP_PUT_URL") || amir_env("AMIR_BACKUP_PUT_TOKEN"));
    }

    public static function replicaMarker(string $file): string
    {
        return hash("sha256", rtrim((string) amir_env("AMIR_BACKUP_PUT_URL"), "/") . "/" . $file);
    }

    public static function summary(string $path, string $db, string $origin): array
    {
        $dir = self::directory($path);
        $backup = $check = $files = null;
        $filesSent = false;
        $online = $replicated = false;
        if ($dir) {
            if (preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]*$/D', $db) && is_readable("$dir/$db.files.latest")) {
                $name = trim((string) file_get_contents("$dir/$db.files.latest", false, null, 0, 250));
                if (preg_match('/^amir-files-' . preg_quote($db, '/') . '-\d{8}T\d{6}Z\.zip$/D', $name)
                    && is_file("$dir/$name") && is_file("$dir/$name.sha256") && filesize("$dir/$name") > 0) {
                    $files = filemtime("$dir/$name");
                    $filesSent = is_readable("$dir/$db.files.replicated")
                        && self::replicaMarker($name) === file_get_contents("$dir/$db.files.replicated", false, null, 0, 128);
                }
            }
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
                    $replicated = is_readable("$dir/$db.replicated")
                        && self::replicaMarker($file) === file_get_contents("$dir/$db.replicated", false, null, 0, 128);
                }
            }
        }
        $recent = fn($time, $age) => is_int($time) && $time <= time() && $time >= time() - $age;
        $stamp = fn($time) => is_int($time) ? gmdate("Y-m-d H:i:s", $time) : null;
        return [
            "configured" => $dir !== null,
            "replicated" => $replicated,
            "files_at" => $stamp($files), "files_recent" => $recent($files, 30 * 3600),
            "files_replicated" => $filesSent,
            "backup_at" => $stamp($backup), "backup_recent" => $recent($backup, 30 * 3600),
            "checked_at" => $stamp($check), "monitor_ok" => $online && $recent($check, 900),
        ];
    }
}
