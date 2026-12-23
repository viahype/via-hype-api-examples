// Local stand-in for POST /api/v2, following the documented contract closely enough to test the client.
// Keys: "vh_test" works, "vh_limited" gets HTTP 429, anything else gets HTTP 401.
// add: a link containing "slow" answers after 2 s; "flaky" returns "Service temporarily unavailable";
// "gateway" returns HTTP 504 with an error object, as hosting platforms do; "cut" drops the connection mid-response;
// "empty" answers without an order ID; "legacy" creates an order whose ID is a UUID string instead of a number.
import { createServer } from "node:http";
import { randomInt, randomUUID } from "node:crypto";

export const SERVICE = {
  service: 101, name: "Instagram Followers", type: "Default", category: "instagram / Followers",
  rate: "1.80", min: 10, max: 10000, refill: true, cancel: false, contasReais: false,
  start_time: "0-1 hour", speed_per_day: { min: 5000, max: 10000 }, refill_days: 30,
  refill_lifetime: false, refill_guarantee: true, quality: "advanced",
  link_example: "https://www.instagram.com/example", description: "",
};

export async function startFakeApi() {
  const requests = [];
  const orders = new Set();
  const server = createServer(async (req, res) => {
    let raw = "";
    for await (const part of req) raw += part;
    const body = JSON.parse(raw || "{}");
    requests.push({ url: req.url, contentType: req.headers["content-type"], body });
    const send = (status, data, headers = {}) => { res.writeHead(status, { "Content-Type": "application/json", ...headers }); res.end(JSON.stringify(data)); };
    if (req.method !== "POST" || req.url !== "/api/v2") return send(404, { error: "Not found" });
    if (body.key === "vh_limited") return send(429, { error: "Rate limit exceeded" }, { "Retry-After": "60" });
    if (body.key !== "vh_test") return send(401, { error: "Invalid API key" });
    const ids = (v) => String(v).split(",");
    switch (body.action) {
      case "services": return send(200, [SERVICE]);
      case "balance": return send(200, { balance: "10.00", currency: "USD" });
      case "add": {
        if (String(body.link).includes("slow")) await new Promise((r) => setTimeout(r, 2000));
        if (String(body.link).includes("flaky")) return send(200, { error: "Service temporarily unavailable" });
        if (String(body.link).includes("gateway")) return send(504, { error: { code: "504", message: "Timed out" } });
        if (String(body.link).includes("cut")) { res.writeHead(200, { "Content-Length": "100" }); res.write('{"order":'); return setTimeout(() => res.destroy(), 20); }
        if (body.runs !== undefined) return send(200, { error: "Drip-feed is not available" });
        if (!(body.quantity >= SERVICE.min)) return send(200, { error: "Invalid link, quantity or comments" });
        if (String(body.link).includes("empty")) return send(200, {});
        const id = String(body.link).includes("legacy") ? randomUUID() : randomInt(100000000, 2147483647); orders.add(String(id));
        return send(200, { order: id });
      }
      case "status": {
        const one = (id) => (orders.has(id) ? { charge: "0.18", start_count: 0, status: "Pending", remains: 100, currency: "USD" } : { error: "Invalid order ID" });
        if (body.orders !== undefined) return send(200, Object.fromEntries(ids(body.orders).map((id) => [id, one(id)])));
        const r = one(body.order);
        return send(200, r);
      }
      case "refill": {
        if (body.orders !== undefined) return send(200, ids(body.orders).map((order) => ({ order, refill: orders.has(order) ? randomInt(100000000, 2147483647) : { error: "Invalid order ID" } })));
        return send(200, orders.has(body.order) ? { refill: randomInt(100000000, 2147483647) } : { error: "Invalid order ID" });
      }
      case "refill_status": {
        if (body.refills !== undefined) return send(200, ids(body.refills).map((refill) => ({ refill, status: "Pending" })));
        return send(200, { status: "Rejected", reason: "Count is below the initial count" });
      }
      case "cancel": return send(200, { error: "Cancellation is not available through the API. Contact support for refill requests." });
      default: return send(200, { error: "Invalid action" });
    }
  });
  await new Promise((r) => server.listen(0, "127.0.0.1", r));
  return {
    baseUrl: `http://127.0.0.1:${server.address().port}`,
    requests,
    close: () => new Promise((r) => { server.closeAllConnections(); server.close(r); }),
  };
}
