<?php
declare(strict_types=1);

final class HttpError extends RuntimeException
{
    public int $status;
    public function __construct(string $message, int $status = 400)
    {
        parent::__construct($message);
        $this->status = $status;
    }
}
function need(
    $condition,
    string $message = "اطلاعات واردشده معتبر نیست.",
    int $status = 400,
): void {
    if (!$condition) {
        throw new HttpError($message, $status);
    }
}
function uid(string $prefix = ""): string
{
    return $prefix . bin2hex(random_bytes(16));
}
function dt(): string
{
    return gmdate("Y-m-d H:i:s");
}
function later(int $seconds): string
{
    return gmdate("Y-m-d H:i:s", time() + $seconds);
}
function en($s): string
{
    need(is_scalar($s) || $s === null, "قالب اطلاعات واردشده معتبر نیست.");
    return strtr(
        (string) ($s ?? ""),
        array_combine(
            preg_split("//u", "۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩", -1, PREG_SPLIT_NO_EMPTY),
            str_split("01234567890123456789"),
        ),
    );
}
function mobile($s): string
{
    return preg_replace(
        "/^(\+98|0098)/",
        "0",
        preg_replace("/[\s()\-]/", "", en($s)),
    );
}
function txt($s, int $min = 0, int $max = 500): string
{
    need(is_string($s), "متن واردشده معتبر نیست.");
    $s = trim($s);
    $len = preg_match_all("/./us", $s);
    need($len >= $min && $len <= $max, "طول متن واردشده معتبر نیست.");
    return $s;
}
function route_slug(mixed $value): string
{
    $slug = txt($value, 1, 180);
    need(preg_match('/\A[\p{L}\p{N}_-][\p{L}\p{M}\p{N}_.\x{200C}-]*\z/u', $slug),
        "نشانی کوتاه را با حروف، اعداد، خط تیره یا زیرخط و بدون فاصله وارد کنید.");
    return $slug;
}
function calendar_stamp($value, bool $endOfDay = false): string
{
    need(
        is_string($value) &&
            preg_match('/^\d{4}-\d{2}-\d{2}( \d{2}:\d{2}:\d{2})?$/', $value),
        "تاریخ میلادی معتبر با قالب YYYY-MM-DD یا YYYY-MM-DD HH:mm:ss وارد کنید.",
    );
    $stamp =
        strlen($value) === 10
            ? $value . ($endOfDay ? " 23:59:59" : " 00:00:00")
            : $value;
    $parsed = DateTimeImmutable::createFromFormat(
        "!Y-m-d H:i:s",
        $stamp,
        new DateTimeZone("UTC"),
    );
    need(
        $parsed && $parsed->format("Y-m-d H:i:s") === $stamp,
        "روز، ماه یا ساعت تاریخ واردشده معتبر نیست.",
    );
    return $stamp;
}
function integer_value($v, int $min = 0, int $max = 1000000000000): int
{
    need(is_int($v) || is_float($v) || (is_string($v) && trim($v) !== ""), "مقدار عددی معتبر نیست.");
    $s = en($v);
    need(
        is_numeric($s) &&
            is_finite((float) $s) &&
            (float) $s === floor((float) $s) &&
            (float) $s >= $min &&
            (float) $s <= $max,
        "مقدار عددی خارج از محدوده مجاز است.",
    );
    return (int) $s;
}
function decode_json($s, $fallback = [])
{
    try {
        return json_decode((string) $s, true, 512, JSON_THROW_ON_ERROR);
    } catch (Throwable $e) {
        return $fallback;
    }
}
function encode_json($v): string
{
    return json_encode(
        $v,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
    );
}
function validate_password($password): void
{
    need(
        is_string($password) &&
            mb_strlen($password, "UTF-8") >= 10 &&
            mb_strlen($password, "UTF-8") <= 200,
        "رمز عبور باید حداقل ۱۰ نویسه باشد.",
    );
}
function pw_hash($password): string
{
    validate_password($password);
    $salt = bin2hex(random_bytes(16));
    return 'pbkdf2_sha256$600000$' .
        $salt .
        '$' .
        hash_pbkdf2("sha256", $password, $salt, 600000, 64);
}
function pw_verify($password, $stored): bool
{
    if (!is_string($password) || strlen($password) > 800) {
        return false;
    }
    $p = explode('$', (string) $stored);
    if (
        count($p) !== 4 ||
        $p[0] !== "pbkdf2_sha256" ||
        (int) $p[1] < 100000 ||
        (int) $p[1] > 1000000
    ) {
        return false;
    }
    return hash_equals(
        $p[3],
        hash_pbkdf2("sha256", $password, $p[2], (int) $p[1], 64),
    );
}
function public_user($u)
{
    return $u
        ? array_intersect_key($u, array_flip(["id", "name", "phone", "role"]))
        : null;
}
function safe_url($v): string
{
    need(is_string($v), "آدرس تصویر معتبر نیست.");
    $s = $v;
    need(
        (preg_match('#^/images/[a-zA-Z0-9/_.-]+$#', $s) &&
            !str_contains($s, "..")) ||
            (str_starts_with($s, "https://") &&
                filter_var($s, FILTER_VALIDATE_URL) &&
                !preg_match("/[\\s<>\"'\\\\]/", $s) &&
                !parse_url($s, PHP_URL_USER) && !parse_url($s, PHP_URL_PASS)),
        "آدرس تصویر معتبر نیست.",
    );
    return $s;
}
