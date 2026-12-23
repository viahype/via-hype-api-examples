"""Tests against a local stand-in for POST /api/v2. Run: python3 -m unittest -v"""
import json
import os
import random
import threading
import time
import unittest
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from unittest import mock

from export_catalog import your_rate
from viahype import UncertainOrderError, ViaHypeClient, ViaHypeError

SERVICE = {"service": 101, "name": "Instagram Followers", "type": "Default", "category": "instagram / Followers",
           "rate": "1.80", "min": 10, "max": 10000, "refill": True, "cancel": False, "contasReais": False,
           "start_time": "0-1 hour", "speed_per_day": {"min": 5000, "max": 10000}, "refill_days": 30,
           "refill_lifetime": False, "refill_guarantee": True, "quality": "advanced",
           "link_example": "https://www.instagram.com/example", "description": ""}
REQUESTS: list = []
ORDERS: set = set()


class FakeApi(BaseHTTPRequestHandler):
    def log_message(self, *args):  # keep test output quiet
        pass

    def send(self, status, data, headers=None):
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        for k, v in (headers or {}).items():
            self.send_header(k, v)
        self.end_headers()
        self.wfile.write(json.dumps(data).encode())

    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        REQUESTS.append({"path": self.path, "content_type": self.headers["Content-Type"], "body": body})
        if body.get("key") == "vh_limited":
            return self.send(429, {"error": "Rate limit exceeded"}, {"Retry-After": "60"})
        if body.get("key") != "vh_test":
            return self.send(401, {"error": "Invalid API key"})
        action, ids = body.get("action"), lambda v: str(v).split(",")
        one = lambda i: ({"charge": "0.18", "start_count": 0, "status": "Pending", "remains": 100, "currency": "USD"}
                         if i in ORDERS else {"error": "Invalid order ID"})
        if action == "services":
            return self.send(200, [SERVICE])
        if action == "balance":
            return self.send(200, {"balance": "10.00", "currency": "USD"})
        if action == "add":
            if "slow" in body["link"]:
                time.sleep(2)
            if "flaky" in body["link"]:
                return self.send(200, {"error": "Service temporarily unavailable"})
            if "gateway" in body["link"]:  # hosting platforms answer with an error object
                return self.send(504, {"error": {"code": "504", "message": "Timed out"}})
            if "cut" in body["link"]:  # the connection drops in the middle of the response
                self.send_response(200)
                self.send_header("Content-Length", "100")
                self.end_headers()
                self.wfile.write(b'{"order":')
                return None
            if body["quantity"] < SERVICE["min"]:
                return self.send(200, {"error": "Invalid link, quantity or comments"})
            if "empty" in body["link"]:
                return self.send(200, {})
            order = str(uuid.uuid4()) if "legacy" in body["link"] else random.randint(100000000, 2147483647)
            ORDERS.add(str(order))
            return self.send(200, {"order": order})
        if action == "status":
            if "orders" in body:
                return self.send(200, {i: one(i) for i in ids(body["orders"])})
            return self.send(200, one(body["order"]))
        if action == "refill":
            if "orders" in body:
                return self.send(200, [{"order": i, "refill": random.randint(100000000, 2147483647) if i in ORDERS else {"error": "Invalid order ID"}}
                                       for i in ids(body["orders"])])
            return self.send(200, {"refill": random.randint(100000000, 2147483647)} if body["order"] in ORDERS else {"error": "Invalid order ID"})
        if action == "refill_status":
            if "refills" in body:
                return self.send(200, [{"refill": i, "status": "Pending"} for i in ids(body["refills"])])
            return self.send(200, {"status": "Rejected", "reason": "Count is below the initial count"})
        return self.send(200, {"error": "Invalid action"})


class ClientTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = ThreadingHTTPServer(("127.0.0.1", 0), FakeApi)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()
        cls.base = f"http://127.0.0.1:{cls.server.server_address[1]}"
        cls.client = ViaHypeClient(key="vh_test", base_url=cls.base, timeout=0.5)

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()

    def setUp(self):
        REQUESTS.clear()

    def new_order(self):
        return self.client.add(service=101, link="https://www.instagram.com/example", quantity=100)

    def test_requires_a_key(self):
        with mock.patch.dict(os.environ, {}, clear=True):
            with self.assertRaisesRegex(ValueError, "Missing API key"):
                ViaHypeClient()

    def test_key_and_action_go_in_the_json_body(self):
        self.assertEqual(self.client.balance(), {"balance": "10.00", "currency": "USD"})
        self.assertEqual(REQUESTS, [{"path": "/api/v2", "content_type": "application/json",
                                     "body": {"key": "vh_test", "action": "balance"}}])

    def test_services_add_and_status(self):
        self.assertEqual(self.client.services(), [SERVICE])
        order = self.new_order()
        self.assertEqual(self.client.status(order)["status"], "Pending")

    def test_comments_list_is_sent_one_per_line(self):
        self.client.add(service=101, link="https://www.instagram.com/p/abc", quantity=10, comments=["Nice", "Great"])
        self.assertEqual(REQUESTS[0]["body"]["comments"], "Nice\nGreat")

    def test_business_error_on_http_200(self):
        with self.assertRaises(ViaHypeError) as ctx:
            self.client.add(service=101, link="https://www.instagram.com/example", quantity=1)
        self.assertNotIsInstance(ctx.exception, UncertainOrderError)
        self.assertEqual((str(ctx.exception), ctx.exception.http_status), ("Invalid link, quantity or comments", 200))

    def test_http_401_and_429(self):
        with self.assertRaises(ViaHypeError) as ctx:
            ViaHypeClient(key="vh_wrong", base_url=self.base).balance()
        self.assertEqual((str(ctx.exception), ctx.exception.http_status), ("Invalid API key", 401))
        with self.assertRaises(ViaHypeError) as ctx:
            ViaHypeClient(key="vh_limited", base_url=self.base).services()
        self.assertEqual((ctx.exception.http_status, ctx.exception.retry_after), (429, 60))

    def test_uncertain_add(self):
        for failure in ("slow", "flaky", "gateway", "cut", "empty"):
            with self.subTest(failure), self.assertRaises(UncertainOrderError):
                self.client.add(service=101, link=f"https://www.instagram.com/{failure}", quantity=100)
        with self.assertRaises(ViaHypeError) as ctx:
            ViaHypeClient(key="vh_test", base_url="http://127.0.0.1:9", timeout=0.5).balance()
        self.assertNotIsInstance(ctx.exception, UncertainOrderError)

    def test_batches_of_at_most_100(self):
        known = self.new_order()
        ids = [known] + [f"00000000-0000-4000-8000-{i:012d}" for i in range(249)]
        REQUESTS.clear()
        result = self.client.statuses(ids)
        self.assertEqual([len(r["body"]["orders"].split(",")) for r in REQUESTS], [100, 100, 50])
        self.assertEqual(len(result), 250)
        self.assertEqual(result[known]["status"], "Pending")
        self.assertEqual(result[ids[1]], {"error": "Invalid order ID"})
        refills = self.client.refills(ids[:120])
        self.assertEqual(len(refills), 120)
        self.assertIsInstance(refills[0]["refill"], int)
        self.assertEqual(refills[1]["refill"], {"error": "Invalid order ID"})
        self.assertEqual(len(self.client.refill_statuses(["a", "b"])), 2)
        with self.assertRaises(ValueError):
            self.client.statuses([])

    def test_numeric_and_uuid_order_ids(self):
        for name, pattern in (("numeric", r"^\d{9,10}$"), ("legacy", r"^[0-9a-f-]{36}$")):
            order = self.client.add(service=101, link=f"https://www.instagram.com/{name}", quantity=100)
            self.assertRegex(order, pattern)
            self.assertEqual(self.client.statuses([order])[order]["status"], "Pending")

    def test_refill_one_order(self):
        self.assertRegex(self.client.refill(self.new_order()), r"^\d{9,10}$")
        self.assertEqual(self.client.refill_status("x"), {"status": "Rejected", "reason": "Count is below the initial count"})


class MarkupTest(unittest.TestCase):
    def test_rounds_up_to_cents_without_float_noise(self):
        from decimal import Decimal
        self.assertEqual(your_rate("2.00", Decimal("1.1")), "2.20")
        self.assertEqual(your_rate("1.23", Decimal("1.5")), "1.85")
        self.assertEqual(your_rate("1.80", Decimal("1")), "1.80")


if __name__ == "__main__":
    unittest.main()
