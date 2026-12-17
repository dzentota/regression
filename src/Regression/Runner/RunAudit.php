<?php
declare(strict_types=1);

namespace Regression\Runner;

use Regression\Config;

/**
 * Run-level safety net for cleanup: lists records created during the run that still exist afterwards,
 * whatever created them (REST, classic UI, side effects of Sugar itself). Scenario cleanups only remove
 * what they know about; this reports what they missed, so leftovers never go unnoticed.
 *
 * Records are matched by date_entered >= the server time at the start of the run, so on an instance
 * that other people or processes use concurrently their records are listed too (disable with
 * --no-leftover-audit there).
 */
final class RunAudit
{
    public const MODULES = [
        'Accounts', 'Contacts', 'Leads', 'Opportunities', 'Cases', 'Bugs', 'Notes', 'Documents', 'Calls',
        'Meetings', 'Tasks', 'Campaigns', 'ProspectLists', 'Project', 'ProjectTask', 'PdfManager',
        'Holidays', 'EmailTemplates', 'ACLRoles', 'Teams', 'Users', 'WorkFlow', 'Reports', 'KBContents',
        'Quotes', 'Products', 'Tags', 'Dashboards', 'DataSets', 'pmse_Project', 'Shippers',
    ];

    private ?string $since = null;

    public function __construct(private Config $config)
    {
    }

    public function start(): void
    {
        try {
            $client = new SugarAdminClient($this->config);
            $client->loginAs('admin')->apiCall('/ping/whattimeisit');
            $time = json_decode((string)$client->getLastResponse()->getBody(), true);
            $this->since = is_string($time) && $time !== '' ? $time : gmdate('Y-m-d\TH:i:s+00:00');
        } catch (\Throwable) {
            $this->since = gmdate('Y-m-d\TH:i:s+00:00');
        }
    }

    /**
     * @param bool $clean also delete the leftovers (dedicated instances only: everything created since the
     *                    start of the run goes, whoever created it)
     * @return string[] one line per leftover record
     */
    public function leftovers(bool $clean = false): array
    {
        if ($this->since === null) {
            return [];
        }
        $lines = [];
        try {
            $client = new SugarAdminClient($this->config);
            $client->loginAs('admin');
            foreach (self::MODULES as $module) {
                $client->apiCall("/$module?" . http_build_query([
                    'filter' => [['date_entered' => ['$gte' => $this->since]]],
                    'fields' => 'id,name',
                    'max_num' => 50,
                ]));
                if ($client->getLastResponse()->getStatusCode() !== 200) {
                    continue; // module not on this instance/edition
                }
                $body = json_decode((string)$client->getLastResponse()->getBody(), true);
                foreach ((array)($body['records'] ?? []) as $record) {
                    $line = sprintf('leftover %s/%s "%s"', $module, $record['id'] ?? '?', $record['name'] ?? '');
                    if ($clean && !empty($record['id'])) {
                        try {
                            $client->removeRecord($module, $record['id']);
                            $line .= ' (deleted by --clean-leftovers)';
                        } catch (\Throwable $e) {
                            $line .= ' (could not delete: ' . $e->getMessage() . ')';
                        }
                    }
                    $lines[] = $line;
                }
            }
        } catch (\Throwable $e) {
            $lines[] = 'leftover audit failed: ' . $e->getMessage();
        }
        return $lines;
    }

    /**
     * JUnit XML for CI systems: one testsuite per license, regressions as <error>, vulnerabilities as
     * <failure>, skipped scenarios as <skipped>; cleanup problems and leftovers go to <system-err>.
     *
     * @param array<string, array> $resultsByLicense license => ScenarioExecutor results
     * @param array<string, string[]> $warningsByLicense license => cleanup errors and leftovers
     */
    public static function writeJunit(string $file, array $resultsByLicense, array $warningsByLicense): void
    {
        $xml = new \DOMDocument('1.0', 'UTF-8');
        $xml->formatOutput = true;
        $suites = $xml->appendChild($xml->createElement('testsuites'));
        $suites->setAttribute('name', 'regression');
        foreach ($resultsByLicense as $license => $results) {
            $suite = $suites->appendChild($xml->createElement('testsuite'));
            $count = fn(string $outcome) => count(array_filter($results, fn($r) => $r['outcome'] === $outcome));
            $suite->setAttribute('name', "regression ($license)");
            $suite->setAttribute('tests', (string)count($results));
            $suite->setAttribute('failures', (string)$count(ScenarioExecutor::VULNERABILITY));
            $suite->setAttribute('errors', (string)($count(ScenarioExecutor::REGRESSION) + $count(ScenarioExecutor::RISKY)));
            $suite->setAttribute('skipped', (string)$count(ScenarioExecutor::SKIPPED));
            $suite->setAttribute('time', sprintf('%.3f', array_sum(array_column($results, 'duration'))));
            foreach ($results as $result) {
                $case = $suite->appendChild($xml->createElement('testcase'));
                $case->setAttribute('name', (string)$result['description']);
                $case->setAttribute('classname', basename((string)$result['file'], '.php'));
                $case->setAttribute('file', (string)$result['file']);
                $case->setAttribute('time', sprintf('%.3f', $result['duration']));
                $message = (string)($result['message'] ?? '');
                $tag = match ($result['outcome']) {
                    ScenarioExecutor::VULNERABILITY => 'failure',
                    ScenarioExecutor::REGRESSION, ScenarioExecutor::RISKY => 'error',
                    ScenarioExecutor::SKIPPED => 'skipped',
                    default => null,
                };
                if ($tag !== null) {
                    $node = $case->appendChild($xml->createElement($tag));
                    $node->setAttribute('message', mb_substr($message, 0, 1000));
                    if ($tag !== 'skipped') {
                        $node->setAttribute('type', (string)$result['outcome']);
                        $node->appendChild($xml->createTextNode($message));
                    }
                }
                if (!empty($result['cleanupErrors'])) {
                    $case->appendChild($xml->createElement('system-err'))
                        ->appendChild($xml->createTextNode(implode("\n", $result['cleanupErrors'])));
                }
            }
            if (!empty($warningsByLicense[$license])) {
                $suite->appendChild($xml->createElement('system-err'))
                    ->appendChild($xml->createTextNode(implode("\n", $warningsByLicense[$license])));
            }
        }
        file_put_contents($file, $xml->saveXML());
    }
}
