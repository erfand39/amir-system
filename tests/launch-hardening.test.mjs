import test from "node:test";
import assert from "node:assert/strict";
import { createClient } from "../src/js/api-client.js";
import { profilePage, guestRecoveryForm } from "../src/js/account-pages.js";
import { provinceField, addressBook, fillSavedAddress, deliveryForm } from "../src/js/addresses.js";
import { adminItemReturns } from "../src/js/item-returns.js";

test("parallel writes share one lazy bootstrap, browsing does not create a session", async (t) => {
  let boot = { csrf: null };
  const api = createClient(() => boot, value => { boot = value; });
  const calls = [];
  t.mock.method(globalThis, "fetch", async (url, options) => {
    calls.push([url, options.headers["X-CSRF-Token"]]);
    const data = url === "/api/bootstrap" ? { csrf: "test-only", checkout_scope: "new" } : {};
    return Response.json({ status: "success", data });
  });
  await api("products");
  await Promise.all(["cart/quote", "contact"].map(path => api(path, { method: "POST", body: {} })));
  assert.equal(boot.checkout_scope, "new");
  assert.deepEqual(calls, [
    ["/api/products", undefined], ["/api/bootstrap", undefined],
    ["/api/cart/quote", "test-only"], ["/api/contact", "test-only"],
  ]);
});

test("manager enrollment takes precedence over the default orders page", async () => {
  const user = { role: "manager", name: "Manager" };
  const html = await profilePage({
    boot: { user, mfa_required: true },
    api: async path => path === "auth/profile" ? { user } : { ready: true, enabled: false },
  });
  assert.match(html, /id="factor-form" data-action="begin"/);
  assert.match(provinceField({ provinces: ["کرمان"] }, "کرمان"), /value="کرمان" selected/);
});

test("settled item refunds still allow warehouse receipt without another payment", () => {
  const html = adminItemReturns({
    id: "order", status: "refunded", refund_balance: 0, items: [],
    item_returns: [{ id: "case", title: "Test", quantity: 1 }],
  }, true, () => "fixture");
  assert.match(html, /data-item-return="receive"/);
  assert.doesNotMatch(html, /data-item-return="refund"/);
});

test("a free-text province cannot silently inherit the previous shipping fee", () => {
  const boot = { provinces: ["کرمان", "تهران"], user: { name: "Customer" } };
  const legacy = { id: "old", name: "Customer", province: "ناشناخته", province_needs_review: true };
  const fields = ["customer_name", "mobile", "city", "postal_code", "province", "address"];
  const form = { elements: Object.fromEntries(fields.map(key => [key, {}])) };
  assert.equal(fillSavedAddress(form, legacy, boot.user, "تهران"), true);
  assert.equal(form.elements.province.value, "");
  assert.match(addressBook(boot, { user: boot.user, addresses: [legacy] }), /data-address-province="old"/);
  const quote = { total_amount: 1000, payment: { cod: true }, shipping: { province: "کرمان" } };
  assert.match(deliveryForm(boot, quote, [legacy], {}), /data-province="کرمان"/);
});

test("guest recovery prompt only appears for a previous cookie and an old receipt", () => {
  const id = "ord-" + "a".repeat(32);
  assert.equal(guestRecoveryForm({}, id), "");
  assert.equal(guestRecoveryForm({ previous_session: true, user: {} }, id), "");
  assert.equal(guestRecoveryForm({ previous_session: true }, "ord-k" + "b".repeat(32)), "");
  assert.match(guestRecoveryForm({ previous_session: true }, id), /restore-guest-form/);
});
