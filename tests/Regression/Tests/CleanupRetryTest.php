<?php
declare(strict_types=1);

namespace Regression\Tests;

use PHPUnit\Framework\TestCase;
use Regression\Config;
use Regression\Regression;

/**
 * Quick Repair (e.g. renaming a module) logs every session out: a cleanup that ran with the revoked token
 * must get one more try after the adapter resets its session, or the instance keeps the scenario's changes.
 */
final class CleanupRetryTest extends TestCase
{
    private function scenario(int $staleRuns): Regression
    {
        return new class (Config::create(['baseUri' => 'https://example.com']), $staleRuns) extends Regression {
            public array $calls = [];

            public function __construct(Config $config, private int $staleRuns)
            {
                parent::__construct($config);
            }

            public function getRegressionDescription(): string
            {
                return 'cleanup retry';
            }

            public function run(): void
            {
                $this->defer(function () {
                    $this->calls[] = 'restore';
                }, 'restore');
            }

            protected function shouldRetryCleanup(): bool
            {
                return $this->staleRuns-- > 0;
            }
        };
    }

    public function testStaleCleanupRunsOnceMore(): void
    {
        $scenario = $this->scenario(1);
        $scenario->execute();
        $this->assertSame(['restore', 'restore'], $scenario->calls);
        $this->assertSame([], $scenario->getCleanupErrors());
    }

    public function testRetriesAtMostOnce(): void
    {
        $scenario = $this->scenario(5);
        $scenario->execute();
        $this->assertSame(['restore', 'restore'], $scenario->calls);
    }

    public function testHealthyCleanupRunsOnce(): void
    {
        $scenario = $this->scenario(0);
        $scenario->execute();
        $this->assertSame(['restore'], $scenario->calls);
    }
}
