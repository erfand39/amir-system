import { esc } from "./format.js";
import { icon } from "./icons.js";
import { field } from "./components.js";

export function brandMark(s) {
  return `<span class="brand-mark">${icon("pulse")}${s.brand_logo ?
    `<img data-shop-logo alt="" width="46" height="46" referrerpolicy="no-referrer" src="${esc(s.brand_logo)}">` : ""}</span>`;
}

function external(url, label) {
  return `<a href="${esc(url)}" target="_blank" rel="noopener noreferrer">${label} ${icon("arrow")}</a>`;
}

function trustSeal(value) {
  if (!value) return "";
  let url;
  try { url = new URL(value); } catch { return ""; }
  if (url.origin !== "https://trustseal.enamad.ir" || url.username || url.password) return "";
  const id = url.searchParams.get("id");
  const code = url.searchParams.get("Code");
  if (!id || !/^[0-9]+$/.test(id)) return "";
  if (!code || !/^[a-zA-Z0-9_-]+$/.test(code)) return external(url.href, "استعلام اینماد");
  const query = esc(new URLSearchParams({ id, Code: code }).toString());
  return `<a class="trust-seal" href="https://trustseal.enamad.ir/?${query}" target="_blank" rel="noopener" referrerpolicy="origin">
    <span>استعلام اینماد</span>
    <img referrerpolicy="origin" src="https://trustseal.enamad.ir/logo.aspx?${query}" code="${code}" alt="استعلام اینماد" loading="eager" fetchpriority="low" width="100" height="110">
  </a>`;
}

export function channels(s) {
  const map = s.map_url || (s.latitude != null && s.longitude != null
    ? "https://www.google.com/maps/search/?api=1&query=" + encodeURIComponent(s.latitude + "," + s.longitude) : "");
  const links = [
    s.whatsapp && external("https://wa.me/" + s.whatsapp, "واتساپ"),
    s.instagram && external("https://www.instagram.com/" + s.instagram + "/", "اینستاگرام"),
    map && external(map, "مسیریابی"),
    trustSeal(s.enamad_url),
  ].filter(Boolean);
  return links.length ? `<nav class="store-channels" aria-label="راه‌های ارتباطی و استعلام">${links.join("")}</nav>` : "";
}

export function directContacts(s) {
  const items = [
    ["تلفن", s.phone && `<a dir="ltr" href="tel:${esc(s.phone)}">${esc(s.phone)}</a>`],
    ["ایمیل", s.email && `<a dir="ltr" href="mailto:${esc(s.email)}">${esc(s.email)}</a>`],
    ["نشانی فروشگاه", esc(s.address)], ["ساعت پاسخ‌گویی", esc(s.hours)],
  ].filter(([,v]) => v);
  return items.length ? `<dl class="shop-contacts">${items.map(([k,v]) => `<div><dt>${k}</dt><dd>${v}</dd></div>`).join("")}</dl>` : "";
}

export function shopPhoto(s) {
  return s.shop_photo ? `<img class="shop-photo" referrerpolicy="no-referrer" src="${esc(s.shop_photo)}" alt="نمای فروشگاه ${esc(s.name)}">` : "";
}

export function terms(s, type) {
  const installation = type === "installation";
  const text = installation ? s.installation_terms : s.warranty_terms;
  return text ? `<section id="${type}" class="shop-terms card padded mt"><h2>${installation ? "شرایط نصب" : "شرایط گارانتی فروشگاه"}</h2><p>${esc(text)}</p></section>` : "";
}

export function aboutShop(s) {
  return `<article class="shop-story card ${s.shop_photo ? "has-photo" : ""}">
    <div class="padded"><div class="brand">${brandMark(s)}<div><b>${esc(s.name)}</b><small>سیستم صوتی خودرو</small></div></div>
      ${s.tagline ? `<h2>${esc(s.tagline)}</h2>` : ""}
      <p>${esc(s.about)}</p><div class="button-row"><a class="btn" href="/contact">ارتباط با فروشگاه</a>
      <a class="text-link" href="/warranty">استعلام گارانتی</a></div>
      ${channels(s)}
    </div>${shopPhoto(s)}
  </article>${terms(s,"installation")}`;
}

export function identitySettings(s) {
  const fields = [
    ["brand_logo","نشانی لوگو","/images/store/logo.png"],
    ["shop_photo","نشانی عکس واقعی فروشگاه","/images/store/shop.webp"],
    ["whatsapp","شماره واتساپ با کد کشور","+98…"],
    ["instagram","شناسه اینستاگرام","@…"],
    ["map_url","لینک نقشه (اختیاری)","https://maps.app.goo.gl/…"],
    ["enamad_url","لینک استعلام اینماد","https://trustseal.enamad.ir/?id=…"],
  ];
  return `<fieldset class="shop-identity"><legend>هویت و ارتباط با مشتری</legend>
    <p>برای تصویر، لینک HTTPS یا مسیر فایل موجود در پوشهٔ تصاویر را وارد کنید. موارد خالی نمایش داده نمی‌شوند و بدون لوگو، نشان موج صدا فعال می‌ماند.</p>
    <div class="form-grid">${fields.map(([k,label,hint]) => `<div class="field">
      <label for="f-${k}">${label}</label><input id="f-${k}" dir="ltr" name="${k}" placeholder="${hint}" value="${esc(s[k])}"></div>`).join("")}
    <p class="small muted wide">لینک نقشه بر مختصات اولویت دارد. فقط لینک استعلام اختصاصی فروشگاه را ثبت کنید. روی سایت لینک استعلام نمایش داده می‌شود.</p>
    ${field("installation_terms","شرایط، محدوده و هماهنگی نصب",s.installation_terms,"textarea",false,"wide")}
    ${field("warranty_terms","پوشش و روند پیگیری گارانتی",s.warranty_terms,"textarea",false,"wide")}</div>
  </fieldset>`;
}
