// Exports the current catalog to CSV with your own selling price per 1,000.
//
//   VIA_HYPE_API_KEY=... node export-catalog.mjs --markup 1.5 > catalog.csv
//
// The markup multiplies the reference `rate`. The amount actually charged by `add` is
// calculated for each quantity and can differ slightly from rate × quantity / 1000.
import { ViaHypeClient } from "./viahype.mjs";

const i = process.argv.indexOf("--markup");
const markup = i > 0 ? Number(process.argv[i + 1]) : 1;
if (!(markup >= 1)) {
  console.error("--markup must be a number >= 1");
  process.exit(2);
}

const csv = (v) => (/[",\n]/.test(String(v)) ? `"${String(v).replaceAll('"', '""')}"` : String(v ?? ""));
const client = new ViaHypeClient();
const [{ currency }, services] = await Promise.all([client.balance(), client.services()]);

const columns = ["service", "category", "name", "type", "min", "max", "rate", "your_rate", "currency", "refill_days", "refill_lifetime", "quality"];
console.log(columns.join(","));
for (const s of services) {
  // toFixed(6) drops float noise (2.00 × 1.1 = 2.2000000000000002) before rounding up to cents.
  const yourRate = (Math.ceil(Number((Number(s.rate) * markup * 100).toFixed(6))) / 100).toFixed(2);
  console.log([s.service, s.category, s.name, s.type, s.min, s.max, s.rate, yourRate, currency, s.refill_days, s.refill_lifetime, s.quality].map(csv).join(","));
}
