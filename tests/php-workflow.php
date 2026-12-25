<?php
declare(strict_types=1);
require __DIR__ . "/workflow-fixture.php";
enrollFixture($shop, $manager, "Test-workflow-Long-8723");
foreach (["a/b", "a#b", "a?b", "a b", "a%2fb", ".."] as $slug) {
    check(rejects(400, fn() => route_slug($slug)), "Invalid path segment rejected");
}
check(route_slug("ضبط‌خودرو-2") === "ضبط‌خودرو-2", "Persian slug preserved");
check(rejects(400, fn() => $shop->address(["province" => "unknown"] + $d)), "Province mandatory for all shipping modes");
$shop->rate("quota-fixture", 1, 1);
check(rejects(429, fn() => $shop->rate("quota-fixture", 1, 1)), "Quota enforced on both engines");
$db->run("UPDATE rate_limits SET window_end=? WHERE id=?", [later(-5), hash("sha256", "quota-fixture")]);
$shop->rate("quota-fixture", 1, 1);
check(rejects(429, fn() => $shop->rate("quota-fixture", 1, 1)), "Quota resets after expiry");
// The quote and the final reservation must use the same checkout rules.
$settings = fn($values) => $call("PUT", "admin/settings", $values, $owner);
$before = $shop->cfg;
$shop->cfg["production"] = true;
$shop->cfg["sandbox"] = true;
$shop->cfg["origin"] = "https://shop.test";
check(!CheckoutPolicy::online($shop->cfg), "Production cannot use the payment sandbox");
check(rejects(409, fn() => $settings(["checkout_paused" => false, "cod_enabled" => false, "transfer_enabled" => false])), "Opening with no working payment method is blocked");
check(rejects(409, fn() => $settings(["checkout_paused" => false, "cod_enabled" => true, "cod_max_total" => 100, "transfer_enabled" => false])), "Capped COD requires an alternative");
check(rejects(400, fn() => $settings(["cod_enabled" => "false"])), "Reject ambiguous payment flags");
$shop->cfg = $before;
$quoteForCart = fn() => $call("POST", "cart/quote", $d, $buyer);
$original = $shop->setting("store");
$subtotal = $quoteForCart()["subtotal"];
check(rejects(400, fn() => $settings(["shipping_mode" => "unknown"])), "unknown shipping mode rejected");
check(rejects(400, fn() => $settings(["cod_max_total" => -1])), "negative COD limit rejected");
$settings(["shipping_mode" => "threshold", "shipping_fee" => 35000, "free_shipping_from" => $subtotal + 1]);
$below = $quoteForCart();
check($below["shipping_amount"] === 35000 && $below["shipping"]["remaining"] === 1, "shipping applies below threshold");
$settings(["free_shipping_from" => $subtotal]);
check($quoteForCart()["shipping_amount"] === 0, "threshold is inclusive");
$settings(["shipping_mode" => "flat", "cod_max_total" => $subtotal + 35000]);
$flat = $quoteForCart();
check($flat["shipping_amount"] === 35000 && $flat["payment"]["cod"], "flat shipping and inclusive COD limit");
$cod = array_replace($d, ["payment_method" => "cod", "expected_total" => $flat["total_amount"]]);
$settings(["cod_max_total" => $subtotal + 34999]);
check(!$quoteForCart()["payment"]["cod"] && $quoteForCart()["payment"]["transfer"], "quote excludes COD above limit");
check(rejects(409, fn() => $shop->createOrder($cod, $buyer, "test-checkout-change-001")), "recheck COD before reserving");
$settings(["shipping_mode" => "free", "cod_max_total" => 0]);
check($quoteForCart()["shipping_amount"] === 0 && $quoteForCart()["payment"]["cod"], "free shipping and uncapped COD");
check(rejects(409, fn() => $shop->createOrder($cod, $buyer, "test-checkout-change-002")), "stale checkout price rejected");
check($available() === $base, "no reservation on checkout conflicts");
$settings(["shipping_mode" => "threshold", "shipping_fee" => $original["shipping_fee"],
    "free_shipping_from" => $original["free_shipping_from"]]);
$bundle = $call("POST", "admin/bundles", ["title" => "Workflow bundle", "discount_bps" => 1000,
    "items" => [["product_id" => $pid, "qty" => 1]], "active" => true], $manager);
$quote = $shop->quote(["items" => [$d["items"][0], ["id" => $bundle["id"], "kind" => "bundle", "qty" => 2]]]);
check($quote["required_stock"][$pid] === 4 && array_sum(array_column($quote["expanded_items"], "line_total")) === $quote["subtotal"],
    "Standalone and bundle quantities share one stock pool and reconcile");
$o = $shop->createOrder($d, $buyer, "test-workflow-transfer-001");
$id = $o["id"];
$settings(["checkout_paused" => true]);
$paused = $quoteForCart();
check($call("GET", "admin/overview", [], $owner)["checkout_paused"], "dashboard shows current checkout pause");
check($paused["checkout_paused"] && !in_array(true, $paused["payment"], true), "paused checkout keeps quotes and hides all methods");
check(rejects(409, fn() => $shop->createOrder($d, $buyer, "test-paused-order-001")), "pause prevents new orders");
check($shop->createOrder($d, $buyer, "test-workflow-transfer-001")["id"] === $id, "pause allows recovery of already accepted orders");
check($shop->order($id, $buyer)["id"] === $id && $available() === $base - 2, "existing order and reservation unchanged");
$settings(["checkout_paused" => false]);
check($quoteForCart()["payment"]["transfer"], "checkout resumes with the configured methods");
$route = "admin/orders/" . $id;
check($o["status"] === "pending_payment" && $o["expires_at"] > dt() && $available() === $base - 2, "Transfer starts unpaid with a bounded reservation");
check($shop->createOrder($d, $buyer, "test-workflow-transfer-001")["id"] === $id, "Order replay returns the same order");
check(rejects(403, fn() => $call("GET", "orders/" . $id, [], $outsider)), "Order details require ownership");
check(rejects(409, fn() => $call("POST", $route . "/status", ["status" => "processing"], $manager)), "Unpaid transfer cannot move to processing");
$receipt = $call("POST", "orders/" . $id . "/transfer-receipt", ["reference" => "۷۷۱۲۳۴"], $buyer);
$again = $call("POST", "orders/" . $id . "/transfer-receipt", ["reference" => "771234"], $buyer);
check($receipt["transfer_receipt"]["reference"] === "771234" && $receipt["expires_at"] === $again["expires_at"], "Repeated bank reference is normalized and leaves the deadline unchanged");
check(rejects(409, fn() => $call("POST", "orders/" . $id . "/cancel", [], $buyer)), "Customer cannot cancel a transfer submitted for review");
check(rejects(403, fn() => $call("POST", $route . "/record-payment", ["reference" => "771234"], $manager)), "Manager cannot record funds");
$orders = $call("GET", "admin/orders", [], $manager, ["status" => "transfer_review", "q" => "۰۹۱۱۱۱۱۰۰۰۳"]);
check($orders["total"] === 1 && $orders["items"][0]["id"] === $id, "Admin filters by bank review and normalized phone");
$paid = $call("POST", $route . "/record-payment", ["reference" => "771234"], $owner);
check($paid["status"] === "confirmed" && $paid["payment_status"] === "paid", "Verified transfer unlocks fulfillment");
$changed = $call("PUT", $route . "/address", array_merge($d, ["address" => "Updated Workflow delivery address"]), $manager);
check($changed["address"] !== $d["address"], "Admin corrects delivery address before dispatch");
$call("POST", $route . "/status", ["status" => "processing"], $manager);
check(rejects(400, fn() => $call("POST", $route . "/status", ["status" => "shipped"], $manager)), "Shipment requires carrier and tracking");
$shipping = ["status" => "shipped", "carrier" => "Post", "tracking_code" => "POST-99100"];
$call("POST", $route . "/status", $shipping, $manager);
$call("POST", $route . "/status", $shipping, $manager);
$call("PUT", $route . "/shipment", ["carrier" => "Post", "tracking_code" => "POST-99101"], $manager);
check(rejects(409, fn() => $call("PUT", $route . "/address", $d, $manager)), "Address is locked once dispatched");
$call("POST", $route . "/status", ["status" => "delivered"], $manager);
$shown = $shop->order($id, $buyer);
check($shown["shipment"]["tracking_code"] === "POST-99101" && $shown["shipment"]["delivered_at"], "Customer sees corrected tracking and delivery time");
$call("POST", $route . "/refund", ["reference" => "BANK-REFUND-001", "confirmed" => true], $owner);
check($available() === $base - 2, "Refund after dispatch does not create sellable stock");
$call("POST", $route . "/return", ["confirmed" => true], $manager);
$call("POST", $route . "/return", ["confirmed" => true], $manager);
check($available() === $base, "Physical return after refund restocks exactly once");

$d["payment_method"] = "cod";
$call("PUT", "admin/settings", ["cod_reservation_hours" => 8], $owner);
$expiring = $shop->createOrder($d, $buyer, "workflow-cod-expiration-01");
$expiringPath = "admin/orders/" . $expiring["id"];
check(abs(strtotime($expiring["expires_at"] . " UTC") - time() - 28800) < 5, "New cash order uses the configured reservation");
$db->run("UPDATE orders SET expires_at=? WHERE id=?", [later(-1), $expiring["id"]]);
check(rejects(409, fn() => $call("POST", $expiringPath . "/status", ["status" => "processing"], $manager)) &&
    rejects(409, fn() => $call("POST", $expiringPath . "/record-payment", ["reference" => "COD-EXPIRED-001"], $owner)), "Expired reservation cannot be packed or paid before the next cron run");
$shop->expire();
$shop->expire();
check($shop->order($expiring["id"], $buyer)["status"] === "expired" && $available() === $base, "Cash reservation expiry releases stock exactly once");
$settings(["shipping_mode" => "free"]);
$cod = $shop->createOrder($d, $buyer, "test-workflow-cod-000001");
$settings(["shipping_mode" => "threshold"]);
$codPath = "admin/orders/" . $cod["id"];
$call("POST", $codPath . "/status", ["status" => "processing"], $manager);
check($shop->order($cod["id"], $buyer)["expires_at"] === null, "Packing clears the cash reservation deadline");
$call("POST", $codPath . "/status", array_merge($shipping, ["tracking_code" => "POST-99102"]), $manager);
check(rejects(409, fn() => $call("POST", $codPath . "/status", ["status" => "delivered"], $manager)), "Cash on delivery requires collection before delivery");
$call("POST", $codPath . "/record-payment", ["reference" => "COD-RECEIPT-002"], $owner);
$exception = $call("PUT", $codPath . "/shipment-exception", ["state" => "failed", "notes" => "Internal delivery fixture"], $manager);
check($exception["shipment_exception"]["state"] === "failed" &&
    !isset($shop->order($cod["id"], $buyer)["shipment_exception"]["notes"]) &&
    !in_array("delivered", $exception["next_statuses"], true) &&
    rejects(409, fn() => $call("POST", $codPath . "/status", ["status" => "delivered"], $manager)),
    "Open shipping exceptions block delivery and preserve internal notes");
$queue = $call("GET", "admin/orders", [], $owner, ["status" => "shipping_exceptions"]);
check($queue["total"] === 1 && $queue["items"][0]["id"] === $cod["id"], "Delivery exceptions appear in the admin queue");
$call("PUT", $codPath . "/shipment-exception", ["state" => "resumed", "notes" => "Sent again for delivery"], $manager);
$call("POST", $codPath . "/status", ["status" => "delivered"], $manager);
check($shop->order($cod["id"], $buyer)["status"] === "delivered", "Collected cash order can be delivered");
$shipment = $shop->order($cod["id"], $buyer)["shipment"];
$db->run("DELETE FROM shipment_exceptions WHERE order_id=?", [$cod["id"]]);
$db->run("DELETE FROM order_shipments WHERE order_id=?", [$cod["id"]]);
$db->run("UPDATE orders SET status='shipped' WHERE id=?", [$cod["id"]]);
check(rejects(409, fn() => $call("POST", $codPath . "/status", ["status" => "delivered"], $manager)) &&
    !health_report($shop)["integrity_ok"], "Missing historical shipment blocks delivery and fails the health check");
$db->run("UPDATE orders SET status='delivered' WHERE id=?", [$cod["id"]]);
$history = array_intersect_key($shipment, array_flip(["carrier", "tracking_code", "delivered_at"]));
$historyFixed = $call("PUT", $codPath . "/shipment", $history, $manager);
check($historyFixed["shipment"]["delivered_at"] === $shipment["delivered_at"] &&
    $call("PUT", $codPath . "/shipment", $history, $manager)["shipment"] === $historyFixed["shipment"] &&
    health_report($shop)["integrity_ok"], "Recorded historical delivery is reconciled without changing the order status");

$stock = ["product_id" => $pid, "type" => "in", "quantity" => 2, "notes" => "Delivery note 501", "event_key" => "workflow-stock-key-0001"];
$stockResult = $call("POST", "admin/stock", $stock, $manager);
check($stockResult === $call("POST", "admin/stock", $stock, $manager) && $available() === $base, "Stock receipt retries preserve the balance");
check(rejects(409, fn() => $call("POST", "admin/stock", array_merge($stock, ["notes" => "Different receipt"]), $manager)), "Changed stock receipt with the same key is rejected");
$movements = $call("GET", "admin/stock_movements", [], $manager, ["q" => $pid, "status" => "manual_in"]);
check($movements["items"][0]["notes"] === "Delivery note 501", "Inventory journal carries notes and operator");
$adjust = ["product_id" => $pid, "type" => "adjust", "quantity" => 1, "expected_stock" => $base - 2, "event_key" => "workflow-stock-key-0002"];
check(rejects(409, fn() => $call("POST", "admin/stock", $adjust, $manager)) && $available() === $base, "Stale absolute counts cannot overwrite changes");

$cancel = $shop->createOrder($d, $buyer, "test-workflow-cancel-001");
$filtered = $call("GET", "admin/products", [], $manager, ["q" => $shop->product($pid)["title"]]);
$filteredProduct = array_values(array_filter($filtered["items"], fn($row) => $row["id"] === $pid))[0];
check($filteredProduct["reserved"] === 2 && $filteredProduct["stock"] === $base - 2, "Admin separates sellable and reserved quantities");
$editable = $shop->product($pid, true);
$metadata = $call("PUT", "admin/products/" . $pid, [
    "version" => $editable["version"], "sku" => "shop-۰۰۱", "shelf" => "Shelf A", "reorder_level" => $base + 1,
], $manager);
$low = $call("GET", "admin/products", [], $manager, ["q" => "SHOP-001", "stock" => "low"]);
check($metadata["sku"] === "SHOP-001" && $low["items"][0]["id"] === $pid &&
    !isset($shop->product($pid)["shelf"]), "Inventory metadata is searchable and stays private");
$normalized = $call("GET", "admin/products", [], $manager, ["q" => "Shelf sh‌op۰۰۱"]);
check(in_array($pid, array_column($normalized["items"], "id"), true), "Mixed digits, joiners and reordered search words");
$shop->cancelByCustomer($cancel["id"], $buyer);
$shop->cancelByCustomer($cancel["id"], $buyer);
check($available() === $base, "Customer cancellation releases only once");

$d["payment_method"] = "transfer";
$preShip = $shop->createOrder($d, $buyer, "test-workflow-preship-001");
$shop->recordPayment($preShip["id"], ["reference" => "PRESHIP-001"], $owner);
$shop->refund($preShip["id"], ["reference" => "PRESHIP-REFUND-001", "confirmed" => true], $owner);
check($available() === $base, "Refund before dispatch automatically releases the reservation");

$late = $shop->createOrder($d, $buyer, "test-workflow-late-tr-001");
$db->run("UPDATE orders SET expires_at=? WHERE id=?", [later(-1), $late["id"]]);
$shop->expire();
$late = $shop->recordPayment($late["id"], ["reference" => "LATE-BANK-001"], $owner);
check($late["status"] === "payment_review" && $available() === $base, "Late bank transfer is recorded without reserving sold inventory");
$shop->refund($late["id"], ["reference" => "LATE-BANK-REFUND-001", "confirmed" => true], $owner);

$d["payment_method"] = "online";
$online = $shop->createOrder($d, $buyer, "test-workflow-online-001");
$payment = new Payment($shop, function ($action, $data) use ($online) {
    if ($data["amount"] !== $online["total_amount"] * 10) throw new RuntimeException("Expected IRR amount");
    return $action === "request"
        ? ["code" => 100, "authority" => "ONLINE-AUTH-WORKFLOW1"]
        : ["code" => 101, "ref_id" => "ONLINE-REF-WORKFLOW1"];
});
$declined = new Payment($shop, fn($action, $data) => ["code" => -9]);
check(rejects(409, fn() => $declined->request($online["id"], $buyer)) &&
    $db->get("SELECT status FROM payments WHERE order_id=?", [$online["id"]])["status"] === "failed",
    "Definitive gateway refusal can be retried");
$payment->request($online["id"], $buyer);
$offline = new Payment($shop, fn() => throw new HttpError("timeout", 502));
$return = $offline->callback("ONLINE-AUTH-WORKFLOW1", "OK");
check(!$return["paid"] && $return["retry_check"] && $return["order_id"] === $online["id"], "Gateway timeout allows safe recheck");
check(!$offline->callback("ONLINE-AUTH-WORKFLOW1", "NOK")["paid"], "Cancelled checkout never marks an order paid");
$invalid = new Payment($shop, fn() => ["code" => "100broken", "ref_id" => "ref"]);
check(rejects(409, fn() => $invalid->verify("ONLINE-AUTH-WORKFLOW1", "OK")), "Malformed gateway status rejected");
$invalid = new Payment($shop, fn() => ["code" => 100, "ref_id" => ["bad"]]);
check(rejects(409, fn() => $invalid->verify("ONLINE-AUTH-WORKFLOW1", "OK")), "Invalid transaction reference rejected");
check($shop->order($online["id"], $buyer)["can_recheck_online"], "Failed callback leaves pending order recheckable");
$db->run("UPDATE orders SET expires_at=? WHERE id=?", [later(-1), $online["id"]]);
$checked = $payment->recheck($online["id"], $buyer);
$payment->verify("ONLINE-AUTH-WORKFLOW1", "OK");
check($checked["requires_review"] && $available() === $base && $shop->order($online["id"], $buyer)["status"] === "payment_review", "Late gateway verification and replay are reconciled once");

$unknown = $shop->createOrder($d, $buyer, "test-workflow-unknown-online");
$route = "admin/orders/" . $unknown["id"] . "/resolve-payment";
$timeout = new Payment($shop, fn() => throw new HttpError("Provider timeout", 502));
check(rejects(502, fn() => $timeout->request($unknown["id"], $buyer)) &&
    rejects(409, fn() => $payment->request($unknown["id"], $buyer)), "Unknown gateway attempt blocks duplicate requests");
$queue = $call("GET", "admin/orders", [], $owner, ["status" => "unknown_payments"]);
$attempt = $shop->order($unknown["id"], $owner, true)["unresolved_payments"][0]["id"];
check($queue["total"] === 1 && $queue["items"][0]["id"] === $unknown["id"] &&
    $shop->order($unknown["id"], $buyer)["payment_uncertain"] &&
    empty($shop->order($unknown["id"], $buyer)["unresolved_payments"]), "Customer sees the payment state without the admin review record");
$resolution = ["attempt_id" => $attempt, "confirmed" => true, "authority" => "RECOVERED-AUTH-1234"];
check(rejects(403, fn() => $call("POST", $route, $resolution, $manager)) &&
    rejects(409, fn() => $call("POST", $route, ["attempt_id" => $attempt, "confirmed" => true], $owner)), "Only the owner can review and active orders cannot be closed without an authority");
$recovered = $call("POST", $route, $resolution, $owner);
check($recovered["can_recheck_online"] && $recovered["unresolved_payments"] === [] &&
    $call("POST", $route, $resolution, $owner)["can_recheck_online"], "Restored authority enables recheck and is idempotent");
$provider = new Payment($shop, fn() => ["code" => 100, "ref_id" => "RECOVERED-REF-1234"]);
check($provider->recheck($unknown["id"], $owner, true)["paid"], "Recovered payment is recorded only after gateway verification");
$shop->refund($unknown["id"], ["reference" => "RECOVERED-REFUND-002", "confirmed" => true], $owner);
$finance = $call("GET", "admin/finance", [], $owner);
$byMethod = array_column($finance["items"], null, "method");
check(count($finance["daily"]) === 30, "Finance includes empty days in Tehran time");
foreach (["payment_count", "refund_count", "received", "refunded", "net"] as $field) {
    check(array_sum(array_column($finance["daily"], $field)) === array_sum(array_column($finance["items"], $field)),
        "Daily amounts reconcile by method for " . $field);
}
check($call("GET", "admin/order-count", [], $manager)["count"] === $call("GET", "admin/overview", [], $manager)["orders"], "Order alerts match overview");
check(rejects(403, fn() => $call("GET", "admin/order-count", [], $buyer)), "Order alerts limited to staff");
$call("PUT", "admin/settings", ["guide_returns" => "Fixture returns", "banner_home" => "Fixture banner"], $owner);
$store = $call("GET", "bootstrap", [], $buyer)["store"];
check(!isset($store["guide_returns"]) && $store["banner_home"] === "Fixture banner", "Only small banners on bootstrap");
check($call("GET", "guides/returns", [], $buyer)["body"] === "Fixture returns", "Customer sees published guide");
check(rejects(404, fn() => $call("GET", "guides/missing", [], $buyer)), "Missing guide not served");
check(rejects(400, fn() => $call("PUT", "admin/settings", ["banner_home" => str_repeat("a", 161)], $owner)), "Reject excessively long announcements");
check(rejects(403, fn() => $call("PUT", "admin/settings", ["guide_returns" => "New"], $manager)), "Publishing limited to owner");
for ($i = 0; $i < 12; $i++) {
    $shop->recordServerError("fixture-" . $i);
}
$errors = $call("GET", "admin/health", [], $owner)["recent_errors"];
check(count($errors) === 10 && $errors[0]["request"] === "fixture-11", "Recent API issue list bounded and latest first");
check($byMethod["online"]["received"] === $online["total_amount"] + $unknown["total_amount"] &&
    $byMethod["online"]["refunded"] === $unknown["total_amount"] &&
    $byMethod["online"]["net"] === $online["total_amount"], "Finance report reconciles receipts and refunds by original method");
check(rejects(403, fn() => $call("GET", "admin/finance", [], $manager)) &&
    rejects(400, fn() => $call("GET", "admin/finance", [], $owner, ["from" => "2025-02-29"])), "Finance report is owner-only and validates its date range");

check(rejects(403, fn() => $call("GET", "admin/users", [], $manager)), "User administration is owner-only");
$found = $call("GET", "admin/users", [], $owner, ["q" => "۰۹۱۱۱۱۱۰۰۰۳"]);
check($found["total"] === 1 && $found["items"][0]["order_count"] >= 5, "Owner can locate users and count their orders");
$call("POST", "admin/users/" . $outsider["user"]["id"] . "/revoke-sessions", [], $owner);
check($shop->session($outsider["token"]) === null, "Revoked session cannot be reused");
$call("PUT", "admin/users/" . $manager["user"]["id"], ["active" => false], $owner);
check($shop->session($manager["token"]) === null, "Disabled manager loses the session");
check(rejects(400, fn() => $call("PUT", "admin/users/" . $owner["user"]["id"], ["active" => false], $owner)), "Last active owner is protected");
$stale = $shop->newSession();
$db->run("UPDATE sessions SET last_seen=? WHERE id=?", [later(-7200), $stale["id"]]);
$db->run("INSERT INTO rate_limits(id,hits,window_end) VALUES(?,?,?)", ["stale-fixture", 1, later(-60)]);
$db->run("INSERT INTO rate_limits(id,hits,window_end) VALUES(?,?,?)", ["active-fixture", 1, later(60)]);
$cleaned = $shop->pruneExpiredState();
check($cleaned["sessions"] >= 1 && $cleaned["rate_limits"] >= 1 &&
    !$db->get("SELECT id FROM sessions WHERE id=?", [$stale["id"]]) &&
    $db->get("SELECT id FROM rate_limits WHERE id='active-fixture'") &&
    $shop->session($owner["token"]), "Maintenance prunes old state and preserves active sessions and counters");
$item = $shop->order($cod["id"], $owner, true)["items"][0];
$return = ["return_id" => "item-return-fixture-001", "item_id" => $item["id"], "quantity" => 1, "reason" => "Returned fixture item"];
$returnPath = $codPath . "/create-item-return";
$call("POST", $returnPath, $return, $owner);
$call("POST", $returnPath, $return, $owner);
check(rejects(409, fn() => $call("POST", $returnPath,
    array_replace($return, ["return_id" => "item-return-fixture-too-many", "quantity" => 2]), $owner)),
    "Item return retries are idempotent and cannot exceed quantities purchased");
$refundPath = $codPath . "/refund-item-return";
$refund = ["return_id" => $return["return_id"], "reference" => "PARTIAL-COD-REFUND", "amount" => $item["unit_price"], "confirmed" => true];
check(rejects(409, fn() => $call("POST", $refundPath, $refund, $owner)), "Item refund requires warehouse receipt");
$stockBeforeReturn = $available();
$receipt = ["return_id" => $return["return_id"], "condition" => "sellable"];
$call("POST", $codPath . "/receive-item-return", $receipt, $owner);
$call("POST", $codPath . "/receive-item-return", $receipt, $owner);
check($available() === $stockBeforeReturn + 1, "Sellable item return restores only its own quantity once");
$result = $call("POST", $refundPath, $refund, $owner);
$call("POST", $refundPath, $refund, $owner);
check($result["payment_status"] === "paid" && (int)$result["item_returns"][0]["refund_amount"] === (int)$refund["amount"] &&
    (int)$db->get("SELECT COUNT(*) n FROM payments WHERE reference=?", [$refund["reference"]])["n"] === 1,
    "Partial item refund preserves the order and records one payment");
$call("POST", $returnPath, array_replace($return, ["return_id" => "item-return-fixture-damaged"]), $owner);
$call("POST", $codPath . "/receive-item-return", ["return_id" => "item-return-fixture-damaged", "condition" => "damaged"], $owner);
check($available() === $stockBeforeReturn + 1, "Damaged returns stay out of sellable inventory");
$last = array_replace($refund, ["return_id" => "item-return-fixture-damaged", "reference" => "COD-LAST-REFUND"]);
check(rejects(409, fn() => $call("POST", $refundPath, ["amount" => $last["amount"] + 1] + $last, $owner)), "No overrefund");
$call("POST", $refundPath, $last, $owner);
$settled = $call("POST", $refundPath, $last, $owner);
check($settled["status"] === "refunded" && !$settled["refund_balance"] &&
    rejects(409, fn() => $shop->receiveReturn($cod["id"], ["confirmed" => true], $owner)) &&
    $available() === $stockBeforeReturn + 1, "Final item settles exactly once without a second restock");

$settings(["shipping_mode" => "flat", "shipping_fee" => 35000]);
$d["payment_method"] = "transfer";
unset($d["expected_total"]);
$extra = $shop->createOrder($d, $buyer, "test-workflow-balance-001");
$shop->recordPayment($extra["id"], ["reference" => "PAID-EXTRA-001"], $owner);
$extraPath = "admin/orders/" . $extra["id"];
foreach ([["status" => "processing"], ["status" => "shipped", "tracking_code" => "POST-99105"] + $shipping, ["status" => "delivered"]] as $update) {
    $call("POST", "$extraPath/status", $update, $owner);
}
$case = ["return_id" => "balance-fixture-001"];
$call("POST", "$extraPath/create-item-return", $case + ["item_id" => $extra["items"][0]["id"], "quantity" => 2] + $return, $owner);
$call("POST", "$extraPath/receive-item-return", $case + $receipt, $owner);
$partial = $call("POST", "$extraPath/refund-item-return", $case + ["amount" => $extra["subtotal"], "reference" => "ITEM-EXTRA-001"] + $refund, $owner);
$final = ["reference" => "FINAL-EXTRA-001", "confirmed" => true, "amount" => 35000];
check($partial["refund_balance"] === 35000 &&
    rejects(409, fn() => $shop->refund($extra["id"], ["amount" => 35001] + $final, $owner)), "Fee balance must match");
$shop->refund($extra["id"], $final, $owner);
check($shop->refund($extra["id"], $final, $owner)["refund_balance"] === 0 && $available() === $stockBeforeReturn + 1, "Settle balance once");
$db->run("UPDATE idempotency_keys SET created_at=? WHERE order_id=?", [later(-31 * 86400), $extra["id"]]);
check($shop->pruneExpiredState()["idempotency_keys"] === 1 &&
    rejects(409, fn() => $shop->createOrder($d, $buyer, "test-workflow-balance-001")) &&
    $call("POST", "orders/recover", ["key" => "test-workflow-balance-001"], $buyer)["id"] === $extra["id"],
    "Pruned order key still prevents duplicate orders and supports recovery");
check(health_report($shop)["integrity_ok"], "Inventory, payments, shipments and journals reconcile at the end");
echo "Workflow checks passed: $checks\n";
