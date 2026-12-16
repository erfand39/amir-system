import { zipSync, strToU8 } from "fflate";
import { esc, money, num } from "./format.js";
import { paymentLabels } from "./checkout.js";

const fa = new Intl.DateTimeFormat("fa-IR-u-ca-persian", {
  timeZone: "UTC", year: "numeric", month: "long", day: "numeric",
});
const month = new Intl.DateTimeFormat("fa-IR-u-ca-persian", {
  timeZone: "UTC", year: "numeric", month: "long",
});
const fields = ["payment_count", "received", "refund_count", "refunded", "net"];
const headings = ["تعداد دریافت", "دریافت", "تعداد برگشت", "بازپرداخت", "خالص دریافت"];
const periods = { day: "روزانه", week: "هفتگی", month: "ماهانه" };

export function series(daily, period) {
  const groups = new Map();
  for (const row of daily) {
    const date = new Date(row.day + "T00:00:00Z");
    let key = row.day;
    if (period === "week") {
      const saturday = new Date(date);
      saturday.setUTCDate(date.getUTCDate() - (date.getUTCDay() + 1) % 7);
      key = saturday.toISOString().slice(0, 10);
    } else if (period === "month") key = month.format(date);
    const group = groups.get(key) || { first: fa.format(date) };
    const last = fa.format(date);
    group.label = period === "month" ? key : group.first === last ? last : `${group.first} تا ${last}`;
    for (const field of fields) group[field] = (group[field] ?? 0) + row[field];
    groups.set(key, group);
  }
  return [...groups.values()];
}

export function salesReport(report, period) {
  const rows = series(report.daily, period);
  const total = field => rows.reduce((sum, row) => sum + row[field], 0);
  return `<section class="card padded mt sales-report">
    <h2>گردش پرداخت‌ها</h2>
    <div class="sales-totals">${["received", "refunded", "net"].map((field, i) =>
      `<div><span>${["دریافت", "بازپرداخت", "خالص دریافت"][i]}</span><strong>${money(total(field))}</strong></div>`).join("")}</div>
    <p class="muted small">مبنای گزارش زمان ثبت پرداخت و بازپرداخت به وقت تهران است. هفته از شنبه شروع می‌شود. فقط روزهای داخل بازه محاسبه شده‌اند.</p>
    <div class="button-row mt">${Object.entries(periods).map(([key, title]) =>
      `<a class="btn small ${key === period ? "" : "secondary"}" href="/admin?section=finance&from=${report.from}&to=${report.to}&period=${key}" ${key === period ? 'aria-current="page"' : ""}>${title}</a>`).join("")}
      <button class="btn secondary small" data-action="sales-xlsx">دریافت اکسل</button></div>
    <div class="table-scroll mt"><table class="data"><thead><tr><th>دوره</th>${headings.map(h => `<th>${h}</th>`).join("")}</tr></thead>
      <tbody>${rows.reverse().map(row => `<tr><th scope="row">${esc(row.label)}</th>${fields.map(key =>
        `<td>${key.endsWith("count") ? num(row[key]) : money(row[key])}</td>`).join("")}</tr>`).join("")}</tbody>
    </table></div></section>`;
}

// Write inline strings and numeric cells, preserving Persian labels and summable amounts.
export function workbook(report, period) {
  const record = row => fields.map(key => row[key]);
  const rows = [
    ["گردش پرداخت‌ها به تومان", report.from, report.to, periods[period]],
    ["دوره", ...headings],
    ...series(report.daily, period).map(row => [row.label, ...record(row)]),
    ["روش پرداخت", ...headings],
    ...report.items.map(row => [paymentLabels[row.method] || row.method, ...record(row)]),
  ];
  const xml = rows.map((row, i) => `<row r="${i+1}">${row.map((value, j) => {
    const ref = String.fromCharCode(65+j) + (i+1);
    return typeof value === "number" ? `<c r="${ref}"><v>${value}</v></c>` :
      `<c r="${ref}" t="inlineStr"><is><t>${esc(value)}</t></is></c>`;
  }).join("")}</row>`).join("");
  const schema = "http://schemas.openxmlformats.org";
  const sheet = schema + "/spreadsheetml/2006/main";
  const rels = schema + "/officeDocument/2006/relationships";
  const relationship = (type, target) => strToU8(`<Relationships xmlns="${schema}/package/2006/relationships"><Relationship Id="rId1" Type="${rels}/${type}" Target="${target}"/></Relationships>`);
  return zipSync({
    "[Content_Types].xml": strToU8(`<Types xmlns="${schema}/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/><Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/></Types>`),
    "_rels/.rels": relationship("officeDocument", "xl/workbook.xml"),
    "xl/workbook.xml": strToU8(`<workbook xmlns="${sheet}" xmlns:r="${rels}"><sheets><sheet name="گردش پرداخت" sheetId="1" r:id="rId1"/></sheets></workbook>`),
    "xl/_rels/workbook.xml.rels": relationship("worksheet", "worksheets/sheet1.xml"),
    "xl/worksheets/sheet1.xml": strToU8(`<worksheet xmlns="${sheet}"><sheetViews><sheetView workbookViewId="0" rightToLeft="1"/></sheetViews><cols><col min="1" max="1" width="42" customWidth="1"/><col min="2" max="6" width="21" customWidth="1"/></cols><sheetData>${xml}</sheetData></worksheet>`),
  });
}

export function downloadSales(report, period) {
  const url = URL.createObjectURL(new Blob([workbook(report, period)], { type:"application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" }));
  const link = document.createElement("a");
  link.href = url;
  link.download = `amir-${period}-${report.from}-${report.to}.xlsx`;
  link.click();
  setTimeout(() => URL.revokeObjectURL(url), 1000);
}
