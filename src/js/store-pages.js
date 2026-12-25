import { esc, stamp } from "./format.js";
import { field, head, select } from "./components.js";
import { channels, directContacts, shopPhoto, terms } from "./identity.js";
import { icon } from "./icons.js";

export function configuratorPage(boot) {
  return `${head("سیستم مناسب خودروی شما")}<div class="card padded"><span class="eyebrow">خودرو، بودجه، سبک شنیداری</span><h2 class="mt">از نیازتان شروع کنیم</h2><p class="small muted">پیشنهادها سقف بودجه را رعایت می‌کنند. سازگاری فنیِ ثبت‌نشده به‌صورت قطعی وعده داده نمی‌شود.</p><form id="configurator-form" class="fit-bar">${select("vehicle_id", "خودرو", [["", "خودرو را انتخاب کنید"], ...boot.vehicles.map((v) => [v.id, v.title])], "", true)}${select(
    "profile",
    "هدف شما",
    [
      ["oem", "ارتقای ساده"],
      ["sq", "وضوح و تفکیک"],
      ["spl", "بیس و قدرت"],
    ],
  )}${field("budget", "سقف بودجه (تومان)", "", "number", true)}<button class="btn">پیشنهاد قطعات ${icon("arrow")}</button></form></div><div id="config-results" class="section"></div>`;
}
export function contactPage(boot) {
  const s = boot.store;
  return `${head("کنار شما هستیم", "تماس با ما")}<div class="contact-layout"><section class="card contact-info"><span class="eyebrow">ارتباط مستقیم</span><h2 class="mt">پرسشی درباره انتخاب یا سفارش دارید؟</h2><p class="small">پیام شما در پنل پشتیبانی فروشگاه ثبت می‌شود.</p>${directContacts(s)}${channels(s)}${shopPhoto(s)}</section><form id="contact-form" class="card padded"><h2>ارسال پیام به پشتیبانی</h2><div class="form-grid">${field("name", "نام شما", boot.user?.name || "", "text", true)}${field("phone", "شماره همراه", boot.user?.phone || "", "tel", true)}${field("email", "ایمیل (اختیاری)", "", "email")}${select(
    "subject",
    "موضوع",
    [
      ["انتخاب محصول", "انتخاب محصول"],
      ["پیگیری سفارش", "پیگیری سفارش"],
      ["هماهنگی نصب", "هماهنگی نصب"],
      ["سایر", "سایر"],
    ],
  )}${field("message", "پیام شما", "", "textarea", true, "wide")}</div><div class="form-error"></div><button class="btn">ثبت پیام ${icon("arrow")}</button></form></div>${terms(s,"installation")}`;
}
export function warrantyPage(boot) {
  return `${head("استعلام گارانتی")}<section class="card padded"><span class="eyebrow">شرایط ثبت‌شده برای کالای شما</span><h2 class="mt">شماره سریال را بررسی کنید</h2><p class="small muted">شماره سریال درج‌شده روی کارت گارانتی فروشگاه را وارد کنید. اطلاعات شخصی خریدار نمایش داده نمی‌شود.</p><form id="warranty-form" class="coupon">${field("serial", "شماره سریال", "", "text", true)}<button class="btn">استعلام</button></form><div id="warranty-result"></div></section>${terms(boot.store,"warranty")}<section class="section card padded prose"><h2>پیش از ارسال کالا برای بررسی</h2><p>مدت و پوشش گارانتی برای هر کالا باید در صفحه همان محصول و مدارک خرید بررسی شود. درباره ایراد مشاهده‌شده و شماره سفارش، با پشتیبانی هماهنگ کنید.</p><p>شرایطی که برای محصول ثبت نشده است، به‌صورت گارانتی عمومی یا مدت فرضی نمایش داده نمی‌شود.</p><a class="text-link" href="/contact">ارتباط با پشتیبانی ${icon("arrow")}</a></section>`;
}
export async function blogPage(api, key) {
  if (key) {
    const a = await api("articles/" + encodeURIComponent(key));
    return `${head(a.title, "مجله")}<article class="card padded prose"><span class="eyebrow">${esc(a.category)} — ${stamp(a.created_at)}</span><p class="mt"><strong>${esc(a.summary)}</strong></p><p>${esc(a.body)}</p><a href="/category" class="text-link">مشاهده تجهیزات ${icon("arrow")}</a></article>`;
  }
  const articles = await api("articles");
  return `${head("مجله انتخاب و نصب")}<div class="article-grid">${articles.map((a, i) => `<article class="card article-card"><div class="article-num">${String(i + 1).padStart(2, "0")}</div><span class="eyebrow">${esc(a.category)}</span><h2 class="mt">${esc(a.title)}</h2><p>${esc(a.summary)}</p><a class="text-link" href="/article/${encodeURIComponent(a.slug)}">مطالعه راهنما ${icon("arrow")}</a></article>`).join("")}</div>`;
}
