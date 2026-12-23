import { esc } from "./format.js";
import { icon } from "./icons.js";

function head(title, subtitle = "فروشگاه امیر سیستم", extra = "", heading = "h1") {
  return `<div class="page-head"><div><div class="crumbs"><a href="/">خانه</a><span>/</span><span>${esc(subtitle)}</span></div><${heading}>${esc(title)}</${heading}></div>${extra}</div>`;
}
function empty(title, message, href = "/category", label = "مشاهده محصولات") {
  return `<div class="empty">${icon("box")}<h2>${esc(title)}</h2><p>${esc(message)}</p>${href ? `<a class="btn" href="${href}">${esc(label)} ${icon("arrow")}</a>` : ""}</div>`;
}
function field(
  name,
  label,
  value = "",
  type = "text",
  required = false,
  extra = "",
) {
  return `<div class="field ${extra}"><label for="f-${esc(name)}">${esc(label)}${required ? " *" : ""}</label>${type === "textarea" ? `<textarea id="f-${esc(name)}" name="${esc(name)}" ${required ? "required" : ""}>${esc(value)}</textarea>` : `<input id="f-${esc(name)}" name="${esc(name)}" type="${type}" value="${esc(value)}" ${required ? "required" : ""} ${type === "password" ? 'minlength="10" maxlength="200" autocomplete="new-password"' : ""}>`}</div>`;
}
function select(name, label, options, value = "", required = false) {
  return `<div class="field"><label for="f-${name}">${label}</label><select name="${name}" id="f-${name}" ${required ? "required" : ""}>${options.map(([v, l]) => `<option value="${esc(v)}" ${String(v) === String(value) ? "selected" : ""}>${esc(l)}</option>`).join("")}</select></div>`;
}
function imageURL(src) {
  return src || "/images/placeholder.svg";
}
function productMedia(src, alt) {
  return `<img src="${esc(imageURL(src))}" width="600" height="600" loading="lazy" decoding="async" alt="${esc(alt)}">`;
}

export { head, empty, field, select, imageURL, productMedia };
