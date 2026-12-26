<?php
declare(strict_types=1);
require __DIR__ . "/workflow-fixture.php";

$settings = fn($changes) => $call("PUT", "admin/settings", $changes, $owner);
$settings(["shipping_mode" => "kerman", "cod_enabled" => true, "checkout_paused" => false, "cod_max_total" => 0]);
$local = ["city"=>"کرمان","carrier"=>"local","payment_method"=>"cod"] + $d;
$remote = ["city"=>"رفسنجان","carrier"=>"tipax"] + $d;
$pending = $shop->quote(["items"=>$d["items"]]);
check($pending["shipping"]["pending"] && !array_filter($pending["payment"]), "No methods without destination");
$q = $shop->quote($local);
check($q["shipping_amount"] === 0 && $q["payment"]["cod"] && !$q["shipping"]["collect"], "Local free COD");
check($shop->quote(["city"=>" كرمان "] + $local)["payment"]["cod"], "Arabic spelling");
$amount = $q["total_amount"];
$create = fn($body) => $shop->createOrder($body + ["expected_total"=>$amount], $buyer, uid());
foreach ([["city"=>"بم"], ["province"=>"فارس"], ["city"=>"کرمانشاه"], ["city"=>"کرمان ۲"]] as $change) {
    check(rejects(409, fn() => $create($change + $local)), "Forged local destination rejected");
}
foreach (["tipax","mahex"] as $carrier) {
    $input = ["carrier"=>$carrier] + $remote;
    $quote = $shop->quote($input);
    check(!$quote["payment"]["cod"] && $quote["shipping"]["collect"] && $quote["total_amount"] === $amount, "Collect only");
    check(rejects(409, fn() => $create(["payment_method"=>"cod"] + $input)), "Reject remote COD");
}
check(rejects(409, fn() => $create(["carrier"=>"post"] + $remote)), "No post until configured");
check(rejects(409, fn() => $create(["carrier"=>"other"] + $remote)), "Unknown carrier");
check(rejects(409, fn() => $shop->createOrder($local, $buyer, uid())), "Confirmation required");
$settings(["cod_max_total"=>$amount-1]);
check(!$shop->quote($local)["payment"]["cod"], "COD ceiling retained");
$settings(["cod_max_total"=>0]);
$call("PUT","admin/shipping",["default_grams"=>501,"base"=>["first"=>100,"extra"=>20],
    "rates"=>["کرمان"=>["first"=>80,"extra"=>15]],"weights"=>[]],$owner);
$post = ["carrier"=>"post"] + $remote;
check($shop->quote($post)["shipping_amount"]===95, "Postal rate within province but outside city");
check($shop->quote(["province"=>"یزد"]+$post)["shipping_amount"]===120, "Postal fallback");
check(rejects(409, fn()=>$create($post)), "Stale amount rejected");
check($available()===$base, "No stock reserved on rejected orders");
$order=$create($local);
check($order["quote"]["shipping"]["carrier"]==="local", "Local method recorded");
check(rejects(409,fn()=>$shop->updateOrderAddress($order["id"],$remote,$owner)), "No destination bypass");
$order=$create($remote);
check($order["quote"]["shipping"]["carrier"]==="tipax" && $order["quote"]["shipping"]["collect"], "Collect recorded");
echo "$checks Kerman checks passed\n";
