import test from "node:test";
import assert from "node:assert/strict";
import { factorPanel, freightEditor, freightData } from "../src/js/admin-tools.js";
import { summary } from "../src/js/checkout.js";
import { money } from "../src/js/format.js";

test("Enrollment prompts never show previous recovery codes", () => {
  assert.doesNotMatch(factorPanel({ ready: false }), /factor-form/);
  assert.match(factorPanel({ ready: true }), /data-action="begin"/);
  assert.match(factorPanel({ ready: true, secret: "ABCDEFGHIJKLMNOP" }), /data-action="confirm"/);
  const state = { enabled: true, remaining: 8, ready: true };
  assert.match(factorPanel({ ...state, codes: ["fixture"] }), /<pre dir="ltr">fixture/);
  assert.doesNotMatch(factorPanel(state), /fixture|<pre/);
});

test("Missing province does not show a free shipment or enable checkout", () => {
  const shipping = { mode: "weight", needs_province: true, province: "", grams: 1450, kg: 2 };
  const quote = { shipping, subtotal: 10000, total_amount: 10000, payment: { cod: true } };
  const html = summary(quote, true, ["تهران"]);
  assert.match(html, /name="destination"/);
  assert.doesNotMatch(html, /رایگان|summary-total|step=delivery/);
  const selected = summary({ ...quote, shipping: { ...shipping, needs_province: false, province: "تهران" },
    shipping_amount: 2300, total_amount: 12300 }, true, ["تهران"]);
  assert.match(selected, /value="تهران" selected/);
  assert.ok(selected.includes(money(2300)) && selected.includes("step=delivery"));
});

test("Shipping editor escapes labels, handles existing installs, and sends only weight changes", () => {
  assert.match(freightEditor({ migration_required: true }), /10_shipping.sql/);
  const editor = freightEditor({ config: null, provinces: ["قم"], items: [{ id: "A", title: "<item>" }] });
  assert.ok(editor.includes("&lt;item&gt;") && !editor.includes("<item>"));
  const inputs = ["", "123", "0"].map((value, i) => ({ value, defaultValue: i === 1 ? "123" : "20", dataset: { weight: String(i) } }));
  const province = { dataset: { province: "قم" }, querySelector: () => ({ value: "0" }) };
  const form = { querySelectorAll: selector => selector === "[data-weight]" ? inputs : [province] };
  const data = freightData(form, { first: "5", extra: "0", default_grams: "500" });
  assert.deepEqual(data.rates["قم"], { first: "0", extra: "0" });
  assert.deepEqual(data.weights, [{ id: "0", grams: null }, { id: "2", grams: "0" }]);
});
