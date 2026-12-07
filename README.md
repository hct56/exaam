# DevSecOps Webmail Platform

This project integrates a simplified Webmail case study with security checks in CI and runtime observability in one Docker Compose environment.

## Architecture

| Layer | Components | Purpose |
| --- | --- | --- |
| Application | PHP Webmail, Google OAuth, Gmail API, Nginx | Google sign-in and mail sending, sample inbox/compose UI, reverse proxy, and JSON access logs |
| Security pipeline | GitHub Actions, Semgrep, Trivy, OWASP ZAP | SAST, dependency/image scanning, secret and IaC scanning, and DAST |
| Metrics and alerts | Prometheus, Blackbox Exporter, Nginx Prometheus Exporter, cAdvisor, Alertmanager, local alert sink | Webmail HTTP health and latency probes, Nginx and container metrics, health rules, and local notification demonstration |
| Logs and traces | Promtail, Loki, Tempo | Centralized Nginx logs and request traces; trace IDs link log entries to Tempo |
| Visualization and load | Grafana, k6 | Provisioned metrics/log/trace data sources and dashboard; repeatable load test |

Prometheus collects infrastructure metrics and probes the Webmail `/health` endpoint every 15 seconds through Blackbox Exporter. Prometheus alerts on sustained endpoint failures and latency; Loki's ruler alerts on more than five Nginx 5xx responses in five minutes and more than 20 Nginx 401/403 responses in five minutes. Alertmanager routes both sets of alerts to a local sink so the workflow can be demonstrated without external credentials. Promtail ships Nginx access logs and structured PHP request logs plus PHP error logs to Loki. Each application request log includes its trace ID, which links it to the corresponding Tempo trace in Grafana. Grafana brings the Prometheus metrics, Loki logs, and Tempo traces together for analysis. The Webmail uses sample inbox content, Google OAuth for sign-in, and the Gmail API to send mail with the signed-in account's consent.

The application provides a responsive mailbox with Google sign-in, inbox/sent navigation, message search, a reading pane, and a CSRF-protected compose dialog. Gmail send permission is requested during OAuth consent; the sent list and OAuth tokens are held only in the current PHP session. It emits a Zipkin-compatible trace to Tempo for each application request. Nginx records the resulting trace ID in its JSON access log. The dashboard shows host CPU and memory from cAdvisor plus PHP CPU time and peak memory per request from structured logs. cAdvisor uses read-only host filesystem mounts; do not expose it or its host data to untrusted networks.

## Run locally on Windows

1. Start Docker Desktop and wait for the engine to become ready.
2. In PowerShell, open this folder and create the local environment file if it does not already exist:

   ```powershell
   if (-not (Test-Path .env)) { Copy-Item .env.example .env }
   notepad .env
   ```

3. In Google Cloud Console, enable the Gmail API, configure the OAuth consent screen, and create an OAuth Client ID of type **Web application**. Add this exact authorized redirect URI:

   ```text
   http://localhost:8080/auth/google/callback
   ```

   Configure the OAuth consent screen with `openid`, `email`, `profile`, and `https://www.googleapis.com/auth/gmail.send`. Add your Google account as a test user if the consent screen is in testing mode.
4. Replace the example Grafana password and add your OAuth client details to the existing `.env`:

   ```dotenv
   GOOGLE_CLIENT_ID=your-oauth-client-id
   GOOGLE_CLIENT_SECRET=your-oauth-client-secret
   GOOGLE_REDIRECT_URI=http://localhost:8080/auth/google/callback
   ```

   Keep `.env` private and never commit or share it. The old `MAIL_*` SMTP settings are not used; remove them locally if present. The login requests Gmail send permission, not access to read your Gmail inbox. Google may require OAuth app verification before this sensitive Gmail scope can be used by the general public.
5. Save and close Notepad, then start or rebuild the stack:

   ```powershell
   docker compose up --build -d
   docker compose ps
   ```

6. Open:
   - Webmail: http://localhost:8080
   - Operations dashboard: http://localhost:8080/dashboard
   - Live service status: http://localhost:8080/status
   - Grafana: http://localhost:3000 (`admin` and the password from `.env`)
   - Prometheus: http://localhost:9090
   - Alertmanager: http://localhost:9093

Run the load profile with `docker compose --profile load run --rm k6`. It ramps to 10 virtual users, holds for one minute, and checks for under 1% failed requests and p95 latency below 500 ms (250 ms for `/health`). Compare the k6 summary with Grafana's CPU, memory, and latency panels. View logs with `docker compose logs -f`; stop the stack with `docker compose down`.

Docker Desktop runs the Linux containers in a VM. If cAdvisor is down or the CPU/memory panels have no data, check whether the Docker Desktop engine exposes the `/sys`, `/var/lib/docker`, and `/dev/disk` paths used by cAdvisor. On a Linux Docker host, those mounts should refer to the host running the containers.

## CI/CD and risk policy

The GitHub Actions workflow runs on pushes, pull requests, and manual dispatch:

1. Composer advisory audit, PHP syntax and application smoke checks, plus tests for the security policy helpers.
2. Semgrep SAST using `p/php` and the project's synthetic demo rule.
3. Trivy source scans for dependencies, secrets, and IaC; Trivy also scans the built application image.
4. A temporary Compose deployment followed by an OWASP ZAP baseline scan.
5. Scan reports are uploaded as workflow artifacts.

High and critical Trivy findings fail the pipeline. The Semgrep policy helper requires the synthetic finding to be detected and fails on error-severity findings. The ZAP policy helper fails on high-risk findings and reports lower-risk findings without blocking. The demo plugin finding is synthetic and classified as a Semgrep warning; it demonstrates reporting without placing exploitable code in the application. Review Semgrep findings in the uploaded scan report.

The DAST job scans only the temporary local application started by the workflow. It does not scan third-party or public targets.

## Demonstration

1. Open the Webmail page, sign in with the Google account configured as a test user, approve the requested permissions, and send a message to an address you control. The app records it in Sent only after Gmail accepts it; delivery to the recipient may take additional time.
2. Start the k6 load profile to create application traffic.
3. In Grafana, open the **DevSecOps Platform Overview** dashboard to inspect scrape health, Webmail availability and probe latency, Nginx connections, Docker host CPU/memory, request latency, 4xx security signals, and 5xx log counts.
4. Open the Mailroom **Operations dashboard** at `/dashboard` for a compact live view of service health, firing Alertmanager alerts, 401/403 requests, health-probe latency, and Docker host CPU/memory. It refreshes every 15 seconds; host resource values describe the Docker host, not the app container alone.
5. Use Grafana Explore with the Tempo data source to inspect traces. In Loki logs, the `trace_id` field links Nginx and application request logs to their traces.
6. Push a change or open a pull request to trigger the CI security pipeline; download the scan reports from the workflow run's artifacts.

Alertmanager sends firing and resolved notifications to a local log-only sink. Loki evaluates its local rule files every 30 seconds; the 401/403 alert requires the threshold to remain exceeded for two minutes, and the 5xx alert for one minute. To demonstrate alert routing, run `docker compose stop nginx-exporter`, wait for the `NginxExporterDown` rule to fire, then inspect `docker compose logs -f alert-sink`. Restore the exporter with `docker compose start nginx-exporter`. Configure an approved notification integration before relying on alerts operationally.

## Scope and limitations

This is a local demonstration, not production Webmail: it has no IMAP inbox, database, or TLS termination. Inbox content is sample data; outbound email is transmitted through Google and delivered to the selected recipient. OAuth tokens and the sent list are kept only in the PHP session, so signing out clears this app's local token copy. Revoke the app's Google access in your Google Account if you want to remove its consent grant. Before deployment, review image versions, secrets management, TLS, OAuth consent and verification, alert routing, host mounts, network policy, access control, and data retention.
