<?php
declare(strict_types=1);

namespace Regression\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use Regression\Client\Retry;

final class RetryTest extends TestCase
{
    private function client(MockHandler $mock, int $retries = 2): Client
    {
        $stack = HandlerStack::create($mock);
        $stack->push(Retry::middleware($retries, static fn(int $n): int => 0));
        return new Client(['handler' => $stack, 'http_errors' => false]);
    }

    private static function connectError(RequestInterface $request, int $errno, string $message): ConnectException
    {
        return new ConnectException("cURL error $errno: $message", $request, null, ['errno' => $errno]);
    }

    public static function retriedProvider(): array
    {
        return [
            'connect timeout, GET' => ['GET', 28, 'Connection timed out after 35656 milliseconds'],
            'connect timeout, POST' => ['POST', 28, 'Connection timed out after 15001 milliseconds'],
            'resolve timeout, POST' => ['POST', 28, 'Resolving timed out after 15000 milliseconds'],
            'connection refused, POST' => ['POST', 7, 'Failed to connect to host port 443'],
            'DNS failure, PUT' => ['PUT', 6, 'Could not resolve host: example.com'],
            'read timeout, GET' => ['GET', 28, 'Operation timed out after 120002 milliseconds with 0 bytes received'],
        ];
    }

    /** @dataProvider retriedProvider */
    public function testRetriesTransientConnectionFailure(string $method, int $errno, string $message): void
    {
        $mock = new MockHandler([
            fn(RequestInterface $r) => self::connectError($r, $errno, $message),
            new Response(200, [], 'ok'),
        ]);

        $response = $this->client($mock)->send(new Request($method, 'https://example.com/rest/v11_27/ping'));

        $this->assertSame(200, $response->getStatusCode());
        $this->assertSame(0, $mock->count(), 'the request must have been sent twice');
    }

    public function testDoesNotReplayNonIdempotentRequestAfterReadTimeout(): void
    {
        // The request reached the server and may have been executed: replaying a POST could create data twice.
        $mock = new MockHandler([
            fn(RequestInterface $r) => self::connectError($r, 28, 'Operation timed out after 120002 milliseconds with 0 bytes received'),
            new Response(200),
        ]);

        $this->expectException(ConnectException::class);
        try {
            $this->client($mock)->send(new Request('POST', 'https://example.com/rest/v11_27/Accounts'));
        } finally {
            $this->assertSame(1, $mock->count(), 'POST must not be replayed');
        }
    }

    public function testGivesUpAfterConfiguredRetries(): void
    {
        $fail = fn(RequestInterface $r) => self::connectError($r, 28, 'Connection timed out after 15001 milliseconds');
        $mock = new MockHandler([$fail, $fail, $fail, new Response(200)]);

        $this->expectException(ConnectException::class);
        try {
            $this->client($mock, 2)->send(new Request('GET', 'https://example.com/'));
        } finally {
            $this->assertSame(1, $mock->count(), '1 attempt + 2 retries, then the error is reported');
        }
    }

    public function testDoesNotRetryHttpResponses(): void
    {
        $mock = new MockHandler([new Response(500), new Response(200)]);

        $response = $this->client($mock)->send(new Request('GET', 'https://example.com/'));

        $this->assertSame(500, $response->getStatusCode(), 'an HTTP error status is a test result, not a transport failure');
    }

    public function testZeroRetriesDisablesRetrying(): void
    {
        $mock = new MockHandler([
            fn(RequestInterface $r) => self::connectError($r, 7, 'Failed to connect'),
            new Response(200),
        ]);

        $this->expectException(ConnectException::class);
        $this->client($mock, 0)->send(new Request('GET', 'https://example.com/'));
    }
}
