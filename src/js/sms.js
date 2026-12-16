import { field } from "./components.js";
import { esc, num } from "./format.js";

const flows = {
  register: ["ساخت حساب کاربری", "تأیید شماره و ثبت‌نام", "/register"],
  login: ["ورود با پیامک", "تأیید و ورود", "/login?mode=sms"],
  reset: ["بازیابی رمز عبور", "ذخیره رمز و ورود", "/login?mode=reset"],
};

export function smsForm(purpose, phone = "") {
  const [title, submit, restart] = flows[purpose];
  const target = `<input type="hidden" name="purpose" value="${purpose}">`;
  const error = '<div class="form-error" role="alert"></div>';
  const fields = phone ? `
    <p role="status">کد شش‌رقمی به <bdi dir="ltr">${esc(phone)}</bdi> ارسال شد و ۳ دقیقه اعتبار دارد.
      <a class="text-link" href="${restart}">ویرایش شماره</a></p>
    <form id="sms-confirm" method="post">
      ${target}<input type="hidden" name="phone" value="${esc(phone)}">
      <div class="field"><label for="sms-code">کد تأیید</label>
        <input id="sms-code" name="code" dir="ltr" inputmode="numeric" autocomplete="one-time-code" minlength="6" maxlength="6" required>
      </div>
      ${purpose === "register" ? field("name", "نام و نام خانوادگی", "", "text", true) : ""}
      ${purpose !== "login" ? field("password", "رمز جدید (حداقل ۱۰ نویسه)", "", "password", true) : ""}
      ${error}<button class="btn block">${submit}</button>
    </form>
    <form id="sms-resend" class="mt" method="post">
      ${target}<input type="hidden" name="phone" value="${esc(phone)}">
      ${error}<button class="btn secondary block" disabled>ارسال دوباره کد</button>
    </form>` : `
    <p>${purpose === "register" ? "برای تأیید شماره همراه، کد پیامکی بگیرید." : "شماره همراه حساب مشتری خود را وارد کنید."}</p>
    <form id="sms-request" method="post">
      ${target}${field("phone", "شماره همراه", "", "tel", true)}
      ${error}<button class="btn block">دریافت کد</button>
    </form>`;
  return `<section class="card form-card sms-card"><span class="eyebrow">امیر سیستم</span>
    <h1 class="mt">${title}</h1>${fields}
    <p class="mt"><a class="text-link" href="/login">ورود با رمز عبور</a></p></section>`;
}

export function startResendTimer(button, seconds) {
  const deadline = Date.now() + seconds * 1000;
  function tick() {
    if (!button.isConnected) return;
    const left = Math.ceil((deadline - Date.now()) / 1000);
    button.disabled = left > 0;
    if (left > 0) button.dataset.countdown = "1";
    else delete button.dataset.countdown;
    button.textContent = left > 0 ? `ارسال دوباره تا ${num(left)} ثانیه دیگر` : "ارسال دوباره کد";
    if (left > 0) setTimeout(tick, 1000);
  }
  tick();
}
