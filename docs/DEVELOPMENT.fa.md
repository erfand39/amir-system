# توسعهٔ امیر سیستم

## مسیر تغییرات

| مسیر | مسئولیت |
| --- | --- |
| `public/` | ریشهٔ وب، صفحهٔ فروشگاه، تصاویر، فونت و فایل‌های آمادهٔ مرورگر |
| `src/js/` | نقطهٔ شروع `app.js`، اجزای مشترک، قالب‌بندی، آیکون‌ها، تصاویر و تنظیمات مرورگر |
| `src/js/dashboard.js` | منوی نقش‌محور، صف پیگیری سفارش و کارت‌های مدیریتی |
| `src/js/checkout.js` | نمایش تعرفه، روش پرداخت و خلاصهٔ سفارش |
| `src/css/` | سبک‌های پایه در `style.css`، قواعد تکمیلی در `polish.css` و چیدمان فروشگاه و پنل در `interface.css` |
| `scripts/build.mjs` | ساخت و بررسی خروجی مرورگر با esbuild |
| `php/Http/` | پردازش درخواست و پاسخ در `Kernel.php` و انتخاب عملیات در `API.php` |
| `php/Shop/` | حساب، کاتالوگ، قیمت سبد، رزرو سفارش، ارسال، ثبت وجه و مرجوعی |
| `php/Admin/` | مدیریت محصولات، موجودی، تنظیمات و گزارش‌ها |
| `php/Payments/` | ارتباط با درگاه پرداخت و استعلام تراکنش |
| `php/Config/`، `php/Database/`، `php/Support/` | تنظیمات، اتصال و تراکنش، کنترل یکپارچگی و توابع مشترک |
| `database/` | SQL نصب و ارتقا، دادهٔ اولیه و قواعد سلامت |
| `tests/` | آزمون‌های PHP، HTTP و رابط کاربری |

فایل‌های `php/core.php` و `php/api.php` وابستگی‌ها را بارگذاری می‌کنند. متدهای کلاس‌های `Shop` و `Admin` با trait بر اساس موضوع جدا شده‌اند و همان اتصال دیتابیس را به اشتراک می‌گذارند. برای نمونه، فیلتر محصولات در `php/Shop/ManagesCatalog.php`، رزرو در `PlacesOrders.php` و تغییر وضعیت سفارش در `ManagesOrders.php` است. مسیر Cron همچنان `php/maintenance.php` است.

## اجرای محلی با دادهٔ آزمایشی

از ریشهٔ مخزن و در یک ترمینال با PHP 8.2 یا جدیدتر، PDO SQLite و mbstring اجرا کنید. دستورها دیتابیس موقت مجزا می‌سازند.

```sh
export DB_DRIVER=sqlite SQLITE_PATH="$(mktemp -d)/shop.sqlite"
export NODE_ENV=test COOKIE_SECURE=false APP_URL=http://127.0.0.1:8080
export ZARINPAL_MERCHANT_ID='' SETUP_TOKEN='' AMIR_MAINTENANCE_CRON=false
AMIR_ALLOW_BOOTSTRAP=true php -r 'require "php/core.php"; $c=read_config(); (new Shop(new DB($c),$c))->init();'
php -S 127.0.0.1:8080 php/router.php
```

فروشگاه را در [مرورگر محلی](http://127.0.0.1:8080/) ببینید. با Ctrl+C سرور متوقف می‌شود. آزمون‌های PHP و HTTP در [راهنمای اصلی](../README.md#guides) آمده‌اند. برای آزمون خرید هم‌زمان از Linux یا macOS استفاده کنید.

## تغییر رابط کاربری

با Node.js 22 و npm در ریشهٔ پروژه اجرا کنید.

```sh
npm ci
npm run build
npm test
```

فایل‌های `src/` را ویرایش کنید. ساخت، شمارهٔ انتشار را از `VERSION.txt` می‌خواند، نام فایل‌ها را از محتوای آن‌ها می‌سازد و ارجاع‌های `public/index.html` و `public/sw.js` را هماهنگ می‌کند. دستور `npm run check:assets` بدون نوشتن فایل، هماهنگی خروجی را کنترل می‌کند. فایل‌های تولیدشده را همراه تغییر سورس در Git ثبت کنید. هنگام انتشار ابتدا فایل‌های جدید را بارگذاری کنید و سپس HTML و سرویس‌ورکر را به‌روز کنید.

## استقرار

روی هاست نیازی به Node.js یا Composer نیست. در این تغییر ساختار، نسخهٔ دیتابیس همان ۶ است. پوشهٔ کامل `php/` را همراه فایل‌های ورودی به‌روزرسانی کنید. جایگزین کردن فقط `core.php` و `api.php` کافی نیست. فایل تنظیمات و داده‌های موجود را حفظ کنید. برای مسیرهای دقیق، [cPanel](../INSTALL-CPANEL.fa.md) یا [InfinityFree](../INSTALL-INFINITYFREE.fa.md) را ببینید.
