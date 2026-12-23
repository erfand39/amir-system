<?php
declare(strict_types=1);

trait InitializesStore
{
    public function init(): void
    {
        // Bootstrap is explicit and CLI-only. Normal requests require imported SQL.
        $bootstrap = PHP_SAPI === 'cli' && amir_env('AMIR_ALLOW_BOOTSTRAP') === 'true';
        try {
            $exists = $this->db->get("SELECT value FROM settings WHERE id=?", ["schema_version"]);
        } catch (PDOException $e) {
            $missing = ($this->db->driver === 'mysql' && (int)($e->errorInfo[1] ?? 0) === 1146)
                || ($this->db->driver === 'sqlite' && str_contains($e->getMessage(), 'no such table'));
            if (!$bootstrap || !$missing) {
                throw new HttpError('دیتابیس آماده نیست؛ فایل‌های نصب را طبق راهنما وارد کنید.', 503);
            }
            $this->db->migrate($this->cfg['root']);
            $exists = null;
        }
        if ($exists) {
            need((int)decode_json($exists['value']) === 6, 'نسخه دیتابیس با برنامه سازگار نیست.', 503);
            return;
        }
        need($bootstrap, 'نصب دیتابیس کامل نشده است. فایل 02_empty_store.sql را طبق راهنما وارد کنید.', 503);
        // Use the same fresh installation as cPanel, with PDO managing the transaction.
        $sql = file_get_contents($this->cfg["root"] . "/database/02_empty_store.sql");
        $this->db->tx(function () use ($sql) {
            if ($this->db->get("SELECT id FROM settings WHERE id='schema_version'")) return;
            foreach (explode(";\n", str_replace("\r\n", "\n", $sql)) as $statement) {
                $statement = trim(preg_replace('/^--.*$/m', '', $statement));
                if (in_array($statement, ["", "SET NAMES utf8mb4", "START TRANSACTION", "COMMIT"], true)) continue;
                $this->db->run($statement);
            }
        });
    }
}
