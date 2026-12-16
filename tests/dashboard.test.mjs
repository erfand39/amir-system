import test from "node:test";
import assert from "node:assert/strict";
import { adminNav, dashboard, sectionsFor } from "../src/js/dashboard.js";

const counts = {
  orders: 8, products: 25, paid_amount: 90000, low_stock: 3, new_messages: 1,
  pending_reviews: 0, ready_to_pack: 0, transfer_review: 2, unknown_payments: 1,
  payment_review: 0, shipping_exceptions: 0, returns_expected: 0,
};

test("desktop links and mobile picker reflect the same role and selection", () => {
  const owner = adminNav(sectionsFor("admin"), "settings");
  assert.match(owner, /section=settings" class="active"/);
  assert.match(owner, /value="settings" selected/);
  assert.equal((owner.match(/<option /g) || []).length, 20);
  const manager = adminNav(sectionsFor("manager"), "orders");
  assert.doesNotMatch(manager, /(section=|value=")(settings|finance|users|warranties|services|coupons)/);
  assert.match(manager, /value="orders" selected/);
});

test("nonempty queues lead to matching order filters and appear first", () => {
  const html = dashboard(counts, { role: "manager", name: "A & B" }, true);
  assert.match(html, /A &amp; B/);
  assert.match(html, /متوقف/);
  assert.doesNotMatch(html, /section=settings|section=finance/);
  assert.match(html, /section=orders&amp;status=transfer_review/);
  assert.ok(html.indexOf("status=unknown_payments") < html.indexOf("status=ready_to_pack"));
  assert.equal((html.match(/section=orders&amp;status=/g) || []).length, 6);
});
