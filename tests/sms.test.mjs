import test from "node:test";
import assert from "node:assert/strict";
import { smsForm, startResendTimer } from "../src/js/sms.js";
import { maintenanceInfo } from "../src/js/checkout.js";

test("request only asks for the phone, even on registration", () => {
  for (const flow of ["login", "reset", "register"]) {
    const html = smsForm(flow);
    assert.match(html, /id="sms-request"/);
    assert.match(html, /name="phone" type="tel"/);
    assert.doesNotMatch(html, /name="password"|name="code"/);
  }
});

test("verification asks for the right fields and escapes the previous entry", () => {
  const login = smsForm("login", '0912"><img>');
  assert.doesNotMatch(login, /<img>|name="password"/);
  assert.match(login, /autocomplete="one-time-code"/);
  assert.match(login, /id="sms-resend"/);
  const reset = smsForm("reset", "09111110003");
  assert.match(reset, /name="password"/);
  assert.doesNotMatch(reset, /name="name"/);
  const register = smsForm("register", "09111110003");
  assert.match(register, /name="name"/);
  assert.match(register, /autocomplete="new-password"/);
});

test("resend is enabled when the timer expires", () => {
  const button = { isConnected: true, disabled: true, dataset: { countdown: "1" } };
  startResendTimer(button, 0);
  assert.equal(button.disabled, false);
  assert.equal(button.dataset.countdown, undefined);
});

test("admin sees SMS backlog only when enabled", () => {
  const sms = { waiting: 5, failed: 3 };
  assert.doesNotMatch(maintenanceInfo({ sms }), /پیامک/);
  sms.orders = true;
  assert.match(maintenanceInfo({ sms }), /در انتظار ۵ · ناموفق ۳/);
});
