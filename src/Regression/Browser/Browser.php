<?php
declare(strict_types=1);

namespace Regression\Browser;

/**
 * Client for the Playwright helper (resources/browser/regression-browser.mjs).
 * One Node process per PHP process, started lazily and reused across scenarios.
 *
 * Requirements (only where browser-based scenarios run): Node.js >= 18 with npm. Playwright (and,
 * unless REGRESSION_BROWSER_CHANNEL is set, its Chromium) is installed on first use, see Installer.
 */
final class Browser
{
    private static ?self $instance = null;

    /** @var resource|null */
    private $process = null;
    /** @var resource|null */
    private $stdin = null;
    /** @var resource|null */
    private $stdout = null;
    private int $nextId = 1;
    /** Set once the helper is known not to work here; later visits fail fast with the same reason. */
    private static ?string $unavailable = null;
    /** Whether the current helper process has answered at least once (it started fine). */
    private bool $answered = false;

    public static function instance(): self
    {
        return self::$instance ??= new self();
    }

    /**
     * Installs the helper's dependencies on first use (see Installer).
     *
     * @throws BrowserUnavailableException
     */
    public static function helperPath(): string
    {
        return Installer::create()->helperPath();
    }

    /**
     * @param array{
     *   cookies?: array<int, array{name: string, value: string, domain: string, path?: string, secure?: bool, httpOnly?: bool}>,
     *   localStorage?: array<string, string>,
     *   headers?: array<string, string>,
     *   markers?: string[],
     *   waitUntil?: string,
     *   timeoutMs?: int,
     *   settleMs?: int,
     *   actions?: array<int, array<string, string>>,
     * } $options
     * @return array{ok: bool, status: ?int, finalUrl: string, hits: array, unmatched: array, pageErrors: array, console: array, error?: string}
     */
    public function visit(string $url, array $options = []): array
    {
        if (self::$unavailable !== null) {
            throw new BrowserUnavailableException(self::$unavailable);
        }
        $this->start();
        $id = $this->nextId++;
        fwrite($this->stdin, json_encode(['id' => $id, 'cmd' => 'visit', 'url' => $url] + $options) . "\n");
        fflush($this->stdin);

        // navigation + Sidecar boot (possibly twice: reload after a metadata change) + actions + settle
        $timeout = (($options['timeoutMs'] ?? 30000) * 2 + ($options['sidecarTimeoutMs'] ?? 45000) * 2
            + ($options['settleMs'] ?? 1500)) / 1000 * (1 + ($options['markerRetries'] ?? 3)) + 30;
        $deadline = microtime(true) + $timeout;
        $line = '';
        while (!str_ends_with($line, "\n")) {
            if (microtime(true) > $deadline) {
                $this->stop();
                throw new BrowserException("Browser helper did not answer within {$timeout}s for $url");
            }
            $read = [$this->stdout];
            $write = $except = null;
            if (@stream_select($read, $write, $except, 1) > 0) {
                $chunk = fgets($this->stdout);
                if ($chunk === false) {
                    $started = $this->answered;
                    $this->stop();
                    if (!$started) {
                        $this->unavailable('Browser helper exited on startup (is Node.js >= 18 installed? set REGRESSION_NODE)');
                    }
                    throw new BrowserException('Browser helper exited unexpectedly');
                }
                $line .= $chunk;
            }
        }
        $response = json_decode($line, true);
        if (!is_array($response)) {
            throw new BrowserException('Invalid answer from browser helper: ' . substr($line, 0, 300));
        }
        if (!empty($response['fatal'])) {
            $started = $this->answered;
            $this->stop();
            // id 0: the helper couldn't initialize (Playwright not installed, browser can't be launched)
            if (!$started || ($response['id'] ?? null) === 0) {
                $this->unavailable($response['error'] ?? 'Browser helper failed to start');
            }
            throw new BrowserException($response['error'] ?? 'Browser helper failed');
        }
        $this->answered = true;
        if (empty($response['ok'])) {
            throw new BrowserException("Browser could not load $url: " . ($response['error'] ?? 'unknown error'));
        }
        return $response;
    }

    private function start(): void
    {
        if ($this->process !== null && proc_get_status($this->process)['running']) {
            return;
        }
        try {
            $helper = self::helperPath();
        } catch (BrowserUnavailableException $e) {
            $this->unavailable($e->getMessage());
        }
        if (!is_file($helper)) {
            $this->unavailable("Browser helper not found: $helper");
        }
        $node = getenv('REGRESSION_NODE') ?: 'node';
        $process = @proc_open([$node, $helper], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => STDERR], $pipes, dirname($helper));
        if (!is_resource($process)) {
            $this->unavailable("Cannot start browser helper with `$node` (Node.js >= 18 required)");
        }
        [$this->process, $this->stdin, $this->stdout] = [$process, $pipes[0], $pipes[1]];
        $this->answered = false;
    }

    private function unavailable(string $reason): never
    {
        self::$unavailable = $reason;
        throw new BrowserUnavailableException($reason);
    }

    public function stop(): void
    {
        if ($this->process === null) {
            return;
        }
        @fwrite($this->stdin, json_encode(['cmd' => 'close']) . "\n");
        @fclose($this->stdin);
        @fclose($this->stdout);
        self::terminate($this->process, 5.0);
        $this->process = $this->stdin = $this->stdout = null;
    }

    /**
     * Waits up to $grace seconds for a process to exit, then kills it. proc_close() alone can block for
     * minutes when a browser lingers on shutdown.
     *
     * @param resource $process
     */
    public static function terminate($process, float $grace): void
    {
        $deadline = microtime(true) + $grace;
        while (proc_get_status($process)['running'] && microtime(true) < $deadline) {
            usleep(100_000);
        }
        if (proc_get_status($process)['running']) {
            proc_terminate($process, 15);
            usleep(500_000);
            if (proc_get_status($process)['running']) {
                proc_terminate($process, 9);
            }
        }
        proc_close($process);
    }

    public function __destruct()
    {
        $this->stop();
    }
}
