import { esc } from "./format.js";
import { field, select } from "./components.js";
import { guideLinks } from "./guides.js";
import { paymentChoices } from "./checkout.js";

export function provinceField(boot, value) {
  return select("province", "استان", [["", "انتخاب استان"], ...boot.provinces.map(p => [p,p])], value, true);
}

export function addressBook(boot, user) {
  const entries = user.addresses.map(a => `<article class="review">
    <strong>${esc(a.name)}</strong>
    <p>${esc(a.province)}، ${esc(a.city)}، ${esc(a.address)}</p>
    <p class="small">${esc(a.phone)} — ${esc(a.postal_code)}</p>
    ${a.province_needs_review ? `<form data-address-province="${esc(a.id)}">
      <p class="notice">برای استفاده از این آدرس، استان را مشخص کنید.</p>
      <label class="field">استان<select name="province" required>
        <option value="">انتخاب استان</option>
        ${boot.provinces.map(p => `<option value="${esc(p)}">${esc(p)}</option>`).join("")}
      </select></label>
      <div class="form-error" role="alert"></div>
      <button class="btn small">ذخیره استان</button>
    </form>` : ""}
    <button class="btn secondary small" data-delete-address="${esc(a.id)}">حذف آدرس</button>
  </article>`).join("");
  return `<div class="card padded"><h2>آدرس‌های من</h2>
    ${entries || '<p class="small muted">هنوز آدرسی ذخیره نشده است.</p>'}
  </div><form id="address-form" class="card padded mt"><h3>افزودن آدرس</h3><div class="form-grid">${field("name", "نام تحویل‌گیرنده", user.user.name, "text", true)}
    ${field("phone", "شماره همراه", user.user.phone, "tel", true)}
    ${provinceField(boot)}
    ${field("city", "شهر", "", "text", true)}
    ${field("address", "آدرس کامل", "", "textarea", true, "wide")}
    ${field("postal_code", "کد پستی", "", "text", true)}</div><div class="form-error" role="alert"></div><button class="btn">ذخیره آدرس</button></form>`;
}

export function deliveryForm(boot, quote, deliveryAddresses, deliveryDraft) {
  const shipping = quote.shipping;
  const regional = shipping?.mode === "kerman";
  const carriers = regional ? Object.entries(shipping.choices) : [];
  return `<form id="checkout-form" data-regional="${regional}" data-city="${esc(shipping?.city || "")}" data-carrier="${esc(shipping?.carrier || "")}" data-total="${quote.total_amount}" data-province="${esc(quote.shipping?.province || deliveryDraft.province || "")}" class="card padded"><h2>اطلاعات تحویل</h2>
    ${deliveryAddresses.length ? select("saved_address", "انتخاب از آدرس‌های شما", [["", "آدرس جدید"], ...deliveryAddresses.map((a) => [a.id, a.name + " — " + a.city + "، " + a.address + (a.province_needs_review ? " (انتخاب استان)" : "")])], deliveryDraft.saved_address) : ""}<div class="form-grid">
    ${field("customer_name", "نام و نام خانوادگی تحویل‌گیرنده", deliveryDraft.customer_name ?? boot.user?.name ?? "", "text", true)}
    ${field("mobile", "شماره همراه", deliveryDraft.mobile ?? boot.user?.phone ?? "", "tel", true)}
    ${provinceField(boot, quote.shipping?.province || deliveryDraft.province)}
    ${field("city", "شهر", deliveryDraft.city ?? "", "text", true)}
    ${carriers.length ? select("carrier", "روش ارسال", [["", "انتخاب روش ارسال"], ...carriers], shipping.carrier, true) : ""}
    ${regional && carriers.length && !shipping.choices.local && !shipping.choices.post ? '<p class="small muted">تعرفه پست این مقصد هنوز تعیین نشده است.</p>' : ""}
    ${field("address", "آدرس کامل", deliveryDraft.address ?? "", "textarea", true, "wide")}
    ${field("postal_code", "کد پستی ۱۰ رقمی", deliveryDraft.postal_code ?? "", "text", true)}</div>
    ${!boot.user ? '<p class="small muted">برای پیگیری از دستگاه دیگر، <a href="/login" class="text-link">وارد حساب شوید</a> یا بعد از خرید در همین مرورگر حساب بسازید. در خرید مهمان، شماره پیگیری را نگه دارید.</p>' : ""}<aside class="checkout-help"><strong>پیش از ثبت سفارش</strong>
    ${guideLinks("", true)}</aside>
    ${paymentChoices(quote, deliveryDraft.payment_method)}</form>`;
}

export function fillSavedAddress(form, address, user, previousProvince) {
  const source = address || { name: user?.name, phone: user?.phone };
  const values = {
    customer_name: source.name, mobile: source.phone, city: source.city,
    address: source.address, postal_code: source.postal_code,
    province: address ? (address.province_needs_review ? "" : address.province) : previousProvince,
  };
  for (const [field, value] of Object.entries(values)) form.elements[field].value = value || "";
  return Boolean(address && !form.elements.province.value);
}
