import json
import pathlib
import subprocess
import sys
import tempfile
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[1]
GATE = ROOT / "scripts" / "check_semgrep_report.py"


class SemgrepGateTests(unittest.TestCase):
    def run_gate(self, report):
        with tempfile.TemporaryDirectory() as directory:
            report_path = pathlib.Path(directory) / "semgrep.json"
            report_path.write_text(json.dumps(report), encoding="utf-8")
            return subprocess.run(
                [sys.executable, str(GATE), str(report_path)],
                capture_output=True,
                text=True,
                check=False,
            )

    def test_error_finding_blocks(self):
        result = self.run_gate(
            {
                "results": [
                    {
                        "check_id": "demo.synthetic-security-finding",
                        "path": "app/example.php",
                        "start": {"line": 7},
                        "extra": {"severity": "ERROR"},
                    }
                ]
            }
        )
        self.assertEqual(result.returncode, 1)
        self.assertIn("app/example.php:7", result.stdout)

    def test_warning_finding_is_reported_but_does_not_block(self):
        result = self.run_gate(
            {
                "results": [
                    {
                        "check_id": "demo.synthetic-security-finding",
                        "extra": {"severity": "WARNING"},
                    }
                ]
            }
        )
        self.assertEqual(result.returncode, 0)
        self.assertIn("1 warning(s)", result.stdout)

    def test_invalid_report_fails_closed(self):
        result = self.run_gate({"findings": []})
        self.assertEqual(result.returncode, 2)
        self.assertIn("Invalid Semgrep report", result.stderr)

    def test_missing_demo_finding_fails_validation(self):
        result = self.run_gate({"results": []})
        self.assertEqual(result.returncode, 2)
        self.assertIn("synthetic demo finding was not detected", result.stderr)


if __name__ == "__main__":
    unittest.main()
