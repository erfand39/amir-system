import { esc, money, stamp } from "./format.js";
import { empty, field, head } from "./components.js";
import { factorPanel } from "./admin-tools.js";
import { icon } from "./icons.js";
import { smsForm } from "./sms.js";
import { addressBook } from "./addresses.js";

export function guestRecoveryForm(boot, oid) {
  if (!boot.previous_session || boot.user || !/^ord-[a-f0-9]{32}$/.test(oid)) return "";
  return `<form class="card padded mt" id="restore-guest-form" data-id="${esc(oid)}">
    <h2>بازیابی خرید مهمان</h2>
    <p>اگر پیش از به‌روزرسانی با همین مرورگر خرید کرده‌اید، شماره پیگیری روی رسید را وارد کنید.</p>
    ${field("tracking_code", "شماره پیگیری سفارش", "", "text", true)}
    <div class="form-error" role="alert"></div><button class="btn">بازیابی سفارش</button>
  </form>`;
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
  const notice = boot.previous_session && mode !== "reset" && !register
    ? '<p class="notice">پس از به‌روزرسانی، دوباره وارد حساب شوید. برای خرید مهمان، لینک رسید را در همین مرورگر باز کنید.</p>' : "";
  return `<section class="card form-card">${notice}<span class="eyebrow">${setup ? "راه‌اندازی امن فروشگاه" : "به امیر سیستم خوش آمدید"}</span><h1 class="mt">${setup ? "ساخت مدیر اصلی" : register ? "ایجاد حساب کاربری" : "ورود به حساب"}</h1><p>${setup ? "کلید نصب را از تنظیمات سرور وارد کنید. هیچ رمز پیش‌فرضی در برنامه وجود ندارد." : register ? "برای مشاهده سفارش‌ها و ثبت دیدگاه حساب بسازید." : "با شماره همراه و رمز عبور خود وارد شوید."}</p><form id="auth-form" data-mode="${setup ? "setup" : register ? "register" : "login"}">${setup ? field("setup_token", "کلید نصب", "", "password", true) : ""}${register || setup ? field("name", "نام و نام خانوادگی", "", "text", true) : ""}${field("phone", "شماره همراه", "", "tel", true)}${field("password", "رمز عبور", "", "password", true)}<div class="form-error"></div><button class="btn block">${setup ? "ساخت مدیر و ورود" : register ? "ثبت‌نام" : "ورود به حساب"}</button></form>${smsLinks}${!setup ? `<p class="mt">${register ? "حساب دارید؟" : "حساب ندارید؟"} <a class="text-link" href="${register ? "/login" : "/register"}">${register ? "وارد شوید" : "ثبت‌نام کنید"}</a></p>` : ""}</section>`;
}
export async function profilePage({ boot, api, wishlist, productCard, tag }) {
  if (!boot.user) return authPage(boot);
  const user = await api("auth/profile");
  const tab = boot.mfa_required ? "profile" : new URLSearchParams(location.search).get("tab") || "orders";
  let content = "";
  if (tab === "profile")
    content = `<form id="profile-form" class="card padded"><h2>اطلاعات حساب</h2>${field("name", "نام و نام خانوادگی", user.user.name, "text", true)}<p class="small muted">شماره ورود: ${esc(user.user.phone)}</p><button class="btn">ذخیره اطلاعات</button></form><form id="password-form" class="card padded mt"><h3>تغییر رمز عبور</h3>${field("current_password", "رمز فعلی", "", "password", true)}${field("password", "رمز جدید (حداقل ۱۰ نویسه)", "", "password", true)}<button class="btn secondary">تغییر رمز و پایان نشست‌های دیگر</button><div class="form-error"></div></form>`;
  else if (tab === "addresses")
    content = addressBook(boot, user);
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
