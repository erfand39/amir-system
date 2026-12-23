<?php
declare(strict_types=1);

trait InitializesStore
{
    public function init(): void
    {
        // Bootstrap is explicit and CLI-only. Normal requests require imported SQL.
        $bootstrap = PHP_SAPI === 'cli' && amir_env('AMIR_ALLOW_BOOTSTRAP') === 'true';
        try {
            $exists = $this->db->get("SELECT value FROM settings WHERE id=?", ["schema_version"]);
        } catch (PDOException $e) {
            $missing = ($this->db->driver === 'mysql' && (int)($e->errorInfo[1] ?? 0) === 1146)
                || ($this->db->driver === 'sqlite' && str_contains($e->getMessage(), 'no such table'));
            if (!$bootstrap || !$missing) {
                throw new HttpError('دیتابیس آماده نیست؛ فایل‌های نصب را طبق راهنما وارد کنید.', 503);
            }
            $this->db->migrate($this->cfg['root']);
            $exists = null;
        }
        if ($exists) {
            need((int)decode_json($exists['value']) === 6, 'نسخه دیتابیس با برنامه سازگار نیست.', 503);
            return;
        }
        need($bootstrap, 'نصب دیتابیس کامل نشده است؛ فایل کاتالوگ اولیه را وارد کنید.', 503);
        $this->db->tx(function () {
            if (
                $this->db->get("SELECT id FROM settings WHERE id=?", [
                    "schema_version",
                ])
            ) {
                return;
            }
            $seed = decode_json(
                file_get_contents(
                    $this->cfg["root"] . "/database/catalog-seed.json",
                ),
            );
            foreach (["categories", "brands", "vehicles"] as $table) {
                foreach ($seed[$table] as $x) {
                    $this->db->run(
                        "INSERT INTO $table(id,title,slug,meta_json) VALUES(?,?,?,?)",
                        [
                            $x["id"],
                            $x["title"] ?? $x["name"],
                            $x["slug"] ?? $x["id"],
                            encode_json(["image" => $x["image"] ?? ""]),
                        ],
                    );
                }
            }
            foreach ($seed["products"] as $p) {
                $this->insertProduct($p);
                if ($p["stock"]) {
                    $this->movement(
                        $p["id"],
                        $p["stock"],
                        $p["stock"],
                        "initial",
                        "initial:" . $p["id"],
                    );
                }
            }
            foreach ($seed["product_vehicles"] ?? [] as $fit) {
                $this->db->run(
                    "INSERT INTO product_vehicles(id,product_id,vehicle_id,verified,notes) VALUES(?,?,?,?,?)",
                    [
                        $fit["product_id"] . ":" . $fit["vehicle_id"],
                        $fit["product_id"],
                        $fit["vehicle_id"],
                        0,
                        $fit["notes"],
                    ],
                );
            }
            foreach ($seed["bundles"] as $b) {
                $this->db->run(
                    "INSERT INTO bundles(id,slug,title,description,discount_bps,active,meta_json) VALUES(?,?,?,?,?,?,?)",
                    [
                        $b["id"],
                        $b["slug"],
                        $b["title"],
                        $b["description"],
                        $b["discount_bps"],
                        0,
                        encode_json([
                            "legacy_contents" => $b["legacy_contents"],
                        ]),
                    ],
                );
            }
            foreach ($seed["installation_services"] as $s) {
                $this->db->run(
                    "INSERT INTO services(id,title,price_toman,active,meta_json) VALUES(?,?,?,?,?)",
                    [
                        $s["id"],
                        $s["title"],
                        $s["price_toman"],
                        1,
                        encode_json([
                            "description" => $s["description"],
                            "duration" => $s["duration"],
                        ]),
                    ],
                );
            }
            $this->settingSave("store", [
                "name" => "امیر سیستم",
                "tagline" => "صدای بهتر، انتخاب دقیق‌تر",
                "phone" => "",
                "email" => "",
                "address" => "",
                "hours" => "",
                "latitude" => null,
                "longitude" => null,
                "about" =>
                    "فروشگاه تخصصی تجهیزات صوتی خودرو؛ مشخصات و شرایط هر کالا را پیش از خرید بررسی کنید.",
                "shipping_fee" => 150000,
                "free_shipping_from" => 3000000,
                "installation_free_from" => 10000000,
                "cod_enabled" => true,
                "transfer_enabled" => false,
                "currency_rate" => 188000,
            ]);
            $this->settingSave("database_pack_version", "1.4.0");
            $this->settingSave("schema_version", 6);
            $articles = [
                [
                    "راهنمای انتخاب سیستم صوتی خودرو",
                    "راهنمای خرید",
                    "انتخاب را از ابعاد محل نصب، بودجه و انتظار خود شروع کنید.",
                    "توان پیوسته، امپدانس، حساسیت و تعداد کانال‌ها باید در کنار یکدیگر بررسی شوند. برای نصب و تنظیم از فرد متخصص کمک بگیرید.",
                ],
                [
                    "پیش از نصب به چه نکاتی توجه کنیم؟",
                    "نصب و نگهداری",
                    "سیم‌کشی، فیوز و تهویه مهم‌اند.",
                    "کابل و فیوز باید با مصرف تجهیزات هماهنگ باشند. مسیر کابل را از اجزای متحرک و نقاط داغ دور نگه دارید.",
                ],
                [
                    "تفاوت انتخاب کیفیتی و قدرتی",
                    "شناخت تجهیزات",
                    "انتخاب به فضای خودرو و سلیقه شما بستگی دارد.",
                    "پیش از خرید، محل نصب، کراس‌اور و مشخصات واقعی تجهیزات را بررسی کنید.",
                ],
            ];
            foreach ($articles as $i => $a) {
                $this->db->run(
                    "INSERT INTO articles(id,slug,title,category,summary,body,published,created_at) VALUES(?,?,?,?,?,?,?,?)",
                    [
                        "article-" . ($i + 1),
                        "guide-" . ($i + 1),
                        $a[0],
                        $a[1],
                        $a[2],
                        $a[3],
                        1,
                        dt(),
                    ],
                );
            }
        });
    }
}
