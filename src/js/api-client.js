export function createClient(readBoot, writeBoot) {
  let sessionRequest;
  async function api(path, options = {}) {
    const method = options.method || "GET";
    if (method !== "GET" && !readBoot()?.csrf) {
      sessionRequest ??= api("bootstrap").finally(() => { sessionRequest = null; });
      writeBoot(await sessionRequest);
    }
    let response;
    try {
      response = await fetch("/api/" + path, {
        method,
        credentials: "same-origin",
        ...(typeof AbortSignal !== "undefined" && AbortSignal.timeout && (method === "GET" || path === "orders" || path === "orders/recover")
          ? { signal: AbortSignal.timeout(25000) } : {}),
        headers: {
          Accept: "application/json",
          ...(method === "GET"
            ? {}
            : {
                "Content-Type": "application/json",
                "X-CSRF-Token": readBoot()?.csrf || "",
              }),
          ...(options.key ? { "Idempotency-Key": options.key } : {}),
        },
        ...(options.body !== undefined
          ? { body: JSON.stringify(options.body) }
          : {}),
      });
    } catch {
      throw Object.assign(
        new Error("ارتباط برقرار نشد. اتصال اینترنت را بررسی کنید."),
        { network: true },
      );
    }
    const r = await response.json().catch(() => null);
    if (!response.ok || !r || r.status !== "success") {
      if (response.status === 419 && path !== "bootstrap") {
        writeBoot(await api("bootstrap"));
      }
      throw Object.assign(
        new Error(r?.message || "پاسخ معتبر از فروشگاه دریافت نشد."),
        { status: response.status, requestId: r?.request_id },
      );
    }
    if (r.data?.csrf && readBoot()) readBoot().csrf = r.data.csrf;
    return r.data;
  }
  return api;
}
