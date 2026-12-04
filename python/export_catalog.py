"""Exports the current catalog to CSV with your own selling price per 1,000.

    VIA_HYPE_API_KEY=... python3 export_catalog.py --markup 1.5 > catalog.csv

The markup multiplies the reference `rate`. The amount actually charged by `add` is
calculated for each quantity and can differ slightly from rate × quantity / 1000.
"""
import argparse
import csv
import sys
from decimal import ROUND_CEILING, Decimal

from viahype import ViaHypeClient

COLUMNS = ["service", "category", "name", "type", "min", "max", "rate", "your_rate", "currency",
           "refill_days", "refill_lifetime", "quality"]


def your_rate(rate: str, markup: Decimal) -> str:
    return str((Decimal(rate) * markup).quantize(Decimal("0.01"), rounding=ROUND_CEILING))


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__.splitlines()[0])
    parser.add_argument("--markup", type=Decimal, default=Decimal(1), help="multiplier >= 1 (default 1)")
    markup = parser.parse_args().markup
    if markup < 1:
        parser.error("--markup must be >= 1")

    client = ViaHypeClient()
    currency = client.balance()["currency"]
    writer = csv.writer(sys.stdout, lineterminator="\n")
    writer.writerow(COLUMNS)
    for s in client.services():
        writer.writerow([s["service"], s["category"], s["name"], s["type"], s["min"], s["max"], s["rate"],
                         your_rate(s["rate"], markup), currency, s["refill_days"],
                         str(s["refill_lifetime"]).lower(), s["quality"]])


if __name__ == "__main__":
    main()
