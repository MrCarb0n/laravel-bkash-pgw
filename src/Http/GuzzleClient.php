<?php

namespace Tiash\LaravelBkash\Http;

use GuzzleHttp\Client as GuzzleHttpClient;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\HandlerStack;
use Tiash\LaravelBkash\Contracts\BkashClientInterface;
use Tiash\LaravelBkash\Exceptions\NetworkException;

class GuzzleClient implements BkashClientInterface
{
    private $client;
    private ResponseNormalizer $normalizer;
    private int $retry;
    private int $retryDelay;

    public function __construct(string $baseUrl, array $httpConfig, ResponseNormalizer $normalizer, ?HandlerStack $handler = null)
    {
        $this->normalizer  = $normalizer;
        $this->retry       = $httpConfig['retry'] ?? 2;
        $this->retryDelay  = $httpConfig['retry_delay'] ?? 100000; // microseconds

        $options = [
            'base_uri'        => rtrim($baseUrl, '/') . '/',
            'timeout'         => $httpConfig['timeout'] ?? 30,
            'connect_timeout' => $httpConfig['connect_timeout'] ?? 10,
            'http_errors'     => false,
        ];

        if ($handler !== null) {
            $options['handler'] = $handler;
        }

        $this->client = new GuzzleHttpClient($options);
    }

    /**
     * @inheritDoc
     */
    public function post(string $endpoint, array $payload, array $headers = []): array
    {
        return $this->request('POST', $endpoint, $payload, $headers);
    }

    /**
     * @inheritDoc
     */
    public function get(string $endpoint, array $headers = []): array
    {
        return $this->request('GET', $endpoint, null, $headers);
    }

    private function request(string $method, string $endpoint, ?array $payload, array $headers): array
    {
        $options = ['headers' => $headers];
        if ($payload !== null) {
            $options['json'] = $payload;
        }

        // Retry GETs and read-only POSTs only. Money-moving POSTs are never
        // retried: after a timeout the caller must query status first
        // (bKash execute allows one attempt per paymentId).
        $path = parse_url($endpoint, PHP_URL_PATH) ?: $endpoint;
        $readOnlySuffixes = [
            '/query/payment',
            '/query/agreement',
            '/general/search-transaction',
            '/refund/payment/status',
        ];
        $isIdempotent = $method === 'GET';
        foreach ($readOnlySuffixes as $suffix) {
            if (str_ends_with($path, $suffix)) {
                $isIdempotent = true;

                break;
            }
        }

        $maxAttempts = $isIdempotent ? $this->retry + 1 : 1;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            try {
                $response = $this->client->request($method, $endpoint, $options);

                return $this->normalizer->normalize($response);
            } catch (GuzzleException $e) {
                if ($attempt >= $maxAttempts) {
                    throw new NetworkException(
                        "bKash {$method} {$endpoint} failed: {$e->getMessage()}",
                        0,
                        $e,
                    );
                }
                usleep($this->retryDelay * $attempt);
            } catch (NetworkException $e) {
                // 5xx / empty / malformed body: transient, retry safe calls.
                if ($attempt >= $maxAttempts) {
                    throw $e;
                }
                usleep($this->retryDelay * $attempt);
            }
        }

        throw new NetworkException("bKash request exhausted retries");
    }
}
