<?php

declare(strict_types=1);

namespace App\Push;

/**
 * Firebase Cloud Messaging, HTTP v1 API.
 *
 * Authenticates with a Firebase service account (the JSON key file from the
 * Firebase console). The key signs a short JWT that Google exchanges for an
 * access token, which is cached on disk for most of its hour.
 *
 * Messages are data-only and high priority, so Android wakes the app even when
 * it is closed, and collapse into one if several arrive while a phone is offline.
 */
final class FcmClient implements PushTransport
{
    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';
    private const TIMEOUT_SECONDS = 5;

    private ?array $account = null;
    private ?string $accessToken = null;
    private int $accessTokenExpires = 0;

    public function __construct(
        private readonly string $credentialsFile,
        private readonly string $cacheFile,
    ) {
    }

    public function send(string $platform, string $pushToken, array $data): string
    {
        if ($platform !== 'fcm') {
            return self::FAILED;
        }
        $account = $this->account();
        $token = $this->accessToken($account);
        if ($token === null) {
            return self::FAILED;
        }

        $message = [
            'message' => [
                'token' => $pushToken,
                'data' => array_map('strval', $data),
                'android' => [
                    'priority' => 'high',
                    'collapse_key' => 'sync',
                    'ttl' => '3600s',
                ],
            ],
        ];
        $url = 'https://fcm.googleapis.com/v1/projects/' . rawurlencode((string) $account['project_id']) . '/messages:send';
        [$status, $body] = self::post($url, json_encode($message, JSON_THROW_ON_ERROR), [
            'Authorization: Bearer ' . $token,
            'Content-Type: application/json',
        ]);

        if ($status === 200) {
            return self::SENT;
        }
        // 404 UNREGISTERED, or 400 INVALID_ARGUMENT about the token: the device is gone.
        $error = json_decode($body, true)['error'] ?? [];
        $code = '';
        foreach (($error['details'] ?? []) as $detail) {
            $code = (string) ($detail['errorCode'] ?? $code);
        }
        if ($status === 404 || $code === 'UNREGISTERED' || ($status === 400 && str_contains((string) ($error['message'] ?? ''), 'registration token'))) {
            return self::GONE;
        }
        if ($status === 401) {
            $this->forgetAccessToken();
        }
        error_log(sprintf('Hourflint push: FCM returned %d %s', $status, $code !== '' ? $code : (string) ($error['status'] ?? '')));
        return self::FAILED;
    }

    private function account(): array
    {
        if ($this->account === null) {
            $json = is_readable($this->credentialsFile) ? file_get_contents($this->credentialsFile) : false;
            $account = $json !== false ? json_decode($json, true) : null;
            if (!is_array($account) || empty($account['project_id']) || empty($account['client_email']) || empty($account['private_key'])) {
                throw new \RuntimeException('Push: the Firebase service account file is missing or incomplete.');
            }
            $this->account = $account;
        }
        return $this->account;
    }

    private function accessToken(array $account): ?string
    {
        $now = time();
        if ($this->accessToken !== null && $this->accessTokenExpires > $now + 60) {
            return $this->accessToken;
        }
        $cached = is_readable($this->cacheFile) ? json_decode((string) file_get_contents($this->cacheFile), true) : null;
        if (is_array($cached) && ($cached['expires'] ?? 0) > $now + 60 && is_string($cached['token'] ?? null)) {
            $this->accessToken = $cached['token'];
            $this->accessTokenExpires = (int) $cached['expires'];
            return $this->accessToken;
        }

        $tokenUri = (string) ($account['token_uri'] ?? 'https://oauth2.googleapis.com/token');
        $jwt = self::jwt([
            'iss' => $account['client_email'],
            'scope' => self::SCOPE,
            'aud' => $tokenUri,
            'iat' => $now,
            'exp' => $now + 3600,
        ], (string) $account['private_key']);
        [$status, $body] = self::post($tokenUri, http_build_query([
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]), ['Content-Type: application/x-www-form-urlencoded']);
        $result = json_decode($body, true);
        if ($status !== 200 || !is_string($result['access_token'] ?? null)) {
            error_log(sprintf('Hourflint push: could not get a Google access token (%d %s)', $status, (string) ($result['error'] ?? '')));
            return null;
        }

        $this->accessToken = $result['access_token'];
        $this->accessTokenExpires = $now + (int) ($result['expires_in'] ?? 3600);
        $dir = dirname($this->cacheFile);
        if (is_dir($dir) || @mkdir($dir, 0775, true)) {
            $tmp = $this->cacheFile . '.' . bin2hex(random_bytes(4));
            if (@file_put_contents($tmp, json_encode(['token' => $this->accessToken, 'expires' => $this->accessTokenExpires])) !== false) {
                @chmod($tmp, 0600);
                @rename($tmp, $this->cacheFile);
            }
        }
        return $this->accessToken;
    }

    private function forgetAccessToken(): void
    {
        $this->accessToken = null;
        $this->accessTokenExpires = 0;
        @unlink($this->cacheFile);
    }

    private static function jwt(array $claims, string $privateKey): string
    {
        $b64 = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
        $input = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT'])) . '.' . $b64(json_encode($claims));
        if (!openssl_sign($input, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Push: could not sign with the Firebase service account key.');
        }
        return $input . '.' . $b64($signature);
    }

    /** @return array{0: int, 1: string} status (0 when unreachable) and body */
    private static function post(string $url, string $body, array $headers): array
    {
        $context = stream_context_create(['http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headers),
            'content' => $body,
            'timeout' => self::TIMEOUT_SECONDS,
            'ignore_errors' => true,
        ]]);
        $response = @file_get_contents($url, false, $context);
        $headers = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? []) // PHP 8.4+
            : ($http_response_header ?? []);
        $status = 0;
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $status = (int) $m[1];
            }
        }
        return [$status, $response === false ? '' : $response];
    }
}
