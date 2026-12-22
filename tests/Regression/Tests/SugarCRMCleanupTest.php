<?php
declare(strict_types=1);

namespace Regression\Tests;

use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Regression\Config;
use Regression\SugarCRMScenario;

final class SugarCRMCleanupTest extends TestCase
{
    private function scenario(array $responses): FakeApiScenario
    {
        (new \ReflectionProperty(SugarCRMScenario::class, 'serverInfoReceived'))->setValue(null, true);
        return new FakeApiScenario(Config::create(['baseUri' => 'https://example.com']), $responses);
    }

    public function testRecordExistsIgnoresRecordsWithAnotherId(): void
    {
        // Currencies always lists the system currency -99, whatever the filter says.
        $scenario = $this->scenario([new Response(200, [], '{"records":[{"id":"-99"}]}')]);
        $this->assertFalse($scenario->exists('Currencies', 'deleted-id'));
    }

    public function testRecordExistsFindsTheRequestedId(): void
    {
        $scenario = $this->scenario([new Response(200, [], '{"records":[{"id":"abc"}]}')]);
        $this->assertTrue($scenario->exists('Accounts', 'abc'));
    }

    public function testRecordExistsWithEmptyList(): void
    {
        $scenario = $this->scenario([new Response(200, [], '{"records":[]}')]);
        $this->assertFalse($scenario->exists('Accounts', 'abc'));
    }

    public function testDeletingARoleUnassignsItsUsersFirst(): void
    {
        $scenario = $this->scenario([
            new Response(200, [], '{"records":[{"id":"u1"},{"id":"u2"}]}'), // role's users
            new Response(200, [], '{}'), // unassign u1
            new Response(200, [], '{}'), // unassign u2
            new Response(200, [], '{}'), // DELETE role
            new Response(200, [], '{"records":[]}'), // recordExists
        ]);
        $scenario->deleteNow('ACLRoles', 'r1');
        $calls = array_map(fn($c) => $c[1] . ' ' . strtok($c[0], '?'), $scenario->calls);
        $this->assertSame([
            'GET /ACLRoles/r1/link/users',
            'DELETE /Users/u1/link/aclroles/r1',
            'DELETE /Users/u2/link/aclroles/r1',
            'DELETE /ACLRoles/r1',
            'GET /ACLRoles',
        ], $calls);
    }
}

class FakeApiScenario extends SugarCRMScenario
{
    public array $calls = [];

    public function __construct(Config $config, private array $responses)
    {
        parent::__construct($config);
    }

    public function getDescription(): string
    {
        return 'fake';
    }

    public function getRegressionDescription(): string
    {
        return 'fake';
    }

    public function run(): void
    {
    }

    public function cleanupAs(string $username = 'admin'): self
    {
        return $this;
    }

    public function apiCall(string $endpoint, string $method = 'GET', array $data = [], array $headers = [], array $options = []): self
    {
        $this->calls[] = [$endpoint, strtoupper($method)];
        $this->lastResponse = array_shift($this->responses) ?? new Response(404);
        return $this;
    }

    public function exists(string $module, string $id): bool
    {
        return $this->recordExists($module, $id);
    }

    public function deleteNow(string $module, string $id): void
    {
        $this->deleteRecord($module, $id);
    }
}
