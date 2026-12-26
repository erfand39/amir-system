import { esc, money, num, stamp } from "./format.js";
import { field, select } from "./components.js";
import { icon } from "./icons.js";

export const paymentLabels = {
  online: "درگاه آنلاین",
  cod: "پرداخت در محل",
  transfer: "واریز بانکی",
};

function available(q) {
  return Object.keys(paymentLabels).filter(key => q.payment[key]);
}

function shippingCost(q) {
  if (q.shipping?.pending) return "پس از انتخاب مقصد و روش ارسال";
  if (q.shipping?.collect) return "پس‌کرایه، پرداخت به شرکت حمل";
  return q.shipping_amount ? money(q.shipping_amount) : "رایگان";
}

function paymentNotice(q) {
  if (q.checkout_paused) {
    return '<div class="notice" role="status">ثبت سفارش جدید موقتاً متوقف است. سبد خریدتان را می‌توانید ویرایش کنید. <a class="text-link" href="/contact">تماس با فروشگاه</a></div>';
  }
  if (q.shipping?.pending) return '<p class="notice">استان، شهر و روش ارسال را مشخص کنید.</p>';
  if (q.shipping?.mode === "kerman" && q.shipping.carrier !== "local") {
    return '<p class="notice">پرداخت بهای کالا در محل فقط در شهر کرمان ممکن است.' +
      (available(q).length ? "" : " پرداخت غیرحضوری هنوز فعال نیست و ثبت سفارش برای این مقصد امکان ندارد.") + '</p>';
  }
  const limit = q.cod_max_total && q.total_amount > q.cod_max_total
    ? `<p class="small muted">پرداخت در محل فقط برای سفارش‌های تا ${money(q.cod_max_total)} امکان‌پذیر است.</p>`
    : "";
  return limit + (available(q).length ? "" : `<div class="notice error" role="alert">برای این سبد روش پرداختی در دسترس نیست. <a class="text-link" href="/contact">تماس با فروشگاه</a></div>`);
}

export function paymentChoices(q, preferred) {
  const methods = available(q);
  const chosen = methods.includes(preferred) ? preferred : methods[0];
  return `<fieldset class="payment-choices"><legend>روش پرداخت</legend>
    <div class="payment-options">${methods.map(key => `<label class="payment-option">
      <input type="radio" name="payment_method" value="${key}" required ${key === chosen ? "checked" : ""}>
      ${paymentLabels[key]}</label>`).join("")}</div>
    ${paymentNotice(q)}
    </fieldset>
    <p class="small muted">با ثبت سفارش، موجودی رزرو می‌شود و شماره پیگیری می‌گیرید.${methods.includes("online") ? " پرداخت آنلاین پس از تأیید درگاه نهایی می‌شود." : ""}</p>
    <div class="form-error" role="alert"></div>
    <div class="button-row checkout-actions">
      <button class="btn" type="submit" ${methods.length ? "" : "disabled"}>ثبت سفارش${q.shipping?.pending ? "" : " · " + money(q.total_amount)} ${icon("arrow")}</button>
      <a class="btn secondary" href="/cart">بازگشت به سبد</a>
    </div>`;
}

export function summary(q, cartStep, provinces = []) {
  const shipping = q.shipping;
  const regional = shipping?.mode === "kerman";
  const destination = regional ? '<p class="small muted">ارسال رایگان و پرداخت در محل فقط برای شهر کرمان است. کرایه تیپاکس و ماهکس جداگانه هنگام تحویل پرداخت می‌شود.</p>' : shipping?.mode === "weight" ? `
    ${cartStep ? select("destination", "استان مقصد", [["", "انتخاب استان"], ...provinces.map(p => [p,p])], shipping.province, true) : ""}
    <p class="small muted">وزن مرسوله ${num(shipping.grams)} گرم · تعرفه ${num(shipping.kg)} کیلوگرم</p>` : "";
  const rows = cartStep ? [["بهای کالاها", money(q.subtotal)]] : [];
  if (cartStep && q.coupon_amount) rows.push(["تخفیف کوپن", money(-q.coupon_amount)]);
  if (cartStep && !shipping?.needs_province) rows.push([esc(shipping?.label || "ارسال"), shippingCost(q)]);
  if (cartStep && q.service) rows.push([esc(q.service.title), q.service_amount ? money(q.service_amount) : "رایگان"]);
  const remaining = q.shipping?.remaining;
  const shippingHint = remaining > 0
    ? `<p class="small muted">با ${money(remaining)} خرید بیشتر، ارسال رایگان می‌شود. ملاک، جمع بهای کالاها پیش از کسر کوپن است.</p>`
    : "";
  const proceed = cartStep && !shipping?.needs_province && (regional ? !q.checkout_paused : available(q).length)
    ? `<a class="btn block" href="/cart?step=delivery">ادامه و اطلاعات تحویل ${icon("arrow")}</a>`
    : "";
  return `<aside class="card summary"><h2>خلاصه سفارش</h2>${cartStep ? "" : deliveryReview(q)}
    ${rows.map(([label, value]) => `<div class="summary-row"><span>${label}</span><b>${value}</b></div>`).join("")}
    ${destination}${shippingHint}
    ${shipping?.pending ? '<p class="notice">مبلغ نهایی پس از انتخاب مقصد و روش ارسال مشخص می‌شود.</p>' : shipping?.needs_province ? '<p class="notice">برای محاسبه هزینه ارسال و مبلغ نهایی، استان مقصد را انتخاب کنید.</p>' : `<div class="summary-total"><span class="small">مبلغ نهایی</span>
      <div class="price">${num(q.total_amount)}<small>تومان</small></div>
    </div>`}${cartStep && ((!regional && !shipping?.needs_province) || q.checkout_paused) ? paymentNotice(q) : ""}${proceed}</aside>`;
}

function deliveryReview(q) {
  return `<details class="checkout-review" open>
    <summary>اقلام سفارش · ${num(q.items.reduce((n, item) => n + item.qty, 0))} عدد</summary>
    ${q.items.map(item => `<div class="summary-row"><span>${esc(item.title)} × ${num(item.qty)}</span>
      <b>${money(item.line_total)}</b></div>`).join("")}
    ${q.coupon_amount ? `<div class="summary-row"><span>تخفیف</span><b>${money(-q.coupon_amount)}</b></div>` : ""}
    ${q.service ? `<div class="summary-row"><span>${esc(q.service.title)}</span><b>${q.service_amount ? money(q.service_amount) : "رایگان"}</b></div>` : ""}
    <div class="summary-row"><span>${esc(q.shipping?.label || "ارسال")}</span><b>${shippingCost(q)}</b></div>
    <a class="text-link small" href="/cart">ویرایش سبد</a>
  </details>`;
}

export function shippingSettings(data) {
  return `${select("shipping_mode", "شیوه محاسبه ارسال", [
    ["threshold", "ارسال رایگان از مبلغ مشخص"],
    ["kerman", "شهر کرمان رایگان، پست وزنی یا پس‌کرایه"],
    ["flat", "هزینه ثابت برای همه سفارش‌ها"],
    ["weight", "بر اساس وزن و استان مقصد"],
    ["free", "رایگان برای همه سفارش‌ها"],
  ], data.shipping_mode ?? "threshold", true)}
  ${field("shipping_fee", "تعرفه ثابت ارسال (تومان)", data.shipping_fee, "number", true)}
  ${field("free_shipping_from", "حد خرید برای ارسال رایگان (تومان)", data.free_shipping_from, "number", true)}
  ${field("cod_max_total", "سقف پرداخت در محل (تومان، صفر یعنی بدون سقف)", data.cod_max_total ?? 0, "number", true)}
  <p class="small muted wide">در روش کرمان، پست فقط با تعرفه مثبت وزن و استان نمایش داده می‌شود. تیپاکس و ماهکس پس‌کرایه‌اند. در حالت مبلغ مشخص، جمع قیمت کالاها پیش از تخفیف کوپن و بدون خدمات نصب ملاک است. سقف پرداخت در محل روی مبلغ نهایی اعمال می‌شود. برای تعیین سقف در فروشگاه فعال، یک روش پرداخت جایگزین هم تنظیم کنید.</p>`;
}

export function launchSummary(data) {
  const checks = data.deployment_checks.filter(c => c.id !== "orders_open");
  const incomplete = checks.filter(c => c.status !== "pass");
  const payments = data.pending_payment_reviews + data.unknown_payments;
  const open = data.deployment_checks.some(c => c.id === "orders_open" && c.status === "pass");
  const title = !data.integrity_ok || payments || incomplete.length
    ? "موارد نیازمند بررسی پیش از فروش" : "بررسی‌های خودکار انجام شد";
  return `<section class="notice mt"><strong>${title}</strong>
    <p>سفارش‌گیری ${open ? "باز" : "متوقف"} است. ${num(checks.length - incomplete.length)} از ${num(checks.length)} بررسی استقرار موفق بوده است.</p>
    ${incomplete.length ? `<ul>${incomplete.map(c => `<li>${esc(c.label)}</li>`).join("")}</ul>` : ""}
    ${payments ? `<a href="/admin?section=orders">بررسی پرداخت‌های تعیین‌تکلیف‌نشده</a>` : ""}
    <p>تست خرید و بازگردانی بکاپ روی هاست واقعی را جداگانه انجام دهید.</p></section>`;
}

export function paymentFollowup(order, query) {
  if (order.payment_method !== "online" || order.payment_status !== "unpaid") return "";
  const status = new URLSearchParams(query).get("payment");
  if (status === "check") return "نتیجه پرداخت هنوز مشخص نیست. اگر وجه کسر شده، پیش از پرداخت دوباره از درگاه استعلام بگیرید یا با پشتیبانی تماس بگیرید.";
  if (status === "unverified") return "پرداخت تأیید نشده است. اگر از حسابتان مبلغی کم شده، پیش از تلاش مجدد از درگاه استعلام بگیرید.";
  return "";
}

export function maintenanceInfo(data) {
  const mode = data.maintenance_fallback ? "موقتاً با درخواست‌های سایت، زمان‌بند را بررسی کنید"
    : !data.maintenance_cron ? "هنگام درخواست‌های سایت"
    : data.web_jobs ? "با زمان‌بند HTTPS" : "با زمان‌بندی سرور";
  const last = data.maintenance_last_success ? stamp(data.maintenance_last_success, true) : "هنوز ثبت نشده";
  const ops = data.operations;
  const status = ops ? `<div class="operations-status">
    <div><span>آخرین بکاپ دیتابیس</span><strong>${ops.backup_at ? esc(stamp(ops.backup_at,true)) : "ثبت نشده"}</strong>
    <small>${ops.backup_recent ? "در ۳۰ ساعت اخیر" : "نیازمند بررسی"}</small></div>
    <div><span>آخرین بکاپ فایل‌ها و تصاویر</span><strong>${ops.files_at ? esc(stamp(ops.files_at,true)) : "ثبت نشده"}</strong>
    <small>${ops.files_recent ? "در ۳۰ ساعت اخیر" : "نیازمند بررسی"}</small></div>
    <div><span>آخرین بررسی دسترسی</span><strong>${ops.checked_at ? esc(stamp(ops.checked_at,true)) : "ثبت نشده"}</strong>
    <small>${ops.monitor_ok ? "پاسخ موفق" : "نیازمند بررسی"}</small></div>
    </div>${ops.configured ? "" : '<p class="small muted">پوشه خصوصی بکاپ و پایش روی سرور تنظیم نشده یا قابل خواندن نیست.</p>'}` : "";
  const sms = data.sms;
  const report = sms && (sms.auth || sms.orders) ? `<p class="small muted">
    پیامک · ورود ${sms.auth ? (sms.auth_ready ? "فعال" : "آماده نیست") : "غیرفعال"}
    · سفارش‌ها ${sms.orders ? "فعال" : "غیرفعال"}
    · در انتظار ${num(sms.waiting)} · ناموفق ${num(sms.failed)}
    · آخرین اجرای صف ${sms.last_run ? esc(stamp(sms.last_run, true)) : "ثبت نشده"}
  </p>` : "";
  return `${status}${report}<p class="small muted">آزادسازی رزروها ${mode} · آخرین اجرای موفق اسکریپت نگهداری: ${esc(last)}</p>`;
}

export function recentErrors(errors) {
  if (!errors?.length) return "";
  return `<details class="notice mt"><summary>خطاهای اخیر سرویس · ${num(errors.length)}</summary>
    <p>شناسه را در گزارش سرور جست‌وجو کنید. حداکثر ۱۰ مورد آخر نمایش داده می‌شود.</p>
    ${errors.map(row => `<p>${esc(stamp(row.at, true))} · <bdi>${esc(row.request)}</bdi></p>`).join("")}</details>`;
}
