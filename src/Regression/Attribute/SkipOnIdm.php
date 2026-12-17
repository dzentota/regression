<?php
declare(strict_types=1);

namespace Regression\Attribute;

/**
 * Skips the scenario on IdM (cloud identity) instances, with the given reason in the report.
 *
 * For scenarios that need what IdM owns: e.g. a payload stored in a user's first/last name, which IdM
 * overwrites from the identity provider on every login (and filters from REST updates), so it never
 * reaches the page under test with pool users.
 *
 *   #[SkipOnIdm('user names are managed by IdM')]
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class SkipOnIdm
{
    public function __construct(public string $reason = 'not applicable on IdM instances')
    {
    }
}
