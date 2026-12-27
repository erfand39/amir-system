<?php
declare(strict_types=1);

trait SepGateway
{
    private function sepCall(string $action, array $data): array
    {
        if ($this->transport) return ($this->transport)("sep." . $action, $data);
        $path = match ($action) {
            "token" => "/onlinepg/onlinepg",
            "verify" => "/verifyTxnRandomSessionkey/ipg/VerifyTransaction",
        };
        need(extension_loaded("curl"), "ارتباط با سپ فعال نیست.", 503);
        $ch = curl_init("https://sep.shaparak.ir" . $path);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => ["Content-Type: application/json", "Accept: application/json"],
            CURLOPT_POSTFIELDS => encode_json($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        $status = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $response = is_string($raw) ? decode_json($raw, null) : null;
        need($status === 200 && is_array($response), "پاسخ سپ دریافت نشد.", 502);
        return $response;
    }

    private function sepRequest(string $id, array $order): array
    {
        $terminal = $this->shop->cfg["sep_terminal"];
        $key = random_int(100000000, 2147483647);
        $this->shop->settingSave("sep:" . $id, ["terminal" => $terminal, "key" => $key]);
        $reply = $this->sepCall("token", [
            "Action" => "token",
            "TerminalId" => (int) $terminal,
            "Amount" => (int) $order["total_amount"] * 10,
            "ResNum" => substr($id, 4),
            "RedirectUrl" => $this->shop->cfg["origin"] . "/payment/sep/callback",
            "TxnRandomSessionKey" => $key,
            "TokenExpiryInMin" => 20,
        ]);
        if (in_array($reply["status"] ?? null, [-1, "-1"], true)) return ["code" => -1];
        $token = $reply["token"] ?? null;
        need(in_array($reply["status"] ?? null, [1, "1"], true) && is_string($token)
            && preg_match('~^[a-zA-Z0-9_+/=-]{10,96}$~D', $token), "توکن سپ معتبر نیست.", 502);
        return ["code" => 100, "authority" => "sep:" . $token];
    }

    private function sepContext(array $payment): array
    {
        $ctx = $this->shop->setting("sep:" . $payment["id"]);
        need(($this->shop->cfg["sep_terminal"] ?? "") !== "" &&
            ($ctx["terminal"] ?? null) === $this->shop->cfg["sep_terminal"] && isset($ctx["key"]),
            "اطلاعات پایانهٔ سپ با تراکنش تطابق ندارد.", 409);
        return $ctx;
    }

    public function sepCallback(array $post): array
    {
        $res = $post["ResNum"] ?? null;
        need(is_string($res) && preg_match('/^[0-9a-f]{32}$/D', $res), "شماره خرید معتبر نیست.");
        $p = $this->db->get("SELECT * FROM payments WHERE id=? AND method='online'", ["sep-" . $res]);
        need($p && str_starts_with((string) $p["authority"], "sep:"), "تراکنش سپ پیدا نشد.", 404);
        $ctx = $this->sepContext($p);
        $token = $post["Token"] ?? $post["token"] ?? null;
        need(is_string($token) && hash_equals($p["authority"], "sep:" . $token)
            && ($post["TerminalId"] ?? $post["MID"] ?? null) === $ctx["terminal"],
            "مشخصات تراکنش سپ معتبر نیست.");
        if ($p["status"] === "paid") return ["order_id" => $p["order_id"], "paid" => true];
        need($p["status"] === "pending", "تراکنش در انتظار پرداخت نیست.", 409);
        if (($post["State"] ?? null) !== "OK" || ($post["Status"] ?? null) !== "2") {
            return ["order_id" => $p["order_id"], "paid" => false];
        }
        $ref = $post["RefNum"] ?? null;
        need(is_string($ref) && preg_match('~^[A-Za-z0-9+/=_-]{1,50}$~D', $ref)
            && ($post["Amount"] ?? null) === (string) ((int) $p["amount"] * 10),
            "رسید یا مبلغ سپ معتبر نیست.");
        // Preserve the receipt for authenticated retries if the bank is unreachable.
        $this->db->tx(function () use ($p, $ref) {
            $row = $this->db->lock("SELECT status FROM payments WHERE id=?", [$p["id"]]);
            if ($row["status"] !== "pending") return;
            $ctx = $this->sepContext($p);
            if (!isset($ctx["ref"])) $this->shop->settingSave("sep:" . $p["id"], $ctx + ["ref" => $ref]);
        });
        try {
            return $this->sepVerify($p, $ref);
        } catch (HttpError $e) {
            if (!in_array($e->status, [409, 502, 503], true)) throw $e;
            return ["order_id" => $p["order_id"], "paid" => false, "retry_check" => true];
        }
    }

    private function sepVerify(array $p, ?string $ref = null): array
    {
        $ctx = $this->sepContext($p);
        $ref ??= $ctx["ref"] ?? null;
        need($ref !== null, "هنوز رسید پرداخت از سپ دریافت نشده است.", 409);
        $reply = $this->sepCall("verify", [
            "RefNum" => $ref,
            "TerminalNumber" => (int) $ctx["terminal"],
            "TxnRandomSessionKey" => $ctx["key"],
        ]);
        $info = $reply["TransactionDetail"] ?? null;
        $amount = (int) $p["amount"] * 10;
        $equal = static fn($v, $expected) => (is_string($v) || is_int($v)) && (string) $v === (string) $expected;
        need(($reply["Success"] ?? null) === true && $equal($reply["ResultCode"] ?? null, 0)
            && is_array($info) && ($info["RefNum"] ?? null) === $ref
            && $equal($info["TerminalNumber"] ?? null, $ctx["terminal"])
            && $equal($info["OrginalAmount"] ?? $info["OriginalAmount"] ?? null, $amount)
            && (!array_key_exists("AffectiveAmount", $info) || $equal($info["AffectiveAmount"], $amount))
            && (!array_key_exists("ResNum", $info) || $info["ResNum"] === substr($p["id"], 4)),
            "تأیید پرداخت از سپ دریافت نشد.", 409);
        return $this->settle($p, "sep:" . $ref);
    }
}
