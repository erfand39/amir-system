<?php
declare(strict_types=1);

require_once __DIR__ . "/Probe.php";

final class StoreJobs
{
    public static function maintenance(Shop $shop): array
    {
        $shop->expire();
        $pruned = $shop->pruneExpiredState();
        $shop->settingSave("maintenance_last_success", dt());
        return $pruned;
    }

    public static function sms(Shop $shop): int
    {
        need($shop->sms->installed(), "SMS tables missing");
        $shop->db->run("DELETE FROM sms_codes WHERE expires_at<=?", [dt()]);
        $shop->db->run("DELETE FROM sms_outbox WHERE status IN ('accepted','failed') AND created_at<?", [later(-2592000)]);
        need($shop->sms->gateway->configured(), "SMS gateway not configured");
        $count = $shop->sms->drain();
        $shop->settingSave("sms_last_success", dt());
        return $count;
    }

    public static function monitor(string $origin, string $dir): array
    {
        $file = $dir . "/monitor.json";
        $last = is_file($file) ? json_decode((string) file_get_contents($file), true) : [];
        $failed = StoreProbe::check($origin);
        $ok = !$failed;
        $now = time();
        $same = ($last["origin"] ?? null) === $origin;
        $notify = !$ok && (!$same || ($last["ok"] ?? true) || ($last["alert"] ?? 0) <= $now - 3600);
        $state = ["origin" => $origin, "time" => $now, "ok" => $ok,
            "alert" => $notify ? $now : ($last["alert"] ?? 0)];
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $tmp = tempnam($dir, ".monitor-");
        if (!$tmp || file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $file)) {
            if ($tmp) @unlink($tmp);
            throw new RuntimeException();
        }
        return [$ok, $notify, $same && $ok && ($last["ok"] ?? null) === false, $failed];
    }
}
