<?php
declare(strict_types=1);

if (PHP_SAPI !== "cli") {
    http_response_code(404);
    exit(1);
}
require __DIR__ . "/core.php";
try {
    $cfg = read_config();
    if (!$cfg["sms"]["orders"] && !$cfg["sms"]["auth"]) {
        exit(0);
    }
    $shop = new Shop(new DB($cfg), $cfg);
    $shop->init();
    need($shop->sms->installed(), "SMS tables missing");
    $shop->db->run("DELETE FROM sms_codes WHERE expires_at<=?", [dt()]);
    $shop->db->run("DELETE FROM sms_outbox WHERE status IN ('accepted','failed') AND created_at<?", [later(-2592000)]);
    need($shop->sms->gateway->configured(), "SMS gateway not configured");
    $count = $shop->sms->drain();
    $shop->settingSave("sms_last_success", dt());
    printf("SMS accepted this run: %d\n", $count);
} catch (Throwable $error) {
    error_log("SMS worker failed: " . get_class($error));
    exit(1);
}
