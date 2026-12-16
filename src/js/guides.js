import { esc } from "./format.js";

export const guides = {
  delivery: "ارسال و تحویل",
  returns: "لغو و مرجوعی",
  terms: "شرایط خرید",
  privacy: "حریم خصوصی",
  faq: "پرسش‌های متداول",
};

const questions = [
  ["هزینهٔ ارسال را کجا ببینم؟", "بعد از افزودن اقلام، هزینهٔ ارسال را در خلاصه سبد ببینید. قبل از ثبت، مبلغ نهایی را دوباره بررسی کنید."],
  ["چطور سفارش مهمان را پیگیری کنم؟", "پیوند صفحهٔ سفارش را ذخیره و با همان مرورگر باز کنید. برای پیگیری از دستگاه دیگر، در همان مرورگر حساب بسازید یا وارد شوید."],
  ["چطور کد رهگیری مرسوله را بگیرم؟", "پس از ثبت اطلاعات ارسال، نام شرکت حمل و کد رهگیری در صفحهٔ سفارش نمایش داده می‌شود."],
  ["اگر نتیجهٔ پرداخت مشخص نباشد چه کنم؟", "وضعیت سفارش را به‌روز کنید. اگر مبلغ از حساب کم شده و تأیید نشده است، پیش از پرداخت دوباره با شماره سفارش به پشتیبانی پیام بدهید."],
];

export function guideLinks(selected = "", checkout = false) {
  return `<nav class="guide-links" aria-label="راهنمای خرید">${Object.entries(guides)
    .filter(([key]) => !checkout || key !== "faq")
    .map(([key, label]) => `<a href="/${key}" ${checkout ? 'target="_blank" rel="noopener"' : ""} ${selected === key ? 'aria-current="page"' : ""}>${label}</a>`).join("")}</nav>`;
}

export function guidePage(key, page, store) {
  const faq = key === "faq" ? questions.map(([q, a]) =>
    `<details><summary>${q}</summary><p>${a}</p></details>`).join("") : "";
  return `<div class="guide-page">
    <article class="card padded"><a href="/" class="eyebrow">${esc(store.name)}</a>
      <h1>${esc(page.title)}</h1><p>${esc(page.intro)}</p>${faq}
      ${page.body ? `<section class="guide-body">${esc(page.body)}</section>` : key !== "faq"
        ? '<p class="notice">برای اطلاع از جزئیات این بخش، پیش از ثبت سفارش با فروشگاه تماس بگیرید.</p>' : ""}
      <div class="button-row mt"><a class="btn" href="/contact">ارتباط با پشتیبانی</a>
      ${store.phone ? `<a class="text-link" dir="ltr" href="tel:${esc(store.phone)}">${esc(store.phone)}</a>` : ""}</div>
    </article><aside class="card padded"><h2>راهنمای خرید</h2>${guideLinks(key)}</aside>
  </div>`;
}

export function contentSettings(data) {
  const hints = {
    delivery: "مناطق تحت پوشش، زمان تحویل و شیوه ارسال",
    returns: "مهلت، شرایط پذیرش، هزینهٔ برگشت و روند بازپرداخت",
    terms: "شرایط پرداخت، لغو و خدمات نصب",
    privacy: "مدت نگهداری اطلاعات، اشتراک‌گذاری و راه تماس",
    faq: "توضیحات تکمیلی برای پرسش‌های پرتکرار",
  };
  return `<form class="card padded mt" id="content-form">
    <h2>اطلاعیه‌ها و صفحات راهنما</h2><p class="muted">متن ذخیره‌شده فوراً منتشر می‌شود. برای حذف اطلاعیه، کادرش را خالی کنید.</p>
    <div class="form-grid">${["home", "cart"].map(key => `<div class="field">
      <label for="banner_${key}">بنر ${key === "home" ? "صفحه اصلی" : "سبد خرید"}</label>
      <input maxlength="160" name="banner_${key}" id="banner_${key}" value="${esc(data["banner_" + key])}"></div>`).join("")}</div>
    ${Object.entries(guides).map(([key, title]) => `<details><summary>${title} · ${data["guide_" + key] ? "تکمیل شده" : "بدون متن اختصاصی"}</summary>
      <div class="field"><label for="guide_${key}">${hints[key]}</label>
      <textarea rows="5" maxlength="4000" id="guide_${key}" name="guide_${key}">${esc(data["guide_" + key])}</textarea></div>
      <a class="text-link" href="/${key}" target="_blank" rel="noopener">مشاهده صفحه منتشرشده</a></details>`).join("")}
    <div class="form-error" role="alert"></div><button class="btn mt">انتشار متن‌ها</button></form>`;
}

export function announcement(text) {
  return text ? `<div class="store-banner"><strong>اطلاعیه فروشگاه</strong>${esc(text)}</div>` : "";
}
