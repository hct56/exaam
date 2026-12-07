import json
import pathlib
import sys


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: check_zap_report.py REPORT.json", file=sys.stderr)
        return 2

    report_path = pathlib.Path(sys.argv[1])
    if not report_path.is_file():
        print(f"ZAP report not found: {report_path}", file=sys.stderr)
        return 2

    try:
        with report_path.open(encoding="utf-8") as report_file:
            report = json.load(report_file)
    except json.JSONDecodeError as error:
        print(f"Invalid ZAP JSON report: {error}", file=sys.stderr)
        return 2
    except OSError as error:
        print(f"Unable to read ZAP report: {error}", file=sys.stderr)
        return 2

    sites = report.get("site") if isinstance(report, dict) else None
    if not isinstance(sites, list):
        print("Invalid ZAP report: expected a 'site' array.", file=sys.stderr)
        return 2

    high_risk_alerts = []
    for site in sites:
        alerts = site.get("alerts") if isinstance(site, dict) else None
        if not isinstance(alerts, list):
            print("Invalid ZAP report: each site must contain an 'alerts' array.", file=sys.stderr)
            return 2
        for alert in alerts:
            if not isinstance(alert, dict):
                print("Invalid ZAP report: alert entries must be objects.", file=sys.stderr)
                return 2
            try:
                risk_code = int(alert["riskcode"])
            except (TypeError, ValueError):
                print("Invalid ZAP report: each alert must have a numeric riskcode.", file=sys.stderr)
                return 2
            except KeyError:
                print("Invalid ZAP report: each alert must have a numeric riskcode.", file=sys.stderr)
                return 2
            if risk_code >= 3:
                high_risk_alerts.append(
                    (alert.get("alert", "Unnamed alert"), alert.get("url", ""))
                )

    if high_risk_alerts:
        print("DAST policy failed: high-risk alerts were found.")
        for name, url in high_risk_alerts:
            print(f"- {name}: {url}")
        return 1

    print("DAST policy passed: no high-risk alerts were found.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
