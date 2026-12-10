<?php
declare(strict_types=1);

namespace Regression\Browser;

/**
 * Makes the Playwright helper runnable without manual setup.
 *
 * The helper's Node dependencies are installed on first use into a per-user cache directory, outside
 * vendor/, so `composer install`/`update` does not wipe them. The directory is keyed by the helper's
 * package-lock.json and script, so a new framework version gets its own install. Parallel workers
 * share one install under a file lock. Unless an installed browser channel is used
 * (REGRESSION_BROWSER_CHANNEL=chrome|msedge), Playwright's Chromium is downloaded as well.
 *
 * Environment:
 *   REGRESSION_BROWSER_HELPER        custom helper script, used as-is
 *   REGRESSION_BROWSER_AUTO_INSTALL  0 to never install (fail with instructions instead)
 *   REGRESSION_CACHE_DIR             install location (default: $XDG_CACHE_HOME or ~/.cache, /sugarcrm-regression)
 *   REGRESSION_NODE, REGRESSION_NPM  node / npm executables
 */
final class Installer
{
    private const HELPER = 'regression-browser.mjs';
    private const FILES = ['package.json', 'package-lock.json', self::HELPER];
    private const MARKER = '.installed';

    /** @var callable(list<string>, string): array{0: int, 1: string} */
    private $run;

    /**
     * @param array<string, string> $env
     * @param callable(list<string>, string): array{0: int, 1: string}|null $run runs a command in a directory,
     *        returns [exit code, output]
     */
    public function __construct(
        private readonly string $sourceDir,
        private readonly array $env,
        ?callable $run = null,
    ) {
        $this->run = $run ?? self::runProcess(...);
    }

    public static function create(): self
    {
        return new self(dirname(__DIR__, 3) . '/resources/browser', getenv());
    }

    /**
     * @throws BrowserUnavailableException when the helper cannot be installed
     */
    public function helperPath(): string
    {
        if ($custom = $this->env('REGRESSION_BROWSER_HELPER')) {
            return $custom;
        }
        // A development checkout (or a manual `npm ci` in vendor) already has everything.
        if (is_file("$this->sourceDir/node_modules/playwright/package.json")) {
            return "$this->sourceDir/" . self::HELPER;
        }

        $dir = $this->installDir();
        if (!is_file("$dir/" . self::MARKER)) {
            if ($this->env('REGRESSION_BROWSER_AUTO_INSTALL') === '0') {
                throw new BrowserUnavailableException(sprintf(
                    'playwright is not installed and REGRESSION_BROWSER_AUTO_INSTALL=0: run `npm ci && npx playwright install chromium` in %s',
                    $this->sourceDir
                ));
            }
            $this->install($dir);
        }
        return "$dir/" . self::HELPER;
    }

    private function installDir(): string
    {
        $hash = '';
        foreach (self::FILES as $file) {
            $hash .= sha1_file("$this->sourceDir/$file") ?: '';
        }
        return $this->cacheRoot() . '/browser-' . substr(sha1($hash), 0, 12);
    }

    private function cacheRoot(): string
    {
        if ($dir = $this->env('REGRESSION_CACHE_DIR')) {
            return rtrim($dir, '/');
        }
        $base = $this->env('XDG_CACHE_HOME') ?: (($this->env('HOME') ?: sys_get_temp_dir()) . '/.cache');
        return rtrim($base, '/') . '/sugarcrm-regression';
    }

    private function install(string $dir): void
    {
        if (!is_dir($dir) && !@mkdir($dir, 0777, true) && !is_dir($dir)) {
            throw new BrowserUnavailableException("Cannot create $dir to install the browser helper (set REGRESSION_CACHE_DIR)");
        }
        $lock = fopen("$dir/.lock", 'c');
        if ($lock === false) {
            throw new BrowserUnavailableException("Cannot lock $dir/.lock");
        }
        try {
            flock($lock, LOCK_EX); // another worker may be installing right now
            if (is_file("$dir/" . self::MARKER)) {
                return;
            }
            foreach (self::FILES as $file) {
                copy("$this->sourceDir/$file", "$dir/$file");
            }
            $this->exec([$this->env('REGRESSION_NPM') ?: 'npm', 'ci', '--no-audit', '--no-fund'], $dir, 'npm ci');
            if (!$this->env('REGRESSION_BROWSER_CHANNEL')) {
                $this->exec(
                    [$this->env('REGRESSION_NODE') ?: 'node', "$dir/node_modules/playwright/cli.js", 'install', 'chromium'],
                    $dir,
                    'playwright install chromium'
                );
            }
            file_put_contents("$dir/" . self::MARKER, date(DATE_ATOM));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param list<string> $command */
    private function exec(array $command, string $dir, string $label): void
    {
        fwrite(STDERR, "Installing browser helper: $label in $dir ...\n");
        [$code, $output] = ($this->run)($command, $dir);
        if ($code !== 0) {
            throw new BrowserUnavailableException(sprintf(
                'cannot install the browser helper (`%s` exited with %d): %s',
                $label,
                $code,
                trim(substr($output, -1000))
            ));
        }
    }

    /**
     * @param list<string> $command
     * @return array{0: int, 1: string}
     */
    private static function runProcess(array $command, string $cwd): array
    {
        $process = @proc_open($command, [1 => ['pipe', 'w'], 2 => ['redirect', 1]], $pipes, $cwd);
        if (!is_resource($process)) {
            return [127, "cannot run {$command[0]} (is Node.js >= 18 with npm installed? set REGRESSION_NODE / REGRESSION_NPM)"];
        }
        $output = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        return [proc_close($process), (string)$output];
    }

    private function env(string $name): string
    {
        return (string)($this->env[$name] ?? '');
    }
}
