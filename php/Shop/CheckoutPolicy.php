<?php
declare(strict_types=1);

final class CheckoutPolicy
{
    public const SHIPPING_MODES = ["threshold", "flat", "free", "weight", "kerman"];

    public static function shipping(array $store, int $subtotal): array
    {
        // Existing stores use the merchandise subtotal before coupons and services.
        $mode = $store["shipping_mode"] ?? "threshold";
        $fee = (int) $store["shipping_fee"];
        $threshold = $mode === "threshold" ? (int) $store["free_shipping_from"] : null;
        $free = $mode === "free" || ($threshold !== null && $subtotal >= $threshold);
        return [
            "mode" => $mode,
            "amount" => $free ? 0 : $fee,
            "threshold" => $threshold,
            "remaining" => $threshold !== null && $fee > 0 ? max(0, $threshold - $subtotal) : 0,
        ];
    }

    public static function online(array $cfg): bool
    {
        $gateway = $cfg["gateway"] ?? "zarinpal";
        if ($gateway === "sep") {
            return (bool) preg_match('/^[1-9][0-9]{0,9}$/D', (string) ($cfg["sep_terminal"] ?? ""))
                && Operations::validOrigin($cfg["origin"] ?? "") && extension_loaded("curl");
        }
        return $gateway === "zarinpal" && !empty($cfg["merchant"]) && !empty($cfg["origin"])
            && (empty($cfg["production"]) || (empty($cfg["sandbox"])
                && Operations::validOrigin($cfg["origin"]) && extension_loaded("curl")));
    }

    public static function methods(array $store, array $cfg, ?int $total = null): array
    {
        if (!empty($store["checkout_paused"])) {
            return ["online" => false, "cod" => false, "transfer" => false];
        }
        $limit = (int) ($store["cod_max_total"] ?? 0);
        return [
            "online" => self::online($cfg),
            "cod" => (bool) $store["cod_enabled"] && (!$limit || $total === null || $total <= $limit),
            "transfer" => (bool) $store["transfer_enabled"] && trim($store["transfer_instructions"] ?? "") !== "",
        ];
    }
}
