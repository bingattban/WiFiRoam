"""Verify relocation aliases used by the owner-approved traceability audit."""
import importlib.util
from pathlib import Path
import unittest

ROOT = Path(__file__).resolve().parents[2]
spec = importlib.util.spec_from_file_location("audit_v4", ROOT / "infra/scripts/audit-v4-traceability.py")
audit = importlib.util.module_from_spec(spec)
spec.loader.exec_module(audit)


class TraceabilityPathsTest(unittest.TestCase):
    def test_live_path(self):
        self.assertEqual(audit.inspection_paths("backend/routes/api.php"), [ROOT / "backend/routes/api.php"])

    def test_relocated_frontend_and_backend(self):
        self.assertEqual(audit.inspection_paths("frontend/src/views/CustomerPortal.vue"), [
            ROOT / "frontend/src/portals/customer/CustomerPortal.vue"
        ])
        self.assertEqual(audit.inspection_paths("backend/routes/customer_portal_auth.php"), [
            ROOT / "backend/routes/api/authenticated/customer_portal.php"
        ])

    def test_relocated_directory(self):
        self.assertEqual(len(audit.inspection_paths("frontend/src/views/")), 7)

    def test_nonexistent_path_rejected(self):
        self.assertEqual(audit.inspection_paths("no-such-file"), [])


if __name__ == "__main__":
    unittest.main()
