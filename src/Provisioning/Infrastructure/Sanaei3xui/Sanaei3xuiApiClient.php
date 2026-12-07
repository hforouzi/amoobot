<?php

declare(strict_types=1);

namespace App\Provisioning\Infrastructure\Sanaei3xui;

use App\Entity\VpnPanel;
use App\Module\Application\DriverDisabledException;
use App\Module\Application\RemoteAccessGate;
use App\Provisioning\Infrastructure\PanelCredentials;
use App\Provisioning\Infrastructure\PanelHttpClientFactory;
use App\Shared\Domain\SecretRedactor;
use App\Shared\Infrastructure\SafeErrorLog;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class Sanaei3xuiApiClient
{
    private array $cookiesByPanel = [];
    private array $loggedInPanels = [];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly PanelHttpClientFactory $panelHttpClientFactory,
        private readonly PanelCredentials $credentials,
        private readonly RemoteAccessGate $gate,
    ) {
    }

    public function login(VpnPanel $panel): array
    {
        if ($this->useBearerAuth($panel)) {
            $this->loggedInPanels[$this->panelKey($panel)] = true;
            $this->log(sprintf('panel_auth_success panel_id=%s mode="bearer"', $panel->getId() ?? 'null'));

            return [
                'ok' => true,
                'status' => 200,
                'data' => ['success' => true, 'auth' => 'bearer'],
                'empty' => false,
                'success' => true,
                'bodyPreview' => '',
                'error' => null,
            ];
        }

        $baseUrl = $this->normalizeBaseUrl($panel);
        $username = trim((string) $panel->getUsername());
        $password = (string) $this->credentials->password($panel);

        if ('' === $baseUrl || '' === $username || '' === $password) {
            $this->log(sprintf('panel_login_failed panel_id=%s reason="missing_credentials_or_base_url"', $panel->getId() ?? 'null'));

            return $this->errorResult('invalid_panel_credentials');
        }

        $result = $this->request(
            $panel,
            'POST',
            '/login',
            [
                'json' => [
                    'username' => $username,
                    'password' => $password,
                ],
            ],
            false
        );

        if ($this->isSuccessfulStatus($result['status'])) {
            $this->loggedInPanels[$this->panelKey($panel)] = true;
            $this->log(sprintf('panel_login_success panel_id=%s base_url="%s"', $panel->getId() ?? 'null', $baseUrl));
        } else {
            $this->loggedInPanels[$this->panelKey($panel)] = false;
            $this->log(sprintf('panel_login_failed panel_id=%s status=%s', $panel->getId() ?? 'null', (string) ($result['status'] ?? null)));
        }

        return $result;
    }

    public function listInbounds(VpnPanel $panel): array
    {
        if (!$this->ensureLogin($panel)) {
            $this->log(sprintf('inbound_list_failure panel_id=%s reason="login_failed"', $panel->getId() ?? 'null'));

            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'GET', '/panel/api/inbounds/list');
    }

    public function listLegacyInbounds(VpnPanel $panel): array
    {
        if (!$this->ensureLogin($panel)) {
            $this->log(sprintf('legacy_inbounds_list_failure panel_id=%s reason="login_failed"', $panel->getId() ?? 'null'));

            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'GET', '/xui/API/inbounds');
    }

    public function getInbound(VpnPanel $panel, string $id): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'GET', '/panel/api/inbounds/get/'.rawurlencode($id));
    }

    public function getClientTraffic(VpnPanel $panel, string $email): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'GET', '/panel/api/inbounds/getClientTraffics/'.rawurlencode($email));
    }

    public function getClientTrafficById(VpnPanel $panel, string $clientId): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'GET', '/panel/api/inbounds/getClientTrafficsById/'.rawurlencode($clientId));
    }

    public function addClient(VpnPanel $panel, int $inboundId, array $client, array $context = []): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        $clientApiMode = $this->getClientApiMode($panel);
        if ('clients' === $clientApiMode) {
            $this->log(sprintf(
                'add_client_request panel_id=%s inbound_id="%s" client_api_mode="%s" add_client_endpoint="/panel/api/clients/add" %s',
                $panel->getId() ?? 'null',
                $inboundId,
                $clientApiMode,
                $this->formatDiagnosticContext($context)
            ));

            $result = $this->request(
                $panel,
                'POST',
                '/panel/api/clients/add',
                [
                    'json' => [
                        'client' => $this->buildClientsApiClientPayload($client),
                        'inboundIds' => [$inboundId],
                    ],
                ]
            );

            $this->logAddClientResponse($panel, $inboundId, $clientApiMode, $result);

            return $result;
        }

        $this->log(sprintf(
            'add_client_request panel_id=%s inbound_id="%s" client_api_mode="%s" add_client_endpoint="/panel/api/inbounds/addClient" %s',
            $panel->getId() ?? 'null',
            $inboundId,
            $clientApiMode,
            $this->formatDiagnosticContext($context)
        ));

        $result = $this->request(
            $panel,
            'POST',
            '/panel/api/inbounds/addClient',
            [
                'json' => [
                    'id' => $inboundId,
                    'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                ],
            ]
        );

        $this->logAddClientResponse($panel, $inboundId, $clientApiMode, $result);

        return $result;
    }

    public function updateClient(VpnPanel $panel, int $inboundId, string $clientId, array $client, array $context = []): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        $this->log(sprintf(
            'update_client_request panel_id=%s inbound_id="%s" %s',
            $panel->getId() ?? 'null',
            $inboundId,
            $this->formatDiagnosticContext($context)
        ));

        $payload = [
            'id' => $inboundId,
            'settings' => json_encode(['clients' => [$client]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        ];

        $this->log(sprintf(
            'update_client_payload_check endpoint="/panel/api/inbounds/updateClient/%s" payload_id_type="%s" payload_id_value="%s" %s',
            $clientId,
            gettype($payload['id']),
            (string) $payload['id'],
            $this->formatDiagnosticContext($context)
        ));

        if (!is_int($payload['id'])) {
            throw new \RuntimeException('Sanaei updateClient payload id must be integer.');
        }

        $result = $this->request(
            $panel,
            'POST',
            '/panel/api/inbounds/updateClient/'.$clientId,
            ['json' => $payload]
        );

        $this->log(sprintf(
            'update_client_response panel_id=%s inbound_id="%s" status=%s ok=%s success=%s empty=%s error="%s" body_preview="%s"',
            $panel->getId() ?? 'null',
            $inboundId,
            (string) ($result['status'] ?? 'null'),
            (($result['ok'] ?? false) === true) ? 'true' : 'false',
            (($result['success'] ?? false) === true) ? 'true' : 'false',
            (($result['empty'] ?? false) === true) ? 'true' : 'false',
            (string) ($result['error'] ?? ''),
            (string) ($result['bodyPreview'] ?? '')
        ));

        return $result;
    }

    public function deleteClient(VpnPanel $panel, string $inboundId, string $clientId): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'POST', sprintf('/panel/api/inbounds/%s/delClient/%s', rawurlencode($inboundId), rawurlencode($clientId)));
    }

    public function deleteClientByEmail(VpnPanel $panel, string $inboundId, string $email): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'POST', sprintf('/panel/api/inbounds/%s/delClientByEmail/%s', rawurlencode($inboundId), rawurlencode($email)));
    }

    public function resetClientTraffic(VpnPanel $panel, string $inboundId, string $email): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'POST', sprintf('/panel/api/inbounds/%s/resetClientTraffic/%s', rawurlencode($inboundId), rawurlencode($email)));
    }

    public function getClientLinks(VpnPanel $panel, int $inboundId, string $email): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'GET', sprintf('/panel/api/inbounds/getClientLinks/%d/%s', $inboundId, rawurlencode($email)));
    }

    public function getSubLinks(VpnPanel $panel, string $subId): array
    {
        if (!$this->ensureLogin($panel)) {
            return $this->errorResult('login_failed');
        }

        return $this->request($panel, 'GET', '/panel/api/inbounds/getSubLinks/'.rawurlencode($subId));
    }

    public function getConfiguredApiVersion(VpnPanel $panel): string
    {
        return $this->isV3($panel) ? 'v3' : 'legacy';
    }

    public function getConfiguredAuthMode(VpnPanel $panel): string
    {
        $config = $this->panelConfig($panel);
        $mode = strtolower(trim((string) ($config['auth_mode'] ?? $panel->getAuthMode() ?? '')));

        return in_array($mode, ['cookie', 'bearer'], true) ? $mode : 'cookie';
    }

    public function isBearerAuthEnabled(VpnPanel $panel): bool
    {
        return $this->useBearerAuth($panel);
    }

    public function getPanelApiBaseUrl(VpnPanel $panel): string
    {
        return $this->buildApiUrl($panel, '/panel/api');
    }

    private function ensureLogin(VpnPanel $panel): bool
    {
        if ($this->useBearerAuth($panel)) {
            return true;
        }

        if (($this->loggedInPanels[$this->panelKey($panel)] ?? false) === true) {
            if (null !== $this->buildCookieHeader($panel)) {
                return true;
            }
            $this->loggedInPanels[$this->panelKey($panel)] = false;
        }

        $result = $this->login($panel);

        return $this->isSuccessfulStatus($result['status']);
    }

    private function request(VpnPanel $panel, string $method, string $path, array $options = [], bool $expectJson = true): array
    {
        // PM3b-2a: nothing is sent while the vpn module or this panel's driver is disabled. This client reports failures
        // as results, never as exceptions, so the gate's refusal is one too: its callers' usual failure handling.
        try {
            $this->gate->assertOpen($panel);
        } catch (DriverDisabledException $e) {
            $this->log(sprintf('panel_request_refused panel_id=%s reason="%s" endpoint="%s"', $panel->getId() ?? 'null', $e->reason, $path));

            return $this->errorResult($e->reason);
        }

        $requestUrl = $this->buildApiUrl($panel, $path);
        if ('' === trim($requestUrl)) {
            return $this->errorResult('invalid_base_url');
        }

        $options = array_replace($this->panelHttpClientFactory->createRequestOptions($panel), $options);
        $transportDiagnostics = $this->panelHttpClientFactory->diagnostics($panel);
        $this->logPanelHttpRequest($panel, $method, $path, $requestUrl, $expectJson, $transportDiagnostics);

        $headers = $options['headers'] ?? [];
        foreach ($this->buildHeaders($panel) as $header) {
            $headers[] = $header;
        }
        $options['headers'] = $headers;

        try {
            $response = $this->httpClient->request($method, $requestUrl, $options);
            $statusCode = $response->getStatusCode();
            if (!$this->useBearerAuth($panel)) {
                $this->captureCookies($panel, $response->getHeaders(false));
            }
            $content = trim($response->getContent(false));

            if ('' === $content) {
                $this->log(sprintf('empty_api_response endpoint="%s" status=%d', $path, $statusCode));

                $result = [
                    'ok' => $this->isSuccessfulStatus($statusCode),
                    'status' => $statusCode,
                    'data' => null,
                    'empty' => true,
                    'success' => $this->isSuccessfulStatus($statusCode),
                    'bodyPreview' => '',
                    'error' => null,
                ];
                $this->logPanelHttpResponse($panel, $method, $path, $requestUrl, $result);

                return $result;
            }

            $decoded = json_decode($content, true);
            if (JSON_ERROR_NONE === json_last_error() && is_array($decoded)) {
                $businessSuccess = $decoded['success'] ?? null;
                $previewRaw = json_encode($decoded, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

                $result = [
                    'ok' => $this->isSuccessfulStatus($statusCode),
                    'status' => $statusCode,
                    'data' => $decoded,
                    'empty' => false,
                    'success' => is_bool($businessSuccess) ? $businessSuccess : $this->isSuccessfulStatus($statusCode),
                    'bodyPreview' => $this->sanitizeSnippet((string) ($previewRaw ?: '')),
                    'error' => null,
                ];
                $this->logPanelHttpResponse($panel, $method, $path, $requestUrl, $result);

                return $result;
            }

            if ($expectJson) {
                $preview = $this->sanitizeSnippet($content);
                $this->log(sprintf(
                    'non_json_api_response endpoint="%s" status=%d body_preview="%s"',
                    $path,
                    $statusCode,
                    $preview
                ));

                $result = [
                    'ok' => false,
                    'status' => $statusCode,
                    'data' => null,
                    'empty' => false,
                    'success' => false,
                    'bodyPreview' => $preview,
                    'error' => 'non_json_response',
                ];
                $this->logPanelHttpResponse($panel, $method, $path, $requestUrl, $result);

                return $result;
            }

            $result = [
                'ok' => $this->isSuccessfulStatus($statusCode),
                'status' => $statusCode,
                'data' => null,
                'empty' => false,
                'success' => $this->isSuccessfulStatus($statusCode),
                'bodyPreview' => $this->sanitizeSnippet($content),
                'error' => null,
            ];
            $this->logPanelHttpResponse($panel, $method, $path, $requestUrl, $result);

            return $result;
        } catch (TransportExceptionInterface $e) {
            $this->logPanelHttpTransportFailure($panel, $method, $path, $requestUrl, $e);
            $this->log(sprintf('api_transport_failure endpoint="%s" message="%s"', $path, $this->sanitizeSnippet($e->getMessage())));

            return $this->errorResult('transport_failure');
        }
    }

    private function logPanelHttpRequest(VpnPanel $panel, string $method, string $path, string $requestUrl, bool $expectJson, array $transportDiagnostics): void
    {
        $basePath = trim((string) ($this->panelConfig($panel)['base_path'] ?? $panel->getBasePath() ?? ''));

        $this->log(sprintf(
            'panel_http_request panel_id=%s method="%s" input_path="%s" final_url="%s" base_url="%s" base_path="%s" api_version="%s" auth_mode="%s" auth_type="%s" expect_json=%s proxy_enabled=%s proxy_source="%s" timeout=%s',
            $panel->getId() ?? 'null',
            $method,
            $this->sanitizeSnippet($path),
            $this->sanitizeUrlForLog($requestUrl),
            $this->sanitizeUrlForLog($this->normalizeBaseUrl($panel)),
            SecretRedactor::mask($basePath),
            $this->getConfiguredApiVersion($panel),
            $this->getConfiguredAuthMode($panel),
            $this->useBearerAuth($panel) ? 'bearer' : 'cookie',
            $expectJson ? 'yes' : 'no',
            (($transportDiagnostics['proxyEnabled'] ?? false) === true) ? 'yes' : 'no',
            (string) ($transportDiagnostics['proxySource'] ?? 'none'),
            (string) ($transportDiagnostics['timeout'] ?? '')
        ));
    }

    private function logPanelHttpResponse(VpnPanel $panel, string $method, string $path, string $requestUrl, array $result): void
    {
        $this->log(sprintf(
            'panel_http_response panel_id=%s method="%s" input_path="%s" final_url="%s" status=%s ok=%s empty=%s body_preview="%s"',
            $panel->getId() ?? 'null',
            $method,
            $this->sanitizeSnippet($path),
            $this->sanitizeUrlForLog($requestUrl),
            (string) ($result['status'] ?? 'null'),
            (($result['ok'] ?? false) === true) ? 'yes' : 'no',
            (($result['empty'] ?? false) === true) ? 'yes' : 'no',
            $this->sanitizeSnippet((string) ($result['bodyPreview'] ?? ''))
        ));
    }

    private function logPanelHttpTransportFailure(VpnPanel $panel, string $method, string $path, string $requestUrl, TransportExceptionInterface $exception): void
    {
        $this->log(sprintf(
            'panel_http_transport_failure panel_id=%s method="%s" input_path="%s" final_url="%s" message="%s"',
            $panel->getId() ?? 'null',
            $method,
            $this->sanitizeSnippet($path),
            $this->sanitizeUrlForLog($requestUrl),
            $this->sanitizeSnippet($exception->getMessage())
        ));
    }

    private function getClientApiMode(VpnPanel $panel): string
    {
        $mode = strtolower(trim((string) ($this->panelConfig($panel)['client_api_mode'] ?? $panel->getClientApiMode() ?? '')));

        return in_array($mode, ['inbound_legacy', 'clients'], true) ? $mode : 'inbound_legacy';
    }

//    private function buildClientsApiClientPayload(array $client): array
//    {
//        $allowedKeys = [
//            'email',
//            'totalGB',
//            'expiryTime',
//            'tgId',
//            'limitIp',
//            'enable',
//            'id',
//            'subId',
//            'flow',
//            'password',
//        ];
//
//        $payload = [];
//        foreach ($allowedKeys as $key) {
//            if (array_key_exists($key, $client) && null !== $client[$key]) {
//                $payload[$key] = $client[$key];
//            }
//        }
//
//        return $payload;
//    }
    private function buildClientsApiClientPayload(array $client): array
    {
        return [
            'email' => (string) ($client['email'] ?? ''),
            'totalGB' => (int) ($client['totalGB'] ?? 0),
            'expiryTime' => (int) ($client['expiryTime'] ?? 0),
            'tgId' => (int) ($client['tgId'] ?? 0),
            'limitIp' => (int) ($client['limitIp'] ?? 0),
            'enable' => (bool) ($client['enable'] ?? true),
        ];
    }
    private function logAddClientResponse(VpnPanel $panel, int $inboundId, string $clientApiMode, array $result): void
    {
        $this->log(sprintf(
            'add_client_response panel_id=%s inbound_id="%s" client_api_mode="%s" status=%s ok=%s success=%s empty=%s error="%s" body_preview="%s"',
            $panel->getId() ?? 'null',
            $inboundId,
            $clientApiMode,
            (string) ($result['status'] ?? 'null'),
            (($result['ok'] ?? false) === true) ? 'true' : 'false',
            (($result['success'] ?? false) === true) ? 'true' : 'false',
            (($result['empty'] ?? false) === true) ? 'true' : 'false',
            $this->sanitizeSnippet((string) ($result['error'] ?? '')),
            $this->sanitizeSnippet((string) ($result['bodyPreview'] ?? ''))
        ));
    }

    private function captureCookies(VpnPanel $panel, array $headers): void
    {
        $cookies = $this->cookiesByPanel[$this->panelKey($panel)] ?? [];

        foreach ($headers['set-cookie'] ?? [] as $rawCookie) {
            $cookieParts = explode(';', (string) $rawCookie, 2);
            $nameValue = trim($cookieParts[0] ?? '');
            if ('' === $nameValue || !str_contains($nameValue, '=')) {
                continue;
            }

            $nameValueParts = explode('=', $nameValue, 2);
            if (2 !== count($nameValueParts)) {
                continue;
            }

            [$cookieName, $cookieValue] = $nameValueParts;
            $cookieName = trim($cookieName);
            if ('' === $cookieName) {
                continue;
            }

            $cookies[$cookieName] = trim($cookieValue);
        }

        if ([] !== $cookies) {
            $this->cookiesByPanel[$this->panelKey($panel)] = $cookies;
        }
    }

    private function panelConfig(VpnPanel $panel): array
    {
        return is_array($panel->getConfig()) ? $panel->getConfig() : [];
    }

    private function isV3(VpnPanel $panel): bool
    {
        $config = $this->panelConfig($panel);
        $apiVersion = strtolower(trim((string) ($config['api_version'] ?? $panel->getApiVersion() ?? 'legacy')));

        return 'v3' === $apiVersion;
    }

    private function useBearerAuth(VpnPanel $panel): bool
    {
        if (!$this->isV3($panel)) {
            return false;
        }

        $config = $this->panelConfig($panel);
        $authMode = strtolower(trim((string) ($config['auth_mode'] ?? '')));
        $apiToken = $this->getApiToken($panel);

        if ('' === $apiToken) {
            return false;
        }

        if ('cookie' === $authMode) {
            return false;
        }

        return '' === $authMode || 'bearer' === $authMode;
    }

    private function buildHeaders(VpnPanel $panel): array
    {
        $headers = ['Accept: application/json'];
        if ($this->useBearerAuth($panel)) {
            $headers[] = 'Authorization: Bearer '.$this->getApiToken($panel);

            return $headers;
        }

        $cookieHeader = $this->buildCookieHeader($panel);
        if (null !== $cookieHeader) {
            $headers[] = 'Cookie: '.$cookieHeader;
        }

        return $headers;
    }

    private function buildApiUrl(VpnPanel $panel, string $path): string
    {
        $baseUrl = $this->normalizeBaseUrl($panel);
        if ('' === $baseUrl) {
            return '';
        }

        $basePath = trim((string) ($this->panelConfig($panel)['base_path'] ?? $panel->getBasePath() ?? ''));
        $basePath = trim($basePath, '/');
        $normalizedPath = '/'.ltrim($path, '/');

        if ('' === $basePath) {
            return $baseUrl.$normalizedPath;
        }

        return $baseUrl.'/'.$basePath.$normalizedPath;
    }

    private function getApiToken(VpnPanel $panel): string
    {
        return trim((string) $this->credentials->apiToken($panel));
    }

    private function buildCookieHeader(VpnPanel $panel): ?string
    {
        $cookies = $this->cookiesByPanel[$this->panelKey($panel)] ?? [];
        if ([] === $cookies) {
            return null;
        }

        $pairs = [];
        foreach ($cookies as $cookieName => $cookieValue) {
            $pairs[] = sprintf('%s=%s', $cookieName, $cookieValue);
        }

        return implode('; ', $pairs);
    }

    private function normalizeBaseUrl(VpnPanel $panel): string
    {
        return rtrim((string) $panel->getBaseUrl(), '/');
    }

    private function panelKey(VpnPanel $panel): string
    {
        return sprintf('%s|%s|%s', $panel->getId() ?? 0, $panel->getBaseUrl() ?? '', $panel->getUsername() ?? '');
    }

    private function isSuccessfulStatus(?int $statusCode): bool
    {
        return null !== $statusCode && $statusCode >= 200 && $statusCode < 300;
    }

    private function sanitizeSnippet(string $text): string
    {
        $snippet = preg_replace('/https?:\/\/\S+/i', '[url-redacted]', $text) ?? $text;
        $snippet = preg_replace('/("?(?:password|passwd|token|cookie|session)"?\s*[:=]\s*)"[^"]*"/i', '$1"[redacted]"', $snippet) ?? $snippet;
        $snippet = preg_replace('/Bearer\s+[A-Za-z0-9\-\._~\+\/]+=*/i', 'Bearer [redacted]', $snippet) ?? $snippet;
        $snippet = preg_replace('/\s+/', ' ', $snippet) ?? $snippet;

        return mb_substr(trim($snippet), 0, 300);
    }

    private function sanitizeUrlForLog(string $url): string
    {
        $sanitized = preg_replace('#^([a-z][a-z0-9+\-.]*://)([^/@\s:]+):([^/@\s]*)@#i', '$1[redacted]@', $url) ?? $url;
        $sanitized = preg_replace('/([?&](?:api[_-]?token|access[_-]?token|token|password|passwd|cookie|session|authorization)=)[^&#]*/i', '$1[redacted]', $sanitized) ?? $sanitized;

        return mb_substr(trim($sanitized), 0, 500);
    }

    private function errorResult(string $error): array
    {
        return [
            'ok' => false,
            'status' => null,
            'data' => null,
            'empty' => false,
            'success' => false,
            'bodyPreview' => '',
            'error' => $error,
        ];
    }

    private function formatDiagnosticContext(array $context): string
    {
        $allowed = [
            'localInboundId',
            'remoteInboundId',
            'remoteInboundIdRaw',
            'remoteInboundIdInt',
            'protocol',
            'network',
            'security',
            'clientUuid',
            'email',
            'serviceId',
            'orderId',
            'totalGB',
            'expiryTime',
            'subId',
        ];

        $pairs = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $context)) {
                continue;
            }

            $value = in_array($key, ['clientUuid', 'subId'], true) ? SecretRedactor::mask((string) $context[$key]) : $this->sanitizeSnippet((string) $context[$key]);
            $pairs[] = sprintf('%s="%s"', $key, $value);
        }

        return implode(' ', $pairs);
    }

    /** Last line of defence: a URL path, config link or UUID that reached a message is masked here too. */
    private function log(string $message): void
    {
        SafeErrorLog::write('[Sanaei3xuiApiClient] '.SecretRedactor::maskAccess($message));
    }
}
