import { brandMark } from "./identity.js";
import { esc, money, num } from "./format.js";
import { icon } from "./icons.js";

const groups = [
  ["عملیات", [
    ["overview", "داشبورد", "chart"],
    ["orders", "سفارش‌ها و فاکتورها", "cart"],
    ["stock_movements", "انبار و رسیدها", "box"],
    ["contacts", "پیام‌های پشتیبانی", "headphone"],
    ["reviews", "دیدگاه‌ها", "heart"],
  ]],
  ["فروشگاه", [
    ["products", "محصولات", "speaker"],
    ["categories", "دسته‌بندی‌ها", "grid"],
    ["brands", "برندها", "tag"],
    ["vehicles", "خودروها", "car"],
    ["bundles", "پکیج‌های قطعه‌محور", "box"],
    ["articles", "مجله و راهنماها", "book"],
    ["coupons", "کدهای تخفیف", "tag", true],
    ["warranties", "گارانتی‌ها", "shield", true],
    ["services", "خدمات نصب", "tool", true],
  ]],
  ["گزارش‌ها و مدیریت", [
    ["finance", "گزارش دریافت و بازپرداخت", "chart", true],
    ["ledger_entries", "اسناد دریافت و برگشت", "book"],
    ["audit_logs", "سوابق تغییرات", "clock"],
    ["users", "کاربران و دسترسی", "user", true],
    ["health", "سلامت و آمادگی نصب", "pulse"],
    ["settings", "تنظیمات فروشگاه", "sliders", true],
  ]],
];

export function sectionsFor(role) {
  return groups.map(([title, links]) => [title, links.filter(([, , , ownerOnly]) => !ownerOnly || role === "admin")]);
}

export function adminHeader(store) {
  return `<header class="header workspace-header"><div class="container">
    <a class="brand" href="/admin">${brandMark(store)}<span><b>${esc(store.name)}</b><small>مدیریت فروشگاه</small></span></a>
    <a class="text-link" href="/">نمای فروشگاه ${icon("arrow")}</a>
    <button class="icon-btn" data-action="theme" aria-label="تغییر تم">${icon("moon")}</button>
    <a class="icon-btn" aria-label="حساب کاربری" href="/profile">${icon("user")}</a>
  </div></header>`;
}

export function adminNav(sections, current) {
  const menu = sections.map(([title, links]) => `<h2>${title}</h2>
    ${links.map(([key, label, glyph]) => `<a href="/admin?section=${key}" ${key === current ? 'class="active" aria-current="page"' : ""}>${icon(glyph)}${label}</a>`).join("")}`).join("");
  const options = sections.map(([title, links]) => `<optgroup label="${title}">
    ${links.map(([key, label]) => `<option value="${key}" ${key === current ? "selected" : ""}>${label}</option>`).join("")}</optgroup>`).join("");
  return `<nav class="card admin-nav" aria-label="بخش‌های مدیریت">${menu}</nav>
    <label class="workspace-picker">${icon("grid")}<span>انتخاب بخش</span><select id="workspace-section">${options}</select></label>`;
}

export function adminTabs(current) {
  const tabs = [["overview", "داشبورد", "chart"], ["orders", "سفارش‌ها", "cart"],
    ["stock_movements", "انبار", "box"], ["contacts", "پیام‌ها", "headphone"], ["health", "سلامت", "pulse"]];
  return `<nav class="bottom-nav" aria-label="دسترسی سریع مدیریت">${tabs.map(([key, label, glyph]) =>
    `<a href="/admin?section=${key}" ${key === current ? 'class="active" aria-current="page"' : ""}>${icon(glyph)}${label}</a>`).join("")}</nav>`;
}

export function dashboard(data, user, paused) {
  const cards = [
    ["سفارش‌ها", num(data.orders), "orders", "cart"],
    ["دریافت تأییدشده", money(data.paid_amount), user.role === "admin" ? "finance" : "ledger_entries", "chart"],
    ["محصولات ثبت‌شده", num(data.products), "products", "box"],
    ["موجودی کم", num(data.low_stock), "products&stock=low", "pulse"],
  ];
  const tasks = [
    ["آمادهٔ بسته‌بندی", data.ready_to_pack, "ready_to_pack", "box"],
    ["رسید واریز در انتظار تأیید", data.transfer_review, "transfer_review", "book"],
    ["پرداخت آنلاین نامشخص", data.unknown_payments, "unknown_payments", "clock"],
    ["پرداخت دیرهنگام", data.payment_review, "payment_review", "cart"],
    ["مرسوله نیازمند پیگیری", data.shipping_exceptions, "shipping_exceptions", "truck"],
    ["مرجوعی در انتظار دریافت", data.returns_expected, "return_expected", "box"],
  ].sort((a,b) => Number(b[1] > 0) - Number(a[1] > 0));
  const row = ([title, count, path, glyph]) =>
    `<a class="task-row" href="/admin?section=${esc(path)}">${icon(glyph)}<span>${title}</span><b class="${count ? "pending" : ""}">${num(count)}</b>${icon("arrow")}</a>`;

  return `<div class="desk-banner">
    <div><h2>${esc(user.name)}، خوش آمدید</h2><span>${paused ? "ثبت سفارش جدید متوقف است" : "پذیرش سفارش جدید باز است"}</span></div>
    <a href="/admin?section=orders" class="btn">مدیریت سفارش‌ها ${icon("arrow")}</a>
  </div>
  <div class="desk-metrics">${cards.map(([title, value, path, glyph]) => `<a class="card" href="/admin?section=${esc(path)}">
    <span>${icon(glyph)}${title}</span><b>${value}</b></a>`).join("")}</div>
  <div class="desk-panels">
    <section class="card"><h2>پیگیری سفارش‌ها</h2>${tasks.map(([t, n, status, glyph]) => row([t,n,"orders&status="+status,glyph])).join("")}</section>
    <div><section class="card"><h2>ارتباط با مشتری</h2>
      ${row(["پیام‌های جدید", data.new_messages, "contacts", "headphone"])}
      ${row(["دیدگاه‌های منتظر بررسی", data.pending_reviews, "reviews", "heart"])}
    </section><section class="card"><h2>دسترسی سریع</h2>
      <a class="task-row" href="/admin?section=health">${icon("pulse")}<span>بررسی سلامت فروشگاه</span>${icon("arrow")}</a>
      <a class="task-row" href="/admin?section=stock_movements">${icon("box")}<span>رسیدهای انبار</span>${icon("arrow")}</a>
      ${user.role === "admin" ? `<a class="task-row" href="/admin?section=settings">${icon("sliders")}<span>تنظیمات ارسال و پرداخت</span>${icon("arrow")}</a>` : ""}
    </section></div>
  </div>`;
}
