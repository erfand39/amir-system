<?php
declare(strict_types=1);

final class StoreProbe
{
    public static function check(string $origin): array
    {
        if (!extension_loaded("curl") || !filter_var($origin, FILTER_VALIDATE_URL)
            || !preg_match('~^https://[a-z0-9.-]+(?::[0-9]+)?$~iD', $origin)) {
            throw new RuntimeException("Invalid HTTPS origin or missing cURL");
        }
        $failed = [];
        foreach (["/healthz", "/"] as $path) {
            $curl = curl_init($origin . $path);
            curl_setopt_array($curl, [
                CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 4, CURLOPT_TIMEOUT => 12,
                CURLOPT_USERAGENT => "AmirStoreMonitor/1.0",
            ]);
            $body = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            if ($status !== 200 || !is_string($body) || !self::valid($path, $body)) {
                $failed[] = $path;
            }
        }
        return $failed;
    }

    public static function valid(string $path, string $body): bool
    {
        if ($path === "/healthz") {
            $response = json_decode($body, true);
            return ($response["status"] ?? "") === "success" && ($response["data"]["ok"] ?? false) === true;
        }
        return str_contains($body, 'id="app"') && str_contains($body, '/assets/app.');
    }
}
