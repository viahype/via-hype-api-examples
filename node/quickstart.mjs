// Quickstart: balance, a filtered look at the catalog and, only when asked, one order.
//
//   VIA_HYPE_API_KEY=... node quickstart.mjs                       # read-only
//   VIA_HYPE_API_KEY=... node quickstart.mjs instagram             # filter by category text
//   VIA_HYPE_API_KEY=... node quickstart.mjs --order 123 https://www.instagram.com/yourprofile 100
//
// --order creates a real order and charges your balance.
import { ViaHypeClient, UncertainOrderError, ViaHypeError } from "./viahype.mjs";

const client = new ViaHypeClient();
const args = process.argv.slice(2);

try {
  const { balance, currency } = await client.balance();
  console.log(`Balance: ${balance} ${currency}`);

  if (args[0] === "--order") {
    const [, service, link, quantity] = args;
    if (!service || !link || !quantity) throw new TypeError("Usage: --order <service> <link> <quantity>");
    const order = await client.add({ service: Number(service), link, quantity: Number(quantity) });
    console.log(`Order created: ${order}`);
    console.log(await client.status(order));
  } else {
    const filter = (args[0] ?? "").toLowerCase();
    const services = (await client.services()).filter((s) => s.category.toLowerCase().includes(filter));
    console.log(`${services.length} services${filter ? ` matching "${filter}"` : ""}:`);
    for (const s of services.slice(0, 15)) {
      const refill = s.refill_lifetime ? "lifetime refill" : s.refill_days ? `${s.refill_days}-day refill` : "no refill";
      console.log(`  #${s.service}  ${s.name}  ·  ${s.rate} ${currency}/1000  ·  ${s.min}-${s.max}  ·  ${refill}`);
    }
  }
} catch (error) {
  if (error instanceof UncertainOrderError) {
    console.error(`The order may have been created: ${error.message}. Check your dashboard before trying again.`);
  } else if (error instanceof ViaHypeError && error.retryAfter) {
    console.error(`Rate limited: wait ${error.retryAfter} seconds.`);
  } else {
    console.error(error.message);
  }
  process.exitCode = 1;
}
