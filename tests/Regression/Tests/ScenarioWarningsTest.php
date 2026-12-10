<?php
declare(strict_types=1);

namespace Regression\Tests;

use PHPUnit\Framework\TestCase;
use Regression\Config;
use Regression\Runner\ScenarioExecutor;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * A PHP warning inside a scenario (e.g. an undefined array key because the instance returned unexpected
 * data) means the scenario did not check what it claims to: it must fail, not pass vacuously.
 */
final class ScenarioWarningsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/rg-warn-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function runScenario(string $class, string $body): array
    {
        $file = "$this->dir/$class.php";
        file_put_contents($file, <<<PHP
        <?php
        class $class extends \Regression\Regression
        {
            public function getRegressionDescription(): string { return '$class'; }
            public function run(): void
            {
                \$this->status = \Regression\Status::NO_ISSUE;
                $body
            }
        }
        PHP);
        $io = new SymfonyStyle(new ArrayInput([]), new BufferedOutput());
        return (new ScenarioExecutor())->run($file, Config::create(['baseUri' => 'https://example.com']), $io);
    }

    public function testWarningFailsTheScenario(): void
    {
        $result = $this->runScenario('WarnUndefinedKeyRegression', '$teams = []; $id = $teams["victim_team_id"];');

        $this->assertSame(ScenarioExecutor::REGRESSION, $result['outcome']);
        $this->assertStringContainsString('PHP Warning: Undefined array key "victim_team_id"', $result['message']);
        $this->assertStringContainsString('WarnUndefinedKeyRegression.php:', $result['message'], 'points at the line');
    }

    public function testCleanScenarioStillPasses(): void
    {
        $result = $this->runScenario('WarnCleanRegression', '$teams = ["a" => 1]; $id = $teams["a"];');

        $this->assertSame(ScenarioExecutor::SUCCESS, $result['outcome']);
    }

    public function testSuppressedWarningsAndDeprecationsAreIgnored(): void
    {
        $result = $this->runScenario('WarnSuppressedRegression', '$x = @file_get_contents("/nonexistent/file"); trigger_error("old api", E_USER_DEPRECATED);');

        $this->assertSame(ScenarioExecutor::SUCCESS, $result['outcome']);
    }

    public function testErrorHandlerIsRestoredAfterTheScenario(): void
    {
        $before = set_error_handler(null);
        set_error_handler($before);

        $this->runScenario('WarnRestoreRegression', '$a = []; $b = $a["x"];');

        $after = set_error_handler(null);
        set_error_handler($after);
        $this->assertSame($before, $after);
    }

    public function testRevokedTokenFailureExplainsConcurrentLogin(): void
    {
        $result = $this->runScenario('RevokedTokenRegression', '
            $this->lastResponse = new \\GuzzleHttp\\Psr7\\Response(401, [], \'{"error":"invalid_grant","error_message":"The access token provided is invalid."}\');
            throw new \\RuntimeException("200 status code is expected, 401 given");');

        $this->assertSame(ScenarioExecutor::REGRESSION, $result['outcome']);
        $this->assertStringContainsString('200 status code is expected, 401 given', $result['message']);
        $this->assertStringContainsString('access token was revoked', $result['message']);
    }

    public function testOrdinary401IsNotAnnotated(): void
    {
        $result = $this->runScenario('Plain401Regression', '
            $this->lastResponse = new \\GuzzleHttp\\Psr7\\Response(401, [], \'{"error":"need_login"}\');
            throw new \\RuntimeException("200 status code is expected, 401 given");');

        $this->assertStringNotContainsString('revoked', $result['message']);
    }
}
