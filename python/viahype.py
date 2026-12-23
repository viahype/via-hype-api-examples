"""Via Hype Reseller API v2 client for Python 3.11+ (standard library only).

Docs: https://viahype.store/developers · Spec: https://viahype.store/openapi.json
"""
from __future__ import annotations

import json
import os
from http.client import HTTPException
from typing import Any, Iterable, Optional, Union
from urllib.error import HTTPError, URLError
from urllib.request import Request, urlopen

DEFAULT_BASE_URL = "https://viahype.store"
BATCH_LIMIT = 100

__all__ = ["ViaHypeClient", "ViaHypeError", "UncertainOrderError", "DEFAULT_BASE_URL"]


class ViaHypeError(Exception):
    """Any error returned by the API or raised by the transport."""

    def __init__(self, message: str, http_status: Optional[int] = None, retry_after: Optional[int] = None):
        super().__init__(message)
        self.http_status = http_status  # 401, 429, or 200 for business errors; None for transport errors
        self.retry_after = retry_after  # seconds, set on HTTP 429


class UncertainOrderError(ViaHypeError):
    """The add request may or may not have created an order (timeout, dropped connection
    or a temporary server failure). Do not repeat add: check your dashboard or the
    status of recent orders first."""


def _chunks(ids: Iterable[Any]) -> list[list[str]]:
    items = [str(i) for i in ids]
    if not items:
        raise ValueError("Provide at least one ID")
    return [items[i:i + BATCH_LIMIT] for i in range(0, len(items), BATCH_LIMIT)]


class ViaHypeClient:
    def __init__(self, key: Optional[str] = None, base_url: Optional[str] = None, timeout: float = 20.0):
        key = key or os.environ.get("VIA_HYPE_API_KEY")
        base_url = base_url or os.environ.get("VIA_HYPE_BASE_URL") or DEFAULT_BASE_URL
        if not key:
            raise ValueError("Missing API key: pass key= or set VIA_HYPE_API_KEY")
        self._key = key
        self._url = base_url.rstrip("/") + "/api/v2"
        self._timeout = timeout

    def _call(self, action: str, **fields: Any) -> Any:
        error_type = UncertainOrderError if action == "add" else ViaHypeError
        body = json.dumps({"key": self._key, "action": action, **fields}).encode()
        request = Request(self._url, data=body, method="POST",
                          headers={"Content-Type": "application/json", "Accept": "application/json"})
        try:
            with urlopen(request, timeout=self._timeout) as response:
                status, retry_after, raw = response.status, None, response.read()
        except HTTPError as e:  # 401 and 429 still carry a JSON body
            with e:
                status, retry_after, raw = e.code, e.headers.get("Retry-After"), e.read()
        except (URLError, OSError, HTTPException) as e:  # timeouts and truncated responses included
            raise error_type(f"Request failed before a response ({e})") from e
        try:
            data = json.loads(raw)
        except ValueError as e:
            raise error_type(f"Unexpected non-JSON response (HTTP {status})", http_status=status) from e
        error = data.get("error") if isinstance(data, dict) and isinstance(data.get("error"), str) else None
        if status != 200 or error:
            message = error or f"HTTP {status}"
            wait = (int(retry_after) if str(retry_after or "").isdigit() else 60) if status == 429 else None
            # A server failure during add can happen after the order was stored.
            uncertain = action == "add" and (status >= 500 or message == "Service temporarily unavailable")
            raise (UncertainOrderError if uncertain else ViaHypeError)(message, http_status=status, retry_after=wait)
        return data

    def services(self) -> list[dict]:
        """Current catalog in the account currency. `rate` is a reference price per 1,000."""
        return self._call("services")

    def balance(self) -> dict:
        """{"balance": "12.34", "currency": "USD" | "BRL"}"""
        return self._call("balance")

    def add(self, service: int, link: str, quantity: int, comments: Union[str, list[str], None] = None) -> str:
        """Creates an order and charges the prepaid balance. Returns the order ID, always as a string.
        Never call it to check a price, and never retry it blindly after an error."""
        fields: dict[str, Any] = {"service": service, "link": link, "quantity": quantity}
        if comments is not None:
            fields["comments"] = "\n".join(comments) if isinstance(comments, list) else comments
        data = self._call("add", **fields)
        order = data.get("order") if isinstance(data, dict) else None
        if order is None:
            raise UncertainOrderError("Unexpected response without an order ID", http_status=200)
        return str(order)

    def status(self, order: str) -> dict:
        """Status of one order: charge, start_count, status, remains, currency."""
        return self._call("status", order=str(order))

    def statuses(self, orders: Iterable[str]) -> dict:
        """Status of many orders, 100 per request. Unknown IDs come back as {"error": ...} items."""
        result: dict = {}
        for batch in _chunks(orders):
            result.update(self._call("status", orders=",".join(batch)))
        return result

    def refill(self, order: str) -> str:
        """Requests a refill for one eligible order. Returns the refill ID, always as a string."""
        return str(self._call("refill", order=str(order))["refill"])

    def refills(self, orders: Iterable[str]) -> list[dict]:
        """Refills for many orders, 100 per request: [{"order", "refill": id | {"error"}}]."""
        result: list = []
        for batch in _chunks(orders):
            result.extend(self._call("refill", orders=",".join(batch)))
        return result

    def refill_status(self, refill: str) -> dict:
        """{"status": "Pending" | "In progress" | "Completed" | "Rejected", "reason": ...}"""
        return self._call("refill_status", refill=str(refill))

    def refill_statuses(self, refills: Iterable[str]) -> list[dict]:
        """Many refill statuses, 100 per request: [{"refill", "status", "reason"?}]."""
        result: list = []
        for batch in _chunks(refills):
            result.extend(self._call("refill_status", refills=",".join(batch)))
        return result
