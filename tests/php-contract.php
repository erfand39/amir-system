<?php
declare(strict_types=1);
require dirname(__DIR__) . "/php/api.php";
error_reporting(E_ALL);
set_error_handler(function ($level, $message, $file, $line) {
    throw new ErrorException($message, 0, $level, $file, $line);
});
if (getenv('AMIR_TEST_MYSQL') === 'true') {
    if (!preg_match('/^amir_test_[a-z0-9_]+$/', getenv('DB_NAME') ?: '')) {
        throw new RuntimeException('Tests require a disposable amir_test_* database.');
    }
    putenv('DB_DRIVER=mysql');
} else {
    putenv('DB_DRIVER=sqlite');
}
putenv('AMIR_ALLOW_BOOTSTRAP=true');
putenv("SQLITE_PATH=:memory:");
$cfg = read_config();
$cfg["driver"] = getenv("DB_DRIVER");
$cfg["merchant"] = "";
$cfg["origin"] = "http://localhost";
$db = new DB($cfg);
$s = new Shop($db, $cfg);
$s->init();
require __DIR__ . "/catalog-fixture.php";
createFixtureProducts($s, 9);
$api = new API($s);
$homeSession = $s->newSession();
$home = $api->handle("GET", "bootstrap", [], ["home" => "1"], $homeSession);
if (
    count($home["home"]["products"]["items"]) !== 8 ||
    !is_array($home["home"]["articles"]) ||
    $home["user"] !== null
) {
    throw new RuntimeException("Combined public home contract failed");
}
$passed = 0;
function check($condition, string $name): void
{
    global $passed;
    if (!$condition) {
        throw new RuntimeException("FAIL: " . $name);
    }
    $passed++;
    echo "PASS: " . $name . "\n";
}
function denied(callable $fn, int $status = 400): void
{
    try {
        $fn();
    } catch (HttpError $e) {
        check($e->status === $status, "expected HTTP " . $status);
        return;
    }
    throw new RuntimeException("Expected rejection");
}
check(
    (int) $db->get("SELECT COUNT(*) n FROM products")["n"] === 9,
    "only test fixtures present",
);
check(count(($db->driver === "sqlite" ? $db->all("PRAGMA foreign_key_check") : [])) === 0, "foreign keys valid");
$item = $db->get("SELECT * FROM products WHERE active=1 AND price_toman>0 LIMIT 1");
$filters = [
    "cat" => substr($item["category_id"], 4) . ",missing",
    "brand" => $item["brand_id"],
    "min" => $item["price_toman"],
    "max" => $item["price_toman"],
    "limit" => 60,
];
$matches = $s->products($filters);
check(in_array($item["id"], array_column($matches["items"], "id"), true), "combined filters include exact price");
check($s->products(["max" => "0"])["total"] === $s->products(["max" => "۰"])["total"], "zero price works in both scripts");
check($s->products(["max" => "0"])["total"] === 0, "zero upper price bound is applied");
$db->run("UPDATE products SET specs_json=? WHERE id=?", [
    encode_json(["سایز" => "۶ اینچ", "امپدانس" => "۴ اهم", "توان اسمی (RMS)" => "۸۲.۵ وات"]), $item["id"]
]);
check($s->products(["q" => "FIX‌TURE", "size" => "5,6", "ohm" => "4", "rms" => "۸۲-۸۳"])["total"] === 1 &&
    $s->products(["rms" => "83-90"])["total"] === 0, "SQL Persian search, numeric range and multiple specs");
$db->run("UPDATE products SET title=?,specs_json=? WHERE id=?", [
    "باندِ پايونير سری ك-٣", encode_json(["سایز" => "۶٫۵ اینچ", "امپدانس" => "٤ اهم", "توان اسمی (RMS)" => "۸۲٫۵ وات"]), $item["id"]
]);
$persian = ["q" => "پایونیر باند ک‌۳", "size" => "6.5", "ohm" => "۴", "rms" => "۸۲٫۵-۸۲٫۵"];
check(array_column($s->products($persian)["items"], "id") === [$item["id"]], "Arabic letters, accents, Persian decimals and exact RMS");
foreach (["size" => "7", "ohm" => "8", "rms" => "80-82.49", "q" => "پایونیر ناموجود"] as $field => $miss) {
    check($s->products([$field => $miss] + $persian)["total"] === 0, "Independent negative filter: $field");
}
$first = $s->products(["sort" => "rating", "limit" => 2])["items"];
$second = $s->products(["sort" => "rating", "limit" => 1, "page" => 2])["items"];
check($first[1]["id"] === $second[0]["id"], "stable ordering across pages");
denied(fn() => $s->products(["size" => ["4"]]));
denied(fn() => $s->products(["cat" => "missing", "min" => "invalid"]));
denied(fn() => $s->products(["rms" => "invalid"]));
$health = health_report($s);
check(
    $health["integrity_ok"] === true && count($health["checks"]) === 12,
    "shared integrity checks pass on clean database",
);
check(
    $s->session("admin-session-fake") === null,
    "forged admin token rejected",
);
$u = $s->register(
    [
        "name" => "مدیر تست",
        "phone" => "09123456789",
        "password" => "Contract-only-long-password",
    ],
    "admin",
);
$session = $s->newSession($u["id"]);
require __DIR__ . "/factor-fixture.php";
enrollFixture($s, $session, "Contract-only-long-password");
$admin = new Admin($s);
$publicSignup = ["name" => "Duplicate", "phone" => $u["phone"], "password" => "Different-password-992"];
$beforeUser = $db->get("SELECT * FROM users WHERE id=?", [$u["id"]]);
$signup = fn($body) => $api->handle("POST", "auth/register", $body, [], $homeSession);
check($signup($publicSignup) === $signup(["phone" => "09180000019"] + $publicSignup)
    && $db->get("SELECT * FROM users WHERE id=?", [$u["id"]]) === $beforeUser, "Signup privacy preserves existing account");
$p = $db->get("SELECT * FROM products LIMIT 1");
$db->run(
    "UPDATE products SET price_toman=1000000,stock=5,active=1 WHERE id=?",
    [$p["id"]],
);
$body = [
    "items" => [["id" => $p["id"], "qty" => 2]],
    "customer_name" => "خریدار آزمایشی",
    "mobile" => "09123456789",
    "province" => "کرمان",
    "city" => "کرمان",
    "address" => "نشانی آزمایشی نرم افزار فروشگاه",
    "postal_code" => "7611111111",
    "payment_method" => "cod",
    "total_amount" => 1,
];
$address = $api->handle("POST", "auth/addresses", ["name" => "مشتری", "phone" => "09123456789"] + $body, [], $session);
$profileAddress = fn() => $api->handle("GET", "auth/profile", [], [], $session)["addresses"][0];
$db->run("UPDATE addresses SET province=? WHERE id=?", ["استان كرمان", $address["id"]]);
check($profileAddress()["province"] === "کرمان" && !$profileAddress()["province_needs_review"], "Normalize recognized legacy spelling");
check($db->get("SELECT province FROM addresses WHERE id=?", [$address["id"]])["province"] === "استان كرمان", "Reading does not modify address");
$db->run("UPDATE addresses SET province=? WHERE id=?", ["نام قدیمی", $address["id"]]);
check($profileAddress()["province_needs_review"], "Unknown legacy province requires a choice");
$fixProvince = fn($user, $value) => $api->handle("PUT", "auth/addresses/" . $address["id"] . "/province", ["province" => $value], [], $user);
denied(fn() => $fixProvince($session, "قدیمی"));
$otherId = $db->get("SELECT id FROM users WHERE phone=?", ["09180000019"])["id"];
$otherAccount = $s->newSession($otherId);
denied(fn() => $fixProvince($otherAccount, "تهران"), 404);
$fixProvince($session, "کرمان");
check(!$profileAddress()["province_needs_review"] && $profileAddress()["province"] === "کرمان", "Owner can repair a saved address");
$o = $s->createOrder($body, $session, "php-order-key-00001");
check($o["total_amount"] === 2150000, "server priced order");
check(
    $s->createOrder($body, $session, "php-order-key-00001")["id"] === $o["id"],
    "durable idempotency",
);
check(
    (int) $db->get("SELECT stock FROM products WHERE id=?", [$p["id"]])[
        "stock"
    ] === 3,
    "actual stock reserved",
);
check(
    (int) $db->get("SELECT COUNT(*) n FROM ledger_entries")["n"] === 0,
    "unpaid orders have no revenue",
);
$bad = $body;
$bad["items"][0]["qty"] = 99;
denied(fn() => $s->createOrder($bad, $session, "php-rejected-00001"), 409);
check(
    (int) $db->get("SELECT COUNT(*) n FROM orders")["n"] === 1,
    "rejected order rolls back",
);
$s->transition($o["id"], "cancelled", $session);
$s->transition($o["id"], "cancelled", $session);
check(
    (int) $db->get("SELECT stock FROM products WHERE id=?", [$p["id"]])[
        "stock"
    ] === 5,
    "cancel releases once",
);
denied(fn() => $s->transition($o["id"], "confirmed", $session), 409);
$receipt = [
    "product_id" => $p["id"],
    "type" => "adjust",
    "expected_stock" => 5,
    "quantity" => 3,
    "event_key" => "php-stock-key-0001",
];
$admin->stock($receipt, $session);
$admin->stock($receipt, $session);
check(
    (int) $db->get("SELECT stock FROM products WHERE id=?", [$p["id"]])[
        "stock"
    ] === 3,
    "stock adjust target idempotent",
);
$receipt["quantity"] = 4;
denied(fn() => $admin->stock($receipt, $session), 409);
$o = $s->createOrder($body, $session, "php-paid-order-0001");
$s->recordPayment($o["id"], ["reference" => "PHP-BANK-0001"], $session);
$s->recordPayment($o["id"], ["reference" => "PHP-BANK-0001"], $session);
$sum = $db->get("SELECT SUM(debit) debit,SUM(credit) credit FROM ledger_lines");
check(
    (int) $sum["debit"] === 2150000 &&
        (int) $sum["debit"] === (int) $sum["credit"],
    "receipt balanced once",
);
$s->refund(
    $o["id"],
    ["reference" => "PHP-REFUND-0001", "confirmed" => true, "restock" => true],
    $session,
);
$s->refund(
    $o["id"],
    ["reference" => "PHP-REFUND-0001", "confirmed" => true, "restock" => true],
    $session,
);
check(
    (int) $db->get("SELECT stock FROM products WHERE id=?", [$p["id"]])[
        "stock"
    ] === 3,
    "refund restock once",
);
check(
    (int) $db->get("SELECT COUNT(*) n FROM ledger_entries")["n"] === 2,
    "one receipt and one refund journal",
);
$anon = $s->newSession();
denied(fn() => $api->handle("GET", "admin/users", [], [], $anon), 401);
denied(fn() => $s->order($o["id"], $anon), 403);
denied(fn() => $api->handle("GET", "unknown", [], [], $anon), 404);
denied(fn() => $api->handle("GET", "users", [], [], $anon), 404);
$contact = $api->handle(
    "POST",
    "contact",
    [
        "name" => "مشتری تست",
        "phone" => "09123456789",
        "email" => "",
        "subject" => "بررسی فنی",
        "message" => "پیام آزمایشی برای پشتیبانی",
    ],
    [],
    $anon,
);
check(
    (bool) $db->get("SELECT id FROM contacts WHERE id=?", [$contact["id"]]),
    "contact persists",
);
$w = $api->handle(
    "POST",
    "warranty/lookup",
    ["serial" => "UNKNOWN-0001"],
    [],
    $anon,
);
check($w["found"] === false, "unknown warranty has no fake validation");
$admin->save(
    "coupons",
    [
        "code" => "PHPTEST",
        "title" => "کد تست",
        "type" => "percentage",
        "value" => 10,
        "min_purchase" => 0,
        "usage_limit" => 1,
        "active" => true,
    ],
    $session,
);
$q = $s->quote([
    "items" => [["id" => $p["id"], "qty" => 1]],
    "coupon" => "PHPTEST",
]);
check($q["coupon_amount"] === 100000, "coupon actual calculation");
$b = $admin->save(
    "bundles",
    [
        "title" => "پکیج تست",
        "slug" => "php-bundle",
        "items" => [["product_id" => $p["id"], "qty" => 1]],
        "active" => true,
        "discount_bps" => 1000,
    ],
    $session,
);
check(
    $s->quote([
        "items" => [["id" => $b["id"], "kind" => "bundle", "qty" => 1]],
    ])["subtotal"] === 900000,
    "bundle components and discount",
);
$listing = $s->publicBundles()[0];
check($listing["available"] && $listing["price"] === 900000 && count($listing["items"]) === 1, "Batch pricing matches checkout");
$db->run("UPDATE products SET active=0 WHERE id=?", [$p["id"]]);
check(!$s->publicBundles()[0]["available"], "Unavailable components block bundle");
$db->run("UPDATE products SET active=1 WHERE id=?", [$p["id"]]);
$s->cfg["merchant"] = "fixture-only";
$online = $body;
$online["items"][0]["qty"] = 1;
$online["payment_method"] = "online";
$o = $s->createOrder($online, $session, "php-online-key-0001");
$payment = new Payment(
    $s,
    fn($action, $data) => $action === "request"
        ? ["code" => 100, "authority" => "PHPFIXTUREAUTH0001"]
        : ["code" => 100, "ref_id" => "PHP-PROVIDER-0001"],
);
denied(fn() => $payment->verify("PHPFIXTUREAUTH0001", "OK"), 404);
$payment->request($o["id"], $session);
$payment->verify("PHPFIXTUREAUTH0001", "OK");
$payment->verify("PHPFIXTUREAUTH0001", "OK");
check(
    $s->order($o["id"], $session)["payment_status"] === "paid",
    "provider verified payment only",
);
check(
    count(($db->driver === "sqlite" ? $db->all("PRAGMA foreign_key_check") : [])) === 0,
    "final foreign keys valid",
);
// Model a receipt from before the HTTPS cookie upgrade, in this disposable store only.
$oldGuest = $s->newSession();
$freshGuest = $s->newSession();
$oid = uid("ord-");
$tracking = strtoupper(uid("AS-"));
$db->run("INSERT INTO orders(id,tracking_code,guest_session_id,customer_name,mobile,province,city,address,postal_code,
    status,payment_method,payment_status,subtotal,coupon_amount,shipping_amount,service_amount,total_amount,quote_json,created_at,updated_at)
    SELECT ?,?,?,customer_name,mobile,province,city,address,postal_code,status,payment_method,payment_status,subtotal,
    coupon_amount,shipping_amount,service_amount,total_amount,quote_json,created_at,updated_at FROM orders WHERE id=?",
    [$oid, $tracking, $oldGuest["id"], $o["id"]]);
$oldKey = "guest-receipt-key-before-upgrade";
$db->run("INSERT INTO idempotency_keys(id,request_hash,order_id,created_at) VALUES(?,?,?,?)",
    [$oldGuest["id"] . ":" . $oldKey, hash("sha256", "fixture"), $oid, later(-40 * 86400)]);
$s->pruneExpiredState();
check($s->order($oid, $oldGuest)["id"] === $oid, "Old receipt is guest-only");
$restore = fn($guest, $prior, $code) => $api->handle("POST", "orders/restore-guest",
    ["id" => $oid, "tracking_code" => $code], [], $guest, ["previous_cookie" => $prior, "ip" => "fixture-restore"]);
$s->cfg["secure"] = true;
denied(fn() => $restore($freshGuest, null, $tracking), 403);
denied(fn() => $restore($freshGuest, $session["token"], $tracking), 403);
denied(fn() => $restore($freshGuest, $oldGuest["token"], strtoupper(uid("AS-"))), 403);
denied(fn() => $s->order($oid, $freshGuest), 403);
$restore($freshGuest, $oldGuest["token"], $tracking);
check($s->order($oid, $freshGuest)["id"] === $oid && !$s->session($freshGuest["token"])["user"], "Only guest receipt migrates, no account login");
denied(fn() => $s->order($oid, $oldGuest), 403);
denied(fn() => $restore($s->newSession(), $oldGuest["token"], $tracking), 403);
check($api->handle("POST", "orders/recover", ["key" => $oldKey], [], $freshGuest)["id"] === $oid, "Legacy replay protection survives maintenance and recovery");
echo "PHP contract checks passed: $passed\n";
