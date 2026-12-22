Security regression testing framework for SugarAI (and any HTTP application).

## Building PHAR

phar is built using [Box](https://github.com/box-project/). Once box is installed, the phar can be built using
the following command from the project directory:

```
box build
```

## Repository

The framework stays at [github.com/dzentota/regression](https://github.com/dzentota/regression) (Composer
package name `sugarcrm/regression`, installed from this VCS repository). Moving it to
`github.com/sugarcrm/regression` needs the repository transferred and the package registered on Packagist
under the sugarcrm vendor account, which this project doesn't have access to: tracked as a follow-up.

## Installation

As a Composer dev dependency (recommended):

```
composer require --dev sugarcrm/regression:^0.3
```

This provides `vendor/bin/regression` and `vendor/bin/regression-platforms`.

The phar is still attached to releases (unsigned). With phive: `phive install --force-accept-unsigned sugarcrm/regression`.

> Upgrading from `dzentota/regression` 0.2.x: the package was renamed. 0.3.0 requires Guzzle 7, runs
> `setUp()`/`tearDown()` and cleans up the data scenarios create (see below).

## Usage

```
vendor/bin/regression <base_uri> -d tests/security -c admin:<password> [-c sally:<password> ...]
```

Common options (`--help` for all):

| Option | Purpose |
|---|---|
| `-d`, `-f`, `-t` | tests directory / single files / `regression` or `assessment` only |
| `-x NAME` | exclude scenarios by class name or path suffix (repeatable or comma-separated), e.g. known-broken tests on a locked branch |
| `-c user:password` | credentials (default: `admin:asdf`, other users: password = user name) |
| `-p N` | run on N parallel workers (see [Parallel runs](#parallel-runs)) |
| `--failed_steps`, `--failed_scenarios`, `--debug` | request/response output |
| `--report-json FILE` | machine-readable results, including per-test outcome and duration |
| `--timings FILE` | previous report: run the longest scenarios first |
| `--keep-data` | don't run cleanups (debugging) |
| `--run-id ID` | tag for data created by the run (default: random) |
| `--timeout S` | HTTP request timeout (default 120) |
| `--retries N` | Retries for a request that could not reach the instance (connection/DNS failure, connect timeout; read timeouts only for idempotent methods), with 1s, 2s, 4s… backoff. HTTP responses are never retried. 0 disables (default 2) |
| `--user-pool user:password` | pre-provisioned users for `createUser()` on IdM instances |
| `-l LICENSE_KEY` | apply license key(s) before running |

## Isolation and cleanup

Every scenario runs `setUp()` → `run()` → deferred cleanups (LIFO) → `tearDown()`. Cleanups and
`tearDown()` always run, even when the scenario fails; their errors are reported as warnings with the
run ID and never change the scenario's outcome.

A PHP warning or notice raised while a scenario runs (e.g. `Undefined array key` because the instance
returned unexpected data) fails the scenario with the message and line: the scenario no longer checks
what it claims to, so it must not pass. `@`-suppressed errors and deprecations are ignored.

```php
protected function setUp(): void { /* prepare state */ }
protected function tearDown(): void { /* revert state */ }

$this->defer(fn() => $this->cleanupAs('admin')->apiCall("/Foo/$id", 'DELETE'), 'delete Foo');
$name = $this->uniqueName('account'); // account_<runId>_<pid>_<n>
```

Done automatically for SugarAI scenarios:

- records created via REST (`POST /<Module>`, `POST /<Module>/<id>/link/<rel>`) or by a classic-UI
  `action=Save` form without a record id are deleted as admin (falling back to the BWC Delete action);
  a record that still exists afterwards is reported as a cleanup error,
- users from `createUser()` are deleted with their private team, their role assignments and their
  outbound email account,
- Module Loader packages that appear during the scenario (`uploadMLP()`, or after `trackPackages()`)
  are uninstalled and deleted,
- ACL roles created with `createRole()` are deleted (`deferDelete('ACLRoles', $id)` for others), after
  their users are unassigned,
- the first `PUT /me/preferences` of a user snapshots their preferences and restores them afterwards.

At the end of a run the runner lists records created during the run that still exist (`leftovers` in
`--report-json`, `<system-err>` in JUnit): whatever a scenario missed is reported, not silently left.
Turn this off with `--no-leftover-audit` on instances other people use at the same time.

What cleanup can't undo through Sugar's public interfaces (document new cases here):

- records Sugar refuses to delete, e.g. WorkFlow (`DELETE /WorkFlow/{id}` answers 500): reported as
  cleanup errors; scenarios must not depend on them being gone,
- files written under `custom/` by Studio and Module Builder (fields, relationships, labels, layouts)
  when the scenario doesn't undo the change itself,
- preference keys added outside the global category (e.g. list-view sort order) and new global keys:
  values of existing keys are restored, keys can't be removed via REST,
- the global preference `__sugar_url` (e.g. `v11_27/me/preferences`): Sugar saves the REST route of every
  `PUT /me/preferences` as a preference, whoever calls it (a Sugar bug, not specific to this suite),
- outbound email accounts of created users (`DELETE /OutboundEmail/{id}` answers 403),
- CommentLog entries: Sugar deletes them only with their parent record, and some parents (e.g.
  WorkFlow) can't be deleted,
- records created by classic-UI wizards and actions the tracker doesn't see, listed by the leftover audit
  every run: Campaign wizard records and their target lists, PdfManager templates, Holidays, Reports,
  and the "Sugar Customer Support Portal" user and role created when the portal is turned on,
- renamed module labels: restoring a module's singular label through `module-names-and-icons` leaves the
  renamed app strings in `custom/include/language` and a cached copy of the module strings, so a scenario
  that renames a label (Mango: BR-12135, Notes singular label) passes only on an instance with clean
  `custom/` language files,
- files a vulnerable instance lets a payload write (e.g. `custom/shell.php`): the failure message says
  which file to delete by hand.

Records whose id is itself a payload are deleted through the classic Delete action with an anti-CSRF
token from a page that always renders.

For a clean slate between runs restore the database **and** `custom/` (a database snapshot alone leaves
Studio files that reference missing columns).

### Dedicated users

Don't change roles, teams or preferences of shared demo users: other scenarios use them too.

```php
$user = $this->createUser(roles: [$role], like: 'sally'); // copies sally's teams, manager, licenses
$this->loginAs($user);
$id = $this->getUserId($user);
$admin = $this->createUser(isAdmin: true);
```

Users are created via `POST /Users` and deleted after the scenario. On IdM instances (detected the same
way `login()` does) users can't be created locally: pass pre-provisioned users with `--user-pool`;
roles/teams/manager applied to them are reverted afterwards.

Pool users must not be demo users that scenarios reference by id (`seed_max_id`, `seed_sally_id`,
`seed_sarah_id`, `seed_will_id`, `seed_jim_id`): a scenario that assigns records to such a user and
leases the same user as the attacker tests the owner's access, not the attacker's.

On IdM, attributes owned by the identity provider (user names, e-mail, password) can't be changed for
pool users. Skip scenarios that need that:

```php
#[SkipOnIdm('the payload is stored in a user name')]
```

### Licenses

```php
#[RequiresLicense('SUGAR_SERVE')]   // skipped unless the instance has one of the listed license types
```

`$this->hasLicense('SUGAR_SELL')` / `getInstanceLicenses()` for conditional logic.

## Browser checks (XSS)

For DOM-based XSS and for cases where substring checks on escaping are fragile, scenarios can render a
page in headless Chromium (Playwright) and check whether injected script actually executes:

```php
$xss = $this->xssPayload('"><img src=x onerror=%s>');   // %s -> alert(/<unique marker>/)
// ... store $xss somewhere ...
$this->expectNoScriptExecution('index.php?module=Accounts&action=DetailView&record=' . $id);   // Regression
$this->assumeScriptExecution('#Accounts/' . $id, $executed)                                    // Assessment
    ->checkAssumptions('Account name is not escaped', $executed);
```

- Length-limited fields (30-char names): use a short marker, `$this->xssPayload($tpl, $this->xssMarker(4))`,
  or split the payload across fields rendered together (first/last name are joined with a space).
- The browser uses the scenario's session: BWC cookies and the OAuth tokens in Sidecar's storage
  (`#Module/...` routes wait for Sidecar to boot). The first-login setup wizard is skipped.
- Only dialogs (`alert`/`confirm`/`prompt`) carrying the scenario's markers count, so the application's
  own dialogs don't produce false positives.
- A Regression fails if the payload isn't on the page at all (wrong page, data not saved yet): such a pass
  would prove nothing. Pages are reloaded a few times first, for caches to catch up. Pass
  `['allowMissingPayload' => true]` when the payload is expected only in the URL.
- Options (third argument / `browse()`): `actions` (`clickText`, `click`, `fill`, `press`, `wait`,
  `evaluate`), `settleMs`, `timeoutMs`, `markerRetries`, `traceRequests`.

Setup: only Node.js >= 18 with npm, where browser scenarios run. On first use the framework installs
Playwright (the version pinned in `resources/browser/package-lock.json`) and its Chromium into
`~/.cache/sugarcrm-regression/` (`$XDG_CACHE_HOME` or `REGRESSION_CACHE_DIR` to change), outside
`vendor/`, so `composer install` doesn't wipe it. Parallel workers share one install. Set
`REGRESSION_BROWSER_AUTO_INSTALL=0` to disable this (e.g. offline CI with a prepared image);
`REGRESSION_NPM` overrides the `npm` binary. On Linux CI the browser may need system libraries:
`npx playwright install-deps chromium`.

To use an installed browser instead of downloading Chromium: `REGRESSION_BROWSER_CHANNEL=chrome` (or `msedge`), or
`REGRESSION_BROWSER_EXECUTABLE=/path/to/chrome`. `REGRESSION_NODE` overrides the `node` binary.

Without Node.js, a successful install or a launchable browser, browser scenarios are **skipped with a warning**
(counted as Skipped, reasons listed in the summary) instead of failing, so the suite can run where the
browser isn't set up yet.

## Parallel runs

Sugar keeps one OAuth token per user and API platform, so each worker logs in on its own platform
(`regression_w<k>`). Install them once per instance:

```
vendor/bin/regression-platforms install <base_uri> -c admin:<password> -w 8   # also: status, uninstall
vendor/bin/regression <base_uri> -d tests/security -c admin:<password> -p 4
```

Scenarios are scheduled by resource locks detected from their source:

- logging in as a user is a read lock on that user; assigning roles to it or changing its preferences is
  a write lock,
- package installs, workflows, global configuration and live Studio changes make a scenario exclusive:
  exclusive scenarios run at the end, alone,
- explicit markers override detection:

```php
#[Exclusive('installs a package')]   // nothing else runs at the same time
#[Uses('packages')]                  // never together with other scenarios using 'packages'
#[Parallel]                          // not exclusive despite what auto-detection thinks
```

Each worker needs a stack that serves N parallel requests: on a small stack (e.g. a CUBA race stack)
`-p 4` was slower than a serial run and requests timed out, so use `-p 2` or a serial run there.

After a failing scenario the runner checks the worker platforms and reinstalls missing ones (reported as
a cleanup error of that scenario), so one scenario that changes the platform list can't fail the rest.

Scenarios failing while others ran concurrently are re-run alone; if they pass, they're reported as
undetected interference so that the culprit can be marked.

## CI

```bash
vendor/bin/regression-platforms install "$URL" -c admin:"$PASS" -w 4     # once per instance
vendor/bin/regression "$URL" -d tests/security -p 4 -c admin:"$PASS" -c sarah:sarah ... \
    --require-browser --run-id "ci-$BUILD" \
    --report-json report.json --report-junit report.xml
```

- Exit code 1 on any regression or possible vulnerability: use it to block the merge.
- `--require-browser`: a missing Node.js/Chromium fails browser scenarios instead of skipping them, so a
  misconfigured job can't pass green.
- `--report-junit`: one test case per scenario (vulnerabilities as failures, regressions as errors,
  skips with their reason); cleanup errors and leftovers go to `<system-err>`.
- `--report-json`: outcome, message, duration and cleanup errors per scenario, run ID, leftovers; for
  agentic pipelines and `--timings` of the next run.
- Both reports are written even when a `-p` run aborts (e.g. the instance stops answering); the error is in
  `aborted` (JSON) and `<system-err>` (JUnit) and the exit code is 2.
- One run per instance at a time: Sugar keeps one token per user and API platform, so concurrent runs
  revoke each other's sessions.
- Browser setup in a container: Node.js >= 18, then `npx playwright install --with-deps chromium` in
  `resources/browser` (or let the first run install it).

Mango has a manually started workflow, `.github/workflows/security-regression.yml` (`workflow_dispatch` with the
instance URL). It will run on every pull request once a per-PR instance URL is available.

## Documentation

To write a regression test:
- create a new `class` that extends `\Regression\Scenario`
- implement `getRegressionDescription()` method that describes possible regression
- implement `run()` method that contains all the test logic

In your regression tests you should ensure that when you are sending a predefined set of `Requests`
you get **expected** `Responses`

Let's create a regression test for example.com

```php
<?php

declare(strict_types=1);

use GuzzleHttp\Psr7\Request;
use Regression\Scenario;

class ExampleRegression extends Scenario
{
    /**
     * @return string
     */
    public function getRegressionDescription(): string
    {
        return 'Response does not fit our expectations';
    }

    /**
     * @throws \GuzzleHttp\Exception\GuzzleException
     * @throws \Regression\RegressionException
     */
    public function run(): void
    {
        $request = new Request(
            'GET',
            '/'
        );

        $this->send($request)
            ->expectStatusCode(200)
            ->expectSubstring('Example Domain');
    }
}

```
put this file into `tests/regression/ExampleRegression.php`

run regression tests

> regression.phar -d tests/regression https://example.com

Expected output:
```
Running Regression Tests...
===========================

1/1 [▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓▓] 100%

 --------- --- 
Total     1  
Success   1  
Failed    0
 --------- --- 


[OK] No issues found                                                                                                   
```

Some functionality in your app may be accessible only for authenticated users. If you need
to send additional information with **each** request to proof that you are logged in you may
implement a custom `session` class that implements `\Regression\Session` interface. E.g for 
OAuth authentication

```php
<?php
declare(strict_types=1);

namespace Regression;

use Psr\Http\Message\RequestInterface;

class OAuthSession implements Session
{
    private string $accessToken;

    public function __construct(string $token)
    {
        $this->accessToken = $token;
    }

    public function init(RequestInterface $request): RequestInterface
    {
        return $request->withHeader('OAuth-Token', $this->accessToken);
    }
}
```

Then you need to init this session right after the authentication. You may add a new method into your scenario
for convenience:

```php
<?php
declare(strict_types=1);

namespace Regression;

use GuzzleHttp\Psr7;

abstract class OAuthScenario extends Scenario
{
    public function login(string $username, string $password): self
    {
        $payload = json_encode([
            'username' => $username,
            'password' => $password,
            'grant_type' => 'password',
        ]);

        $tokenRequest = new Psr7\Request(
            'POST',
            '/oauth2/token',
            ['Content-Type' => 'application/json'],
            $payload
        );
        $this->send($tokenRequest);
        if (($token = (json_decode((string)$this->lastResponse->getBody()))->access_token) === null) {
            throw new \RuntimeException("Login failed");
        }
        $this->session = new OAuthSession($token);
        return $this;
    }
}
```
