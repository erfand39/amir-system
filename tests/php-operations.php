<?php
declare(strict_types=1);
require dirname(__DIR__) . "/php/core.php";
require dirname(__DIR__) . "/php/Operations/Probe.php";

$count = 0;
function expectOps(bool $ok, string $label): void
{
    global $count;
    if (!$ok) throw new RuntimeException($label);
    $count++;
}

$store = Brand::update(["name" => "Sample"], [
    "instagram" => "https://www.instagram.com/store.test/",
    "whatsapp" => "۰۹۱۲ ۱۲۳ ۴۵۶۷",
    "shop_photo" => "/images/store/shop.webp",
    "map_url" => "https://www.google.com/maps/search/?api=1&query=12,23",
    "enamad_url" => "https://trustseal.enamad.ir/?id=123&Code=test",
]);
expectOps($store["instagram"] === "store.test", "Handle");
expectOps($store["whatsapp"] === "989121234567", "Iranian number");
$org = Brand::organization($store, "https://shop.example");
expectOps($org["image"] === "https://shop.example/images/store/shop.webp", "Absolute image");
expectOps($org["sameAs"] === ["https://www.instagram.com/store.test/"], "Social profile");
$business = Brand::localStore($store + ["address" => "کرمان، خیابان سرباز"], "https://shop.example");
expectOps($business["@type"] === "Store" && $business["hasMap"] === $store["map_url"], "Local business uses verified map");
expectOps($business["address"]["streetAddress"] === "کرمان، خیابان سرباز" && !isset($business["geo"]), "Do not invent coordinates");
expectOps(Brand::localStore($store, "https://shop.example") === null, "Physical store requires address");
foreach ([
    ["instagram" => "bad handle"], ["whatsapp" => "number"],
    ["enamad_url" => "https://example.org/?id=123"],
    ["enamad_url" => "https://trustseal.enamad.ir/"],
    ["map_url" => "https://www.google.com/search?q=abc"],
    ["brand_logo" => "invalid"],
] as $input) {
    try {
        Brand::update([], $input);
        throw new RuntimeException("Invalid settings accepted");
    } catch (HttpError $e) {
        expectOps($e->status === 400, "Invalid settings");
    }
}
expectOps(Brand::update($store, ["instagram" => ""])["instagram"] === "", "Clear contact channel");
expectOps(StoreProbe::valid("/healthz", '{"status":"success","data":{"ok":true}}'), "Database responds");
expectOps(!StoreProbe::valid("/healthz", '{"status":"success","data":{"ok":false}}'), "Invalid health");
expectOps(!StoreProbe::valid("/", "<html>maintenance</html>"), "Wrong homepage");
expectOps(StoreProbe::valid("/", '<div id="app"></div><script src="/assets/app.fixture.js"></script>'), "Homepage");
$origin = "https://shop.example";
$dir = sys_get_temp_dir() . "/amir-ops-" . bin2hex(random_bytes(8));
mkdir($dir, 0700);
$file = "amir-testdb-20261216T131510Z.sql.gz";
try {
    expectOps(!Operations::summary($dir, "testdb", $origin)["backup_recent"], "No backup");
    file_put_contents("$dir/testdb.latest", $file);
    file_put_contents("$dir/$file", "fixture");
    file_put_contents("$dir/$file.sha256", hash("sha256", "fixture"));
    file_put_contents("$dir/monitor.json", encode_json(["origin" => $origin, "ok" => true, "time" => time()]));
    $status = Operations::summary($dir, "testdb", $origin);
    expectOps($status["monitor_ok"] && $status["backup_recent"], "Fresh status");
    expectOps(!Operations::summary($dir, "otherdb", $origin)["backup_recent"], "Database mismatch");
    expectOps(!Operations::summary($dir, "testdb", "https://other.example")["monitor_ok"], "Domain mismatch");
    touch("$dir/$file", time() - 31 * 3600);
    clearstatcache();
    file_put_contents("$dir/monitor.json", encode_json(["origin" => $origin, "ok" => true, "time" => time()-1000]));
    $status = Operations::summary($dir, "testdb", $origin);
    expectOps(!$status["backup_recent"] && !$status["monitor_ok"], "Stale status");
} finally {
    foreach (glob($dir . "/*") as $entry) unlink($entry);
    rmdir($dir);
}
echo "Store operations checks passed: $count\n";
