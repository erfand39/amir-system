<?php
declare(strict_types=1);

final class Guides
{
    public const TITLES = [
        "delivery" => "ارسال و تحویل",
        "returns" => "لغو، مرجوعی و بازپرداخت",
        "terms" => "شرایط خرید",
        "privacy" => "حریم خصوصی",
        "faq" => "پرسش‌های متداول",
    ];

    private const INTRO = [
        "delivery" => "هزینهٔ ارسال و مبلغ نهایی را قبل از ثبت سفارش در سبد خرید بررسی کنید. پس از ارسال، اطلاعات مرسوله را در صفحهٔ سفارش ببینید.",
        "returns" => "برای پیگیری لغو یا مرجوعی، شماره سفارش و دلیل درخواست را به پشتیبانی اعلام کنید. پیش از فرستادن بسته، نشانی و روش بازگشت را با فروشگاه هماهنگ کنید.",
        "terms" => "مبالغ به تومان نمایش داده می‌شوند. پیش از ثبت سفارش، سازگاری تجهیزات با خودرو، نشانی تحویل، اقلام، مبلغ نهایی و روش پرداخت را بررسی کنید. شماره سفارش را برای پیگیری نگه دارید.",
        "privacy" => "فروشگاه نام، شماره همراه و نشانی تحویل را برای ثبت و پیگیری سفارش دریافت می‌کند. سبد خرید در مرورگر ذخیره می‌شود. پس از خرید با دستگاه مشترک از حساب خود خارج شوید.",
        "faq" => "برای راهنمایی بیشتر، شماره سفارش یا مشخصات خودروی خود را هنگام تماس با پشتیبانی آماده داشته باشید.",
    ];

    public static function page(string $key, array $store): array
    {
        need(isset(self::TITLES[$key]), "صفحه پیدا نشد.", 404);
        return [
            "title" => self::TITLES[$key],
            "intro" => self::INTRO[$key],
            "body" => $store["guide_" . $key] ?? "",
        ];
    }

    public static function update(array $store, array $data): array
    {
        foreach (self::TITLES as $key => $title) {
            $field = "guide_" . $key;
            if (isset($data[$field])) {
                $store[$field] = txt($data[$field], 0, 4000);
            }
        }
        foreach (["banner_home", "banner_cart"] as $field) {
            if (isset($data[$field])) {
                $store[$field] = txt($data[$field], 0, 160);
            }
        }
        return $store;
    }

    public static function publicStore(array $store): array
    {
        return array_filter($store, fn($k) => $k !== "transfer_instructions" && !str_starts_with($k, "guide_"), ARRAY_FILTER_USE_KEY);
    }
}
