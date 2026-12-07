import json
from http.server import BaseHTTPRequestHandler, HTTPServer


MAX_BODY_SIZE = 1024 * 1024


class AlertHandler(BaseHTTPRequestHandler):
    def do_GET(self):
        if self.path != "/health":
            self.send_error(404)
            return
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(b'{"status":"ok"}')

    def do_POST(self):
        if self.path != "/api/v1/alerts":
            self.send_error(404)
            return

        try:
            body_size = int(self.headers.get("Content-Length", ""))
        except ValueError:
            self.send_error(400, "A valid Content-Length is required.")
            return

        if body_size < 0 or body_size > MAX_BODY_SIZE:
            self.send_error(413, "Alert payload is too large.")
            return

        try:
            payload = json.loads(self.rfile.read(body_size))
        except (UnicodeDecodeError, json.JSONDecodeError):
            self.send_error(400, "Alert payload must be valid JSON.")
            return

        alerts = payload.get("alerts") if isinstance(payload, dict) else None
        if not isinstance(alerts, list):
            self.send_error(400, "Alert payload must contain an alerts array.")
            return

        for alert in alerts:
            if not isinstance(alert, dict):
                self.send_error(400, "Each alert must be an object.")
                return
            labels = alert.get("labels", {})
            annotations = alert.get("annotations", {})
            if not isinstance(labels, dict) or not isinstance(annotations, dict):
                self.send_error(400, "Alert labels and annotations must be objects.")
                return

        for alert in alerts:
            labels = alert.get("labels", {})
            annotations = alert.get("annotations", {})
            notification = {
                "status": alert.get("status", "unknown"),
                "alertname": labels.get("alertname", "unknown"),
                "severity": labels.get("severity", "unknown"),
                "summary": annotations.get("summary", ""),
            }
            print(json.dumps(notification, ensure_ascii=True), flush=True)

        self.send_response(204)
        self.end_headers()


if __name__ == "__main__":
    HTTPServer(("0.0.0.0", 8080), AlertHandler).serve_forever()
