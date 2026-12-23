import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync, existsSync } from "node:fs";
import { preferences, readList } from "../src/js/preferences.js";
import { productMedia, imageURL } from "../src/js/components.js";

test("cart reads use the latest value when browser storage is full", (t) => {
  const previous = Object.getOwnPropertyDescriptor(globalThis, "localStorage");
  const blocked = () => { throw new Error("Storage unavailable"); };
  const storage = { getItem: () => '["old"]', setItem: blocked, removeItem: blocked };
  Object.defineProperty(globalThis, "localStorage", { configurable: true, value: storage });
  t.after(() => {
    if (previous) Object.defineProperty(globalThis, "localStorage", previous);
    else delete globalThis.localStorage;
  });
  preferences.setItem("cart", '["new"]');
  assert.deepEqual(readList("cart"), ["new"]);
  preferences.removeItem("cart");
  assert.deepEqual(readList("cart"), []);
  storage.getItem = blocked;
  assert.deepEqual(readList("other"), []);
  preferences.setItem("cart", "invalid");
  assert.deepEqual(readList("cart"), []);
});

test("product images have a fallback, escaped alt text and support merchant images", () => {
  assert.equal(imageURL(null), "/images/placeholder.svg");
  assert.match(productMedia(null, 'A & "B"'), /alt="A &amp; &quot;B&quot;"/);
  assert.ok(existsSync("public" + imageURL(null)));
  const src = "/images/products/new-item.webp";
  assert.equal(imageURL(src), src);
  assert.ok(productMedia(src, "New").includes(`src="${src}"`));
  assert.match(productMedia("https://shop.test/x?a=1&b=2", "New"), /a=1&amp;b=2/);
});

test("all service worker install assets are present", () => {
  const worker = readFileSync("public/sw.js", "utf8");
  const paths = worker.match(/const ASSETS = \[([\s\S]*?)\];/)[1].matchAll(/"([^"]+)"/g);
  const assets = [...paths].map(match => match[1]);
  assert.ok(assets.includes("/offline.html"));
  for (const path of assets) assert.ok(existsSync("public" + path), path);
});
