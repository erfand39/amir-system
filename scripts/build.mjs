import { build, transform } from "esbuild";
import { createHash } from "node:crypto";
import { existsSync, readFileSync, writeFileSync } from "node:fs";

const check = process.argv.includes("--check");
const read = (path) => readFileSync(path, "utf8");
const hash = (text) => createHash("sha256").update(text).digest("hex").slice(0, 8);
const version = read("VERSION.txt").match(/^Version (\d+\.\d+\.\d+)$/m)?.[1];
if (!version) throw new Error("Missing release number in VERSION.txt");

// Keep the spreadsheet writer off the public storefront's critical path.
const reports = (await build({
  entryPoints: ["src/js/reports.js"], bundle:true, format:"esm", minify:true, write:false,
})).outputFiles[0].text;
const reportPath = `/assets/reports.${version}.${hash(reports)}.min.js`;

const bundle = await build({
  plugins: [{
    name: "admin-reports",
    setup(builder) {
      builder.onResolve({ filter: /^\.\/reports\.js$/ }, () => ({ path:reportPath, external:true }));
    },
  }],
  entryPoints: ["src/js/app.js"],
  bundle: true,
  format: "esm",
  minify: true,
  write: false,
});
const js = bundle.outputFiles[0].text;
const css = (await transform(["style", "polish", "interface"].map(name => read(`src/css/${name}.css`)).join("\n"),
  { loader: "css", minify: true })).code;
const app = `/assets/app.${version}.${hash(js)}.min.js`;
const style = `/assets/style.${version}.${hash(css)}.min.css`;

function replaceOne(text, pattern, value) {
  if (text.match(pattern)?.length !== 1) throw new Error(`Expected one reference to ${pattern}`);
  return text.replace(pattern, value);
}

function updateAssets(path) {
  const text = replaceOne(read(path), /\/assets\/app\.[\d.]+\.[a-f0-9]+\.min\.js/g, app);
  return replaceOne(text, /\/assets\/style\.[\d.]+\.[a-f0-9]+\.min\.css/g, style);
}

const html = updateAssets("public/index.html");
const sw = replaceOne(updateAssets("public/sw.js"), /"amir-shell-v[^"]+"/g,
  `"amir-shell-v${version}-${hash(js)}-${hash(css)}"`);

for (const [path, text] of [
  ["public" + app, js],
  ["public" + reportPath, reports],
  ...["public/404.html", "public/offline.html"].map(path => [
    path, replaceOne(read(path), /\/assets\/style(?:\.[\d.]+\.[a-f0-9]+\.min)?\.css/g, style),
  ]),
  ["public" + style, css],
  ["public/index.html", html],
  ["public/sw.js", sw],
]) {
  if (existsSync(path) && read(path) === text) continue;
  if (check) throw new Error(`Stale or missing ${path}. Run npm run build.`);
  writeFileSync(path, text);
  console.log("Updated", path);
}
