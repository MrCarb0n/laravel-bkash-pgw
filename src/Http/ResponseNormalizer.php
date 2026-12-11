<?php

namespace Tiash\LaravelBkash\Http;

use Psr\Http\Message\ResponseInterface;
use Tiash\LaravelBkash\Exceptions\ApiException;
use Tiash\LaravelBkash\Exceptions\ErrorCodeMap;
use Tiash\LaravelBkash\Exceptions\NetworkException;

class ResponseNormalizer
{
    public function normalize(ResponseInterface $response): array
    {
        $body = (string) $response->getBody();
        $statusCode = $response->getStatusCode();

        if ($statusCode >= 500) {
            throw new NetworkException("bKash HTTP {$statusCode}: {$body}");
        }

        // Handle 4xx client errors
        if ($statusCode >= 400) {
            $message = "bKash HTTP {$statusCode}";
            $data = [];

            if ($body !== '') {
                $decoded = json_decode($body, true);
                if (is_array($decoded)) {
                    $data = $decoded;
                    $message = $this->extractMessage($data) ?? $message;
                }
            }

            $errorCode = $this->extractCode($data) ?? (string) $statusCode;

            throw new ApiException($message, $errorCode, $data);
        }

        if ($body === '') {
            throw new NetworkException("bKash HTTP {$statusCode}: empty response body");
        }

        $data = json_decode($body, true);

        if (!is_array($data)) {
            throw new NetworkException('bKash returned invalid JSON: ' . substr($body, 0, 200));
        }

        $errorCode = $this->extractCode($data);
        if ($errorCode !== null && $errorCode !== '0000') {
            throw new ApiException(
                $this->extractMessage($data) ?? 'bKash API error',
                $errorCode,
                $data,
            );
        }

        return $data;
    }

    /**
     * v2 APIs use externalCode; legacy APIs use errorCode/statusCode.
     */
    private function extractCode(array $data): ?string
    {
        foreach (['externalCode', 'errorCode', 'statusCode'] as $key) {
            if (isset($data[$key]) && $data[$key] !== '') {
                return (string) $data[$key];
            }
        }

        return null;
    }

    private function extractMessage(array $data): ?string
    {
        $message = $data['errorMessageEn']
            ?? $data['errorMessage']
            ?? $data['statusMessage']
            ?? null;

        if ($message === null) {
            return null;
        }

        $code = $this->extractCode($data);
        if ($code !== null && ErrorCodeMap::has($code)) {
            return ErrorCodeMap::getMessage($code);
        }

        return (string) $message;
    }
}
