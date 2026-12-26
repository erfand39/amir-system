<?php
declare(strict_types=1);

require_once __DIR__ . "/Jobs.php";
require_once __DIR__ . "/FileBackup.php";

final class WebJobs
{
    public static function authorized(array $cfg, string $job, array $server): bool
    {
        return ($cfg["web_jobs"] ?? false)
            && in_array($job, ["maintenance", "monitor", "sms", "backup", "files", "preflight"], true)
            && ($server["REQUEST_METHOD"] ?? "") === "POST"
            && in_array($server["HTTPS"] ?? "", ["on", "1"], true)
            && ($server["QUERY_STRING"] ?? "") === ""
            && preg_match('~^https://[a-z0-9.-]+(:[0-9]+)?$~iD', $cfg["origin"])
            && strcasecmp($cfg["origin"], "https://" . ($server["HTTP_HOST"] ?? "")) === 0
            && preg_match('/^[a-f0-9]{64}$/D', $cfg["job_key"] ?? "")
            && hash_equals($cfg["job_key"], $server["HTTP_X_AMIR_JOB_KEY"] ?? "");
    }

    public static function handle(array $cfg, string $job): void
    {
        header("Cache-Control: no-store");
        header("Content-Type: application/json");
        if (!self::authorized($cfg, $job, $_SERVER)) {
            http_response_code(404);
            return;
        }
        umask(0077);
        try {
            $dir = Operations::directory($cfg["ops_dir"]);
            if (!$dir || !is_writable($dir) || $cfg["driver"] !== "mysql") {
                throw new RuntimeException("Private directory or driver unavailable");
            }
            $db = new DB($cfg);
            // Connection-scoped locks also release on a terminated PHP request.
            $lock = hash("sha256", "amir:" . amir_env("DB_NAME") . ":" . $job);
            $result = $db->get("SELECT GET_LOCK(?, 0) AS acquired", [$lock]);
            if ((int) $result["acquired"] !== 1) {
                http_response_code(409);
                echo '{"ok":false}';
                return;
            }
            try {
                $ok = self::run($cfg, $db, $dir, $job);
            } finally {
                $db->get("SELECT RELEASE_LOCK(?)", [$lock]);
            }
            http_response_code($ok ? 200 : 503);
            echo json_encode(["ok" => $ok]);
        } catch (Throwable $error) {
            error_log("Amir job $job failed: " . get_class($error) . " at " . basename($error->getFile()) . ":" . $error->getLine());
            http_response_code(503);
            echo '{"ok":false}';
        }
    }

    private static function run(array $cfg, DB $db, string $dir, string $job): bool
    {
        if ($job === "preflight") {
            $shop = new Shop($db, $cfg);
            $shop->init();
            return (new AdminFactor($shop))->keyMatchesStore();
        }
        if ($job === "monitor") {
            return StoreJobs::monitor($cfg["origin"], $dir)[0];
        }
        if ($job === "files") {
            FileBackup::create($cfg);
            return true;
        }
        $shop = new Shop($db, $cfg);
        $shop->init();
        switch ($job) {
            case "maintenance":
                StoreJobs::maintenance($shop);
                break;
            case "sms":
                if ($cfg["sms"]["auth"] || $cfg["sms"]["orders"]) StoreJobs::sms($shop);
                break;
            case "backup":
                SharedBackup::create($db->pdo, $dir);
                break;
            default:
                throw new LogicException();
        }
        return true;
    }
}
