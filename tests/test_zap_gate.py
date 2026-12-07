import json
import pathlib
import subprocess
import sys
import tempfile
import unittest


ROOT = pathlib.Path(__file__).resolve().parents[1]
GATE = ROOT / "scripts" / "check_zap_report.py"


class ZapGateTests(unittest.TestCase):
    def run_gate(self, report):
        with tempfile.TemporaryDirectory() as directory:
            report_path = pathlib.Path(directory) / "zap.json"
            report_path.write_text(json.dumps(report), encoding="utf-8")
            return subprocess.run(
                [sys.executable, str(GATE), str(report_path)],
                capture_output=True,
                text=True,
                check=False,
            )

    def test_high_risk_finding_blocks(self):
        result = self.run_gate(
            {"site": [{"alerts": [{"riskcode": "3", "alert": "High risk", "url": "http://app/"}]}]}
        )
        self.assertEqual(result.returncode, 1)
        self.assertIn("High risk", result.stdout)

    def test_lower_risk_finding_does_not_block(self):
        result = self.run_gate(
            {"site": [{"alerts": [{"riskcode": "2", "alert": "Medium risk"}]}]}
        )
        self.assertEqual(result.returncode, 0)

    def test_invalid_report_fails_closed(self):
        result = self.run_gate({"alerts": []})
        self.assertEqual(result.returncode, 2)
        self.assertIn("Invalid ZAP report", result.stderr)


if __name__ == "__main__":
    unittest.main()
