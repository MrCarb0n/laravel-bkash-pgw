<?php

namespace Tiash\LaravelBkash\Security;

use Illuminate\Contracts\Cache\Repository;
use Tiash\LaravelBkash\Exceptions\SignatureException;

class SnsCertificateStore
{
    private Repository $cache;
    private int $ttl;

    public function __construct(Repository $cache, int $ttl = 3600)
    {
        $this->cache = $cache;
        $this->ttl   = $ttl;
    }

    public function get(string $url): string
    {
        $key = 'bkash_sns_cert_' . md5($url);
        $cached = $this->cache->get($key);

        if ($cached) {
            return $cached;
        }

        $context = stream_context_create([
            'http' => [
                'method'         => 'GET',
                'timeout'        => 5,
                'follow_location' => 0,
            ],
            'ssl' => [
                'verify_peer'      => true,
                'verify_peer_name' => true,
            ],
        ]);

        $content = @file_get_contents($url, false, $context);
        if ($content === false) {
            throw new SignatureException("Failed to download SNS certificate from {$url}");
        }

        $this->cache->put($key, $content, $this->ttl);

        return $content;
    }
}
