"""Verify literal route inventory, security scope, nested groups and fail-closed syntax."""
import pathlib
import sys
import tempfile
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parents[1] / "scripts"))
from route_contract import inventory  # noqa: E402


class RouteContractTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.root = pathlib.Path(self.temp.name)
        self.entry = self.root / "api.php"
        self.entry.write_text(
            "<?php\nuse App\\AuthGuard;\nuse Illuminate\\Support\\Facades\\Route;\n"
            "Route::prefix('v1')->group(function (): void {\n"
            "Route::middleware(['auth:sanctum', AuthGuard::class])->group(function (): void {\n"
            "require __DIR__.'/customer.php';\n"
            "});\n});\n"
        )
        self.fragment = self.root / "customer.php"
        self.fragment.write_text(
            "<?php\nuse App\\CustomerController;\n"
            "Route::prefix('customer')->group(function (): void {\n"
            "Route::get('/wallet/{id}', [CustomerController::class, 'wallet'])\n"
            "->whereNumber('id')->middleware('throttle:15,1')->name('customer.wallet');\n"
            "});\n"
        )

    def test_nested_require_prefix_controller_and_guards(self):
        route, = inventory(self.entry)
        self.assertEqual(route["path"], "/api/v1/customer/wallet/{id}")
        self.assertEqual(route["controller"], r"App\CustomerController")
        self.assertEqual(route["middleware_groups"], [r"'auth:sanctum',App\AuthGuard"])
        self.assertEqual(route["modifiers"], "->whereNumber('id')->middleware('throttle:15,1')->name('customer.wallet')")

    def test_duplicate_detection(self):
        with self.fragment.open("a") as file:
            file.write("Route::get('/unused', [CustomerController::class, 'wallet']);\n" * 2)
        with self.assertRaisesRegex(ValueError, "Duplicate route"):
            inventory(self.entry)

    def test_unknown_route_construct_rejected(self):
        with self.fragment.open("a") as file:
            file.write("Route::resource('users', CustomerController::class);\n")
        with self.assertRaisesRegex(ValueError, "unsupported route"):
            inventory(self.entry)

    def test_recursive_include_rejected(self):
        with self.fragment.open("a") as file:
            file.write("require __DIR__.'/api.php';\n")
        with self.assertRaisesRegex(ValueError, "recursive route include"):
            inventory(self.entry)


if __name__ == "__main__":
    unittest.main()
