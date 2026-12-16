<?php
declare(strict_types=1);

final class SmsGateway
{
    private ?Closure $transport;
    public function __construct(private array $config, ?Closure $transport = null)
    {
        $this->transport = $transport;
    }

    public function configured(): bool
    {
        if ($this->transport) {
            return true;
        }
        $url = $this->config["url"];
        return extension_loaded("curl") && filter_var($url, FILTER_VALIDATE_URL)
            && parse_url($url, PHP_URL_SCHEME) === "https"
            && !parse_url($url, PHP_URL_USER) && !parse_url($url, PHP_URL_PASS)
            && preg_match('/^[!-~]+$/D', $this->config["token"]);
    }

    public function send(string $id, string $event, string $phone, array $variables, string $message): bool
    {
        if (!$this->configured()) {
            return false;
        }
        $payload = compact("id", "event", "phone", "variables", "message");
        $payload["sender"] = $this->config["sender"];
        if ($this->transport) {
            return ($this->transport)($payload) === true;
        }
        $ch = curl_init($this->config["url"]);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => encode_json($payload),
            CURLOPT_HTTPHEADER => [
                "Content-Type: application/json",
                "Authorization: Bearer " . $this->config["token"],
                "Idempotency-Key: " . $id,
            ],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 8,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        return $status >= 200 && $status < 300 && is_string($raw)
            && (json_decode($raw, true)["accepted"] ?? null) === true;
    }
}
