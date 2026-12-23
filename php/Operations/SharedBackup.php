<?php
declare(strict_types=1);

// For a dedicated InnoDB store database. Restore into an empty schema only.
final class SharedBackup
{
    public static function create(PDO $pdo, string $dir): void
    {
        $db = $pdo->query("SELECT DATABASE()")->fetchColumn();
        if (!preg_match('/^[a-zA-Z0-9_][a-zA-Z0-9_-]*$/D', $db) || Operations::directory($dir) !== $dir) {
            throw new RuntimeException("Invalid backup destination");
        }
        $prefix = "amir-$db-";
        $name = $prefix . gmdate("Ymd\\THis\\Z") . ".sql.gz";
        $target = "$dir/$name";
        $latest = "$dir/$db.latest";
        $tmp = "$dir/.$db.partial";
        if (file_exists($target)) throw new RuntimeException("Duplicate timestamp");
        // Only one writer can hold the database job lock. Reuse staging paths after a timeout.
        try {
            self::dump($pdo, $tmp);
            $hash = hash_file("sha256", $tmp);
            if (!$hash) throw new RuntimeException("Unreadable archive");
            $checksum = "$hash  $name\n";
            if (file_put_contents("$tmp.sha256", $checksum) !== strlen($checksum)
                || file_put_contents("$tmp.latest", $name) !== strlen($name)
                || !rename($tmp, $target) || !rename("$tmp.sha256", "$target.sha256")
                || !rename("$tmp.latest", $latest)) {
                throw new RuntimeException("Failed to publish backup");
            }
        } finally {
            foreach ([$tmp, "$tmp.sha256", "$tmp.latest"] as $file) {
                if (is_file($file)) unlink($file);
            }
        }
        // Local retention must also run during a prolonged remote outage.
        foreach (glob("$dir/$prefix*.sql.gz") ?: [] as $old) {
            if (preg_match('/^' . preg_quote($prefix, '/') . '\d{8}T\d{6}Z\.sql\.gz$/D', basename($old))
                && is_file("$old.sha256") && $old !== $target && filemtime($old) < time() - 14 * 86400) {
                if (!unlink($old) || !unlink("$old.sha256")) throw new RuntimeException("Rotation failed");
            }
        }
        if (Operations::remoteConfigured()) {
            self::replicate($target);
            self::replicate("$target.sha256");
            // Mark only after both files have been accepted by the configured destination.
            $marker = Operations::replicaMarker($name);
            if (file_put_contents("$dir/$db.replicated", $marker) !== strlen($marker)) {
                throw new RuntimeException("Cannot record remote backup");
            }
        }
    }

    private static function dump(PDO $pdo, string $path): void
    {
        $out = gzopen($path, "wb6");
        if (!$out) throw new RuntimeException("Cannot open archive");
        $digest = hash_init("sha256");
        $write = static function (string $sql) use ($out, $digest): void {
            if (gzwrite($out, $sql) !== strlen($sql)) throw new RuntimeException("Short backup write");
            hash_update($digest, $sql);
        };
        $buffered = $pdo->getAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY);
        try {
            $pdo->exec("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
            $pdo->beginTransaction();
            $tables = $pdo->query("SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()")
                ->fetchAll(PDO::FETCH_KEY_PAIR);
            if (!isset($tables["settings"], $tables["orders"]) || $pdo->query("SHOW TRIGGERS")->fetch()) {
                throw new RuntimeException("Unexpected store schema");
            }
            $write("SET NAMES utf8mb4;\nSET time_zone='+00:00';\nSET sql_mode='STRICT_ALL_TABLES,NO_AUTO_VALUE_ON_ZERO';\nSET FOREIGN_KEY_CHECKS=0;\n");
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
            foreach ($tables as $table => $engine) {
                if ($engine !== "InnoDB" || !preg_match('/^[a-zA-Z0-9_]+$/D', $table)) {
                    throw new RuntimeException("Only store tables are supported");
                }
                $quoted = chr(96) . $table . chr(96);
                $schema = $pdo->query("SHOW CREATE TABLE $quoted");
                $ddl = $schema->fetchColumn(1);
                $schema->closeCursor();
                if (!$ddl) throw new RuntimeException("Missing table definition");
                $write($ddl . ";\n");
                $rows = $pdo->query("SELECT * FROM $quoted");
                try {
                    while ($row = $rows->fetch(PDO::FETCH_NUM)) {
                        $values = [];
                        foreach ($row as $value) {
                            $literal = $value === null ? "NULL" : $pdo->quote((string) $value);
                            if ($literal === false) throw new RuntimeException("Invalid SQL literal");
                            $values[] = $literal;
                        }
                        $write("INSERT INTO $quoted VALUES (" . implode(",", $values) . ");\n");
                    }
                } finally {
                    $rows->closeCursor();
                }
            }
            $write("SET FOREIGN_KEY_CHECKS=1;\n");
            $pdo->commit();
        } finally {
            gzclose($out);
            $pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, $buffered);
            if ($pdo->inTransaction()) $pdo->rollBack();
        }
        $actual = hash_file("sha256", "compress.zlib://" . $path);
        if ($actual !== hash_final($digest)) throw new RuntimeException("Archive verification failed");
    }

    private static function replicate(string $path): void
    {
        $url = rtrim(amir_env("AMIR_BACKUP_PUT_URL") ?: "", "/");
        $token = amir_env("AMIR_BACKUP_PUT_TOKEN") ?: "";
        if (!preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?(/[a-z0-9._/-]*)?$~iD', $url)
            || !preg_match('/^[!-~]+$/D', $token)) throw new RuntimeException("Invalid storage configuration");
        $stream = fopen($path, "rb");
        if (!$stream) throw new RuntimeException("Cannot read archive");
        try {
            $curl = curl_init($url . "/" . basename($path));
            curl_setopt_array($curl, [
                CURLOPT_UPLOAD => true, CURLOPT_INFILE => $stream, CURLOPT_INFILESIZE => filesize($path),
                CURLOPT_HTTPHEADER => ["Authorization: Bearer $token", "Content-Type: application/octet-stream"],
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 25,
                CURLOPT_WRITEFUNCTION => static fn($ch, $data) => strlen($data),
            ]);
            if (!curl_exec($curl) || !in_array(curl_getinfo($curl, CURLINFO_RESPONSE_CODE), [200, 201, 204], true)) {
                throw new RuntimeException("Storage upload failed");
            }
        } finally {
            fclose($stream);
        }
    }
}
