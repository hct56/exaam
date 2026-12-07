import json
import pathlib
import sys


def main() -> int:
    if len(sys.argv) != 2:
        print("Usage: check_semgrep_report.py REPORT.json", file=sys.stderr)
        return 2

    report_path = pathlib.Path(sys.argv[1])
    if not report_path.is_file():
        print(f"Semgrep report not found: {report_path}", file=sys.stderr)
        return 2

    try:
        with report_path.open(encoding="utf-8") as report_file:
            report = json.load(report_file)
    except json.JSONDecodeError as error:
        print(f"Invalid Semgrep JSON report: {error}", file=sys.stderr)
        return 2
    except OSError as error:
        print(f"Unable to read Semgrep report: {error}", file=sys.stderr)
        return 2

    results = report.get("results") if isinstance(report, dict) else None
    if not isinstance(results, list):
        print("Invalid Semgrep report: expected a 'results' array.", file=sys.stderr)
        return 2

    errors = []
    warnings = 0
    demo_finding_found = False
    for result in results:
        if not isinstance(result, dict):
            print("Invalid Semgrep report: finding entries must be objects.", file=sys.stderr)
            return 2

        check_id = result.get("check_id")
        if isinstance(check_id, str) and check_id.endswith(
            "demo.synthetic-security-finding"
        ):
            demo_finding_found = True

        extra = result.get("extra") if isinstance(result, dict) else None
        severity = extra.get("severity") if isinstance(extra, dict) else None
        if severity not in ("ERROR", "WARNING", "INFO"):
            print("Invalid Semgrep report: finding has an unknown severity.", file=sys.stderr)
            return 2

        if severity == "ERROR":
            errors.append(result)
        elif severity == "WARNING":
            warnings += 1

    if not demo_finding_found:
        print(
            "SAST validation failed: the synthetic demo finding was not detected.",
            file=sys.stderr,
        )
        return 2

    print(f"SAST report: {len(errors)} error(s), {warnings} warning(s).")
    if errors:
        print("SAST policy failed: error-severity findings must be resolved.")
        for result in errors:
            rule_id = result.get("check_id", "unknown rule")
            path = result.get("path", "unknown file")
            start = result.get("start", {})
            line = start.get("line", "?") if isinstance(start, dict) else "?"
            print(f"- {rule_id}: {path}:{line}")
        return 1

    print("SAST policy passed.")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
