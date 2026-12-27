<?php
declare(strict_types=1);
require __DIR__ . "/workflow-fixture.php";

$shop->cfg["gateway"] = "sep";
$shop->cfg["origin"] = "https://shop.test";
$shop->cfg["sep_terminal"] = "";
check(!CheckoutPolicy::online($shop->cfg), "No implicit fallback to another merchant");
$shop->cfg["sep_terminal"] = "12345678";
check(CheckoutPolicy::online($shop->cfg), "Configured SEP checkout");
check(!CheckoutPolicy::online(["origin"=>"http://shop.test"] + $shop->cfg), "HTTPS required");
$d["payment_method"] = "online";
$d["items"][0]["qty"] = 1;
$token = str_repeat("a", 32);
$order = $shop->createOrder($d, $buyer, "test-sep-online-001");
$amount = $order["total_amount"] * 10;
$calls = 0;
$request = [];
$verify = null;
$payment = new Payment($shop, function ($action, $body) use (&$calls, &$request, &$verify, &$token) {
    $calls++;
    if ($action === "sep.token") {
        $request = $body;
        return ["status"=>1, "token"=>$token];
    }
    check($action === "sep.verify" && $body["TerminalNumber"] === 12345678
        && $body["TxnRandomSessionKey"] === $request["TxnRandomSessionKey"]
        && in_array($body["RefNum"], ["abc/123+456=", "unique/receipt="], true), "Bound verification request");
    if (!$verify) throw new HttpError("timeout", 502);
    return $verify;
});
$url = $payment->request($order["id"], $buyer);
check($url["url"] === "https://sep.shaparak.ir/OnlinePG/SendToken?token=".$token, "Bank redirect");
check($request["RedirectUrl"] === "https://shop.test/payment/sep/callback"
    && $request["TerminalId"] === 12345678 && $request["Amount"] === $amount, "Callback, terminal and rial conversion");
check($url === $payment->request($order["id"], $buyer) && $calls === 1, "Repeated request reuses the same attempt");
$post = ["State"=>"OK","Status"=>"2","MID"=>"12345678","Token"=>$token,
    "ResNum"=>$request["ResNum"],"Amount"=>(string)$amount,"RefNum"=>"abc/123+456="];
foreach (["Token"=>"wrong","Amount"=>"0","MID"=>"1","RefNum"=>[],"ResNum"=>null] as $k=>$v) {
    check(rejects(400, fn()=>$payment->sepCallback([$k=>$v]+$post)), "Invalid callback ".$k);
}
check(!$payment->sepCallback(["State"=>"Canceled"]+$post)["paid"] && $calls===1, "Canceled return cannot settle");
check($payment->sepCallback($post)["retry_check"], "Gateway timeout keeps receipt recheckable");
$detail = ["RefNum"=>$post["RefNum"], "TerminalNumber"=>12345678, "OrginalAmount"=>$amount, "AffectiveAmount"=>$amount];
$ok = ["Success"=>true, "ResultCode"=>0, "TransactionDetail"=>$detail];
foreach (["RefNum"=>"other","TerminalNumber"=>9,"OrginalAmount"=>1,"AffectiveAmount"=>2,"ResNum"=>"another"] as $k=>$v) {
    $verify = ["TransactionDetail"=>[$k=>$v]+$detail]+$ok;
    check(!$payment->sepCallback($post)["paid"], "Refuse mismatched bank ".$k);
}
foreach ([["Success"=>false],["ResultCode"=>2],["ResultCode"=>"0bad"]] as $values) {
    $verify = $values + $ok;
    check(!$payment->sepCallback($post)["paid"], "Require explicit verification success");
}
$verify = $ok;
check($payment->recheck($order["id"],$buyer)["paid"], "Authenticated recheck settles");
$beforeCalls = $calls;
check($payment->sepCallback($post)["paid"] && $calls===$beforeCalls &&
    (int)$db->get("SELECT COUNT(*) n FROM ledger_entries WHERE order_id=?",[$order["id"]])["n"]===1, "Callback replay creates no second journal");
$token = str_repeat("b", 32);
$second = $shop->createOrder($d, $buyer, "test-sep-online-002");
$payment->request($second["id"], $buyer);
$post["ResNum"] = $request["ResNum"];
$post["Token"] = $token;
check(!$payment->sepCallback($post)["paid"], "One receipt cannot pay two orders");
$post["RefNum"] = "unique/receipt=";
$verify["TransactionDetail"]["RefNum"] = $post["RefNum"];
$db->run("UPDATE orders SET expires_at=? WHERE id=?", [later(-1), $second["id"]]);
$late = $payment->sepCallback($post);
check($late["paid"] && $late["requires_review"], "Late verified callback requires review");
check(!array_filter(health_report($shop)["checks"], fn($r) => $r["count"] !== 0), "All ledger and stock checks pass");
echo "SEP checks passed: $checks\n";
