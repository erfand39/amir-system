import { esc, money, stamp } from "./format.js";
import { empty, field, head, select } from "./components.js";
import { factorPanel } from "./admin-tools.js";
import { icon } from "./icons.js";
import { smsForm } from "./sms.js";

export function provinceField(boot, value) {
  return select("province", "استان", [["", "انتخاب استان"], ...boot.provinces.map(p => [p,p])], value, true);
}
export function authPage(boot, register = false, setup = false) {
  if (boot.user && !setup)
    return `<div class="empty"><h2>شما وارد حساب شده‌اید</h2><a class="btn" href="${["admin", "manager"].includes(boot.user.role) ? "/admin" : "/profile"}">ادامه به حساب</a></div>`;
  if (!setup && register && boot.registration_unavailable)
    return empty("ثبت‌نام موقتاً در دسترس نیست", "لطفاً کمی بعد دوباره تلاش کنید.", "/login", "ورود با رمز عبور");
  const mode = new URLSearchParams(location.search).get("mode");
  if (!setup && boot.sms_auth && (register || mode === "sms" || mode === "reset"))
    return smsForm(register ? "register" : mode === "reset" ? "reset" : "login");
  const smsLinks = !setup && boot.sms_auth ? `<div class="sms-links mt">
    <a class="text-link" href="/login?mode=sms">ورود با پیامک</a>
    <a class="text-link" href="/login?mode=reset">رمز را فراموش کرده‌اید؟</a></div>` : "";
  return `<section class="card form-card"><span class="eyebrow">${setup ? "راه‌اندازی امن فروشگاه" : "به امیر سیستم خوش آمدید"}</span><h1 class="mt">${setup ? "ساخت مدیر اصلی" : register ? "ایجاد حساب کاربری" : "ورود به حساب"}</h1><p>${setup ? "کلید نصب را از تنظیمات سرور وارد کنید. هیچ رمز پیش‌فرضی در برنامه وجود ندارد." : register ? "برای مشاهده سفارش‌ها و ثبت دیدگاه حساب بسازید." : "با شماره همراه و رمز عبور خود وارد شوید."}</p><form id="auth-form" data-mode="${setup ? "setup" : register ? "register" : "login"}">${setup ? field("setup_token", "کلید نصب", "", "password", true) : ""}${register || setup ? field("name", "نام و نام خانوادگی", "", "text", true) : ""}${field("phone", "شماره همراه", "", "tel", true)}${field("password", "رمز عبور", "", "password", true)}<div class="form-error"></div><button class="btn block">${setup ? "ساخت مدیر و ورود" : register ? "ثبت‌نام" : "ورود به حساب"}</button></form>${smsLinks}${!setup ? `<p class="mt">${register ? "حساب دارید؟" : "حساب ندارید؟"} <a class="text-link" href="${register ? "/login" : "/register"}">${register ? "وارد شوید" : "ثبت‌نام کنید"}</a></p>` : ""}</section>`;
}
export async function profilePage({ boot, api, wishlist, productCard, tag }) {
  if (!boot.user) return authPage(boot);
  const user = await api("auth/profile");
  const tab = boot.mfa_required ? "profile" : new URLSearchParams(location.search).get("tab") || "orders";
  let content = "";
  if (tab === "profile")
    content = `<form id="profile-form" class="card padded"><h2>اطلاعات حساب</h2>${field("name", "نام و نام خانوادگی", user.user.name, "text", true)}<p class="small muted">شماره ورود: ${esc(user.user.phone)}</p><button class="btn">ذخیره اطلاعات</button></form><form id="password-form" class="card padded mt"><h3>تغییر رمز عبور</h3>${field("current_password", "رمز فعلی", "", "password", true)}${field("password", "رمز جدید (حداقل ۱۰ نویسه)", "", "password", true)}<button class="btn secondary">تغییر رمز و پایان نشست‌های دیگر</button><div class="form-error"></div></form>`;
  else if (tab === "addresses")
    content = `<div class="card padded"><h2>آدرس‌های من</h2>${user.addresses.map((a) => `<article class="review"><strong>${esc(a.name)}</strong><p>${esc(a.province)}، ${esc(a.city)}، ${esc(a.address)}</p><p class="small">${esc(a.phone)} — ${esc(a.postal_code)}</p><button class="btn secondary small" data-delete-address="${esc(a.id)}">حذف آدرس</button></article>`).join("") || '<p class="small muted">هنوز آدرسی ذخیره نشده است.</p>'}</div><form id="address-form" class="card padded mt"><h3>افزودن آدرس</h3><div class="form-grid">${field("name", "نام تحویل‌گیرنده", user.user.name, "text", true)}${field("phone", "شماره همراه", user.user.phone, "tel", true)}${provinceField(boot)}${field("city", "شهر", "", "text", true)}${field("address", "آدرس کامل", "", "textarea", true, "wide")}${field("postal_code", "کد پستی", "", "text", true)}</div><button class="btn">ذخیره آدرس</button></form>`;
  else if (tab === "wishlist") {
    const items = await Promise.all(
      wishlist.map((id) =>
        api("products/" + encodeURIComponent(id)).catch(() => null),
      ),
    );
    content = `<div class="product-grid">${items.filter(Boolean).map(productCard).join("")}</div>`;
    if (!items.filter(Boolean).length)
      content = empty(
        "هنوز علاقه‌مندی ندارید",
        "در صفحه محصول، روی دکمه علاقه‌مندی بزنید.",
      );
  } else {
    const orders = await api("orders");
    content = `<div class="card padded"><h2>سفارش‌های من</h2>${orders.length ? `<div class="table-scroll"><table class="data"><thead><tr><th>شماره پیگیری</th><th>تاریخ</th><th>مبلغ</th><th>وضعیت</th><th></th></tr></thead><tbody>${orders.map((o) => `<tr><td>${esc(o.tracking_code)}</td><td>${stamp(o.created_at)}</td><td>${money(o.total_amount)}</td><td>${tag(o.status)}</td><td><a class="text-link" href="/order/${o.id}">جزئیات</a></td></tr>`).join("")}</tbody></table></div>` : empty("هنوز سفارشی ثبت نکرده‌اید", "انتخاب‌های شما اینجا قابل پیگیری خواهند بود.", "/category", "شروع خرید")}</div>`;
  }
  if (tab === "profile" && ["admin", "manager"].includes(boot.user.role))
    content += factorPanel(await api("auth/factor"));
  return `${head("حساب کاربری")}<div class="account-layout"><aside class="card account-nav">${[
    ["orders", "cart", "سفارش‌ها"],
    ["profile", "user", "اطلاعات حساب"],
    ["addresses", "truck", "آدرس‌ها"],
    ["wishlist", "heart", "علاقه‌مندی‌ها"],
  ]
    .map(
      ([v, i, t]) =>
        `<a href="/profile?tab=${v}" class="${v === tab ? "active" : ""}">${icon(i)}${t}</a>`,
    )
    .join(
      "",
    )}${["admin", "manager"].includes(boot.user.role) ? '<a href="/admin">مدیریت فروشگاه</a>' : ""}<button data-action="logout">${icon("logout")}خروج از حساب</button></aside><section>${content}</section></div>`;
}
