<?php
declare(strict_types=1);

namespace Regression\Client;

use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Retries requests that failed in transport (the instance could not be reached), so a network
 * hiccup is not reported as a regression. HTTP responses, whatever their status, are never retried.
 */
final class Retry
{
    private const CURLE_COULDNT_RESOLVE_HOST = 6;
    private const CURLE_COULDNT_CONNECT = 7;
    private const CURLE_OPERATION_TIMEDOUT = 28;
    private const IDEMPOTENT_METHODS = ['GET', 'HEAD', 'OPTIONS', 'PUT', 'DELETE', 'TRACE'];

    /**
     * @param int $retries Retries after the first attempt; 0 disables retrying.
     * @param callable(int): int|null $delay Milliseconds to wait before retry N (1-based); default 1s, 2s, 4s...
     */
    public static function middleware(int $retries, ?callable $delay = null): callable
    {
        return Middleware::retry(
            static fn(int $attempt, RequestInterface $request, ?ResponseInterface $response = null, ?\Throwable $e = null): bool
                => $attempt < $retries && $e instanceof ConnectException && self::isRetryable($request, $e),
            $delay ?? static fn(int $attempt): int => 1000 * 2 ** ($attempt - 1),
        );
    }

    private static function isRetryable(RequestInterface $request, ConnectException $e): bool
    {
        if (self::neverReachedServer($e)) {
            return true;
        }
        // Read timeouts etc.: the server may already have executed the request; replay only if that is harmless.
        return in_array(strtoupper($request->getMethod()), self::IDEMPOTENT_METHODS, true);
    }

    private static function neverReachedServer(ConnectException $e): bool
    {
        $errno = $e->getHandlerContext()['errno'] ?? null;
        $message = $e->getMessage();
        if ($errno === null && preg_match('/cURL error (\d+):/', $message, $m)) {
            $errno = (int)$m[1];
        }

        return match ($errno) {
            self::CURLE_COULDNT_RESOLVE_HOST, self::CURLE_COULDNT_CONNECT => true,
            // cURL uses 28 for both connect and transfer timeouts; only the former is safe to replay.
            self::CURLE_OPERATION_TIMEDOUT => (bool)preg_match('/(Connection|Resolving) timed out/i', $message),
            default => false,
        };
    }
}
