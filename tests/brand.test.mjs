import test from "node:test";
import assert from "node:assert/strict";
import { aboutShop, brandMark, channels, directContacts, identitySettings, terms } from "../src/js/identity.js";
import { maintenanceInfo } from "../src/js/checkout.js";

test("unconfigured store uses the existing mark and omits empty channels", () => {
  assert.match(brandMark({}), /<svg/);
  assert.doesNotMatch(brandMark({}), /<img/);
  assert.equal(channels({}), "");
  assert.equal(directContacts({}), "");
  assert.equal(terms({}, "warranty"), "");
  assert.doesNotMatch(aboutShop({name:"Test"}), /href="https:|<img/);
});
test("maps prefer the selected address, contact routes display only when supplied", () => {
  const store = { instagram:"store.test", whatsapp:"989121234567", latitude:35.25, longitude:51.15 };
  const html = channels(store);
  assert.match(html, /35.25%2C51.15/);
  assert.match(html, /wa.me\/989121234567/);
  assert.match(html, /instagram.com\/store.test/);
  assert.doesNotMatch(html, /اینماد/);
  assert.doesNotMatch(channels({ ...store,map_url:"https://neshan.org/maps/123" }), /google.com/);
});
test("settings, terms and store profile escape entered text", () => {
  const s = {name:"Name", about:"<test>", installation_terms:"<test>", brand_logo:"/images/brand.png", shop_photo:"/images/photo.webp"};
  assert.doesNotMatch(aboutShop(s), /<test>/);
  assert.match(aboutShop(s), /shop-photo/);
  assert.match(aboutShop(s), /data-shop-logo/);
  assert.doesNotMatch(identitySettings(s), /<test>/);
});
test("health includes the backup and monitoring dates", () => {
  const html = maintenanceInfo({operations:{configured:true,backup_recent:true,monitor_ok:false}});
  assert.match(html,/۳۰ ساعت اخیر/);
  assert.match(html,/نیازمند بررسی/);
});
