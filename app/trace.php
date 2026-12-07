<?php
declare(strict_types=1);

$traceId = '';
$parentSpanId = null;
$traceParent = $_SERVER['HTTP_TRACEPARENT'] ?? '';

if (is_string($traceParent) && preg_match('/^00-([a-f0-9]{32})-([a-f0-9]{16})-([a-f0-9]{2})$/i', $traceParent, $matches)) {
    $traceId = strtolower($matches[1]);
    $parentSpanId = strtolower($matches[2]);
}

if ($traceId === '') {
    $requestId = $_SERVER['HTTP_X_REQUEST_ID'] ?? '';
    $traceId = is_string($requestId) && preg_match('/^[a-f0-9]{32}$/i', $requestId)
        ? strtolower($requestId)
        : bin2hex(random_bytes(16));
}

$spanId = bin2hex(random_bytes(8));
$startedAt = microtime(true);
$usageAtStart = getrusage();
$requestPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$requestPath = is_string($requestPath) ? $requestPath : '/';

header('X-Trace-ID: ' . $traceId);

register_shutdown_function(static function () use (
    $traceId,
    $spanId,
    $parentSpanId,
    $startedAt,
    $usageAtStart,
    $requestPath
): void {
    $status = http_response_code();
    $statusCode = $status === false ? 200 : $status;
    $usageAtEnd = getrusage();
    $cpuSeconds = static function (array $usage): float {
        return (float) ($usage['ru_utime.tv_sec'] ?? 0)
            + (float) ($usage['ru_utime.tv_usec'] ?? 0) / 1000000
            + (float) ($usage['ru_stime.tv_sec'] ?? 0)
            + (float) ($usage['ru_stime.tv_usec'] ?? 0) / 1000000;
    };
    $requestCpuSeconds = max(0, $cpuSeconds($usageAtEnd) - $cpuSeconds($usageAtStart));
    $requestLog = json_encode([
        'timestamp' => gmdate('Y-m-d\TH:i:s\Z'),
        'level' => $statusCode >= 500 ? 'error' : 'info',
        'event' => 'http_request_completed',
        'trace_id' => $traceId,
        'span_id' => $spanId,
        'method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
        'route' => $requestPath,
        'status' => $statusCode,
        'duration_ms' => max(0, (int) round((microtime(true) - $startedAt) * 1000)),
        'php_cpu_seconds' => round($requestCpuSeconds, 6),
        'php_memory_peak_bytes' => memory_get_peak_usage(true),
    ], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    if (file_put_contents('/var/log/php/app-requests.jsonl', $requestLog . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        error_log('Unable to write structured application request log.');
    }

    $endpoint = getenv('TRACE_ENDPOINT');
    if (!is_string($endpoint) || $endpoint === '') {
        return;
    }

    $span = [
        'traceId' => $traceId,
        'id' => $spanId,
        'name' => strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . $requestPath,
        'timestamp' => (int) round($startedAt * 1000000),
        'duration' => max(1, (int) round((microtime(true) - $startedAt) * 1000000)),
        'localEndpoint' => ['serviceName' => 'webmail-app'],
        'kind' => 'SERVER',
        'tags' => [
            'http.method' => $_SERVER['REQUEST_METHOD'] ?? 'GET',
            'http.route' => $requestPath,
            'http.status_code' => (string) $statusCode,
        ],
    ];

    if ($parentSpanId !== null) {
        $span['parentId'] = $parentSpanId;
    }

    $payload = json_encode([$span], JSON_THROW_ON_ERROR);
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: application/json\r\n",
            'content' => $payload,
            'timeout' => 0.2,
            'ignore_errors' => true,
        ],
    ]);

    $response = @file_get_contents($endpoint, false, $context);
    $responseStatus = $http_response_header[0] ?? '';
    if ($response === false || !preg_match('/\s2\d\d\s/', $responseStatus)) {
        $lastError = error_get_last();
        $reason = is_array($lastError) ? $lastError['message'] : 'collector returned a non-success status';
        error_log('Trace export failed: ' . $reason);
    }
});
