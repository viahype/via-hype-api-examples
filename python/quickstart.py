"""Quickstart: balance, a filtered look at the catalog and, only when asked, one order.

    VIA_HYPE_API_KEY=... python3 quickstart.py                      # read-only
    VIA_HYPE_API_KEY=... python3 quickstart.py instagram            # filter by category text
    VIA_HYPE_API_KEY=... python3 quickstart.py --order 123 https://www.instagram.com/yourprofile 100

--order creates a real order and charges your balance.
"""
import sys

from viahype import UncertainOrderError, ViaHypeClient, ViaHypeError


def main(args: list) -> int:
    client = ViaHypeClient()
    try:
        account = client.balance()
        currency = account["currency"]
        print(f"Balance: {account['balance']} {currency}")

        if args[:1] == ["--order"]:
            if len(args) != 4:
                print("Usage: --order <service> <link> <quantity>", file=sys.stderr)
                return 2
            order = client.add(service=int(args[1]), link=args[2], quantity=int(args[3]))
            print(f"Order created: {order}")
            print(client.status(order))
            return 0

        text = args[0].lower() if args else ""
        services = [s for s in client.services() if text in s["category"].lower()]
        print(f"{len(services)} services" + (f' matching "{text}"' if text else "") + ":")
        for s in services[:15]:
            refill = ("lifetime refill" if s["refill_lifetime"]
                      else f"{s['refill_days']}-day refill" if s["refill_days"] else "no refill")
            print(f"  #{s['service']}  {s['name']}  ·  {s['rate']} {currency}/1000  ·  {s['min']}-{s['max']}  ·  {refill}")
        return 0
    except UncertainOrderError as e:
        print(f"The order may have been created: {e}. Check your dashboard before trying again.", file=sys.stderr)
    except ViaHypeError as e:
        print(f"Rate limited: wait {e.retry_after} seconds." if e.retry_after else str(e), file=sys.stderr)
    return 1


if __name__ == "__main__":
    sys.exit(main(sys.argv[1:]))
