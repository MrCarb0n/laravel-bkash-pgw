<?php

namespace Tiash\LaravelBkash\Api\Concerns;

use Tiash\LaravelBkash\Auth\TokenManager;
use Tiash\LaravelBkash\Exceptions\ApiException;
use Tiash\LaravelBkash\Http\HeaderFactory;

/**
 * Shared authenticated requests for the API classes. Uses $this->client
 * and $this->tokenManager from the using class (credentials live in the
 * token manager); a different token manager may be passed per call.
 *
 * On an auth rejection (401 / error 2079, e.g. a token revoked by credential
 * rotation) the token is force-refreshed and the call retried exactly once.
 * The first attempt was rejected before any money moved, so retrying is safe.
 */
trait SendsAuthenticatedRequests
{
    private function postAuthenticated(string $endpoint, array $payload, string $account = 'default', ?TokenManager $tokenManager = null): array
    {
        return $this->requestAuthenticated('POST', $endpoint, $payload, $account, $tokenManager);
    }

    private function getAuthenticated(string $endpoint, string $account = 'default', ?TokenManager $tokenManager = null): array
    {
        return $this->requestAuthenticated('GET', $endpoint, null, $account, $tokenManager);
    }

    private function requestAuthenticated(string $method, string $endpoint, ?array $payload, string $account, ?TokenManager $tokenManager = null): array
    {
        $manager = $tokenManager ?? $this->tokenManager;

        $send = fn (array $headers) => $method === 'GET'
            ? $this->client->get($endpoint, $headers)
            : $this->client->post($endpoint, $payload ?? [], $headers);

        try {
            return $send($this->authHeaders($account, $manager));
        } catch (ApiException $e) {
            if (!in_array($e->getErrorCode(), ['2079', '401'], true)) {
                throw $e;
            }

            $token = $manager->forceRefresh($account);

            return $send(HeaderFactory::idToken($token, $manager->appKey($account)));
        }
    }

    private function authHeaders(string $account, ?TokenManager $tokenManager = null): array
    {
        $manager = $tokenManager ?? $this->tokenManager;

        return HeaderFactory::idToken(
            $manager->getToken($account),
            $manager->appKey($account),
        );
    }
}
