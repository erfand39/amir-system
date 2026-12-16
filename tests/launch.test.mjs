import assert from "node:assert/strict";
import test from "node:test";
import { unzipSync, strFromU8 } from "fflate";
import { guideLinks, guidePage, contentSettings, announcement } from "../src/js/guides.js";
import { series, workbook, salesReport } from "../src/js/reports.js";

const report = {
  from:"2026-03-20", to:"2026-03-22",
  daily:["2026-03-20","2026-03-21","2026-03-22"].map((day,i) => ({
    day, received:i*500, refunded:i===2 ? 150 : 0, net:i*500-(i===2 ? 150 : 0), payment_count:i, refund_count:i===2 ? 1 : 0,
  })),
  items:[{method:"cod", received:1500, refunded:150, net:1350, payment_count:3, refund_count:1}],
};

test("Saturday starts the week and Persian new year starts a month", () => {
  for (const period of ["week","month"]) {
    const rows = series(report.daily,period);
    assert.equal(rows.length,2);
    assert.equal(rows[1].net,1350);
    assert.equal(rows[1].payment_count,3);
  }
  assert.equal(series(report.daily,"day").length,3);
  assert.match(salesReport(report,"week"), /sales-xlsx/);
});
test("real Excel archive contains RTL worksheet and numeric net amount", () => {
  const files = unzipSync(workbook(report,"week"));
  assert.ok(files["xl/workbook.xml"]);
  const xml = strFromU8(files["xl/worksheets/sheet1.xml"]);
  assert.match(xml,/rightToLeft="1"/);
  assert.match(xml,/<c r="F4"><v>1350<\/v>/);
  assert.match(xml,/پرداخت در محل/);
});
test("shop copy is plain text, checkout keeps the form open", () => {
  const bad = '</textarea><img src="x">';
  assert.doesNotMatch(contentSettings({ guide_delivery:bad }), /<img/);
  assert.doesNotMatch(guidePage("delivery",{title:"",intro:"",body:bad},{}), /<img/);
  assert.doesNotMatch(announcement(bad), /<img/);
  assert.equal(announcement(""), "");
  assert.equal((guideLinks("",true).match(/target="_blank"/g) || []).length,4);
  assert.match(guidePage("faq",{title:"",intro:""},{}), /<summary>/);
});
