<?php
declare(strict_types=1);
require __DIR__ . "/workflow-fixture.php";

check(rejects(403, fn() => $call("GET", "admin/overview", [], $manager)) &&
    $call("GET", "bootstrap", [], $manager)["mfa_required"], "Manager restricted until enrollment");
$login = ["phone" => $manager["user"]["phone"], "password" => "Test-workflow-Long-8723"];
$factor = fn($body, $session) => $call("POST", "auth/factor", $body, $session);
$signIn = fn($code) => $call("POST", "auth/login", $login + ["factor_code" => $code], []);
$second = $shop->newSession($manager["user"]["id"]);
check(AdminFactor::code("GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ", 1) === "287082", "RFC time 59 seconds, six digits");
check(rejects(403, fn() => $call("GET", "auth/factor", [], $buyer)), "Customer cannot enroll");
check(rejects(403, fn() => $factor(["action" => "begin", "password" => "wrong"], $manager)), "Enrollment checks password");
$key = $factor(["action" => "begin"] + $login, $manager)["secret"];
$step = intdiv(time(), 30);
$confirm = ["action" => "confirm", "code" => AdminFactor::code($key, $step - 1)];
check(rejects(409, fn() => $factor($confirm, $second)), "Secret bound to enrolling session");
$codes = $factor($confirm, $manager)["codes"];
check(count(array_unique($codes)) === 8 && !$shop->session($second["token"]), "Recovery codes and session revocation");
$stored = encode_json($shop->setting("mfa:" . $manager["user"]["id"]));
check(!str_contains($stored, $key) && !str_contains($stored, $codes[0]), "No plaintext factor in DB");
check(rejects(428, fn() => $signIn("")) && rejects(401, fn() => $signIn("bad")), "Password alone or invalid code rejected");
$code = AdminFactor::code($key, $step);
check($signIn($code)["user"]["role"] === "manager" && rejects(401, fn() => $signIn($code)), "OTP accepted once");
check($signIn($codes[0])["user"]["role"] === "manager" && rejects(401, fn() => $signIn($codes[0])), "Recovery accepted once");
check($call("GET", "auth/factor", [], $manager)["remaining"] === 7, "Remaining codes");
$factor(["action" => "disable", "code" => $codes[1]] + $login, $manager);
check(!$call("GET", "auth/factor", [], $manager)["enabled"], "Disable with password and second factor");

$before = $db->all("SELECT * FROM products ORDER BY id");
check(rejects(403, fn() => $call("GET", "admin/order-count", [], $manager)), "Disable locks the panel");
enrollFixture($shop, $manager, $login["password"]);
$enable = fn() => $call("PUT", "admin/settings", ["shipping_mode" => "weight", "checkout_paused" => false], $owner);
check(rejects(409, $enable), "Cannot enable without rates");
check(rejects(403, fn() => $call("GET", "admin/shipping", [], $manager)), "Only owner can edit rates");
$editor = $call("GET", "admin/shipping", [], $owner);
check(count($editor["provinces"]) === 31 && !$editor["config"], "Initial shipping editor");
$save = fn($body) => $call("PUT", "admin/shipping", $body, $owner);
$rates = ["default_grams" => "501", "base" => ["first" => "100", "extra" => "30"],
    "rates" => ["تهران" => ["first" => "90", "extra" => "20"]], "weights" => []];
check(rejects(400, fn() => $save(["rates" => ["Invalid" => $rates["base"]]] + $rates)), "Reject unknown province");
$save($rates);
$enable();
$d["province"] = "تهران";
$pending = $shop->quote(["items" => $d["items"]]);
check($pending["shipping"]["needs_province"] && !array_filter($pending["payment"]), "No checkout without destination");
check($shop->quote($d)["shipping_amount"] === 110, "Province override and rounding up");
check($shop->quote(["province" => "فارس"] + $d)["shipping_amount"] === 130, "Default tariff");
check(rejects(400, fn() => $shop->quote(["province" => "invalid"] + $d)), "Invalid destination");
$old = $shop->quote($d);
$save(["weights" => [["id" => $pid, "grams" => "500"]]] + $rates);
$q = $shop->quote($d);
check($q["shipping_amount"] === 90 && $q["shipping"]["grams"] === 1000, "Exact kg boundary");
$bundle = $call("POST", "admin/bundles", ["title" => "Fixture bundle", "discount_bps" => 0,
    "items" => [["product_id" => $pid, "qty" => 1]], "active" => true], $manager);
check($shop->publicBundles()[0]["available"], "Batched bundle listing uses freight weights");
$combined = $shop->quote(["items" => [$d["items"][0], ["id" => $bundle["id"], "kind" => "bundle", "qty" => 1]]] + $d);
check($combined["shipping"]["grams"] === 1500 && $combined["shipping_amount"] === 110, "Bundle plus standalone weight");
check(rejects(409, fn() => $shop->createOrder($d, $buyer, uid())), "Weight checkout requires expected amount");
check(rejects(409, fn() => $shop->createOrder($d + ["expected_total" => $old["total_amount"]], $buyer, uid())), "Reconfirm tariff changes");
check($db->all("SELECT * FROM products ORDER BY id") === $before, "Shipping setup and quotes preserve entire catalog");
$order = $shop->createOrder($d + ["expected_total" => $q["total_amount"]], $buyer, uid());
check($order["shipping_amount"] === 90, "Persist server-computed shipping");
check(rejects(409, fn() => $shop->updateOrderAddress($order["id"], ["province" => "فارس"] + $d, $owner)), "No stale fee on province change");
$save(["weights" => [["id" => $pid, "grams" => null]]] + $rates);
check($shop->quote($d)["shipping_amount"] === 110, "Clear weight to use default");
echo "$checks factor and freight checks passed\n";
