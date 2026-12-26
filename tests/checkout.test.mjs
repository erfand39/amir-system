import test from "node:test";
import assert from "node:assert/strict";
import { paymentChoices, shippingSettings, summary } from "../src/js/checkout.js";
import { money } from "../src/js/format.js";

const quote = {
  items: [{ qty: 2, title: "A & B", line_total: 2000000 }],
  payment: { cod: true, transfer: false, online: true },
  subtotal: 2000000, coupon_amount: 0, shipping_amount: 35000,
  shipping: { remaining: 1000000 }, total_amount: 2035000,
};

test("quote controls available methods and preserves only a valid selection", () => {
  const html = paymentChoices(quote, "cod");
  assert.match(html, /value="cod" required checked/);
  assert.doesNotMatch(html, /value="transfer"/);
  assert.match(paymentChoices(quote, "transfer"), /value="online" required checked/);
});

test("unsupported cart explains the limit and offers contact instead of checkout", () => {
  const blocked = { ...quote, payment: { cod: false }, cod_max_total: 2000000 };
  assert.match(paymentChoices(blocked), /type="submit" disabled/);
  const cart = summary(blocked, true);
  assert.ok(cart.includes(money(blocked.cod_max_total)));
  assert.match(cart, /href="\/contact"/);
  assert.doesNotMatch(cart, /step=delivery/);
});

test("review displays escaped lines and the actual shipping calculation", () => {
  assert.ok(summary(quote, true).includes(money(1000000)));
  const html = summary({ ...quote, shipping: { remaining: 0 }, shipping_amount: 0, total_amount: 2000000 }, false);
  assert.match(html, /A &amp; B/);
  assert.match(html, /رایگان/);
  assert.doesNotMatch(html, /خرید بیشتر/);
});

test("existing stores retain threshold shipping and have no COD cap", () => {
  const settings = shippingSettings({ shipping_fee: 10, free_shipping_from: 100 });
  assert.match(settings, /value="threshold" selected/);
  assert.match(settings, /name="cod_max_total" type="number" value="0"/);
});

test("a paused checkout has a specific notice instead of a payment error", () => {
  const html = summary({ ...quote, checkout_paused: true, payment: { online: false, cod: false, transfer: false } }, true);
  assert.match(html, /موقتاً متوقف/);
  assert.doesNotMatch(html, /step=delivery|روش پرداختی در دسترس نیست/);
});

import { launchSummary, paymentFollowup, maintenanceInfo } from "../src/js/checkout.js";

test("launch summary distinguishes paused orders from missing configuration", () => {
  const health = {integrity_ok:true, pending_payment_reviews:0, unknown_payments:0,
    deployment_checks:[{id:"orders_open",status:"warn"},{id:"backup",status:"pass"}]};
  assert.match(launchSummary(health), /بررسی‌های خودکار انجام شد/);
  health.deployment_checks.push({id:"remote_backup",status:"warn",label:"ارسال بکاپ"});
  assert.match(launchSummary(health), /ارسال بکاپ/);
  assert.match(maintenanceInfo({maintenance_cron:true,maintenance_fallback:true}), /زمان‌بند را بررسی کنید/);
});

test("payment return hints never override server-side confirmation", () => {
  const order = {payment_method:"online",payment_status:"unpaid"};
  assert.match(paymentFollowup(order, "?payment=check"), /استعلام/);
  assert.equal(paymentFollowup(order, "?payment=verified"), "");
  assert.equal(paymentFollowup({...order, payment_status:"paid"}, "?payment=check"), "");
});

test("Kerman checkout distinguishes freight collect from local free delivery", () => {
  const q = { ...quote, shipping_amount: 0, shipping: {mode:"kerman", pending:true}, payment:{} };
  assert.match(summary(q,true), /step=delivery/);
  assert.doesNotMatch(summary({...q,checkout_paused:true},true), /step=delivery/);
  assert.match(paymentChoices(q), /disabled/);
  q.shipping = {mode:"kerman", carrier:"mahex", collect:true, label:"ماهکس (پس‌کرایه)"};
  assert.match(summary(q,false), /ماهکس.*پس‌کرایه، پرداخت به شرکت حمل/);
  assert.doesNotMatch(paymentChoices(q,"cod"), /value="cod"/);
  assert.match(paymentChoices(q), /پرداخت غیرحضوری هنوز فعال نیست/);
});
