<?php
declare(strict_types=1);

namespace Regression\Browser;

/**
 * The browser can't be used in this environment at all (Node.js, Playwright or the browser binary missing).
 * Scenarios that need it are skipped with a warning instead of being reported as regressions.
 */
final class BrowserUnavailableException extends BrowserException
{
}
