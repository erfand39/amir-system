<?php
declare(strict_types=1);

// Some shared hosts disable putenv. Keep .env values request-local, with
// process settings taking precedence for CLI, containers and tests.
function amir_env(string $key): string|false
{
    $value = getenv($key);
    if ($value !== false) return $value;
    static $values = null;
    if ($values === null) {
        $values = [];
        $path = dirname(__DIR__, 2) . "/.env";
        if (is_file($path)) {
            foreach (file($path, FILE_IGNORE_NEW_LINES) as $line) {
                if (preg_match('/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*)$/', $line, $m)) {
                    $values[$m[1]] ??= trim($m[2], "\"'");
                }
            }
        }
    }
    return $values[$key] ?? false;
}

function read_config(): array
{
    $root = dirname(__DIR__, 2);
    return [
        "root" => $root,
        "production" => amir_env("NODE_ENV") === "production",
        "web_jobs" => amir_env("AMIR_WEB_JOBS") === "true",
        "job_key" => amir_env("AMIR_JOB_KEY") ?: "",
        "ops_dir" => trim(amir_env("AMIR_OPS_DIR") ?: ""),
        "sms" => [
            "auth" => amir_env("SMS_AUTH_ENABLED") === "true",
            "orders" => amir_env("SMS_ORDERS_ENABLED") === "true",
            "url" => trim(amir_env("SMS_GATEWAY_URL") ?: ""),
            "token" => amir_env("SMS_GATEWAY_TOKEN") ?: "",
            "sender" => amir_env("SMS_SENDER") ?: "",
            "secret" => amir_env("SMS_OTP_SECRET") ?: "",
        ],
        "driver" => amir_env("DB_DRIVER") ?: "mysql",
        "origin" => rtrim(amir_env("APP_URL") ?: "", "/"),
        "gateway" => strtolower(trim(amir_env("PAYMENT_GATEWAY") ?: "zarinpal")),
        "sep_terminal" => trim(amir_env("SEP_TERMINAL_ID") ?: ""),
        "merchant" => amir_env("ZARINPAL_MERCHANT_ID") ?: "",
        "sandbox" => amir_env("ZARINPAL_SANDBOX") === "true",
        "setup_token" => amir_env("SETUP_TOKEN") ?: "",
        "session_hours" => (int) (amir_env("SESSION_HOURS") ?: 24),
        "idle_minutes" => (int) (amir_env("SESSION_IDLE_MINUTES") ?: 60),
        "maintenance_cron" => amir_env("AMIR_MAINTENANCE_CRON") === "true",
        "secure" =>
            amir_env("COOKIE_SECURE") === "true" ||
            amir_env("NODE_ENV") === "production",
    ];
}
