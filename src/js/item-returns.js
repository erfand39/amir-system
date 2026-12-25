import { esc, num, money, stamp } from "./format.js";
import { field, select } from "./components.js";

export function adminItemReturns(order, owner, commandId) {
  if (order.status !== "delivered" && !(order.status === "refunded" && order.item_returns.length)) return "";
  const orderId = esc(order.id);
  const cases = order.item_returns.map((item) => {
    const hidden = `<input type="hidden" name="return_id" value="${esc(item.id)}">`;
    const formStart = `<form data-id="${orderId}" class="mt"`;
    const formEnd = '<div class="form-error" role="alert"></div>';
    return `<article class="order-action"><h4>${esc(item.title)} · ${num(item.quantity)} عدد</h4><p class="small">${esc(item.reason)}</p>
      ${item.item_condition ? `<p class="small">دریافت ${stamp(item.received_at, true)} · ${item.item_condition === "sellable" ? "قابل فروش" : "معیوب"}</p>` :
        `${formStart} data-item-return="receive">${hidden}${select("condition", "وضعیت کالا", [["sellable", "سالم و قابل فروش"], ["damaged", "معیوب"]])}${formEnd}<button class="btn secondary">ثبت دریافت کالا</button></form>`}
      ${item.refund_payment_id ? `<p class="small">بازپرداخت ${money(item.refund_amount)} · <bdi>${esc(item.refund_reference)}</bdi></p>` :
        owner && order.refund_balance > 0 && item.received_at ? `${formStart} data-item-return="refund">${hidden}${field("amount", "مبلغ واقعی بازپرداخت (تومان)", "", "number", true)}${field("reference", "مرجع بازپرداخت", "", "text", true)}<label class="check"><input type="checkbox" name="confirmed" required>مبلغ پس از لحاظ تخفیف واریز شد</label>${formEnd}<button class="btn secondary">ثبت سند بازپرداخت</button></form>` : ""}
    </article>`;
  }).join("");
  const items = order.items.map((item) => {
    const returned = order.item_returns.filter((row) => row.order_item_id === item.id).reduce((sum, row) => sum + Number(row.quantity), 0);
    return [item.id, item.title + " · " + num(item.qty - returned) + " قابل ثبت", item.qty > returned];
  }).filter(([, , available]) => available);
  return `<section class="mt"><h3>مرجوعی اقلام</h3>${cases}
    ${items.length ? `<details class="order-action"><summary>ثبت مرجوعی قلم</summary><form data-id="${orderId}" data-item-return="create"><input type="hidden" name="return_id" value="${commandId()}">${select("item_id", "قلم سفارش", items, "", true)}${field("quantity", "تعداد مرجوعی", 1, "number", true)}${field("reason", "علت مرجوعی", "", "text", true)}<div class="form-error" role="alert"></div><button class="btn secondary">ثبت مرجوعی</button></form></details>` : ""}
  </section>`;
}
