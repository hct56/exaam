<?php
declare(strict_types=1);

function googleOAuthConfig(): array
{
    $clientId = getenv('GOOGLE_CLIENT_ID') ?: '';
    $clientSecret = getenv('GOOGLE_CLIENT_SECRET') ?: '';
    $redirectUri = getenv('GOOGLE_REDIRECT_URI') ?: '';

    if ($clientId === '' || $clientSecret === '' || $redirectUri === '') {
        throw new RuntimeException(
            'Google sign-in is not configured. Add GOOGLE_CLIENT_ID, GOOGLE_CLIENT_SECRET, and GOOGLE_REDIRECT_URI to .env.'
        );
    }

    return [
        'client_id' => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri' => $redirectUri,
    ];
}

function googleBase64Url(string $value): string
{
    return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
}

function googleHttpRequest(
    string $url,
    string $method,
    array $headers,
    string $body,
    string $operation,
    string $failureMessage
): array {
    $context = stream_context_create([
        'http' => [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'ignore_errors' => true,
            'timeout' => 20,
        ],
        'ssl' => [
            'verify_peer' => true,
            'verify_peer_name' => true,
        ],
    ]);

    $response = @file_get_contents($url, false, $context);
    $statusLine = $http_response_header[0] ?? '';
    $status = preg_match('/\s([0-9]{3})\s/', $statusLine, $matches) === 1
        ? (int) $matches[1]
        : 0;

    if ($response === false || $status < 200 || $status >= 300) {
        $errorStatus = '';
        $errorReason = '';
        if (is_string($response)) {
            $errorData = json_decode($response, true);
            $apiError = is_array($errorData) && is_array($errorData['error'] ?? null)
                ? $errorData['error']
                : [];
            $errors = is_array($apiError['errors'] ?? null) ? $apiError['errors'] : [];
            $firstError = is_array($errors[0] ?? null) ? $errors[0] : [];
            $errorStatus = is_string($apiError['status'] ?? null)
                ? preg_replace('/[^A-Za-z0-9_.-]/', '', $apiError['status'])
                : '';
            $errorReason = is_string($firstError['reason'] ?? null)
                ? preg_replace('/[^A-Za-z0-9_.-]/', '', $firstError['reason'])
                : '';
        }

        error_log(
            'Google ' . $operation . ' failed with HTTP ' . $status .
            ($errorStatus !== '' ? ' (' . $errorStatus . ')' : '') .
            ($errorReason !== '' ? ', reason ' . $errorReason : '') . '.'
        );
        throw new RuntimeException($failureMessage);
    }

    try {
        $data = json_decode($response, true, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException $exception) {
        error_log('Google ' . $operation . ' returned invalid JSON.');
        throw new RuntimeException($failureMessage);
    }

    if (!is_array($data)) {
        error_log('Google ' . $operation . ' returned an unexpected response.');
        throw new RuntimeException($failureMessage);
    }

    return $data;
}

function startGoogleOAuth(): void
{
    $config = googleOAuthConfig();
    $state = bin2hex(random_bytes(32));
    $verifier = googleBase64Url(random_bytes(32));
    $challenge = googleBase64Url(hash('sha256', $verifier, true));

    $_SESSION['google_oauth_state'] = $state;
    $_SESSION['google_oauth_started_at'] = time();
    $_SESSION['google_pkce_verifier'] = $verifier;

    $parameters = [
        'client_id' => $config['client_id'],
        'redirect_uri' => $config['redirect_uri'],
        'response_type' => 'code',
        'scope' => 'openid email profile https://www.googleapis.com/auth/gmail.send',
        'access_type' => 'offline',
        'prompt' => 'consent',
        'include_granted_scopes' => 'true',
        'state' => $state,
        'code_challenge' => $challenge,
        'code_challenge_method' => 'S256',
    ];

    header(
        'Location: https://accounts.google.com/o/oauth2/v2/auth?' .
        http_build_query($parameters, '', '&', PHP_QUERY_RFC3986),
        true,
        302
    );
    exit;
}

function completeGoogleOAuth(): void
{
    $config = googleOAuthConfig();
    $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
    $code = is_string($_GET['code'] ?? null) ? $_GET['code'] : '';
    $expectedState = $_SESSION['google_oauth_state'] ?? '';
    $startedAt = $_SESSION['google_oauth_started_at'] ?? 0;
    $verifier = $_SESSION['google_pkce_verifier'] ?? '';

    unset(
        $_SESSION['google_oauth_state'],
        $_SESSION['google_oauth_started_at'],
        $_SESSION['google_pkce_verifier']
    );

    if (
        isset($_GET['error'])
        || !is_string($expectedState)
        || !is_string($verifier)
        || !is_int($startedAt)
        || $code === ''
        || $state === ''
        || !hash_equals($expectedState, $state)
        || $startedAt < time() - 600
    ) {
        throw new RuntimeException('Google sign-in was cancelled or expired. Please try again.');
    }

    $tokenResponse = googleHttpRequest(
        'https://oauth2.googleapis.com/token',
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'code' => $code,
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'redirect_uri' => $config['redirect_uri'],
            'grant_type' => 'authorization_code',
            'code_verifier' => $verifier,
        ]),
        'OAuth token exchange',
        'Google sign-in failed. Check your OAuth client settings and try again.'
    );

    $accessToken = $tokenResponse['access_token'] ?? '';
    $tokenScope = is_string($tokenResponse['scope'] ?? null)
        ? explode(' ', $tokenResponse['scope'])
        : [];
    if (
        !is_string($accessToken)
        || $accessToken === ''
        || !in_array('https://www.googleapis.com/auth/gmail.send', $tokenScope, true)
    ) {
        throw new RuntimeException('Google did not grant Gmail send access. Sign in again and approve the requested permission.');
    }

    $profile = googleHttpRequest(
        'https://openidconnect.googleapis.com/v1/userinfo',
        'GET',
        ['Authorization: Bearer ' . $accessToken, 'Accept: application/json'],
        '',
        'OpenID profile lookup',
        'Google could not verify your account. Please try signing in again.'
    );
    $emailVerified = ($profile['email_verified'] ?? false) === true
        || ($profile['email_verified'] ?? '') === 'true';
    $email = is_string($profile['email'] ?? null) ? $profile['email'] : '';
    $subject = is_string($profile['sub'] ?? null) ? $profile['sub'] : '';

    if (!$emailVerified || $email === '' || $subject === '') {
        throw new RuntimeException('Google did not return a verified email address for this account.');
    }

    $refreshToken = is_string($tokenResponse['refresh_token'] ?? null)
        ? $tokenResponse['refresh_token']
        : '';
    $previousUser = $_SESSION['google_user'] ?? [];
    if (
        $refreshToken === ''
        && is_array($previousUser)
        && ($previousUser['sub'] ?? '') === $subject
        && is_string($_SESSION['google_refresh_token'] ?? null)
    ) {
        $refreshToken = $_SESSION['google_refresh_token'];
    }
    if ($refreshToken === '') {
        throw new RuntimeException('Google did not grant offline access. Sign in again and approve the requested permission.');
    }

    if (isset($previousUser['sub']) && $previousUser['sub'] !== $subject) {
        unset($_SESSION['sent_messages'], $_SESSION['read_messages']);
    }

    session_regenerate_id(true);
    $_SESSION['google_user'] = [
        'sub' => $subject,
        'email' => $email,
        'name' => is_string($profile['name'] ?? null) && $profile['name'] !== ''
            ? $profile['name']
            : $email,
    ];
    $_SESSION['google_access_token'] = $accessToken;
    $_SESSION['google_access_expires_at'] = time() + max(60, (int) ($tokenResponse['expires_in'] ?? 3600));
    $_SESSION['google_refresh_token'] = $refreshToken;
}

function googleAccessToken(): string
{
    $accessToken = $_SESSION['google_access_token'] ?? '';
    $expiresAt = $_SESSION['google_access_expires_at'] ?? 0;
    if (
        is_string($accessToken)
        && $accessToken !== ''
        && is_int($expiresAt)
        && $expiresAt > time() + 60
    ) {
        return $accessToken;
    }

    $refreshToken = $_SESSION['google_refresh_token'] ?? '';
    if (!is_string($refreshToken) || $refreshToken === '') {
        throw new RuntimeException('Your Google session expired. Sign out and sign in again.');
    }

    $config = googleOAuthConfig();
    $response = googleHttpRequest(
        'https://oauth2.googleapis.com/token',
        'POST',
        ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
        http_build_query([
            'client_id' => $config['client_id'],
            'client_secret' => $config['client_secret'],
            'refresh_token' => $refreshToken,
            'grant_type' => 'refresh_token',
        ]),
        'access token refresh',
        'Google could not refresh your session. Sign out and sign in again.'
    );

    $accessToken = $response['access_token'] ?? '';
    if (!is_string($accessToken) || $accessToken === '') {
        throw new RuntimeException('Google returned an invalid access token. Sign out and sign in again.');
    }

    $_SESSION['google_access_token'] = $accessToken;
    $_SESSION['google_access_expires_at'] = time() + max(60, (int) ($response['expires_in'] ?? 3600));

    return $accessToken;
}
