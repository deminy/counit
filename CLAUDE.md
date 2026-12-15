# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository. The same file
is kept on both maintained branches, `master` and `0.x`; where they differ, it says so. Run `git branch --show-current`
to see which branch you are on.

**Keeping this file in sync:** whenever `CLAUDE.md` changes, make the same change on both `master` and `0.x` in the
same piece of work, so the file stays byte-for-byte identical on both branches. Write branch-specific facts as such
(e.g. "on `0.x`: ..."), never as if the current branch were the only one. Check with
`git diff master 0.x -- CLAUDE.md`, which must print nothing.

## What this is

`counit` is a small PHP library/CLI that makes time/IO-bound PHPUnit tests (`sleep()`, DB queries, HTTP calls) run
concurrently inside a single PHP process using Swoole coroutines, while staying compatible with plain PHPUnit. Without
the Swoole extension everything falls back to normal blocking PHPUnit behavior. This dual mode (coroutine vs.
blocking) is the central design constraint of the codebase: every change must behave correctly in both.

## Branches and versions

| | `master` | `0.x` |
|---|---|---|
| Release series | 1.x (install as `^1.1`) | 0.3.x (install as `^0.3`) |
| PHPUnit | `~12.5.24 \|\| ~13.0` | `~8.0 \|\| ~9.0` |
| PHP | >= 8.3 (PHPUnit 12.5), >= 8.4.1 (PHPUnit 13) | >= 7.2 |
| Swoole (optional) | 5.1+ with PHPUnit 12.5, 6.0+ with PHPUnit 13 (Swoole 4.8 and 5.0 do not support PHP 8.3, nor 5.1 PHP 8.4); fully supported: 6.1+ (tested: 6.1, 6.2, 6.3); optionally supported: 5.1 (tested, on PHP 8.3) and 6.0 (tested) | 4.8+; fully supported: 6.1+ (tested: 6.1, 6.2, 6.3); optionally supported: 4.8 (on PHP 7), 5.0, 5.1 and 6.0 (all tested) |
| Test metadata | attributes (`#[DataProvider]`, ...) | annotations (`@dataProvider`, ...) |
| Registering `CounitExtension` | `<bootstrap class="..."/>` in `<extensions>` | `<extension class="..."/>` in `<extensions>` |

- PHPUnit releases before 12.5.24 are deliberately unsupported on `master`: they lack the `invokeTestMethod()` hook, so
  automatic-approach tests would silently run blocking.
- `0.x` is not bug-fix-only: compatibility work developed on `master` is back-ported wherever it applies.
- When support for a Swoole series or a PHP version is dropped (or added), update in the same piece of work, on
  both branches: the version table in `README.md` (its PHP and "Swoole (optional)" columns, and the sentence in
  "Use counit in Your Project" that names the tested Swoole series), the table above, every other place in this
  file that names the version (the CI workflows section, the local development defaults, the static-analysis and
  coding-style images), the workflows' matrices, `composer.json`'s constraints, and
  `.claude/skills/compatibility-review/SKILL.md` where it names a version or carries a rule about one (such as the
  "Swoole series older than 6.1 are optional" rule, which goes away once all of them are dropped). Dropping one is a new major or minor
  release, never a patch release.
- Tags carry no `v` prefix. `CHANGELOG.md` exists only on `master` and covers both series; when a change is ported,
  the 0.3.x entry is written alongside the 1.x one and may defer to it.
- Remote branches other than `master` and `0.x` (e.g. the stale 2024 `0.3.x`, `9.x` and `10.x`) are not release
  lines; the 0.3.x *series* is released from `0.x`. PHPUnit 10 support was attempted once and deliberately dropped:
  no PHPUnit 10 release is both hookable and free of CVE-2026-24765.

## Architecture

### Shared core

- **`src/Helper.php`** — `isCoroutineFriendly()` is the single gate used everywhere: true only when `swoole` is loaded
  *and* code runs inside a coroutine. `coroutineHookFlags()` is the hook mask: `SWOOLE_HOOK_ALL` minus STDIO, FILE and
  PROC, because PHPUnit itself writes output/files and spawns process-isolation children *between* tests, where a
  yield would let pending coroutines run outside any assertion-counting window. Swoole only honors the hook flags
  given to `Coroutine::set()` before the scheduler starts, so the authoritative call is in the `counit` script;
  `Swoole\Runtime::setHookFlags()` applies at once inside a running scheduler (checked on Swoole 5.1 to 6.3). On
  `master`, `suspendCoroutineHooks()`/`resumeCoroutineHooks()` use it to switch every hook off while PHPUnit waits
  for a child process: PHPUnit 13.5 polls for the child's end with `usleep()`, which the mask leaves hooked.
  `endProcess()` is the one way to end the process from inside the scheduler (an `exit()` in a test; on `master`
  also a second `SIGINT` and an exit PHPUnit asks for): it records the status, leaves the scheduler through
  `Swoole\Event::exit()`, and the `counit` script exits with that status outside it. Coroutines are not resumed
  after that; `parkIfEnding()`, at the top of the `catch`/`finally` blocks of counit's coroutine wrappers (`Counit`,
  `CoroutineGroup`), suspends one that wakes up anyway. Swoole 6.3.0 on PHP 8.5 aborts a process (exit code 134) that ends while a coroutine waits in a curl
  request, so with Swoole 6.3+ `endProcess()` first cancels counit's coroutines that wait in one.
  `hideFramesFromStackTraces()` keeps counit's frames out of every stack trace by putting `src/` on PHPUnit's
  `Util\ExcludeList` (a public method; before PHPUnit 9.5, on `0.x`, through the public
  `Util\Blacklist::$blacklistedClassNames`). Besides the extension it is called where each approach enters counit:
  the child of a process-isolated test does not load the extension.
- **`src/Counit.php`** — the coroutine primitive. `create(callable, int $count = 0)` runs the callback in a new
  coroutine when coroutine-friendly, otherwise calls it directly; `$count` credits assertions up front to suppress
  "did not perform any assertions" (credits are reconciled at the end of the run). A Throwable thrown before the
  coroutine first yields is rethrown synchronously; one thrown after is deferred (Swoole would otherwise kill the
  process). `createAndJoin()` waits for the coroutine to finish — the "join" used throughout. `sleep()` uses
  `Swoole\Coroutine::sleep()` when possible. An `exit()` in a test body or a coroutine it starts (on `master`
  also a `Counit::defer()` cleanup) ends the run as under PHPUnit, through `honorTestExit()` and
  `Helper::endProcess()`. On `master` it first registers PHPUnit's "Premature end" message for the test, found
  through the coroutine's ancestors, and an `exit()` in `setUp()` or an after-test hook still makes the test error
  with `Swoole\ExitException`. PHPUnit 8/9 end silently with the status given, so on `0.x` there is no message;
  the automatic approach's coroutine runs the whole `runBare()`, so `setUp()` and `tearDown()` are covered there,
  and in the manual approach they still error.
- **`src/CounitExtension.php`** — the PHPUnit extension. At the end of the run it drains all coroutines, reports the
  verdicts that only became known after a yield, and corrects the reported assertion total
  (`reported − credits + post-drain residue`) so the summary matches a blocking run exactly.
- **`counit`** (root executable) — the PHPUnit CLI entry point. With Swoole it sets the hook flags, runs PHPUnit inside
  `Swoole\Coroutine\run()`, and computes the exit code back outside the coroutine (Swoole intercepts `exit()` inside
  one). Failures that could not be reported through PHPUnit are printed after the summary and force a non-zero exit.
  On `master`, `InterceptedExit` removes the crash report PHPUnit prints when its own `exit()` (a bail-out found
  after the XML configuration is loaded) is intercepted, and restores the status.
  Swoole 6.3.1+ disables `pcntl_signal()`, `pcntl_alarm()` and their kin while a scheduler runs, and PHPUnit times
  `--enforce-time-limit` (and on `master` `--timeout`) with them. So a time-limited run (`Helper::timeLimitedRun()`:
  those options, also from the XML configuration, with pcntl) runs PHPUnit outside the scheduler, on every Swoole
  series, and each test gets a scheduler of its own (`Helper::inOwnScheduler()`, from `TestCase` -- on `master`
  around `invokeTestMethod()`, on `0.x` around the whole `runBare()` -- and from `Counit::create()`/`createAndJoin()`).
  Those runs join every test anyway; data providers and the class-level hooks (on `master` every test hook) then run
  outside any coroutine (documented). Each such scheduler ends with its test (`Swoole\Event::exit()`): what the test
  left behind (`go()`, a timer) is never resumed, and what it printed is captured and printed again outside, since
  every coroutine has its own output-buffer stack. A `CoroutineGroup` called outside a coroutine there gets one too.
  A time limit's exception is thrown only into code below `Helper::abortable()` (a frame inside a catch-all of
  counit's); anywhere else (a wrapper's tail, a coroutine the test started) it becomes the test's verdict and ends
  that scheduler; on `master` `Signals::join()` also aborts only a coroutine below it.
  On `master` the script also registers PHPUnit 13.2+'s `SIGINT` handler before the scheduler starts
  (`Helper::registerInterruptHandlerEarly()`).

### The core problem

Under counit, the test body runs in a coroutine and hands control back to PHPUnit at its *first yield*. PHPUnit takes
that as "the test is over" and goes on to verify, record and count it. Everything beyond the core is one of three
remedies:

1. **Join** — wait for the body when correctness needs it, trading that test's concurrency for native PHPUnit
   behavior. Per-test joins cover `@depends`/`#[Depends]` producers (`DependencyMap`), exception expectations
   (`ExceptionExpectations`), mock invocation-count expectations (`MockExpectations`), customized post-conditions
   (`PostConditions`) and backed-up global state (`GlobalState`). What is registered only after the first yield cannot
   be joined for; it is verified when the body ends instead, inside the test's coroutine and in PHPUnit's order
   (`LateExpectations`, `MockExpectations`; on `0.x` for the manual approach only). Run-level joins serialize the
   whole run and print a STDERR notice: `--enforce-time-limit` (`TimeLimit`) and the `--stop-on-*` options
   (`VerdictSequencing`). Never add a run-level join for a common CI flag (`--fail-on-risky` was deliberately
   rejected): it would silently serialize real runs.
2. **Late reporting** — verdicts that only exist after a yield (failures, errors, skips, risky tests) are reported to
   PHPUnit after the end-of-run drain, so summaries, listings, exit codes and reports come out as in blocking mode.
3. **Correction** — results PHPUnit already wrote are fixed up: `JunitXmlCorrector` (per-test assertion counts,
   verdict elements, times), `HistoryCorrector` (result cache / test-run history), `TestDoxCorrector` (on `master`:
   the TestDox rows of tests whose verdict is reported late), `OtrXmlCorrector` (on `master`: rewrites the Open
   Test Reporting log after the run; PHPUnit 12.5.40+/13.4.3+), `SurplusRiskyVerdicts` (on `master`: withdraws
   risky verdicts PHPUnit reached at the first yield for a test that then did not pass) and `Coverage`. On `0.x`
   `Coverage` opens one extra coverage window around the drain, so aggregate coverage is exact. On `master` it
   also cuts the driver's data at `Attribution`'s observation points, keeps each segment for the test that ran
   it, and appends it at the end of the run with that test's targets and final verdict (only when the loaded
   suite has coverage metadata, or `requireCoverageMetadata` or `--strict-coverage` is set). A segment has one
   owner only when `Attribution::mayHaveRunBesides()` proves that no other test's code ran in it; otherwise its
   lines get the union of the possible owners' targets and no `--strict-coverage` verdict: never a guess.

Supporting pieces: `Attribution` (attributes assertion-counter increments to the coroutine that made them; its
observation points -- the sleep shims, `Counit::sleep()`, a coroutine's start and end -- are the seams the other
per-test pieces hang on, and a claim a coroutine left behind at a yield it cannot observe is dropped, not credited),
`UselessTests` (the "no assertions" risky check), `Diagnostics` (deprecations/warnings/notices raised after a yield),
`OutputCapture` (Swoole gives every coroutine its own output-buffer stack), `CoroutineGroup` (a nesting-safe
substitute for `Swoole\Coroutine\Scheduler`) and, on `master`, `HandlerIsolation` (lifts the error/exception handlers
a test holds off the process-wide stacks while it is suspended; for a coroutine that yields unobserved it leaves
stand-in handlers, and `HandlerSlot` tells it when one is restored) and `Signals`: PHP runs a pcntl signal handler
only when PHP code runs, so the waits counit owns (the joins, and `Signals::awaitOthers()` for the end-of-run drain
and the `#[Retry]` barrier) poll every 50 ms; PHPUnit's `--timeout`, `--enforce-time-limit` and `SIGINT` handlers then
run, an exceeded limit aborts the joined test's coroutine, and an exit PHPUnit asks for goes through
`Helper::endProcess()`. It needs `ext-pcntl` and Swoole 6.1+ (`Coroutine::cancel()` with an exception). An abort
passes through the sleep shims, so their `Attribution::suspended()`/`resumed()` brackets must stay exception-safe
(`resumed()` in a `finally`).

A coroutine a test starts itself (`go()`) is outside all of this: nothing announces it, so its assertions,
diagnostics and handlers belong to no test. Code that acts "on the runner" must compare against the recorded
runner coroutine (`Diagnostics::initialize()` records it, on both branches), never infer it from "not one of
counit's coroutines".

Each class's docblock explains its design, the alternatives rejected and its known residuals; user-facing behavior is
documented per feature in `docs/compatibility.md`.

### `master` specifics

- `TestCase` overrides `invokeTestMethod()` (PHPUnit 13, backported to 12.5.24) and wraps only the test body in
  `Counit::create(..., 1)`; `setUp()` runs outside the coroutine. PHPUnit's final `runBare()` (split into
  `runLifecycle()` and private phase methods as of 13.4) treats the body's first yield as the end of the test, so
  `tearDown()`/`#[After]` are *taken over*: PHPUnit's cached hook collection is pointed at a method nothing declares,
  and the hooks are replayed inside the coroutine right after the body.
  `tearDownCoroutine()` and `Counit::defer()` cleanups always observe a finished body; the order is body,
  `tearDownCoroutine()`, deferred cleanups, late verification, relocated hooks, with and without Swoole.
- The relocated hook replay mirrors whichever generation of PHPUnit's after-test hook rules the installed version
  applies (`TestCase::AFTER_HOOK_RULES_*`): PHPUnit changed them in patch releases (12.5.40/13.4.3, 12.5.43/13.4.6),
  so a hook skip or incomplete is a failure on older releases and a skip/incomplete on newer ones (13.5 adds a PHPUnit
  deprecation for it). The compatibility workflow derives the expected outcomes from the PHPUnit version on its own.
  A body that finishes before its first yield replays nothing: its hooks are handed back to PHPUnit, whose own
  invocation is still to come and has the correct timing (otherwise an expected exception looks like a failed body,
  and a joined test runs `tearDown()` twice).
- `Helper::invocationRunsTests()` routes CLI commands (`--version`, `--help`, ...) and invalid usage to the blocking
  path; on any unexpected failure it keeps the concurrent path.
- Extra joins: output expectations, plus the run-level `--disallow-test-output` (`OutputExpectations`),
  `--require-coverage-contribution` while coverage is collected (`CoverageContribution`), `--repeat`/`--retry` and
  the run-wide `--timeout` (`VerdictSequencing`). Per test: deprecation and error-log
  expectations (`DiagnosticExpectations`) and the `#[Repeat]`/`#[Retry]` attributes (`VerdictSequencing`); a
  `#[Retry]` test also waits for the tests in flight first, as a backed-up test does
  (`Attribution::awaitInFlightCoroutines()` is the one bracketed wait for both).
- Late reporting replays PHPUnit's own events from `ExecutionFinished`, in test start order and in this sequence:
  `LateProgress::begin()`, `LateSkips`, `LateFailures`, `UselessTests`, `HandlerIsolation::emitDeferred()`
  (error/exception-handler leak checks), `Coverage::appendDeferred()` (which emits the `--strict-coverage`
  verdicts), `LateProgress::end()`; then the corrections: `TestDoxCorrector::finish()`, `OtrXmlCorrector::finish()`
  (after the last emitter: it closes the log's open entry), `SurplusRiskyVerdicts::withdraw()`,
  `JunitXmlCorrector::correct()`, `HistoryCorrector::correct()`. A new emitter goes between `begin()` and `end()`.
  A replayed event that PHPUnit's JUnit logger subscribes
  to must be emitted inside `JunitXmlCorrector::shieldLogger()`: the logger's state has unwound by then, and an
  unshielded `Test\Failed`, `Test\Errored`, `Test\Skipped` or `Test\MarkedIncomplete` crashes it. Events it does not
  subscribe to (`Test\ConsideredRisky`, the issue events) need no shield; check the logger's subscriber list
  (`src/Logging/JUnit/Subscriber/`) when adding an emitter. The default progress printer only notes a replayed
  verdict, so every emitter calls `LateProgress::note($test)` after emitting: `end()` prints one marker per test.
  A diagnostic raised while another test is the one PHPUnit reports on is bracketed with
  `LateProgress::setAside()`/`attribute()` so that it marks its own test.
- `NotSuccessfulHook` calls `onNotSuccessfulTest()` inside the test's coroutine for a verdict reached after the first
  yield; PHPUnit's own call came at the first yield, when nothing had failed.
- `Diagnostics` registers its delegating error handler *only* while the main coroutine is suspended; a permanently
  registered handler silently disables PHPUnit 12.5's own. A `CoroutineGroup` a manual-approach test runs in the
  test method waits on the main coroutine too: `Attribution::awaitingMembers()` registers the handler for that
  wait (unless the test has a handler of its own on top) and has `HandlerIsolation` take the waiting test's base
  depth again afterwards, since the stack below its handlers changes meanwhile. PHPUnit finds the test a diagnostic
  belongs to on the call stack, so every coroutine counit starts runs inside `Diagnostics::onStackOf($test, ...)`.
  That test is also the coroutine's owner for `Attribution`, `Coverage` and `HandlerIsolation`, but only when it is
  the test the creating coroutine runs for (`Attribution::runningHere()`); otherwise the coroutine has no owner. A
  handler registered before PHPUnit's (bootstrap script, `setUpBeforeClass()`) is forwarded to as the installed
  PHPUnit does (13.2+): while the main coroutine is suspended, `Diagnostics` writes two private `ErrorHandler`
  properties (the previous handler and the original error-reporting level) and restores them on resume (notice key
  `previous-error-handler`).

### `0.x` specifics

- `TestCase` overrides `runBare()` and runs the *whole* `runBare()` — `setUp()`, body, `tearDown()`, mock verification,
  post-conditions — inside the coroutine. Many `master` problems therefore never affected the automatic approach here;
  only a signal that *throws* out of `runBare()` after a yield (a skip, an incomplete, a failed verification) does. The
  manual approach shares `master`'s problems, so ports often land there only.
- PHPUnit 8/9 have no extension `bootstrap()`: run-level settings are read lazily from the first test's `TestResult`,
  and `AssertionCountListener` (a TestListener) provides the per-test seams.
- Late reporting hands verdicts to the public `TestResult::addFailure()`/`addError()`/`addWarning()` from
  `CounitExtension::executeAfterLastTest()`.
  They are listed in test start order, a late error in PHPUnit's own format.
- `Diagnostics` throws converted deprecations/warnings/notices at the trigger site, as PHPUnit 8/9 do.
- Manual approach: `Counit::create()` verifies what was registered after the first yield when the last of the test's
  coroutines finishes (`LateExpectations`, `MockExpectations::verifyLate()`), counts a failed `assert()` statement
  as a failure, and prints late output on the stream the run prints to (`OutputCapture::printLate()`).
- The assertion-count risky checks are gated per test (`Attribution::inflatableFor()`, as on `master`), and a
  joined or backed-up test's window is cleared of what other tests asserted meanwhile; both stay silent where
  counit cannot tell whose assertion it was.
- Handlers a test registers across a yield are not isolated (`master`'s `HandlerIsolation` is not ported): a
  documented difference.
- `NotSuccessfulHook` serves the manual approach only: `Counit::create()` calls `onNotSuccessfulTest()` for a verdict
  reached after the first yield, and what the hook throws becomes the verdict. In the automatic approach PHPUnit's own
  call runs inside the coroutine.

### Porting between `master` and `0.x`

Fixes are usually *adapted* rather than cherry-picked:

- Guard manual-approach logic in `0.x`'s `Counit::create()` with `!($caller instanceof \Deminy\Counit\TestCase)` (the
  leading backslash matters: inside `namespace Deminy\Counit` the unqualified name resolves to a class that does not
  exist, and the guard silently never matches), so the automatic wrapper's own `create()` call is not wrapped or
  joined twice.
- PHPUnit 8.0 lacks some APIs 9.x has (e.g. `@postCondition` exists only from 9.1): feature-detect rather than assume.
- Verify `0.x` on PHPUnit 9.6 and 8.0.x (the floor), `master` on 13.x and 12.5.x, each with and without Swoole.
- Finish each port with the "matrix follow-up": update the other branch's `docs/compatibility.md` (see below).

### Assertion counting

PHPUnit attributes assertions through a per-test window over one static counter (`Assert::$count`): reset at a test's
start, harvested at its end. Under counit a delayed assertion is either harvested into whichever test's window is open
(misattributed, but still in the total), left in the counter after the last window (the residue), or — only if
something yields between one harvest and the next reset — wiped. The hook mask (and, for the wait for an isolation
child, the hook switch described under `Helper`) prevents the last case for PHPUnit's own code between tests, and the
credits-plus-residue correction reconciles the other two, so run totals are exact and deterministic. Two yields
between tests remain: counit's own waits there (the `#[Retry]` barrier) count what they let through and add it to the
correction, while a class-level hook that yields (`setUpBeforeClass()` waiting on IO) still loses the assertions tests
in flight make meanwhile — a documented difference. Per-test numbers
are corrected in the JUnit report via `Attribution`. A miscounted run still exits 0, so tests and CI assert exact
summary lines, not just exit codes.

### Relying on PHPUnit internals

counit reaches into PHPUnit internals (private properties, `@internal` classes) where no public seam exists. Rules:

- Every such access is fail-soft: on failure, fall back to the pre-existing behavior and announce it once with
  `Helper::notice()` (a `counit notice:` line on STDERR, silenced with `COUNIT_SILENCE_TEARDOWN_NOTICE=1`). Never
  fail a run, and never degrade silently: a clean run prints no notice, and CI fails one that does.
- Reflect a private property on its *declaring* class; it is invisible through a subclass.
- On `master`, instantiate PHPUnit internals through `Helper` (its private `newPhpunitObject()`, used by wrappers such
  as `Helper::hookMethods()`). PHPUnit 13.4.0 added a required `Emitter` constructor parameter to
  `CliArguments\Builder` and `Metadata\Api\HookMethods`; a bare `new` broke routing, the hook takeover and
  post-condition joins at once, and every run still exited 0.
- New PHPUnit releases can move internals, and change behavior counit mirrors, without notice -- even in patch
  releases; the weekly CI runs and the notice canary exist to catch that. Gate version-specific behavior on
  `Helper::phpunitIncludes()` (first release per maintained series), never on scattered version compares.
  PHPUnit's parallel-execution work (planned for 13.5) wraps the event dispatcher's subscriber entries;
  `JunitXmlCorrector::registeredSubscribers()` reads both layouts.
- Swoole runs a `Swoole\Event::defer()` or `Swoole\Timer` callback in a new coroutine. Code that tells counit's
  coroutines from foreign ones (by coroutine id or count) must account for the callbacks counit registers itself
  (`Attribution::mayHaveRunBesides()`, `Helper::endProcess()`).

## Test suites and approaches

Consumers write tests in one of two approaches, side by side in `tests/unit/`:

- **Automatic approach** (`tests/unit/automatic/`) — extend `Deminy\Counit\TestCase`; no other changes needed.
- **Manual approach** (`tests/unit/manual/`) — extend `PHPUnit\Framework\TestCase`, wrap the body in
  `Counit::create()`, and use `Counit::sleep()` instead of `sleep()`. Documented as an escape hatch.

Use the branch's metadata style (see the table above). On `master`, PHPUnit 12+ ignores doc-comment annotations, so a
stray `@dataProvider` silently breaks a test; data providers must be static.

`tests/unit/compatibility/` checks edge cases against real PHPUnit behavior in both approaches. `tests/regression/`
holds fixtures that are *expected* to fail, skip or report risky; the compatibility workflow runs them individually
and asserts their exact output. When touching `TestCase`, `Counit::create()`, `CounitExtension` or `Helper`, run all
suites with and without Swoole: behavior regresses easily in one mode while the other stays green.

Process-isolated tests (`@runInSeparateProcess`/`#[RunInSeparateProcess]`, `--process-isolation`) run blocking in a
plain child process and count exactly as under PHPUnit. The `counit` script registers itself in PHPUnit's
isolation exclude list (`__PHPUNIT_ISOLATION_EXCLUDE_LIST`, also `__PHPUNIT_ISOLATION_BLACKLIST` before PHPUnit 9.3)
so that, run through the Composer bin proxy, the child does not re-execute the whole entry script (pinned by
`ProcessIsolationBinProxyTest`).

## Compatibility documentation

Both branches document compatibility in `docs/compatibility.md`: two matrix tables (compatible and incompatible
features, each row with a `Counit 1.x` and a `Counit 0.x` cell), followed by "Feature notes" written from that
branch's perspective.

**Whenever a compatibility issue is fixed, introduced or discovered on either branch, update the matrix tables on BOTH
branches**: move or reword the row, adjust its ✅/⚠️/❌ status and both version cells, and keep it consistent with
the branch's feature notes. The other branch's copy is updated in its own commit.

Rows are grouped by area (writing tests, fixtures and hooks, test doubles, outcomes and diagnostics, execution control,
reporting) under a bold group row, ordered from the most to the least widely used feature. Keep the first column to the
feature's name; qualifiers belong in the verdict cells.

## Local development environment

Docker Compose (`docker-compose.yml`) starts five containers: `php` (no Swoole; blocking baseline), `swoole`, `mysql`,
`redis` and `web` (`deminy/delayed-http-response:1.0.0`, serving `http://web/sleep/:seconds` for the CURL tests). The
`php`/`swoole` images are built locally from `dockerfiles/` with the build args `PHP_VERSION` and `SWOOLE_VERSION`
(defaults: PHP 8.5 and Swoole 6.3 on `master`; PHP 7.4 and Swoole 4.8 on `0.x`). Compose passes both on from the
environment, e.g. `PHP_VERSION=8.4 SWOOLE_VERSION=6.1 docker compose up -d --build`; the pair must exist as a
`phpswoole/swoole:<swoole>-php<php>-alpine` image.

```bash
docker compose up -d --build
docker compose exec -ti swoole composer install -n
```

After switching branches, delete the gitignored `composer.lock`, then rebuild the images and reinstall dependencies:
the images and `vendor/` differ between the branches (PHPUnit 13 vs 9), and a stale stack makes `counit` refuse to start
or test the wrong version.

## Running tests

Three suites are defined in `phpunit.xml.dist`: `automatic`, `manual` and `compatibility`.

```bash
# Blocking mode (~48s per suite): plain PHPUnit, or counit without Swoole -- identical behavior.
docker compose exec -ti php    ./vendor/bin/phpunit --testsuite automatic
docker compose exec -ti php    ./counit --testsuite automatic

# counit with Swoole -- the concurrent path (~7s per suite):
docker compose exec -ti swoole ./counit --testsuite automatic
docker compose exec -ti swoole ./counit --testsuite manual

# Compatibility suite (no Docker needed, only a local PHP that the branch supports and composer install):
./counit --testsuite compatibility
```

Expected results (blocking and counit + Swoole, unless noted):

| Suite | `master` | `0.x` |
|---|---|---|
| `automatic` | `OK (16 tests, 24 assertions)` | `OK (16 tests, 24 assertions)` |
| `compatibility` | `OK (72 tests, 95 assertions)` | `OK (55 tests, 72 assertions)` |
| `manual`, blocking | `Tests: 38, Assertions: 62, Skipped: 2.` | same as `master` |
| `manual`, counit + Swoole | `Tests: 38, Assertions: 64, Skipped: 1.` | same as `master` |

`manual` differs by design: some `CoroutineGroupTest` tests only make sense inside (or outside) a coroutine. That
difference doubles as a check — a Swoole run that silently fell back to blocking mode prints the blocking line, and
CI fails on it. Always check the summary line, not just the exit code.

The six blocking-mode runs in `unit_tests.yml` (four plain PHPUnit, two counit without Swoole) take ~290s in total;
budget timeouts accordingly.

## Static analysis

PHPStan `^2.0` at level 9 over `src/` and `tests/` (`phpstan.neon.dist`). It needs the `swoole` extension loaded and
reports differently across PHP versions, so run it on the PHP and Swoole versions CI uses — PHP 8.4 with the latest
Swoole (6.3 at the time of writing) on `master`, PHP 8.1 with Swoole 5.1 on `0.x` — after `composer install`:

```bash
IMAGE=phpswoole/swoole:6.3-php8.4-alpine   # on 0.x: phpswoole/swoole:5.1-php8.1-alpine
docker run --rm -v "$(pwd):/app" -w /app "$IMAGE" sh -c \
  'composer global require phpstan/phpstan=^2.0 -nq --no-progress &&
   "$(composer global config bin-dir --absolute)/phpstan" analyse --no-progress --memory-limit 2G'
```

## Coding style

Rules live in `.php-cs-fixer.dist.php`. CI checks with the command below (drop `--dry-run` to apply fixes); the image
is `jakzal/phpqa:php8.4-alpine` on `master` and `jakzal/phpqa:php8.2-alpine` on `0.x`. CI uses the *latest* fixer from
that image, so style failures can appear without a code change.

```bash
docker run -q --rm -v "$(pwd):/project" -w /project -i jakzal/phpqa:php8.4-alpine php-cs-fixer fix --dry-run
```

Docblocks must not contain the literal `*/` — e.g. writing `--stop-on-*/--repeat` ends the comment early.

## CI workflows (`.github/workflows/`)

- `unit_tests.yml` — Docker Compose based; both approaches under plain PHPUnit and under counit, with and without
  Swoole. PHPUnit ~12.5.24, ~13.0.0 and ~13.0 on `master`; ~8.0.0, ~8.0, ~9.0.0 and ~9.0 on `0.x`. Each runs with
  every supported Swoole series, on the newest PHP its `phpswoole/swoole` image is published for (see below).
- `compatibility_tests.yml` — the `compatibility` suite plus the `tests/regression/` steps on GitHub-hosted runners,
  with and without Swoole (job names say which). On `master`: PHPUnit 12.5.24 and ~12.5.24 on PHP 8.3, ~13.0.0 and
  ~13.0 on PHP 8.4. On `0.x`: PHPUnit ~8.0.0, ~8.0, ~9.0.0 and ~9.0 on PHP 7.4, plus ~8.0 on PHP 7.2 (the floor) and
  ~8.0 and ~9.0 on PHP 8.3, 8.4 and 8.5 (the newest). PHP 7.2 lacks functions such as `hrtime()`, and PHP 8.5
  deprecates `ReflectionProperty::setAccessible()` (call it only under `PHP_VERSION_ID < 80100`), so syntax checks
  alone miss both.
- Both test workflows cover every supported Swoole release series, not just the newest: 6.3, 6.2, 6.1, 6.0 and
  5.1, plus 5.0 and 4.8 (the only series for PHP 7) on `0.x`. On `master` the abort-dependent legs of the signals
  step are left out on a Swoole older than 6.1. A new series can change coroutine behavior counit relies on -- Swoole 6.3
  gave every coroutine its own `error_reporting()` level, so counit hands the creator's level to each coroutine it
  starts -- and "the newest stable release" alone stops testing the older series the day a new one ships. Swoole 5.1
  does not support PHP 8.4, so `master` pairs it with PHPUnit 12.5 only; the PHPUnit 8.0.x/9.0.x floor releases do not
  support PHP 8, so `0.x` tests them with Swoole 4.8 only. The compatibility workflow looks the newest stable release
  of a series up on PECL (setup-php installs exact releases only); both workflows check that the loaded Swoole
  version is of the series the job names. When a new Swoole series is released, add it to both workflows on both
  branches. `README.md` on both branches lists the supported Swoole series per counit/PHPUnit line in the "Swoole
  (optional)" column of its version table (the table is the same on both branches). The column gives
  each line's oldest series -- the oldest one that supports the line's PHP floor: `6.0+` for PHPUnit 13 (PHP 8.4),
  `5.1+` for PHPUnit 12.5 (PHP 8.3) and `4.8+` for `0.x` (Swoole 4.8 runs on PHP 7.2 to 8.2, 5.0 on 8.0 to 8.2,
  5.1 on 8.0 to 8.3, 6.0 and 6.1 on 8.1 to 8.4, 6.2 and 6.3 on 8.2 to 8.5). The paragraph under the table says
  which series are optionally supported, and the sentence in "Use counit in Your Project" names the series that
  are tested. A newer series is expected to work. When a series is added, update that paragraph, that sentence and
  the "tested" list in the table under "Branches and versions" above; when one is dropped, or a new one turns out
  not to work, also the column. Do all of it on both branches.
- Supporting a Swoole series older than 6.1 is optional: 5.1 and 6.0 on `master`, and 4.8 and 5.0 as well on `0.x`. A fix or update
  that works on Swoole 6.1 and newer need not be held back because it cannot be made to work on one of them: when
  an older series becomes a blocking issue, skip the fix or update for that series only (it keeps the old behavior
  there), and tell the maintainers, who can then drop the series in a new major or minor release. Dropping one is
  not the goal, so try to make the change work there first. Some features already need Swoole 6.1 (see `Signals`).
  Swoole 4.8 is the only series for PHP 7 and for the PHPUnit 8.0.x/9.0.x floor releases, so a change skipped for
  4.8 has no Swoole run on those.
- `static_analysis.yml` — PHPStan, on PHP 8.4 (`master`) or 8.1 (`0.x`).
- `coding_style_checks.yml` — php-cs-fixer, as above.
- `syntax_checks.yml` — `phplint` on PHP 8.3–8.5 (`master`) or 7.2–8.3 (`0.x`).
- Both test workflows run weekly as well, so a breaking PHPUnit release is noticed without a push. GitHub runs
  schedules only from the default branch, so `master`'s `weekly_0x_tests.yml` starts `0.x`'s two test workflows.
- Both fail a clean run that prints a `counit notice:` line (see "Relying on PHPUnit internals").
- The compatibility workflow `composer require`s the matrix's PHPUnit version; a plain install (there is no committed
  lock file) always resolves the newest release PHP allows.
- On `0.x` it also installs `phpunit/php-invoker` for PHPUnit 8, which only *suggests* it but needs it for
  `--enforce-time-limit`; allows the PHPUnit 8.0.x/9.0.x floor releases despite their security advisory
  (CVE-2026-24765), which current Composer refuses by default; and skips the coverage step for PHPUnit 8 on PHP 8,
  which cannot collect coverage there.
- On `master`, add no PHP file under a directory a coverage step uses as `--coverage-filter` (today
  `tests/regression/support/`): it changes the ratios those steps pin. Put fixture helpers beside the fixture.
- In workflow scripts, write a negative check as `if grep -q ...; then exit 1; fi`, not `! grep -q ...`: bash's
  errexit ignores a negated command unless it is the step's last line.
