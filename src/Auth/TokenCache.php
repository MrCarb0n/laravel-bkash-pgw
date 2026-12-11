<?php

namespace Tiash\LaravelBkash\Auth;

use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;

class TokenCache
{
    private Repository $cache;
    private int $ttlBuffer;
    private string $scope;

    public function __construct(Repository $cache, int $ttlBuffer = 300, string $scope = 'sandbox')
    {
        $this->cache     = $cache;
        $this->ttlBuffer = $ttlBuffer;
        $this->scope     = $scope;
    }

    /**
     * Cached access token; when it has expired but a refresh token survives,
     * returns ['refresh_token' => ...] so callers can rotate instead of re-granting.
     */
    public function get(string $account): ?array
    {
        $data = $this->cache->get($this->tokenKey($account));

        if (is_array($data) && isset($data['id_token'])) {
            return $data;
        }

        $refreshToken = $this->cache->get($this->refreshKey($account));

        return is_string($refreshToken) && $refreshToken !== ''
            ? ['refresh_token' => $refreshToken]
            : null;
    }

    public function put(string $account, array $tokenData): void
    {
        $this->cache->put($this->tokenKey($account), $tokenData, $this->calculateTtl($tokenData));

        if (!empty($tokenData['refresh_token'])) {
            // Refresh tokens live 30 days; keep them past access-token expiry.
            $this->cache->put($this->refreshKey($account), $tokenData['refresh_token'], 2592000);
        }
    }

    public function forget(string $account): void
    {
        $this->cache->forget($this->tokenKey($account));
    }

    public function calculateTtl(array $tokenData): int
    {
        $expiresIn = $tokenData['expires_in'] ?? 3600;

        return max(60, (int) $expiresIn - $this->ttlBuffer);
    }

    /**
     * Owner-aware lock (Laravel cache lock) for token acquisition.
     * Requires a lock-capable store: array, file, database, redis, memcached.
     */
    public function lock(string $account, int $seconds = 40): Lock
    {
        $store = $this->cache->getStore();

        if (!$store instanceof LockProvider) {
            throw new \RuntimeException('bKash token lock requires a lock-capable cache store (array, file, database, redis, memcached).');
        }

        return $store->lock($this->lockKey($account), $seconds);
    }

    private function tokenKey(string $account): string
    {
        return "bkash_token_{$this->scope}_{$account}";
    }

    private function refreshKey(string $account): string
    {
        return "bkash_refresh_{$this->scope}_{$account}";
    }

    private function lockKey(string $account): string
    {
        return "bkash_token_lock_{$this->scope}_{$account}";
    }
}
