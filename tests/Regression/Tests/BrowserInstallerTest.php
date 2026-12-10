<?php
declare(strict_types=1);

namespace Regression\Tests;

use PHPUnit\Framework\TestCase;
use Regression\Browser\BrowserUnavailableException;
use Regression\Browser\Installer;

final class BrowserInstallerTest extends TestCase
{
    private string $tmp;
    private string $source;
    private string $cache;
    /** @var list<array{0: list<string>, 1: string}> commands run, with their working directory */
    private array $commands = [];

    protected function setUp(): void
    {
        $this->tmp = sys_get_temp_dir() . '/rg-installer-' . bin2hex(random_bytes(4));
        $this->source = "$this->tmp/resources/browser";
        $this->cache = "$this->tmp/cache";
        mkdir($this->source, 0777, true);
        file_put_contents("$this->source/package.json", '{"dependencies":{"playwright":"1.49.1"}}');
        file_put_contents("$this->source/package-lock.json", '{"lockfileVersion":3}');
        file_put_contents("$this->source/regression-browser.mjs", '// helper');
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->tmp));
    }

    private function installer(array $env = [], int $exitCode = 0): Installer
    {
        $runner = function (array $command, string $cwd) use ($exitCode): array {
            $this->commands[] = [$command, $cwd];
            if ($exitCode === 0 && $command[0] === 'npm') {
                mkdir("$cwd/node_modules/playwright", 0777, true);
                file_put_contents("$cwd/node_modules/playwright/package.json", '{}');
            }
            return [$exitCode, $exitCode === 0 ? '' : 'npm ERR! network unreachable'];
        };
        return new Installer($this->source, $env + ['REGRESSION_CACHE_DIR' => $this->cache], $runner);
    }

    private function commandNames(): array
    {
        return array_map(fn(array $c) => implode(' ', array_slice($c[0], 0, 2)), $this->commands);
    }

    public function testUsesBundledHelperWhenPlaywrightIsAlreadyInstalledThere(): void
    {
        mkdir("$this->source/node_modules/playwright", 0777, true);
        file_put_contents("$this->source/node_modules/playwright/package.json", '{}');

        $this->assertSame("$this->source/regression-browser.mjs", $this->installer()->helperPath());
        $this->assertSame([], $this->commands, 'nothing to install');
    }

    public function testInstallsIntoCacheOutsideVendorWhenMissing(): void
    {
        $helper = $this->installer()->helperPath();

        $this->assertStringStartsWith($this->cache . '/', $helper, 'composer reinstalls must not wipe the install');
        $this->assertFileExists($helper);
        $this->assertFileExists(dirname($helper) . '/node_modules/playwright/package.json');
        $this->assertSame(['npm ci', 'node ' . dirname($helper) . '/node_modules/playwright/cli.js'], $this->commandNames());
        $this->assertContains('chromium', $this->commands[1][0], 'downloads the browser');
    }

    public function testSecondCallReusesTheInstall(): void
    {
        $first = $this->installer()->helperPath();
        $this->commands = [];

        $this->assertSame($first, $this->installer()->helperPath());
        $this->assertSame([], $this->commands);
    }

    public function testNewHelperVersionGetsItsOwnInstall(): void
    {
        $first = $this->installer()->helperPath();
        file_put_contents("$this->source/package-lock.json", '{"lockfileVersion":3,"v":2}');

        $this->assertNotSame($first, $this->installer()->helperPath());
    }

    public function testSkipsBrowserDownloadWhenAnInstalledChromeChannelIsUsed(): void
    {
        $this->installer(['REGRESSION_BROWSER_CHANNEL' => 'chrome'])->helperPath();

        $this->assertSame(['npm ci'], $this->commandNames());
    }

    public function testCustomHelperIsUsedAsIs(): void
    {
        $this->assertSame('/opt/helper.mjs', $this->installer(['REGRESSION_BROWSER_HELPER' => '/opt/helper.mjs'])->helperPath());
        $this->assertSame([], $this->commands);
    }

    public function testAutoInstallCanBeDisabled(): void
    {
        $this->expectException(BrowserUnavailableException::class);
        $this->expectExceptionMessageMatches('/REGRESSION_BROWSER_AUTO_INSTALL/');
        try {
            $this->installer(['REGRESSION_BROWSER_AUTO_INSTALL' => '0'])->helperPath();
        } finally {
            $this->assertSame([], $this->commands);
        }
    }

    public function testFailedInstallIsReportedAndRetriedNextTime(): void
    {
        try {
            $this->installer(exitCode: 1)->helperPath();
            $this->fail('expected BrowserUnavailableException');
        } catch (BrowserUnavailableException $e) {
            $this->assertStringContainsString('npm ERR! network unreachable', $e->getMessage());
        }

        $this->commands = [];
        $this->installer()->helperPath();
        $this->assertNotSame([], $this->commands, 'a failed install must not be cached as done');
    }
}
