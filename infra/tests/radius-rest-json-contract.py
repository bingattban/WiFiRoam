#!/usr/bin/env python3
"""Static RADIUS REST JSON boundary contract (actual FreeRADIUS qualification separate)."""
import json
from pathlib import Path
import re
import unittest

ROOT = Path(__file__).resolve().parents[2]
AUTH = {
    "username": "User-Name", "password": "User-Password",
    "nas_id": "NAS-Identifier", "nas_src_ip": "Packet-Src-IP-Address",
    "acct_session_id": "Acct-Session-Id", "calling_station_id": "Calling-Station-Id",
}
ACCT_TEXT = {
    "username": "User-Name", "nas_id": "NAS-Identifier",
    "nas_src_ip": "Packet-Src-IP-Address", "acct_session_id": "Acct-Session-Id",
    "status_type": "Acct-Status-Type", "class_token": "Class",
    "terminate_cause": "Acct-Terminate-Cause",
}
ACCT_UINT = {
    "in_octets": "Acct-Input-Octets", "in_gigawords": "Acct-Input-Gigawords",
    "out_octets": "Acct-Output-Octets", "out_gigawords": "Acct-Output-Gigawords",
    "session_time": "Acct-Session-Time",
}

# Wire timing differs from cumulative counters: the date needs integer
# conversion and a missing delay must remain empty, not become measured zero.
ACCT_WIRE_UINT = {
    "event_timestamp_epoch": "%{%{integer:Event-Timestamp}:-0}",
    "acct_delay_time": "%{Acct-Delay-Time}",
}


class RadiusRestContract(unittest.TestCase):
    def test_all_custom_data_expansions_have_safe_types(self):
        for path in ("infra/freeradius/mods-enabled/rest",
                     "infra/freeradius/prod/mods-enabled/rest",
                     "infra/poc-radius-07-9/freeradius_conf/radiusd.conf"):
            with self.subTest(path=path):
                text = (ROOT / path).read_text()
                data = [json.loads(body) for body in re.findall(r"data = '([^'\n]+)'", text)]
                self.assertEqual(len(data), 2)
                auth, acct = data
                for fields, contract in ((auth, AUTH), (acct, ACCT_TEXT)):
                    for key, attribute in contract.items():
                        if key in fields:
                            self.assertEqual(fields[key], "%{jsonquote:%{" + attribute + "}}")
                for key, attribute in ACCT_UINT.items():
                    if key in acct:
                        self.assertEqual(acct[key], "%{%{" + attribute + "}:-0}")
                for key, expansion in ACCT_WIRE_UINT.items():
                    if key in acct:
                        self.assertEqual(acct[key], expansion)
                if "freeradius/" in path:
                    self.assertEqual(auth.get("auth_method"), "PAP")
                    policy = ROOT / path.replace("mods-enabled/rest", "sites-enabled/wifi-roam")
                    for attribute in ("CHAP-Password", "CHAP-Challenge", "MS-CHAP-Response",
                                      "MS-CHAP2-Response", "MS-CHAP-Challenge", "EAP-Message",
                                      "User-Password"):
                        self.assertIn("&" + attribute, policy.read_text())
                self.assertFalse(set(auth) - set(AUTH) - {"auth_method"})
                self.assertFalse(set(acct) - set(ACCT_TEXT) - set(ACCT_UINT) - set(ACCT_WIRE_UINT))
                self.assertTrue({"nas_id", "username", "password", "acct_session_id"} <= set(auth))
                self.assertTrue({"nas_id", "acct_session_id", "status_type", "in_octets",
                                 "in_gigawords", "out_octets", "out_gigawords"} <= set(acct))
                if "freeradius/" in path:
                    self.assertTrue({"calling_station_id", "nas_src_ip"} <= set(auth))
                    self.assertTrue({"nas_src_ip", "class_token", "terminate_cause", "session_time"} <= set(acct))
                    self.assertTrue(set(ACCT_WIRE_UINT) <= set(acct))


if __name__ == "__main__":
    unittest.main(verbosity=2)
