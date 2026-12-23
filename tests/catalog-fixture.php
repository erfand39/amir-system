<?php
declare(strict_types=1);

// Never included in deployment packages. Only run in an isolated test database.
function createFixtureProducts(Shop $shop, int $count = 1): void
{
    $db = $shop->db;
    $testDb = $db->driver === "sqlite"
        ? (amir_env("SQLITE_PATH") === ":memory:" || amir_env("NODE_ENV") === "test")
        : preg_match('/^amir_test_[a-z0-9_]+$/D', amir_env("DB_NAME") ?: "");
    if (PHP_SAPI !== "cli" || !$testDb || $db->get("SELECT id FROM products LIMIT 1")
        || !$shop->setting("store")["checkout_paused"]) {
        throw new RuntimeException("Expected a fresh, paused, empty test store.");
    }
    $shop->settingSave("store", [
        "shipping_mode" => "threshold", "shipping_fee" => 150000, "free_shipping_from" => 3000000,
        "installation_free_from" => 10000000, "cod_enabled" => true, "checkout_paused" => false,
    ] + $shop->setting("store"));
    for ($i = 1; $i <= $count; $i++) {
        $id = "fixture-$i";
        $shop->insertProduct([
            "id" => $id, "slug" => $id, "title" => "Fixture item $i",
            "category_id" => "cat-speakers", "brand_id" => "brand-pioneer",
            "price_toman" => 1000000, "stock" => 10,
        ]);
        $shop->movement($id, 10, 10, "initial", "initial:$id");
    }
}
