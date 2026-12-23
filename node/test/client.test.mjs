import { test, before, after } from "node:test";
import assert from "node:assert/strict";
import { ViaHypeClient, ViaHypeError, UncertainOrderError } from "../viahype.mjs";
import { startFakeApi, SERVICE } from "./fake-api.mjs";

let api, client;
before(async () => { api = await startFakeApi(); client = new ViaHypeClient({ key: "vh_test", baseUrl: api.baseUrl, timeoutMs: 500 }); });
after(() => api.close());

test("requires a key", () => {
  const saved = process.env.VIA_HYPE_API_KEY;
  delete process.env.VIA_HYPE_API_KEY;
  try { assert.throws(() => new ViaHypeClient(), /Missing API key/); }
  finally { if (saved !== undefined) process.env.VIA_HYPE_API_KEY = saved; }
});

test("sends key and action as JSON in the body, never in the URL", async () => {
  api.requests.length = 0;
  assert.deepEqual(await client.balance(), { balance: "10.00", currency: "USD" });
  const [r] = api.requests;
  assert.equal(r.url, "/api/v2");
  assert.equal(r.contentType, "application/json");
  assert.deepEqual(r.body, { key: "vh_test", action: "balance" });
});

test("services, add and status", async () => {
  assert.deepEqual(await client.services(), [SERVICE]);
  const order = await client.add({ service: 101, link: "https://www.instagram.com/example", quantity: 100 });
  assert.match(order, /^\d{9,10}$/);
  assert.equal((await client.status(order)).status, "Pending");
});

test("numeric and UUID order IDs are returned as strings and accepted back", async () => {
  for (const [name, format] of [["numeric", /^\d{9,10}$/], ["legacy", /^[0-9a-f-]{36}$/]]) {
    const order = await client.add({ service: 101, link: `https://www.instagram.com/${name}`, quantity: 100 });
    assert.match(order, format);
    assert.equal((await client.statuses([order]))[order].status, "Pending");
  }
});

test("comments given as an array are sent one per line", async () => {
  api.requests.length = 0;
  await client.add({ service: 101, link: "https://www.instagram.com/p/abc", quantity: 10, comments: ["Nice", "Great"] });
  assert.equal(api.requests[0].body.comments, "Nice\nGreat");
});

test("business errors on HTTP 200 become ViaHypeError", async () => {
  await assert.rejects(client.add({ service: 101, link: "https://www.instagram.com/example", quantity: 1 }),
    (e) => e instanceof ViaHypeError && !(e instanceof UncertainOrderError) && e.message === "Invalid link, quantity or comments" && e.httpStatus === 200);
});

test("HTTP 401 and 429 keep the status and Retry-After", async () => {
  const bad = new ViaHypeClient({ key: "vh_wrong", baseUrl: api.baseUrl });
  await assert.rejects(bad.balance(), (e) => e.httpStatus === 401 && e.message === "Invalid API key");
  const limited = new ViaHypeClient({ key: "vh_limited", baseUrl: api.baseUrl });
  await assert.rejects(limited.services(), (e) => e.httpStatus === 429 && e.retryAfter === 60);
});

test("an add that times out or fails temporarily is reported as uncertain", async () => {
  for (const failure of ["slow", "flaky", "gateway", "cut", "empty"]) {
    await assert.rejects(client.add({ service: 101, link: `https://www.instagram.com/${failure}`, quantity: 100 }), UncertainOrderError, failure);
  }
  // The same failure outside add is an ordinary error.
  const unreachable = new ViaHypeClient({ key: "vh_test", baseUrl: "http://127.0.0.1:9", timeoutMs: 500 });
  await assert.rejects(unreachable.balance(), (e) => e instanceof ViaHypeError && !(e instanceof UncertainOrderError));
});

test("batches are split into requests of at most 100 IDs and merged", async () => {
  const known = await client.add({ service: 101, link: "https://www.instagram.com/example", quantity: 100 });
  const ids = [known, ...Array.from({ length: 249 }, (_, i) => `00000000-0000-4000-8000-${String(i).padStart(12, "0")}`)];
  api.requests.length = 0;
  const result = await client.statuses(ids);
  assert.deepEqual(api.requests.map((r) => r.body.orders.split(",").length), [100, 100, 50]);
  assert.equal(Object.keys(result).length, 250);
  assert.equal(result[known].status, "Pending");
  assert.deepEqual(result[ids[1]], { error: "Invalid order ID" });

  const refills = await client.refills(ids.slice(0, 120));
  assert.equal(refills.length, 120);
  assert.equal(typeof refills[0].refill, "number");
  assert.deepEqual(refills[1].refill, { error: "Invalid order ID" });
  assert.equal((await client.refillStatuses(["a", "b"])).length, 2);
  await assert.rejects(client.statuses([]), /at least one ID/);
});

test("refill and refill status for one order", async () => {
  const order = await client.add({ service: 101, link: "https://www.instagram.com/example", quantity: 100 });
  assert.match(await client.refill(order), /^\d{9,10}$/);
  assert.deepEqual(await client.refillStatus("x"), { status: "Rejected", reason: "Count is below the initial count" });
});
