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
$cfg["merchant"] = "test-fixture";
$cfg["origin"] = "http://localhost";
$db = new DB($cfg);
$shop = new Shop($db, $cfg);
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
$manager = actor($shop, "manager", "09111110002");
$buyer = actor($shop, "customer", "09111110003");
$outsider = actor($shop, "customer", "09111110004");
$call = fn($method, $route, $body, $session, $query = []) => $api->handle($method, $route, $body, $query, $session);
$call("PUT", "admin/settings", ["transfer_enabled" => true, "transfer_instructions" => "Workflow-only bank instructions"], $owner);
check(!isset($call("GET", "bootstrap", [], $buyer)["store"]["transfer_instructions"]), "Bank instructions scoped to the order");
$p = $db->get("SELECT id,stock FROM products WHERE active=1 AND stock>=4 ORDER BY id LIMIT 1");
$pid = $p["id"];
$available = fn() => (int) $db->get("SELECT stock FROM products WHERE id=?", [$pid])["stock"];
$base = $available();
$d = [
    "items" => [["kind" => "product", "id" => $pid, "qty" => 2]], "customer_name" => "Workflow Buyer",
    "mobile" => "09111110003", "province" => "کرمان", "city" => "Kerman",
    "address" => "Workflow fixture delivery address", "postal_code" => "7612345678", "payment_method" => "transfer",
];
