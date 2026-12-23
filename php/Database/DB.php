<?php
declare(strict_types=1);

final class DB
{
    public PDO $pdo;
    public string $driver;
    private int $depth = 0;
    public function __construct(array $config)
    {
        $this->driver = $config["driver"];
        need(
            in_array($this->driver, ["sqlite", "mysql"], true),
            "DB_DRIVER must be sqlite or mysql",
            500,
        );
        $dsn =
            $this->driver === "sqlite"
                ? "sqlite:" .
                    (amir_env("SQLITE_PATH") ?:
                        $config["root"] . "/data/shop.sqlite")
                : "mysql:host=" .
                    (amir_env("DB_HOST") ?: "127.0.0.1") .
                    ";port=" .
                    (amir_env("DB_PORT") ?: "3306") .
                    ";dbname=" .
                    amir_env("DB_NAME") .
                    ";charset=utf8mb4";
        $this->pdo = new PDO(
            $dsn,
            amir_env("DB_USER") ?: null,
            amir_env("DB_PASSWORD") ?: null,
            [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
            ] +
                ($this->driver === "mysql" && amir_env("DB_SSL_CA")
                    ? [
                        PDO::MYSQL_ATTR_SSL_CA => amir_env("DB_SSL_CA"),
                        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
                    ]
                    : []),
        );
        if ($this->driver === "sqlite") {
            $this->pdo->exec(
                "PRAGMA foreign_keys=ON; PRAGMA busy_timeout=10000; PRAGMA journal_mode=WAL;",
            );
        } else {
            $this->pdo->exec("SET SESSION time_zone = '+00:00'");
            $this->pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        }
    }
    public function all(string $sql, array $args = []): array
    {
        $q = $this->pdo->prepare($sql);
        $q->execute($args);
        return $q->fetchAll();
    }
    public function get(string $sql, array $args = [])
    {
        $q = $this->pdo->prepare($sql);
        $q->execute($args);
        return $q->fetch() ?: null;
    }
    public function run(string $sql, array $args = []): int
    {
        $q = $this->pdo->prepare($sql);
        $q->execute($args);
        return $q->rowCount();
    }
    public function lock(string $sql, array $args = [])
    {
        return $this->get(
            $sql . ($this->driver === "mysql" ? " FOR UPDATE" : ""),
            $args,
        );
    }
    public function tx(callable $fn)
    {
        if ($this->depth) {
            return $fn();
        }
        for ($attempt = 1; ; $attempt++) {
            $this->depth = 1;
            $started = false;
            try {
                if ($this->driver === "sqlite") {
                    $this->pdo->exec("BEGIN IMMEDIATE");
                } else {
                    $this->pdo->beginTransaction();
                }
                $started = true;
                $result = $fn();
                if ($this->driver === "sqlite") {
                    $this->pdo->exec("COMMIT");
                } else {
                    $this->pdo->commit();
                }
                return $result;
            } catch (Throwable $e) {
                if ($started && $this->driver === "sqlite") {
                    $this->pdo->exec("ROLLBACK");
                } elseif ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                // InnoDB can reject a locking read if another transaction changed its snapshot row.
                $retryable = $this->driver === "mysql" && $e instanceof PDOException &&
                    in_array((int) ($e->errorInfo[1] ?? 0), [1020, 1205, 1213], true);
                if (!$retryable || $attempt === 3) {
                    throw $e;
                }
                usleep(random_int(10000, 40000) * $attempt);
            } finally {
                $this->depth = 0;
            }
        }
    }
    public function migrate(string $root): void
    {
        foreach (
            preg_split(
                '/;\s*(?:\n|$)/',
                file_get_contents(
                    $root . "/database/schema." . $this->driver . ".sql",
                ),
            )
            as $statement
        ) {
            if (trim($statement)) {
                $this->pdo->exec($statement);
            }
        }
    }
}
