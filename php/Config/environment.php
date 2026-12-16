<?php
declare(strict_types=1);

function read_config(): array
{
    $root = dirname(__DIR__, 2);
    if (is_file($root . "/.env")) {
        foreach (file($root . "/.env", FILE_IGNORE_NEW_LINES) as $line) {
            if (
                preg_match(
                    '/^\s*([A-Z][A-Z0-9_]*)\s*=\s*(.*)\s*$/',
                    $line,
                    $m,
                ) &&
                getenv($m[1]) === false
            ) {
                putenv($m[1] . "=" . trim($m[2], "\"'"));
            }
        }
    }
    return [
        "root" => $root,
        "ops_dir" => trim(getenv("AMIR_OPS_DIR") ?: ""),
        "sms" => [
            "auth" => getenv("SMS_AUTH_ENABLED") === "true",
            "orders" => getenv("SMS_ORDERS_ENABLED") === "true",
            "url" => trim(getenv("SMS_GATEWAY_URL") ?: ""),
            "token" => getenv("SMS_GATEWAY_TOKEN") ?: "",
            "sender" => getenv("SMS_SENDER") ?: "",
            "secret" => getenv("SMS_OTP_SECRET") ?: "",
        ],
        "driver" => getenv("DB_DRIVER") ?: "mysql",
        "origin" => rtrim(getenv("APP_URL") ?: "", "/"),
        "merchant" => getenv("ZARINPAL_MERCHANT_ID") ?: "",
        "sandbox" => getenv("ZARINPAL_SANDBOX") === "true",
        "setup_token" => getenv("SETUP_TOKEN") ?: "",
        "session_hours" => (int) (getenv("SESSION_HOURS") ?: 24),
        "idle_minutes" => (int) (getenv("SESSION_IDLE_MINUTES") ?: 60),
        "maintenance_cron" => getenv("AMIR_MAINTENANCE_CRON") === "true",
        "secure" =>
            getenv("COOKIE_SECURE") === "true" ||
            getenv("NODE_ENV") === "production",
    ];
}
