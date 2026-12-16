const esc = (s) =>
  String(s ?? "").replace(
    /[&<>"']/g,
    (c) =>
      ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" })[
        c
      ],
  );
const num = (n) => new Intl.NumberFormat("fa-IR").format(Number(n) || 0),
  money = (n) => `${num(n)} تومان`,
  stamp = (s, withTime = false) => {
    if (!s) return "—";
    const date = new Date(s.replace(" ", "T") + "Z");
    if (Number.isNaN(date.getTime())) return s;
    return new Intl.DateTimeFormat("fa-IR", {
      timeZone: "Asia/Tehran", dateStyle: "medium",
      ...(withTime ? { timeStyle: "short" } : {}),
    }).format(date);
  };

export { esc, num, money, stamp };
