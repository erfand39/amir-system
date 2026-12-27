<?php
declare(strict_types=1);

function health_report(Shop $shop): array
{
    return $shop->db->tx(function () use ($shop) {
        $db = $shop->db;
        $definitions = json_decode(
            file_get_contents(
                $shop->cfg["root"] . "/database/health-checks.json",
            ),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $checks = [];
        foreach ($definitions as $check) {
            $sql = $check["sql"];
            if ($db->driver === "sqlite") {
                $sql = str_replace(
                    ["CONCAT('paid:',o.id)", "CONCAT('refund:',o.id)", "CONCAT('item-return:',r.id)", "CONCAT('item-refund:',r.id)"],
                    ["('paid:' || o.id)", "('refund:' || o.id)", "('item-return:' || r.id)", "('item-refund:' || r.id)"],
                    $sql,
                );
            }
            $count = (int) $db->get($sql)["n"];
            $checks[] = [
                "id" => $check["id"],
                "label" => $check["label"],
                "status" => $count ? "fail" : "pass",
                "count" => $count,
            ];
        }
        $store = $shop->setting("store");
        $admin = (bool) $db->get(
            "SELECT id FROM users WHERE role='admin' AND active=1 LIMIT 1",
        );
        $cfg = $shop->cfg;
        $lastRun = $shop->setting("maintenance_last_success", null);
        $cronRecent = $shop->maintenanceFresh();
        // Check configuration independently of an intentional pause in new sales.
        $methods = CheckoutPolicy::methods(["checkout_paused" => false] + $store, $cfg);
        $sms = $shop->sms->health();
        $smsRun = $shop->setting("sms_last_success", null);
        $sms["last_run"] = $smsRun;
        $ops = Operations::summary($cfg["ops_dir"], amir_env("DB_NAME") ?: "", $cfg["origin"]);
        $deployment = [
            ["database", "دیتابیس سرویس روی MySQL", $db->driver === "mysql"],
            [
                "https",
                "آدرس اصلی HTTPS",
                Operations::validOrigin($cfg["origin"]),
            ],
            ["secure_cookie", "کوکی امن فعال", $cfg["secure"]],
            [
                "production",
                "حالت تولید فعال",
                amir_env("NODE_ENV") === "production",
            ],
            ["admin", "مدیر اصلی فعال ساخته شده", $admin],
            [
                "setup_closed",
                "کلید نصب پس از ساخت مدیر حذف شده",
                $admin && !$cfg["setup_token"],
            ],
            [
                "business_details",
                "تلفن و نشانی فروشگاه تکمیل شده",
                (bool) trim($store["phone"] ?? "") &&
                (bool) trim($store["address"] ?? ""),
            ],
            ["orders_open", "پذیرش سفارش جدید باز است", empty($store["checkout_paused"])],
            ["checkout", "حداقل یک روش پرداخت فعال", in_array(true, $methods, true)],
            ["unrestricted_payment", "امکان پرداخت بالاتر از سقف پرداخت در محل",
                !$methods["cod"] || empty($store["cod_max_total"]) || $methods["online"] || $methods["transfer"]],
            ["transfer", "راهنمای واریز برای روش بانکی فعال", !$store["transfer_enabled"] || $methods["transfer"]],
            ["gateway_sep", "پیکربندی پایانه سپ", ($cfg["gateway"] ?? "zarinpal") !== "sep" || CheckoutPolicy::online($cfg)],
            ["gateway_origin", "تنظیم نشانی بازگشت درگاه", !$cfg["merchant"] || (bool) $cfg["origin"]],
            ["gateway_mode", "درگاه فعال خارج از حالت آزمایشی", !$cfg["merchant"] || !$cfg["sandbox"]],
            ["gateway_curl", "دسترسی درگاه فعال به افزونه cURL", !$cfg["merchant"] || extension_loaded("curl")],
            ["maintenance", "اجرای موفق نگهداری در ۱۵ دقیقهٔ اخیر در صورت فعال بودن کرون",
                !$cfg["maintenance_cron"] || $cronRecent],
        ];
        $env = $cfg["root"] . "/.env";
        $deployment[] = ["config_permissions", "دسترسی فایل تنظیمات فقط برای مالک",
            !is_file($env) || (fileperms($env) & 0077) === 0];
        if ($cfg["web_jobs"]) {
            $deployment[] = ["web_schedule", "فعال بودن زمان‌بندی نگهداری روی هاست", $cfg["maintenance_cron"]];
            $deployment[] = ["web_key", "قالب معتبر و مستقل کلید زمان‌بندی",
                preg_match('/^[a-f0-9]{64}$/D', $cfg["job_key"]) &&
                !in_array($cfg["job_key"], [$cfg["setup_token"], $cfg["sms"]["secret"], $cfg["sms"]["token"]], true)];
            $deployment[] = ["web_backup", "افزونه فشرده‌سازی و دسترسی نوشتن در پوشه خصوصی",
                extension_loaded("zlib") && $ops["configured"] && is_writable($cfg["ops_dir"])];
            if (Operations::remoteConfigured()) {
                $deployment[] = ["remote_backup", "ارسال بکاپ آخر و فایل صحت‌سنجی به فضای مستقل", $ops["replicated"]];
            }
        }
        $deployment[] = ["business_hours", "تکمیل ساعت پاسخ‌گویی فروشگاه", !empty($store["hours"])];
        $deployment[] = ["installation", "تکمیل شرایط نصب در صورت ارائهٔ خدمات",
            !empty($store["installation_terms"]) || !$db->get("SELECT id FROM services WHERE active=1 LIMIT 1")];
        $deployment[] = ["warranty", "ثبت روش پیگیری گارانتی", !empty($store["warranty_terms"])];
        $deployment[] = ["backup", "وجود بکاپ پایگاه داده در ۳۰ ساعت اخیر", $ops["backup_recent"]];
        $deployment[] = ["file_backup", "بکاپ فایل‌ها و تصاویر در ۳۰ ساعت اخیر", $ops["files_recent"]];
        if (amir_env("AMIR_FILE_BACKUP_REMOTE") === "true") {
            $deployment[] = ["remote_files", "انتقال آخرین آرشیو فایل‌ها به فضای مستقل", $ops["files_replicated"]];
        }
        $missingFactor = $db->get("SELECT COUNT(*) n FROM users u LEFT JOIN settings s ON s.id=" .
            ($db->driver === "sqlite" ? "('mfa:' || u.id)" : "CONCAT('mfa:', u.id)") .
            " WHERE u.active=1 AND u.role IN ('admin','manager') AND s.id IS NULL");
        $deployment[] = ["mfa_key", "صحت کلید ورود دومرحله‌ای و تطابق با حساب‌های موجود", (new AdminFactor($shop))->keyMatchesStore()];
        $deployment[] = ["admin_factor", "فعال بودن ورود دومرحله‌ای برای همه مدیران", $admin && AdminFactor::ready() && !(int) $missingFactor["n"]];
        $deployment[] = ["monitor", "پاسخ موفق فروشگاه و پایگاه داده در ۱۵ دقیقهٔ اخیر", $ops["monitor_ok"]];
        foreach (Guides::TITLES as $key => $title) {
            if ($key !== "faq") {
                $deployment[] = ["guide_" . $key, "تکمیل متن فروشگاه برای «" . $title . "»", !empty($store["guide_" . $key])];
            }
        }
        if ($sms["auth"] || $sms["orders"]) {
            $deployment[] = ["sms_setup", "پیکربندی پیامک و جدول‌های آن", $sms["installed"] && $sms["gateway"] && (!$sms["auth"] || $sms["auth_ready"])];
            $deployment[] = ["sms_worker", "اجرای پردازش پیامک در پنج دقیقه اخیر", is_string($smsRun) && $smsRun >= later(-300) && $smsRun <= dt()];
            $deployment[] = ["sms_failures", "نبود پیامک ناموفق در صف", !$sms["failed"]];
        }
        $integrity = !array_filter($checks, fn($c) => $c["status"] !== "pass");
        return [
            "operations" => $ops,
            "recent_errors" => $shop->setting("recent_errors"),
            "maintenance_last_success" => $lastRun,
            "maintenance_cron" => $cfg["maintenance_cron"],
            "maintenance_fallback" => $cfg["maintenance_cron"] && !$cronRecent,
            "web_jobs" => $cfg["web_jobs"],
            "sms" => $sms,
            "database" => $db->driver,
            "schema_version" => $shop->setting("schema_version"),
            "ledger_balanced" => $checks[0]["status"] === "pass",
            "integrity_ok" => $integrity,
            "online_payment_configured" => $methods["online"],
            "checks" => $checks,
            "deployment_checks" => array_map(
                fn($c) => [
                    "id" => $c[0],
                    "label" => $c[1],
                    "status" => $c[2] ? "pass" : "warn",
                ],
                $deployment,
            ),
            "pending_payment_reviews" => (int) $db->get(
                "SELECT COUNT(*) n FROM orders WHERE status='payment_review'",
            )["n"],
            "unknown_payments" => (int) $db->get(
                "SELECT COUNT(*) n FROM orders o WHERE o.payment_status='unpaid' AND EXISTS (
                    SELECT 1 FROM payments p WHERE p.order_id=o.id AND p.authority IS NULL
                    AND (p.status='unknown' OR (p.status='requesting' AND p.updated_at<=?)))",
                [later(-120)],
            )["n"],
            "checked_at" => gmdate("Y-m-d\TH:i:s\Z"),
            "notice" =>
                "این گزارش جای آزمون درگاه واقعی، تنظیمات وب‌سرور و تأیید اطلاعات تجاری را نمی‌گیرد.",
        ];
    });
}
