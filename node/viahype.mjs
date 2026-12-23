// Via Hype Reseller API v2 client for Node.js 20+ (no dependencies).
// Docs: https://viahype.store/developers · Spec: https://viahype.store/openapi.json

export const DEFAULT_BASE_URL = "https://viahype.store";
const BATCH_LIMIT = 100;

/** Any error returned by the API or raised by the transport. */
export class ViaHypeError extends Error {
  constructor(message, { httpStatus = null, retryAfter = null, cause } = {}) {
    super(message, cause ? { cause } : undefined);
    this.name = "ViaHypeError";
    this.httpStatus = httpStatus; // 401, 429, or 200 for business errors; null for transport errors
    this.retryAfter = retryAfter; // seconds, set on HTTP 429
  }
}

/**
 * The add request may or may not have created an order (timeout, dropped connection
 * or a temporary server failure). Do not repeat add: check your dashboard or the
 * status of recent orders first.
 */
export class UncertainOrderError extends ViaHypeError {
  constructor(message, options) {
    super(message, options);
    this.name = "UncertainOrderError";
  }
}

const chunks = (ids) => {
  const list = [...ids].map(String);
  if (!list.length) throw new TypeError("Provide at least one ID");
  const out = [];
  for (let i = 0; i < list.length; i += BATCH_LIMIT) out.push(list.slice(i, i + BATCH_LIMIT));
  return out;
};

export class ViaHypeClient {
  #key; #url; #timeoutMs; #fetch;

  constructor({ key = process.env.VIA_HYPE_API_KEY, baseUrl = process.env.VIA_HYPE_BASE_URL || DEFAULT_BASE_URL, timeoutMs = 20000, fetch = globalThis.fetch } = {}) {
    if (!key) throw new TypeError("Missing API key: pass { key } or set VIA_HYPE_API_KEY");
    this.#key = key;
    this.#url = new URL("/api/v2", baseUrl).href;
    this.#timeoutMs = timeoutMs;
    this.#fetch = fetch;
  }

  async #call(action, fields = {}) {
    let response;
    try {
      response = await this.#fetch(this.#url, {
        method: "POST",
        headers: { "Content-Type": "application/json", Accept: "application/json" },
        body: JSON.stringify({ key: this.#key, action, ...fields }),
        signal: AbortSignal.timeout(this.#timeoutMs),
      });
    } catch (cause) {
      const ErrorType = action === "add" ? UncertainOrderError : ViaHypeError;
      throw new ErrorType(`Request failed before a response (${cause?.name ?? "error"})`, { cause });
    }
    let data;
    try { data = await response.json(); } catch (cause) {
      const ErrorType = action === "add" ? UncertainOrderError : ViaHypeError;
      throw new ErrorType(`Unexpected non-JSON response (HTTP ${response.status})`, { httpStatus: response.status, cause });
    }
    const error = data && !Array.isArray(data) && typeof data.error === "string" ? data.error : null;
    if (!response.ok || error) {
      const retryAfter = response.status === 429 ? Number(response.headers.get("retry-after")) || 60 : null;
      const message = error ?? `HTTP ${response.status}`;
      // A server failure during add can happen after the order was stored.
      const uncertain = action === "add" && (response.status >= 500 || message === "Service temporarily unavailable");
      const ErrorType = uncertain ? UncertainOrderError : ViaHypeError;
      throw new ErrorType(message, { httpStatus: response.status, retryAfter });
    }
    return data;
  }

  /** Current catalog in the account currency. `rate` is a reference price per 1,000. */
  services() { return this.#call("services"); }

  /** { balance: "12.34", currency: "USD" | "BRL" } */
  balance() { return this.#call("balance"); }

  /**
   * Creates an order and charges the prepaid balance. Returns the order ID, always as a string.
   * Never call it to check a price, and never retry it blindly after an error.
   */
  async add({ service, link, quantity, comments }) {
    const fields = { service, link, quantity };
    if (comments !== undefined) fields.comments = Array.isArray(comments) ? comments.join("\n") : comments;
    const order = (await this.#call("add", fields))?.order ?? null;
    if (order === null) throw new UncertainOrderError("Unexpected response without an order ID", { httpStatus: 200 });
    return String(order);
  }

  /** Status of one order: { charge, start_count, status, remains, currency }. */
  status(order) { return this.#call("status", { order: String(order) }); }

  /** Status of many orders, 100 per request. Unknown IDs come back as { error } items. */
  async statuses(orders) {
    const result = {};
    for (const batch of chunks(orders)) Object.assign(result, await this.#call("status", { orders: batch.join(",") }));
    return result;
  }

  /** Requests a refill for one eligible order. Returns the refill ID, always as a string. */
  async refill(order) {
    const refill = (await this.#call("refill", { order: String(order) }))?.refill ?? null;
    if (refill === null) throw new ViaHypeError("Unexpected response without a refill ID", { httpStatus: 200 });
    return String(refill);
  }

  /** Refills for many orders, 100 per request: [{ order, refill: id | { error } }]. */
  async refills(orders) {
    const result = [];
    for (const batch of chunks(orders)) result.push(...await this.#call("refill", { orders: batch.join(",") }));
    return result;
  }

  /** { status: "Pending" | "In progress" | "Completed" | "Rejected", reason } */
  refillStatus(refill) { return this.#call("refill_status", { refill: String(refill) }); }

  /** Many refill statuses, 100 per request: [{ refill, status, reason? }]. */
  async refillStatuses(refills) {
    const result = [];
    for (const batch of chunks(refills)) result.push(...await this.#call("refill_status", { refills: batch.join(",") }));
    return result;
  }
}
