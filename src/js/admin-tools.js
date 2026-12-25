import { esc, num } from "./format.js";
import { field } from "./components.js";

export function factorInput(name) {
  return `<label class="field">کد برنامه یا کد بازیابی
    <input name="${name}" dir="ltr" autocomplete="one-time-code" maxlength="24" required>
  </label>`;
}

export function factorPanel({ enabled, ready, remaining, secret, codes }) {
  const action = secret ? "confirm" : enabled ? "disable" : "begin";
  const hint = secret
    ? `در برنامه احراز هویت، افزودن دستی و نوع «مبتنی بر زمان» را انتخاب کنید. این کلید را وارد کنید و تا ۱۰ دقیقه کد شش‌رقمی را تأیید کنید.<p><code dir="ltr">${secret.match(/.{1,8}/g).map(esc).join("<wbr>")}</code></p>`
    : enabled ? `فعال است. ${num(remaining)} کد بازیابی باقی مانده است.`
    : ready ? "برای دسترسی به پنل مدیریت، ورود دومرحله‌ای را فعال کنید."
    : "برای شروع، کلید ورود دومرحله‌ای را در تنظیمات سرور قرار دهید.";
  return `<section id="factor-panel" class="card padded mt">
    <h2>ورود دومرحله‌ای مدیر</h2><div>${hint}</div>
    ${codes?.length ? `<div class="notice" role="status">کدهای یک‌بارمصرف را در جای امن نگه دارید. فقط همین بار نمایش داده می‌شوند.
      <pre dir="ltr">${codes.map(esc).join("\n")}</pre><a class="btn" href="/admin">کدها را ذخیره کردم، ورود به مدیریت</a></div>` : ""}
    ${enabled || ready ? `<form id="factor-form" data-action="${action}">
      ${secret ? "" : '<label class="field">رمز فعلی<input type="password" name="password" autocomplete="current-password" required></label>'}
      ${secret || enabled ? factorInput("code") : ""}
      <div class="form-error" role="alert"></div>
      <button class="btn secondary mt">${secret ? "تأیید کد" : enabled ? "غیرفعال کردن" : "شروع فعال‌سازی"}</button>
    </form>` : ""}</section>`;
}

function amount(label, value, attr) {
  return `<label class="field">${label}<input type="number" min="0" max="100000000" value="${esc(value ?? "")}" ${attr}></label>`;
}

export function freightEditor({ config, provinces, items, migration_required }) {
  if (migration_required) return '<p class="notice">برای ارسال وزنی، فایل 10_shipping.sql را در دیتابیس اجرا کنید.</p>';
  return `<details class="card padded mt"><summary>تعرفه ارسال بر اساس وزن و استان</summary>
    <p>مبالغ به تومان است. هر بخش از کیلوگرم اضافه، یک کیلوگرم حساب می‌شود. ابتدا تعرفه را ذخیره کنید، سپس شیوه محاسبه ارسال را در تنظیمات فروشگاه تغییر دهید.</p>
    <form id="freight-form">
      <div class="form-grid">${field("default_grams", "وزن پیش‌فرض هر قلم (گرم)", config?.default_grams, "number", true)}
        ${amount("کیلوگرم اول", config?.base.first, 'name="first" required')}
        ${amount("هر کیلوگرم اضافه", config?.base.extra, 'name="extra" required')}</div>
      <details class="mt"><summary>تعرفه اختصاصی استان‌ها</summary>
        <p>برای استفاده از تعرفه پایه، هر دو مبلغ استان را خالی بگذارید.</p>
        ${provinces.map(p => `<fieldset class="form-grid" data-province="${esc(p)}"><legend>${esc(p)}</legend>
          ${amount("کیلوگرم اول", config?.rates[p]?.first, "data-first")}
          ${amount("هر کیلوگرم اضافه", config?.rates[p]?.extra, "data-extra")}</fieldset>`).join("")}
      </details>
      <details class="mt"><summary>وزن حمل هر قلم به گرم</summary>
        <p>وزن خالی از مقدار پیش‌فرض استفاده می‌کند. وزن پکیج از مجموع اجزای آن به دست می‌آید.</p>
        <div class="form-grid">${items.map(item => `<label class="field">${esc(item.title)} · ${esc(item.id)}
          <input type="number" min="1" max="1000000" data-weight="${esc(item.id)}" value="${esc(item.grams ?? "")}"></label>`).join("")}</div>
      </details>
      <div class="form-error" role="alert"></div><button class="btn secondary mt">ذخیره تعرفه و وزن‌ها</button>
    </form></details>`;
}

export function freightData(form, data) {
  const rates = {};
  for (const row of form.querySelectorAll("[data-province]")) {
    const first = row.querySelector("[data-first]").value;
    const extra = row.querySelector("[data-extra]").value;
    if (!first && !extra) continue;
    const province = row.dataset.province;
    if (!first || !extra) throw new Error(`هر دو مبلغ ${province} را وارد کنید.`);
    rates[province] = { first, extra };
  }
  const weights = [...form.querySelectorAll("[data-weight]")]
    .filter(input => input.value !== input.defaultValue)
    .map(input => ({ id: input.dataset.weight, grams: input.value || null }));
  return { default_grams: data.default_grams, base: { first: data.first, extra: data.extra }, rates, weights };
}
