<?php
declare(strict_types=1);

require_once __DIR__ . "/SharedBackup.php";

final class FileBackup
{
    private static function files(string $root, string $public): array
    {
        $files = [];
        foreach (["index.php", "index.html", ".htaccess", ".user.ini", "sw.js", "manifest.json", "404.html", "offline.html"] as $name) {
            $files["public/$name"] = "$public/$name";
        }
        $files["database/health-checks.json"] = "$root/database/health-checks.json";
        $files["VERSION.txt"] = "$root/VERSION.txt";
        foreach (["php" => "$root/php", "public/images" => "$public/images", "public/assets" => "$public/assets"] as $base => $dir) {
            if (realpath($dir) !== $dir) throw new RuntimeException("Invalid source");
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $item) {
                $relative = substr($item->getPathname(), strlen($dir) + 1);
                if (!$item->isFile() || $item->isLink() || preg_match('~(^|/)\.|[\\\\\r\n]~', $relative)) continue;
                $pattern = match ($base) {
                    "php" => '/\.php$/D',
                    "public/images" => '/\.(png|gif|avif|jpe?g|webp|svg|ico)$/iD',
                    default => '/\.(js|css|woff2?|ttf)$/iD',
                };
                if (preg_match($pattern, $relative)) $files["$base/$relative"] = $item->getPathname();
            }
        }
        foreach ($files as $path) {
            if (!is_file($path) || !is_readable($path) || realpath($path) !== $path) {
                throw new RuntimeException("Unreadable file");
            }
        }
        return $files;
    }

    private static function archive(array $files, string $path): void
    {
        $hashes = [];
        foreach ($files as $name => $file) {
            $hashes[$name] = hash_file("sha256", $file);
            if (!$hashes[$name]) throw new RuntimeException("File read failed");
        }
        if (class_exists(ZipArchive::class)) {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::CREATE | ZipArchive::EXCL) !== true) throw new RuntimeException("ZIP unavailable");
            foreach ($files as $name => $file) {
                if (!$zip->addFile($file, $name)) throw new RuntimeException("ZIP add failed");
            }
            if (!$zip->close() || $zip->open($path, ZipArchive::CHECKCONS) !== true) throw new RuntimeException("ZIP incomplete");
            foreach ($hashes as $name => $expected) {
                $stream = $zip->getStream($name);
                $digest = hash_init("sha256");
                hash_update_stream($digest, $stream);
                fclose($stream);
                if (hash_final($digest) !== $expected) throw new RuntimeException("ZIP verification failed");
            }
            $zip->close();
        } else {
            $zip = new PharData($path, 0, null, Phar::ZIP);
            $zip->buildFromIterator(new ArrayIterator($files));
            unset($zip);
            foreach ($hashes as $name => $expected) {
                if (hash_file("sha256", "phar://$path/$name") !== $expected) throw new RuntimeException("ZIP verification failed");
            }
        }
    }

    public static function create(array $cfg): void
    {
        $dir = Operations::directory($cfg["ops_dir"]);
        $public = realpath(amir_env("AMIR_PUBLIC_DIR") ?: (defined("AMIR_CPANEL_RELEASE")
            ? dirname($cfg["root"]) . "/public_html" : $cfg["root"] . "/public"));
        $db = amir_env("DB_NAME") ?: "";
        if (!$dir || !$public || !is_writable($dir) || str_starts_with("$dir/", "$public/")
            || !preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]*$/D', $db)) throw new RuntimeException("Invalid backup configuration");
        $prefix = "amir-files-$db-";
        $name = $prefix . gmdate('Ymd\THis\Z') . ".zip";
        $target = "$dir/$name";
        $tmp = "$dir/.$db.partial.zip";
        if (file_exists($target)) throw new RuntimeException("Already created");
        try {
            if (is_file($tmp) && !unlink($tmp)) throw new RuntimeException("Cannot clean staging");
            self::archive(self::files($cfg["root"], $public), $tmp);
            $hash = hash_file("sha256", $tmp);
            $line = "$hash  $name\n";
            if (!$hash || file_put_contents("$tmp.sha256", $line) !== strlen($line)
                || file_put_contents("$tmp.latest", $name) !== strlen($name)
                || !rename($tmp, $target) || !rename("$tmp.sha256", "$target.sha256")
                || !rename("$tmp.latest", "$dir/$db.files.latest")) throw new RuntimeException("Publish failed");
        } finally {
            foreach ([$tmp, "$tmp.sha256", "$tmp.latest"] as $path) if (is_file($path)) unlink($path);
        }
        $completed = array_filter(glob("$dir/$prefix*.zip") ?: [], static fn($file) =>
            preg_match('/^' . preg_quote($prefix, '/') . '\d{8}T\d{6}Z\.zip$/D', basename($file))
            && $file !== $target && is_file("$file.sha256"));
        rsort($completed, SORT_STRING);
        foreach (array_slice($completed, 1) as $old) {
            if (!unlink($old) || !unlink("$old.sha256")) throw new RuntimeException("Rotation failed");
        }
        if (amir_env("AMIR_FILE_BACKUP_REMOTE") === "true") {
            SharedBackup::replicate($target);
            SharedBackup::replicate("$target.sha256");
            if (file_put_contents("$dir/$db.files.replicated", Operations::replicaMarker($name)) !== 64) {
                throw new RuntimeException("Missing upload confirmation");
            }
        }
    }
}
