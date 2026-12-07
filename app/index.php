<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$assetRoot = realpath(__DIR__);
$assetPath = realpath(__DIR__ . DIRECTORY_SEPARATOR . ltrim((string) $path, '/\\'));
if (
    is_string($path)
    && preg_match('~^/assets/[A-Za-z0-9._/-]+\.(?:css|js)$~D', $path) === 1
    && $assetRoot !== false
    && $assetPath !== false
    && str_starts_with($assetPath, $assetRoot . DIRECTORY_SEPARATOR)
    && is_file($assetPath)
) {
    return false;
}

require_once __DIR__ . '/trace.php';
require_once __DIR__ . '/vendor/autoload.php';
require_once __DIR__ . '/google_auth.php';
require_once __DIR__ . '/mailer.php';

header('Content-Type: text/html; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; script-src 'self'; img-src 'self' data:; connect-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
header('Cache-Control: no-store');

function healthEndpointAvailable(string $url): bool
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'ignore_errors' => true,
            'timeout' => 0.5,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    $statusLine = $http_response_header[0] ?? '';

    return $response !== false && preg_match('/\s2\d{2}\s/', $statusLine) === 1;
}

function platformServices(): array
{
    $services = [
        ['name' => 'Webmail application', 'healthy' => true],
        ['name' => 'Nginx', 'url' => 'http://nginx:8080/nginx_status'],
        ['name' => 'Prometheus', 'url' => 'http://prometheus:9090/-/healthy'],
        ['name' => 'Grafana', 'url' => 'http://grafana:3000/api/health'],
        ['name' => 'Alertmanager', 'url' => 'http://alertmanager:9093/-/healthy'],
        ['name' => 'Loki', 'url' => 'http://loki:3100/ready'],
        ['name' => 'Tempo', 'url' => 'http://tempo:3200/ready'],
        ['name' => 'Blackbox Exporter', 'url' => 'http://blackbox-exporter:9115/metrics'],
        ['name' => 'Nginx Exporter', 'url' => 'http://nginx-exporter:9113/metrics'],
        ['name' => 'cAdvisor', 'url' => 'http://cadvisor:8080/healthz'],
    ];

    foreach ($services as &$service) {
        if (isset($service['url'])) {
            $service['healthy'] = healthEndpointAvailable($service['url']);
        }
    }
    unset($service);

    return $services;
}

function fetchJson(string $url): ?array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'ignore_errors' => true,
            'timeout' => 0.5,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    if ($response === false) {
        return null;
    }

    $decoded = json_decode($response, true);

    return is_array($decoded) ? $decoded : null;
}

function queryScalar(string $endpoint, string $query): ?float
{
    $result = fetchJson($endpoint . '?' . http_build_query(['query' => $query]));
    if (($result['status'] ?? null) !== 'success') {
        return null;
    }

    $value = $result['data']['result'][0]['value'][1] ?? null;

    return is_numeric($value) ? (float) $value : null;
}

if ($path === '/health') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['status' => 'ok', 'service' => 'webmail-demo'], JSON_THROW_ON_ERROR);
    exit;
}

if ($path === '/status') {
    $services = platformServices();

    $healthyCount = count(array_filter(
        $services,
        static fn (array $service): bool => $service['healthy']
    ));
    $allHealthy = $healthyCount === count($services);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <meta http-equiv="refresh" content="15">
        <title>Service status · Mailroom</title>
        <link rel="stylesheet" href="/assets/app.css">
    </head>
    <body class="status-page">
        <main class="status-container">
            <header class="status-header">
                <a class="brand status-brand" href="/" aria-label="Mailroom home">
                    <span class="brand-mark" aria-hidden="true">
                        <svg viewBox="0 0 32 32" fill="none">
                            <path d="M5 10.5 16 19l11-8.5M7 8h18a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V10a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                    <span class="brand-copy"><strong>Mailroom</strong><small>DEVSECOPS PLATFORM</small></span>
                </a>
                <a class="status-back" href="/dashboard">Operations dashboard</a>
            </header>

            <section class="status-hero <?= $allHealthy ? 'status-hero--healthy' : 'status-hero--degraded' ?>" aria-live="polite">
                <span class="status-eyebrow">LIVE SERVICE HEALTH</span>
                <h1><?= $allHealthy ? 'All systems operational' : 'Some systems need attention' ?></h1>
                <p><?= $healthyCount ?> of <?= count($services) ?> monitored services operational.</p>
            </section>

            <section class="status-panel" aria-labelledby="status-services-heading">
                <div class="status-panel__heading">
                    <h2 id="status-services-heading">Services</h2>
                    <span>Updated <?= htmlspecialchars(gmdate('H:i:s'), ENT_QUOTES, 'UTF-8') ?> UTC</span>
                </div>
                <ul class="status-services">
                    <?php foreach ($services as $service): ?>
                        <?php $state = $service['healthy'] ? 'healthy' : 'unavailable'; ?>
                        <li class="status-service">
                            <span class="status-service__name"><?= htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="status-service__state status-service__state--<?= $state ?>">
                                <span class="status-service__dot" aria-hidden="true"></span>
                                <?= $service['healthy'] ? 'Operational' : 'Unavailable' ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <footer class="status-footer">
                <span>Refreshes automatically every 15 seconds.</span>
                <a href="/health">Machine health endpoint</a>
            </footer>
        </main>
    </body>
    </html>
    <?php
    exit;
}

if ($path === '/dashboard') {
    $services = platformServices();
    $healthyCount = count(array_filter(
        $services,
        static fn (array $service): bool => $service['healthy']
    ));
    $allHealthy = $healthyCount === count($services);

    $alertData = fetchJson('http://alertmanager:9093/api/v2/alerts');
    $alertsAvailable = $alertData !== null && array_is_list($alertData);
    $activeAlerts = $alertsAvailable
        ? array_values(array_filter(
            $alertData,
            static fn ($alert): bool => is_array($alert) && ($alert['status']['state'] ?? '') === 'active'
        ))
        : [];

    $probeLatency = queryScalar(
        'http://prometheus:9090/api/v1/query',
        'probe_duration_seconds{job="webmail-health"}'
    );
    $hostCpu = queryScalar(
        'http://prometheus:9090/api/v1/query',
        'rate(container_cpu_usage_seconds_total{id="/"}[5m])'
    );
    $hostMemory = queryScalar(
        'http://prometheus:9090/api/v1/query',
        'container_memory_working_set_bytes{id="/"}'
    );
    $unauthorizedRequests = queryScalar(
        'http://loki:3100/loki/api/v1/query',
        'sum(count_over_time({job="nginx",status=~"401|403"}[5m])) or vector(0)'
    );

    $probeLatencyLabel = $probeLatency === null ? 'Unavailable' : number_format($probeLatency * 1000, 1) . ' ms';
    $hostCpuLabel = $hostCpu === null ? 'Unavailable' : number_format($hostCpu, 2) . ' cores';
    if ($hostMemory === null) {
        $hostMemoryLabel = 'Unavailable';
    } else {
        $memoryUnits = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
        $memoryValue = $hostMemory;
        $memoryUnit = 0;
        while ($memoryValue >= 1024 && $memoryUnit < count($memoryUnits) - 1) {
            $memoryValue /= 1024;
            $memoryUnit++;
        }
        $hostMemoryLabel = number_format($memoryValue, 1) . ' ' . $memoryUnits[$memoryUnit];
    }
    $unauthorizedRequestsLabel = $unauthorizedRequests === null
        ? 'Unavailable'
        : number_format($unauthorizedRequests, 0);
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">
        <meta http-equiv="refresh" content="15">
        <title>Operations dashboard · Mailroom</title>
        <link rel="stylesheet" href="/assets/app.css">
    </head>
    <body class="status-page dashboard-page">
        <main class="status-container dashboard-container">
            <header class="status-header">
                <a class="brand status-brand" href="/" aria-label="Mailroom home">
                    <span class="brand-mark" aria-hidden="true">
                        <svg viewBox="0 0 32 32" fill="none">
                            <path d="M5 10.5 16 19l11-8.5M7 8h18a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V10a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                    <span class="brand-copy"><strong>Mailroom</strong><small>DEVSECOPS PLATFORM</small></span>
                </a>
                <a class="status-back" href="/">Back to Mailroom</a>
            </header>

            <section class="status-hero <?= $allHealthy ? 'status-hero--healthy' : 'status-hero--degraded' ?>" aria-live="polite">
                <span class="status-eyebrow">OPERATIONS OVERVIEW</span>
                <h1><?= $allHealthy ? 'All systems operational' : 'Some systems need attention' ?></h1>
                <p><?= $healthyCount ?> of <?= count($services) ?> monitored services operational. Updated <?= htmlspecialchars(gmdate('H:i:s'), ENT_QUOTES, 'UTF-8') ?> UTC.</p>
            </section>

            <section class="dashboard-metrics" aria-label="Security and performance metrics">
                <article class="dashboard-metric">
                    <span class="dashboard-metric__label">ACTIVE ALERTS</span>
                    <strong><?= $alertsAvailable ? count($activeAlerts) : 'Unavailable' ?></strong>
                    <span><?= $alertsAvailable ? 'from Alertmanager' : 'Alertmanager data unavailable' ?></span>
                </article>
                <article class="dashboard-metric">
                    <span class="dashboard-metric__label">401 / 403 REQUESTS</span>
                    <strong><?= htmlspecialchars($unauthorizedRequestsLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                    <span>last 5 minutes · Nginx logs</span>
                </article>
                <article class="dashboard-metric">
                    <span class="dashboard-metric__label">HEALTH PROBE</span>
                    <strong><?= htmlspecialchars($probeLatencyLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                    <span>latest /health response</span>
                </article>
                <article class="dashboard-metric">
                    <span class="dashboard-metric__label">DOCKER HOST CPU</span>
                    <strong><?= htmlspecialchars($hostCpuLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                    <span>5-minute rate · cAdvisor</span>
                </article>
                <article class="dashboard-metric">
                    <span class="dashboard-metric__label">DOCKER HOST MEMORY</span>
                    <strong><?= htmlspecialchars($hostMemoryLabel, ENT_QUOTES, 'UTF-8') ?></strong>
                    <span>working set · cAdvisor</span>
                </article>
            </section>

            <section class="status-panel dashboard-alerts" aria-labelledby="dashboard-alerts-heading">
                <div class="status-panel__heading">
                    <h2 id="dashboard-alerts-heading">Firing alerts</h2>
                    <span><?= $alertsAvailable ? count($activeAlerts) . ' active' : 'Data unavailable' ?></span>
                </div>
                <?php if (!$alertsAvailable): ?>
                    <p class="dashboard-empty" role="status">Could not load active alerts from Alertmanager.</p>
                <?php elseif ($activeAlerts === []): ?>
                    <p class="dashboard-empty" role="status">No firing alerts. Alert checks are still running.</p>
                <?php else: ?>
                    <ul class="dashboard-alert-list">
                        <?php foreach ($activeAlerts as $alert): ?>
                            <?php
                            $labels = is_array($alert['labels'] ?? null) ? $alert['labels'] : [];
                            $annotations = is_array($alert['annotations'] ?? null) ? $alert['annotations'] : [];
                            $alertName = (string) ($labels['alertname'] ?? 'Active alert');
                            $severity = (string) ($labels['severity'] ?? 'unspecified');
                            $summary = (string) ($annotations['summary'] ?? $alertName);
                            ?>
                            <li class="dashboard-alert">
                                <span class="dashboard-alert__severity dashboard-alert__severity--<?= htmlspecialchars(preg_replace('/[^a-z0-9_-]/i', '', $severity), ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($severity, ENT_QUOTES, 'UTF-8') ?>
                                </span>
                                <span class="dashboard-alert__details">
                                    <strong><?= htmlspecialchars($summary, ENT_QUOTES, 'UTF-8') ?></strong>
                                    <small><?= htmlspecialchars($alertName, ENT_QUOTES, 'UTF-8') ?></small>
                                </span>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                <?php endif; ?>
            </section>

            <section class="status-panel" aria-labelledby="dashboard-services-heading">
                <div class="status-panel__heading">
                    <h2 id="dashboard-services-heading">Monitored services</h2>
                    <span><?= $healthyCount ?> / <?= count($services) ?> operational</span>
                </div>
                <ul class="status-services">
                    <?php foreach ($services as $service): ?>
                        <?php $state = $service['healthy'] ? 'healthy' : 'unavailable'; ?>
                        <li class="status-service">
                            <span class="status-service__name"><?= htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') ?></span>
                            <span class="status-service__state status-service__state--<?= $state ?>">
                                <span class="status-service__dot" aria-hidden="true"></span>
                                <?= $service['healthy'] ? 'Operational' : 'Unavailable' ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            </section>

            <footer class="status-footer dashboard-footer">
                <span>Refreshes automatically every 15 seconds. Host CPU and memory are Docker host metrics, not app-only metrics.</span>
                <span class="dashboard-links">
                    <a href="/status">Service status</a>
                    <a href="http://localhost:3000/d/platform-overview" target="_blank" rel="noopener noreferrer">Open Grafana</a>
                </span>
            </footer>
        </main>
    </body>
    </html>
    <?php
    exit;
}

session_set_cookie_params([
    'httponly' => true,
    'secure' => (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'),
    'samesite' => 'Lax',
]);
ini_set('session.gc_maxlifetime', '28800');
session_start();

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

if ($path === '/auth/google') {
    try {
        startGoogleOAuth();
    } catch (RuntimeException $exception) {
        $_SESSION['auth_error'] = $exception->getMessage();
        header('Location: /', true, 303);
        exit;
    }
}

if ($path === '/auth/google/callback') {
    try {
        completeGoogleOAuth();
        header('Location: /', true, 303);
        exit;
    } catch (RuntimeException $exception) {
        $_SESSION['auth_error'] = $exception->getMessage();
        header('Location: /', true, 303);
        exit;
    }
}

if ($path === '/logout') {
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        header('Allow: POST');
        exit('Method not allowed.');
    }

    $logoutToken = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';
    if (!hash_equals($_SESSION['csrf_token'], $logoutToken)) {
        http_response_code(403);
        exit('Your session expired. Reload the page and try again.');
    }

    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $cookie = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires' => time() - 42000,
            'path' => $cookie['path'],
            'domain' => $cookie['domain'],
            'secure' => $cookie['secure'],
            'httponly' => $cookie['httponly'],
            'samesite' => $cookie['samesite'] ?? 'Lax',
        ]);
    }
    session_destroy();
    header('Location: /', true, 303);
    exit;
}

if (!is_array($_SESSION['google_user'] ?? null)) {
    $loginError = is_string($_SESSION['auth_error'] ?? null) ? $_SESSION['auth_error'] : '';
    unset($_SESSION['auth_error']);
    $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    ?>
    <!doctype html>
    <html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="theme-color" content="#f5f7fb">
        <title>Sign in · Mailroom</title>
        <link rel="stylesheet" href="/assets/app.css">
    </head>
    <body class="login-page">
        <main class="login-shell">
            <section class="login-card">
                <a class="brand login-brand" href="/" aria-label="Mailroom home">
                    <span class="brand-mark" aria-hidden="true">
                        <svg viewBox="0 0 32 32" fill="none">
                            <path d="M5 10.5 16 19l11-8.5M7 8h18a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V10a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                        </svg>
                    </span>
                    <span class="brand-copy"><strong>Mailroom</strong><small>SECURE WORKSPACE</small></span>
                </a>
                <span class="login-eyebrow">GOOGLE WORKSPACE ACCESS</span>
                <h1>Welcome back.</h1>
                <p class="login-copy">Sign in with Google to open your mailbox and send email from your account.</p>
                <?php if ($loginError !== ''): ?>
                    <div class="notice notice--error" role="alert"><?= $escape($loginError) ?></div>
                <?php endif; ?>
                <a class="google-button" href="/auth/google">
                    <span class="google-letter" aria-hidden="true">G</span>
                    <span>Continue with Google</span>
                    <span class="google-arrow" aria-hidden="true">→</span>
                </a>
                <div class="login-permissions">
                    <strong>Google permissions</strong>
                    <span>Basic profile, email address, and permission to send email through Gmail.</span>
                </div>
                <p class="login-disclosure">This demo mailbox contains sample inbox messages. Sending uses your Google account; message content is shared with Google and your recipient.</p>
            </section>
            <footer class="login-footer">Mailroom · DevSecOps Webmail · <a href="/dashboard">Operations dashboard</a> · <a href="/status">Service status</a></footer>
        </main>
    </body>
    </html>
    <?php
    exit;
}

if (!isset($_SESSION['sent_messages'])) {
    $_SESSION['sent_messages'] = [];
}

$googleUser = $_SESSION['google_user'];
$escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$notice = '';
$error = '';
$formRecipient = '';
$formSubject = '';
$formBody = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $formRecipient = is_string($_POST['recipient'] ?? null) ? trim($_POST['recipient']) : '';
    $formSubject = is_string($_POST['subject'] ?? null) ? trim($_POST['subject']) : '';
    $formBody = is_string($_POST['body'] ?? null) ? trim($_POST['body']) : '';
    $token = is_string($_POST['csrf_token'] ?? null) ? $_POST['csrf_token'] : '';

    if (!hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        $error = 'Your session expired. Reload the page and try again.';
    } elseif (!filter_var($formRecipient, FILTER_VALIDATE_EMAIL)) {
        $error = 'Enter a valid recipient email address.';
    } elseif ($formSubject === '' || $formBody === '') {
        $error = 'Add a subject and message before sending.';
    } elseif (strlen($formSubject) > 160 || strlen($formBody) > 10000) {
        $error = 'The subject or message is longer than the demo allows.';
    } elseif (preg_match('/[\r\n]/', $formSubject) === 1) {
        $error = 'The subject cannot contain line breaks.';
    } else {
        try {
            deliverEmail(
                $formRecipient,
                $formSubject,
                $formBody,
                $googleUser['email'],
                $googleUser['name']
            );
            $_SESSION['sent_messages'][] = [
                'recipient' => $formRecipient,
                'subject' => $formSubject,
                'body' => $formBody,
                'sent_at' => date('H:i'),
            ];
            $notice = 'Gmail accepted your message for delivery to ' . $formRecipient . '.';
            $formRecipient = '';
            $formSubject = '';
            $formBody = '';
        } catch (RuntimeException $exception) {
            $error = $exception->getMessage();
        }
    }
}

$demoMessages = [
    [
        'id' => 'welcome',
        'sender' => 'Amina Benali',
        'email' => 'amina@example.test',
        'subject' => 'Welcome to the security lab',
        'preview' => 'This mailbox is a demonstration environment.',
        'body' => "Hello there,\n\nWelcome to the DevSecOps Webmail lab. This sample message gives you a safe place to explore the inbox while the platform’s monitoring and security checks run in the background.\n\nThis inbox contains sample content. Composed messages are delivered through your configured Gmail account.",
        'time' => '09:42',
        'tone' => 'violet',
        'unread' => true,
        'tag' => 'Getting started',
    ],
    [
        'id' => 'report',
        'sender' => 'Platform Monitor',
        'email' => 'monitor@example.test',
        'subject' => 'Your daily platform summary',
        'preview' => 'Services are healthy and your latest checks are ready.',
        'body' => "Good morning,\n\nThe local monitoring stack is reporting healthy services. Prometheus is collecting metrics, logs are available in Loki, and traces are sent to Tempo.\n\nOpen the observability dashboard from the left navigation to explore the demo telemetry.",
        'time' => '08:16',
        'tone' => 'blue',
        'unread' => true,
        'tag' => 'Updates',
    ],
    [
        'id' => 'security',
        'sender' => 'Security Lab',
        'email' => 'security@example.test',
        'subject' => 'A note about the demo finding',
        'preview' => 'The sample finding is intentionally synthetic and non-exploitable.',
        'body' => "Hi,\n\nThe security finding shown in this lab is a synthetic fixture for demonstrating how CI policy gates report results. It does not contain a working exploit or expose a real service.\n\nThanks for taking a look at the project.",
        'time' => 'Yesterday',
        'tone' => 'amber',
        'unread' => false,
        'tag' => 'Security',
    ],
];

$folder = is_string($_GET['folder'] ?? null) ? $_GET['folder'] : 'inbox';
if (!in_array($folder, ['inbox', 'sent'], true)) {
    $folder = 'inbox';
}
$query = is_string($_GET['q'] ?? null) ? trim($_GET['q']) : '';
$query = substr($query, 0, 100);
$messages = $demoMessages;

if ($folder === 'sent') {
    $messages = [];
    foreach ($_SESSION['sent_messages'] as $index => $sentMessage) {
        $messages[] = [
            'id' => 'sent-' . $index,
            'sender' => 'You',
            'email' => 'to ' . $sentMessage['recipient'],
            'subject' => $sentMessage['subject'],
            'preview' => $sentMessage['body'],
            'body' => $sentMessage['body'],
            'time' => $sentMessage['sent_at'],
            'tone' => 'green',
            'unread' => false,
            'tag' => 'Sent',
        ];
    }
}

if ($query !== '') {
    $messages = array_values(array_filter($messages, static function (array $message) use ($query): bool {
        return stripos(
            $message['sender'] . ' ' . $message['email'] . ' ' . $message['subject'] . ' ' . $message['preview'],
            $query
        ) !== false;
    }));
}

$selectedMessage = null;
$requestedMessage = is_string($_GET['message'] ?? null) ? $_GET['message'] : '';
foreach ($messages as $message) {
    if ($message['id'] === $requestedMessage) {
        $selectedMessage = $message;
        break;
    }
}
if ($selectedMessage === null && $messages !== []) {
    $selectedMessage = $messages[0];
}

$unreadCount = count(array_filter($demoMessages, static fn (array $message): bool => $message['unread']));
$sentCount = count($_SESSION['sent_messages']);
$pageTitle = $folder === 'sent' ? 'Sent' : 'Inbox';
$showCompose = $error !== '' || $notice !== '' || (($_GET['compose'] ?? '') === '1');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f5f7fb">
    <title><?= $escape($pageTitle) ?> · Mailroom</title>
    <link rel="stylesheet" href="/assets/app.css">
    <script src="/assets/app.js" defer></script>
</head>
<body>
<div class="app-shell">
    <aside class="sidebar" aria-label="Main navigation">
        <a class="brand" href="/" aria-label="Mailroom home">
            <span class="brand-mark" aria-hidden="true">
                <svg viewBox="0 0 32 32" fill="none">
                    <path d="M5 10.5 16 19l11-8.5M7 8h18a2 2 0 0 1 2 2v13a2 2 0 0 1-2 2H7a2 2 0 0 1-2-2V10a2 2 0 0 1 2-2Z" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
            </span>
            <span class="brand-copy"><strong>Mailroom</strong><small>SECURE WORKSPACE</small></span>
        </a>

        <button class="compose-button" type="button" data-open-compose>
            <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
            <span>Compose message</span>
        </button>

        <div class="nav-label">NAVIGATION</div>
        <nav class="folder-nav">
            <a class="nav-item <?= $folder === 'inbox' ? 'is-active' : '' ?>" href="/" <?= $folder === 'inbox' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M3 4.5h14v11H3v-11Zm0 7h4l1.2 2h3.6l1.2-2h4M3 7l7 4 7-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span>Inbox</span><span class="nav-count"><?= $unreadCount ?></span>
            </a>
            <a class="nav-item <?= $folder === 'sent' ? 'is-active' : '' ?>" href="/?folder=sent" <?= $folder === 'sent' ? 'aria-current="page"' : '' ?>>
                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="m3 9 14-6-5.8 14-2.8-5.2L3 9Zm5.4 2.8L17 3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span>Sent</span><span class="nav-count"><?= $sentCount ?></span>
            </a>
            <a class="nav-item" href="/dashboard">
                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M3 16.5h14M5 13V9m5 4V4m5 9V7" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span>Dashboard</span>
            </a>
            <a class="nav-item" href="/status">
                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M10 3.2 17 6v4.3c0 3.3-2.2 5.7-7 7.5-4.8-1.8-7-4.2-7-7.5V6l7-2.8Z" stroke="currentColor" stroke-width="1.5" stroke-linejoin="round"/><path d="m7.2 10.1 1.8 1.8 3.8-4" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <span>Service status</span>
            </a>
        </nav>

        <div class="sidebar-spacer"></div>
        <section class="health-card" aria-label="Platform status">
            <div class="health-card__top"><span class="status-dot"></span><span>PLATFORM STATUS</span></div>
            <p>Service health, alerts, and performance.</p>
            <a href="/dashboard">Open operations dashboard <span aria-hidden="true">→</span></a>
        </section>
        <div class="account-chip">
            <span class="account-avatar" aria-hidden="true"><?= $escape(strtoupper(substr($googleUser['name'], 0, 1))) ?></span>
            <span><strong><?= $escape($googleUser['name']) ?></strong><small><?= $escape($googleUser['email']) ?></small></span>
        </div>
    </aside>

    <main class="workspace">
        <header class="topbar">
            <div class="breadcrumb"><span>Workspace</span><span class="breadcrumb-separator">/</span><strong><?= $escape($pageTitle) ?></strong></div>
            <form class="search-form" method="get" action="/" role="search">
                <input type="hidden" name="folder" value="<?= $escape($folder) ?>">
                <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><circle cx="8.8" cy="8.8" r="5.8" stroke="currentColor" stroke-width="1.6"/><path d="m13.2 13.2 4 4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/></svg>
                <label class="sr-only" for="mail-search">Search messages</label>
                <input id="mail-search" type="search" name="q" value="<?= $escape($query) ?>" placeholder="Search messages">
                <kbd>/</kbd>
            </form>
            <div class="topbar-account">
                <span class="topbar-status"><span class="status-dot"></span><?= $escape($googleUser['email']) ?></span>
                <span class="topbar-avatar" aria-hidden="true"><?= $escape(strtoupper(substr($googleUser['name'], 0, 1))) ?></span>
                <form method="post" action="/logout" class="topbar-logout-form">
                    <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
                    <button class="logout-button" type="submit">Sign out</button>
                </form>
            </div>
        </header>

        <div class="workspace-content">
            <section class="page-heading">
                <div>
                    <div class="eyebrow"><?= $folder === 'sent' ? 'OUTGOING MAIL' : 'YOUR MAILBOX' ?></div>
                    <h1><?= $escape($pageTitle) ?></h1>
                    <p><?= $folder === 'sent' ? 'Messages sent from your Google account in this session.' : 'A calm place to catch up on what matters.' ?></p>
                </div>
                <button class="mobile-compose" type="button" data-open-compose>
                    <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="M10 4v12M4 10h12" stroke="currentColor" stroke-width="1.8" stroke-linecap="round"/></svg>
                    Compose
                </button>
            </section>

            <?php if ($notice !== ''): ?>
                <div class="notice notice--success" role="status"><?= $escape($notice) ?></div>
            <?php endif; ?>

            <section class="mail-grid" aria-label="<?= $escape($pageTitle) ?> messages">
                <div class="message-panel">
                    <div class="panel-heading">
                        <div><h2><?= $folder === 'sent' ? 'Sent messages' : 'All messages' ?></h2><span><?= count($messages) ?> <?= count($messages) === 1 ? 'message' : 'messages' ?></span></div>
                        <span class="sort-label">Newest first <svg viewBox="0 0 16 16" fill="none" aria-hidden="true"><path d="m4 6 4 4 4-4" stroke="currentColor" stroke-width="1.4" stroke-linecap="round" stroke-linejoin="round"/></svg></span>
                    </div>
                    <div class="message-list">
                        <?php if ($messages === []): ?>
                            <div class="empty-list">
                                <span class="empty-icon" aria-hidden="true">✉</span>
                                <strong><?= $query !== '' ? 'No matching messages' : 'Nothing sent yet' ?></strong>
                                <p><?= $query !== '' ? 'Try another search term.' : 'Messages sent through your Google account will appear here.' ?></p>
                            </div>
                        <?php else: ?>
                            <?php foreach ($messages as $message): ?>
                                <?php
                                $messageUrl = '?' . http_build_query(array_filter([
                                    'folder' => $folder === 'inbox' ? null : $folder,
                                    'message' => $message['id'],
                                    'q' => $query === '' ? null : $query,
                                ], static fn ($value): bool => $value !== null));
                                $initial = strtoupper(substr($message['sender'], 0, 1));
                                $isSelected = $selectedMessage !== null && $selectedMessage['id'] === $message['id'];
                                ?>
                                <a class="message-row <?= $isSelected ? 'is-selected' : '' ?> <?= $message['unread'] ? 'is-unread' : '' ?>" href="<?= $escape($messageUrl) ?>" <?= $isSelected ? 'aria-current="true"' : '' ?>>
                                    <span class="message-avatar avatar--<?= $escape($message['tone']) ?>" aria-hidden="true"><?= $escape($initial) ?></span>
                                    <span class="message-row__main">
                                        <span class="message-row__meta"><strong><?= $escape($message['sender']) ?></strong><time><?= $escape($message['time']) ?></time></span>
                                        <span class="message-row__subject"><?= $escape($message['subject']) ?></span>
                                        <span class="message-row__preview"><?= $escape($message['preview']) ?></span>
                                        <span class="message-tag tag--<?= $escape($message['tone']) ?>"><?= $escape($message['tag']) ?></span>
                                    </span>
                                    <?php if ($message['unread']): ?><span class="unread-dot" aria-label="Unread"></span><?php endif; ?>
                                </a>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </div>
                    <div class="list-footer"><span class="footer-lock" aria-hidden="true">◆</span> Outgoing mail uses your Gmail account</div>
                </div>

                <article class="reader-panel" aria-label="Message preview">
                    <?php if ($selectedMessage === null): ?>
                        <div class="reader-empty">
                            <div class="reader-empty__illustration" aria-hidden="true">
                                <svg viewBox="0 0 88 72" fill="none"><rect x="8" y="12" width="72" height="50" rx="8" fill="#EEF2FF"/><path d="m15 22 29 22 29-22" stroke="#7185E8" stroke-width="4" stroke-linecap="round" stroke-linejoin="round"/><path d="M15 54h18" stroke="#C1CAF7" stroke-width="4" stroke-linecap="round"/></svg>
                            </div>
                            <h2>Your inbox, at a glance.</h2>
                            <p>Select a message to read it here. Your demo mailbox is private to this session.</p>
                            <button class="text-button" type="button" data-open-compose>Write a message <span aria-hidden="true">→</span></button>
                        </div>
                    <?php else: ?>
                        <div class="reader-toolbar">
                            <span class="reader-toolbar__label"><span class="reader-status-dot"></span> <?= $folder === 'sent' ? 'SENT MESSAGE' : 'MESSAGE DETAILS' ?></span>
                            <span class="reader-toolbar__secure"><svg viewBox="0 0 16 16" fill="none" aria-hidden="true"><rect x="3" y="7" width="10" height="7" rx="1.5" stroke="currentColor" stroke-width="1.3"/><path d="M5.5 7V5a2.5 2.5 0 0 1 5 0v2" stroke="currentColor" stroke-width="1.3" stroke-linecap="round"/></svg> SESSION ONLY</span>
                        </div>
                        <div class="reader-content">
                            <span class="reader-category tag--<?= $escape($selectedMessage['tone']) ?>"><?= $escape($selectedMessage['tag']) ?></span>
                            <h2 class="reader-subject"><?= $escape($selectedMessage['subject']) ?></h2>
                            <div class="sender-card">
                                <span class="sender-avatar avatar--<?= $escape($selectedMessage['tone']) ?>" aria-hidden="true"><?= $escape(strtoupper(substr($selectedMessage['sender'], 0, 1))) ?></span>
                                <div class="sender-details">
                                    <strong><?= $escape($selectedMessage['sender']) ?></strong>
                                    <span><?= $escape($selectedMessage['email']) ?></span>
                                </div>
                                <time class="sender-time"><?= $escape($selectedMessage['time']) ?></time>
                            </div>
                            <div class="message-body"><?= nl2br($escape($selectedMessage['body']), false) ?></div>
                            <div class="reader-signoff">
                                <span class="signoff-rule"></span>
                                <span>End of message</span>
                                <span class="signoff-rule"></span>
                            </div>
                            <div class="demo-disclaimer">
                                <span class="disclaimer-icon" aria-hidden="true">i</span>
                                <p><strong>Demo environment</strong><br>The inbox contains sample messages. Sent messages use your configured Gmail account.</p>
                            </div>
                        </div>
                    <?php endif; ?>
                </article>
            </section>
            <footer class="workspace-footer"><span>Mailroom · DevSecOps Webmail</span><span>Built for a local security lab</span></footer>
        </div>
    </main>
</div>

<dialog class="compose-dialog" id="compose-dialog" data-open-on-load="<?= $showCompose ? 'true' : 'false' ?>" aria-labelledby="compose-title">
    <div class="compose-heading">
        <div><span class="eyebrow">NEW MESSAGE</span><h2 id="compose-title">Compose</h2></div>
        <button class="icon-button" type="button" data-close-compose aria-label="Close compose window">
            <svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="m5 5 10 10M15 5 5 15" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
        </button>
    </div>
    <p class="compose-help">Gmail sends your message to the recipient. Its content is shared with Google and that recipient.</p>
    <?php if ($error !== ''): ?><div class="notice notice--error" role="alert"><?= $escape($error) ?></div><?php endif; ?>
    <form method="post" action="/" class="compose-form">
        <input type="hidden" name="csrf_token" value="<?= $escape($_SESSION['csrf_token']) ?>">
        <label for="recipient">To</label>
        <input id="recipient" name="recipient" type="email" required maxlength="254" autocomplete="email" placeholder="name@example.com" value="<?= $escape($formRecipient) ?>">
        <label for="subject">Subject</label>
        <input id="subject" name="subject" type="text" required maxlength="160" placeholder="Add a subject" value="<?= $escape($formSubject) ?>">
        <label for="body">Message</label>
        <textarea id="body" name="body" required maxlength="10000" rows="7" placeholder="Write your message..."><?= $escape($formBody) ?></textarea>
        <div class="compose-actions">
            <span class="compose-note"><span aria-hidden="true">●</span> Send as <?= $escape($googleUser['email']) ?></span>
            <button class="send-button" type="submit"><svg viewBox="0 0 20 20" fill="none" aria-hidden="true"><path d="m3 9 14-6-5.8 14-2.8-5.2L3 9Zm5.4 2.8L17 3" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round"/></svg>Send email</button>
        </div>
    </form>
</dialog>
</body>
</html>
