<?php

namespace NimblePHP\Firebase;

/**
 * Firebase Cloud Messaging (FCM HTTP v1) transport.
 *
 * Stateless sender: loads a service account, mints an OAuth2 access token
 * (JWT bearer, RS256) with in-memory caching and posts to the FCM v1 endpoint.
 * No database, no NimblePHP module dependencies - only curl + openssl.
 *
 * Configuration (env):
 *  - FCM_CREDENTIALS_PATH  path to firebase-adminsdk.json (default /run/secrets/firebase-adminsdk.json)
 *  - or FCM_PROJECT_ID / FCM_CLIENT_EMAIL / FCM_PRIVATE_KEY (inline)
 */
class FcmService
{

    protected ?string $accessToken = null;

    protected int $accessTokenExpiresAt = 0;

    /**
     * Send a notification to a single device token.
     * @param string $deviceToken
     * @param array $notification keys: title, body, priority (>=2 => HIGH)
     * @param array $data scalar data payload (stringified)
     * @return array decoded FCM response
     * @throws FcmDeliveryException
     */
    public function sendToDevice(string $deviceToken, array $notification, array $data = []): array
    {
        $config = $this->loadConfig();
        $deviceToken = trim($deviceToken);

        if ($deviceToken === '') {
            throw new FcmDeliveryException('FCM device token is empty', true);
        }

        $response = $this->postJson(
            'https://fcm.googleapis.com/v1/projects/' . rawurlencode($config['project_id']) . '/messages:send',
            [
                'message' => [
                    'token' => $deviceToken,
                    'notification' => [
                        'title' => (string)($notification['title'] ?? ''),
                        'body' => (string)($notification['body'] ?? ''),
                    ],
                    'data' => $this->normalizeData($data),
                    'android' => [
                        'priority' => ((int)($notification['priority'] ?? 0) >= 2) ? 'HIGH' : 'NORMAL',
                    ],
                ],
            ],
            [
                'Authorization: Bearer ' . $this->getAccessToken($config),
                'Content-Type: application/json',
            ]
        );

        if ($response['status_code'] < 200 || $response['status_code'] >= 300) {
            $message = $this->resolveErrorMessage($response['decoded'], $response['body']);
            throw new FcmDeliveryException(
                $message,
                $this->isInvalidTokenResponse($response['body'], $response['decoded']),
                is_array($response['decoded']) ? $response['decoded'] : []
            );
        }

        return is_array($response['decoded']) ? $response['decoded'] : ['name' => $response['body']];
    }

    /**
     * @throws FcmDeliveryException
     */
    protected function getAccessToken(array $config): string
    {
        if ($this->accessToken !== null && time() < ($this->accessTokenExpiresAt - 60)) {
            return $this->accessToken;
        }

        $jwt = $this->buildJwtAssertion($config['client_email'], $config['private_key']);
        $response = $this->postForm(
            'https://oauth2.googleapis.com/token',
            [
                'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
                'assertion' => $jwt,
            ]
        );

        if ($response['status_code'] < 200 || $response['status_code'] >= 300 || !is_array($response['decoded']) || empty($response['decoded']['access_token'])) {
            throw new FcmDeliveryException(
                $this->resolveErrorMessage($response['decoded'], $response['body'], 'Unable to fetch Google OAuth token'),
                false,
                is_array($response['decoded']) ? $response['decoded'] : []
            );
        }

        $this->accessToken = (string)$response['decoded']['access_token'];
        $this->accessTokenExpiresAt = time() + (int)($response['decoded']['expires_in'] ?? 3600);

        return $this->accessToken;
    }

    /**
     * @throws FcmDeliveryException
     */
    protected function buildJwtAssertion(string $clientEmail, string $privateKey): string
    {
        $now = time();
        $header = $this->base64UrlEncode(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $this->base64UrlEncode(json_encode([
            'iss' => $clientEmail,
            'scope' => 'https://www.googleapis.com/auth/firebase.messaging',
            'aud' => 'https://oauth2.googleapis.com/token',
            'iat' => $now,
            'exp' => $now + 3600,
        ]));

        $unsignedToken = $header . '.' . $payload;
        $signature = '';
        $privateKeyResource = openssl_pkey_get_private($privateKey);

        if ($privateKeyResource === false || !openssl_sign($unsignedToken, $signature, $privateKeyResource, OPENSSL_ALGO_SHA256)) {
            throw new FcmDeliveryException('Unable to sign Firebase JWT assertion');
        }

        return $unsignedToken . '.' . $this->base64UrlEncode($signature);
    }

    /**
     * @throws FcmDeliveryException
     */
    protected function loadConfig(): array
    {
        $credentialsPath = trim((string)($_ENV['FCM_CREDENTIALS_PATH'] ?? '/run/secrets/firebase-adminsdk.json'));

        if ($credentialsPath !== '' && is_file($credentialsPath)) {
            $credentials = json_decode((string)file_get_contents($credentialsPath), true);

            if (!is_array($credentials)) {
                throw new FcmDeliveryException('FCM credentials file is invalid JSON');
            }

            return $this->normalizeConfig(
                (string)($credentials['project_id'] ?? ''),
                (string)($credentials['client_email'] ?? ''),
                (string)($credentials['private_key'] ?? '')
            );
        }

        $projectId = trim((string)($_ENV['FCM_PROJECT_ID'] ?? ''));
        $clientEmail = trim((string)($_ENV['FCM_CLIENT_EMAIL'] ?? ''));
        $privateKey = trim((string)($_ENV['FCM_PRIVATE_KEY'] ?? ''));

        return $this->normalizeConfig($projectId, $clientEmail, $privateKey);
    }

    /**
     * @throws FcmDeliveryException
     */
    protected function normalizeConfig(string $projectId, string $clientEmail, string $privateKey): array
    {
        $projectId = trim($projectId);
        $clientEmail = trim($clientEmail);
        $privateKey = trim($privateKey);

        if ($projectId === '' || $clientEmail === '' || $privateKey === '') {
            throw new FcmDeliveryException('FCM configuration is incomplete');
        }

        return [
            'project_id' => $projectId,
            'client_email' => $clientEmail,
            'private_key' => str_replace(["\r\n", "\r"], "\n", str_replace('\n', "\n", $privateKey)),
        ];
    }

    protected function normalizeData(array $data): array
    {
        $normalized = [];

        foreach ($data as $key => $value) {
            if (!is_scalar($value) && $value !== null) {
                $value = json_encode($value);
            }

            $normalized[(string)$key] = match (true) {
                is_bool($value) => $value ? '1' : '0',
                $value === null => '',
                default => (string)$value,
            };
        }

        return $normalized;
    }

    /**
     * @throws FcmDeliveryException
     */
    protected function postJson(string $url, array $payload, array $headers = []): array
    {
        $encodedPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        if ($encodedPayload === false) {
            throw new FcmDeliveryException('Unable to encode FCM payload');
        }

        return $this->request($url, $encodedPayload, array_merge($headers, ['Content-Length: ' . strlen($encodedPayload)]));
    }

    /**
     * @throws FcmDeliveryException
     */
    protected function postForm(string $url, array $payload): array
    {
        $encodedPayload = http_build_query($payload);

        return $this->request(
            $url,
            $encodedPayload,
            [
                'Content-Type: application/x-www-form-urlencoded',
                'Content-Length: ' . strlen($encodedPayload),
            ]
        );
    }

    /**
     * @throws FcmDeliveryException
     */
    protected function request(string $url, string $payload, array $headers): array
    {
        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_TIMEOUT => 30,
        ]);

        $body = curl_exec($ch);

        if ($body === false) {
            $message = curl_error($ch);
            curl_close($ch);

            throw new FcmDeliveryException('FCM request failed: ' . $message);
        }

        $statusCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        $decoded = json_decode($body, true);

        return [
            'status_code' => $statusCode,
            'body' => $body,
            'decoded' => is_array($decoded) ? $decoded : null,
        ];
    }

    protected function resolveErrorMessage(?array $decoded, string $body, string $fallback = 'FCM request failed'): string
    {
        $message = $decoded['error']['message'] ?? null;

        if (is_string($message) && $message !== '') {
            return $message;
        }

        return $body !== '' ? substr($body, 0, 255) : $fallback;
    }

    protected function isInvalidTokenResponse(string $body, ?array $decoded): bool
    {
        $message = strtoupper((string)($decoded['error']['message'] ?? $body));

        return str_contains($message, 'UNREGISTERED')
            || str_contains($message, 'REGISTRATION TOKEN')
            || str_contains($message, 'INVALID_ARGUMENT')
            || str_contains($message, 'REQUESTED ENTITY WAS NOT FOUND');
    }

    protected function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

}
