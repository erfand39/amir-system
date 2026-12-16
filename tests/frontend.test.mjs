import test from "node:test";
import assert from "node:assert/strict";
import { readFileSync, existsSync } from "node:fs";
import { preferences, readList } from "../src/js/preferences.js";
import { productMedia, imageURL } from "../src/js/components.js";
import { imageVariants } from "../src/js/media-map.js";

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

test("product images have a fallback, escaped alt text and valid variants", () => {
  assert.equal(imageURL(null), "/images/placeholder.svg");
  assert.match(productMedia(null, 'A & "B"'), /alt="A &amp; &quot;B&quot;"/);
  for (const [original, sizes] of Object.entries(imageVariants)) {
    for (const url of [original, ...Object.values(sizes)]) {
      assert.ok(existsSync("public" + url), url);
    }
  }
});

test("all service worker install assets are present", () => {
  const worker = readFileSync("public/sw.js", "utf8");
  const paths = worker.match(/const ASSETS = \[([\s\S]*?)\];/)[1].matchAll(/"([^"]+)"/g);
  const assets = [...paths].map(match => match[1]);
  assert.ok(assets.includes("/offline.html"));
  for (const path of assets) assert.ok(existsSync("public" + path), path);
});
