<?php
declare(strict_types=1);
require dirname(__DIR__) . "/php/api.php";

error_reporting(E_ALL);
set_error_handler(fn($level, $message, $file, $line) => throw new ErrorException($message, 0, $level, $file, $line));
$mysql = getenv("AMIR_TEST_MYSQL") === "true";
if ($mysql && !preg_match('/^amir_test_[a-z0-9_]+$/', getenv("DB_NAME") ?: "")) {
    throw new RuntimeException("Use a disposable amir_test_* database.");
}
putenv("DB_DRIVER=" . ($mysql ? "mysql" : "sqlite"));
putenv("SQLITE_PATH=:memory:");
putenv("AMIR_ALLOW_BOOTSTRAP=true");
$cfg = read_config();
$cfg["sms"] = [
    "auth" => true, "orders" => true, "url" => "", "token" => "", "sender" => "Test", "secret" => bin2hex(random_bytes(32)),
];
$db = new DB($cfg);
$sent = [];
$accept = true;
$shop = new Shop($db, $cfg, function ($message) use (&$sent, &$accept) {
    $sent[] = $message;
    return $accept;
});
$shop->init();
require __DIR__ . "/catalog-fixture.php";
createFixtureProducts($shop);
$api = new API($shop);
$checks = 0;
function check(bool $ok, string $label): void
{
    global $checks;
    if (!$ok) {
        throw new RuntimeException("FAIL: " . $label);
    }
    $checks++;
    echo "PASS: $label\n";
}
function rejects(int $status, callable $fn): bool
{
    try {
        $fn();
    } catch (HttpError $e) {
        return $e->status === $status;
    }
    return false;
}
function actor(Shop $shop, string $role, string $phone): array
{
    $user = $shop->register(["name" => "Workflow " . $role, "phone" => $phone, "password" => "Test-workflow-Long-8723"], $role);
    return $shop->newSession($user["id"]);
}

$owner = actor($shop, "admin", "09111110001");
require __DIR__ . "/factor-fixture.php";
enrollFixture($shop, $owner, "Test-workflow-Long-8723");
$guest = $shop->newSession();
$phone = "09111110003";
$account = ["phone" => $phone, "name" => "SMS Customer", "password" => "Fixture-original-302"];
$login = ["phone" => $phone, "purpose" => "login"];
$registration = ["purpose" => "register"] + $account;
$reset = ["purpose" => "reset", "phone" => $phone, "password" => "Fixture-reset-503"];
$call = fn($method, $route, $body, $session) => $api->handle($method, $route, $body, [], $session);
$request = fn($data) => $call("POST", "auth/code/request", $data, $guest);
$confirm = fn($data) => $call("POST", "auth/code/confirm", $data, $guest);
$issue = function ($data) use ($request, $db, &$sent) {
    $db->run("DELETE FROM rate_limits");
    $request($data);
    return $data + ["code" => end($sent)["variables"]["code"]];
};
$unready = new API(new Shop($db, $cfg));
check($unready->handle("GET", "bootstrap", [], [], $guest)["registration_unavailable"], "Incomplete setup suspends registration");
check(rejects(503, fn() => $unready->handle("POST", "auth/code/request", $login, [], $guest)), "Unconfigured gateway unavailable");
check(rejects(409, fn() => $call("POST", "auth/register", $account, $guest)), "Verified registration required");
check(rejects(400, fn() => $request(["purpose" => "login", "phone" => "abc"])), "Validate phone");
check($request($registration) === ["expires_in" => 180, "resend_after" => 61], "Only timer information returned");
check(rejects(429, fn() => $request($login)), "Cooldown shared across purposes");
$code = end($sent)["variables"]["code"];
check(end($sent)["event"] === "otp.register" && strlen($code) === 6, "Registration code sent");
$row = $db->get("SELECT * FROM sms_codes");
check(strlen($row["digest"]) === 64 && !in_array($code, $row, true), "Digest stored");
check(rejects(400, fn() => $confirm($login + ["code" => $code])), "Purpose bound");
$verified = $registration + ["code" => $code];
check(rejects(400, fn() => $call("POST", "auth/code/confirm", $verified, $shop->newSession())), "Browser bound");
$user = $confirm($verified)["user"];
check($user["role"] === "customer" && $user["phone"] === $phone, "Customer registered");
check(rejects(400, fn() => $confirm($verified)), "Used code rejected");
$buyer = $shop->newSession($user["id"]);
$valid = $issue($login);
for ($i = 0; $i < 5; $i++) {
    check(rejects(400, fn() => $confirm($login + ["code" => "000000"])), "Invalid attempt counted");
}
check(rejects(400, fn() => $confirm($valid)), "Attempt limit respected");
$valid = $issue($login);
$db->run("UPDATE sms_codes SET expires_at=?", [later(-1)]);
check(rejects(400, fn() => $confirm($valid)), "Expired code refused");
check($confirm($issue($login))["user"]["id"] === $user["id"], "Customer login succeeds");
$pendingLogin = $issue($login);
check($confirm($issue($reset))["user"]["id"] === $user["id"], "Reset succeeds");
check(!$db->get("SELECT id FROM sessions WHERE user_id=?", [$user["id"]]), "Previous sessions removed");
check(rejects(400, fn() => $confirm($pendingLogin)), "Reset revokes pending codes");
check(rejects(401, fn() => $shop->login($account, "local")), "Original password retired");
check($shop->login($reset, "local")["id"] === $user["id"], "New password works");
foreach ([$login, $reset] as $purpose) {
    $staffCode = $issue(["phone" => $owner["user"]["phone"]] + $purpose);
    check(rejects(404, fn() => $confirm($staffCode)), "Customer flow excludes staff");
}
$accept = false;
check(rejects(503, fn() => $issue($login)) && !$db->get("SELECT id FROM sms_codes"), "Rejected send clears code");
$sent = [];
$buyer = $shop->newSession($user["id"]);
$call("PUT", "admin/settings", ["transfer_enabled" => true, "transfer_instructions" => "Fixture transfer"], $owner);
$pid = $db->get("SELECT id FROM products WHERE active=1 AND stock>0 ORDER BY id LIMIT 1")["id"];
$data = [
    "items" => [["kind" => "product", "id" => $pid, "qty" => 1]], "customer_name" => "SMS Buyer",
    "mobile" => $phone, "province" => "کرمان", "city" => "Kerman",
    "address" => "Workflow fixture delivery address", "postal_code" => "7612345678", "payment_method" => "transfer",
];
$create = fn() => $shop->createOrder($data, $buyer, "sms-workflow-order-001");
check(rejects(409, fn() => $db->tx(function () use ($create) {
    $create();
    throw new HttpError("Rollback", 409);
})) && !$db->get("SELECT id FROM sms_outbox"), "Rolled back orders do not enqueue");
$id = $create()["id"];
$create();
$path = "admin/orders/$id";
$call("POST", "orders/$id/transfer-receipt", ["reference" => "771234"], $buyer);
$call("POST", "$path/record-payment", ["reference" => "771234"], $owner);
$call("POST", "$path/status", ["status" => "processing"], $owner);
$ship = ["status" => "shipped", "carrier" => "Post", "tracking_code" => "POST-99100"];
$call("POST", "$path/status", $ship, $owner);
$call("POST", "$path/status", $ship, $owner);
$call("POST", "$path/status", ["status" => "delivered"], $owner);
check(!$sent && $shop->sms->health()["waiting"] === 5, "One queue entry per transition, no synchronous sends");
check($shop->sms->drain() === 0 && count($sent) === 1, "Failure delays subsequent events");
$accept = true;
$db->run("UPDATE sms_outbox SET due_at=?", [dt()]);
check($shop->sms->drain() === 5 && $shop->sms->drain() === 0, "Worker drains once after recovery");
check($sent[0]["id"] === $sent[1]["id"], "Stable retry identifier");
check(array_column(array_slice($sent, 1), "event") === [
    "order.created", "order.paid", "order.processing", "order.shipped", "order.delivered",
], "Ordered notifications");
check($sent[4]["phone"] === $phone && $sent[4]["variables"]["tracking"] === "POST-99100", "Tracking sent to delivery contact");
$call("POST", "$path/refund", ["reference" => "BANK-REFUND-001", "confirmed" => true], $owner);
$accept = false;
for ($i = 0; $i < 4; $i++) {
    $db->run("UPDATE sms_outbox SET due_at=?", [dt()]);
    $shop->sms->drain();
}
check(end($sent)["event"] === "order.refunded" && $shop->sms->health()["failed"] === 1, "Retry limit and failure reporting");
$health = $call("GET", "admin/health", [], $owner);
check($health["sms"]["failed"] === 1 && $health["sms"]["auth_ready"], "Admin health includes SMS state");
check(!str_contains(encode_json($health), $cfg["sms"]["secret"]), "Secret omitted from health");
$off = $cfg;
$off["sms"]["orders"] = $off["sms"]["auth"] = false;
$disabled = new Shop($db, $off, function () { throw new RuntimeException("Unexpected send"); });
$legacyApi = new API($disabled);
check(!$legacyApi->handle("GET", "bootstrap", [], [], $guest)["sms_auth"], "Standard sign-in when disabled");
check(rejects(503, fn() => $legacyApi->handle("POST", "auth/code/request", $login, [], $guest)), "Disabled code requests do not send");
$shop->sms->record("order.status", $id, ["to" => "expired"]);
$db->run("UPDATE sms_outbox SET created_at=? WHERE status='pending'", [later(-90000)]);
$accept = true;
check($shop->sms->drain() === 0 && $shop->sms->health()["failed"] === 2, "Stale messages expire without sending");
echo "SMS checks passed: $checks\n";
