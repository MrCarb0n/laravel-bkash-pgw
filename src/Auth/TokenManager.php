<?php

namespace Tiash\LaravelBkash\Auth;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Tiash\LaravelBkash\Contracts\BkashClientInterface;
use Tiash\LaravelBkash\Exceptions\ApiException;
use Tiash\LaravelBkash\Exceptions\NetworkException;
use Tiash\LaravelBkash\Http\HeaderFactory;

class TokenManager
{
    private BkashClientInterface $client;
    private TokenCache $cache;
    private Credentials $credentials;
    private string $baseUrl;
    private string $grantPath;
    private string $refreshPath;

    public function __construct(
        BkashClientInterface $client,
        TokenCache $cache,
        Credentials $credentials,
        string $baseUrl,
        string $grantPath = '/auth/grant-token',
        string $refreshPath = '/auth/refresh-token',
    ) {
        $this->client      = $client;
        $this->cache       = $cache;
        $this->credentials = $credentials;
        $this->baseUrl     = rtrim($baseUrl, '/');
        $this->grantPath   = $grantPath;
        $this->refreshPath = $refreshPath;
    }

    public function appKey(string $account = 'default'): string
    {
        return $this->credentials->get($account)['app_key'];
    }

    public function getToken(string $account = 'default'): string
    {
        $cached = $this->cache->get($account);
        if ($cached !== null && isset($cached['id_token'])) {
            return $cached['id_token'];
        }

        return $this->withTokenLock($account, function () use ($account) {
            $cached = $this->cache->get($account);
            if ($cached !== null && isset($cached['id_token'])) {
                return $cached['id_token'];
            }

            return $this->refreshOrGrant($account);
        });
    }

    public function refreshToken(string $account = 'default'): string
    {
        return $this->withTokenLock($account, fn () => $this->refreshOrGrant($account));
    }

    public function forceRefresh(string $account = 'default'): string
    {
        $this->cache->forget($account);

        return $this->withTokenLock($account, fn () => $this->grantToken($account));
    }

    /**
     * Refresh when a refresh token is available; fall back to a fresh grant.
     */
    private function refreshOrGrant(string $account): string
    {
        $cached = $this->cache->get($account);

        if ($cached !== null && !empty($cached['refresh_token'])) {
            try {
                $token = $this->refreshTokenInner($account, $cached['refresh_token']);
                if ($token !== null) {
                    return $token;
                }
            } catch (ApiException) {
                // Refresh token rejected/expired: fall through to a fresh grant.
            }
        }

        return $this->grantToken($account);
    }

    private function refreshTokenInner(string $account, string $refreshToken): ?string
    {
        $creds = $this->credentials->get($account);
        $headers = HeaderFactory::grant($creds['username'], $creds['password']);

        $payload = [
            'app_key'       => $creds['app_key'],
            'app_secret'    => $creds['app_secret'],
            'refresh_token' => $refreshToken,
        ];
        $response = $this->client->post($this->baseUrl . $this->refreshPath, $payload, $headers);

        if (isset($response['id_token'])) {
            $this->cache->put($account, $response);

            return $response['id_token'];
        }

        return null;
    }

    private function grantToken(string $account): string
    {
        $creds = $this->credentials->get($account);
        $headers = HeaderFactory::grant($creds['username'], $creds['password']);

        $payload = [
            'app_key'    => $creds['app_key'],
            'app_secret' => $creds['app_secret'],
        ];

        $response = $this->client->post($this->baseUrl . $this->grantPath, $payload, $headers);

        if (isset($response['id_token'])) {
            $this->cache->put($account, $response);

            return $response['id_token'];
        }

        throw new ApiException(
            'Failed to obtain bKash token: ' . ($response['errorMessageEn'] ?? $response['statusMessage'] ?? 'Unknown error'),
            (string) ($response['externalCode'] ?? $response['errorCode'] ?? $response['statusCode'] ?? 'TOKEN_GRANT_FAILED'),
            $response,
        );
    }

    /**
     * Run $callback while holding the per-account token lock.
     * Lease (40s) must exceed bkash.http.timeout so a slow grant still owns it;
     * waiters block up to 45s instead of granting in parallel.
     */
    private function withTokenLock(string $account, callable $callback): string
    {
        $lock = $this->cache->lock($account, 40);

        try {
            $lock->block(45);
        } catch (LockTimeoutException $e) {
            throw new NetworkException("Timed out waiting for bKash token lock for account [{$account}]", 0, $e);
        }

        try {
            return $callback();
        } finally {
            $lock->release();
        }
    }
}
