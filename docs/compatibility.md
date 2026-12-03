# Compatibility with PHPUnit

_Part of the [counit](../README.md) documentation._

_Counit_ is designed as a drop-in companion to _PHPUnit_, not a replacement. In short:

* When the Swoole extension is not enabled, unit tests written for _PHPUnit_ and/or _counit_ run in _PHPUnit_ and/or
  _counit_ in exactly the same way, without any changes: every _counit_ API falls back to plain blocking behavior.
* Unit tests written for _counit_ run in _PHPUnit_ without any issue, **with or without** the Swoole extension
  loaded: _counit_'s coroutine behavior activates only inside the coroutine scheduler that the _counit_ runner itself
  starts, which plain _PHPUnit_ never does — a loaded-but-idle Swoole extension changes nothing.

The two matrices below therefore describe the one remaining combination: running tests **under the _counit_ runner
with Swoole enabled** — the fast, concurrent mode this package exists for.

> **Prerequisite: everything below assumes PHPUnit extension `Deminy\Counit\CounitExtension` is registered** in your
> _phpunit.xml_ / _phpunit.xml.dist_ — see [Register the PHPUnit extension](../README.md#register-the-phpunit-extension).
> The extension is what waits for every coroutine to drain before the summary is taken, and it is therefore what makes
> the reported time, the assertion totals, and the late failure/skip/risky replays described here hold at all. Without
> it, _PHPUnit_ prints its summary mid-run: the reported time can understate the truth by orders of magnitude, and
> assertion totals are neither correct nor consistent between a full run and the same tests run in isolation. A run
> that creates a coroutine without it registered says so once on STDERR (silenced by
> _COUNIT_SILENCE_TEARDOWN_NOTICE=1_), so the divergence is announced rather than silent. Read the
> ✅ entries below as "✅, with the extension registered".

The _Counit 0.x_ column (the maintenance line for _PHPUnit_ ~8.0/~9.0, which uses annotations instead of attributes
and a different internal architecture) is included for reference only; the feature notes describe the 1.x line
unless they name 0.x.

Legend: ✅ behaves as under plain _PHPUnit_, apart from the residuals its cell names; ⚠️ works, with documented
differences; ❌ do not rely on it under Swoole. Details for every ⚠️/❌ entry are in [Feature notes](#feature-notes).
In the cells, a test is *joined* when _counit_ waits for its body to finish before handing control back to
_PHPUnit_: the test is then verified natively and gets no concurrency of its own, while the other tests still
overlap with it. A run is *serialized* when every test is joined.

Rows are grouped by area — writing tests, fixtures and hooks, test doubles, outcomes and diagnostics, execution
control, and reporting — and, within each area, ordered from the most widely used feature to the most niche one,
so the entries a typical suite depends on come first.

## Compatible features

| Feature | Counit 1.x | Counit 0.x |
|---|---|---|
| **Writing tests** | | |
| Test discovery and naming | ✅ `test*` methods and `#[Test]` | ✅ (`@test`) |
| Assertions (`assert*()`) | ✅ exact; for the total a run reports, see the incompatible table | ✅ exact |
| `#[DataProvider]` / `#[TestWith]` | ✅ providers run serialized, at collection time; `#[DataProviderClosure]` (_PHPUnit_ 13.1+) included | ✅ (`@dataProvider`) |
| `expectException()` and friends | ✅ exact in both approaches — match, mismatch and never-thrown; message, code and object variants included. A test with a registered expectation is joined at its first yield. Residual: an expectation declared only after the first yield is never verified: a thrown exception errors the test, a missing one goes unnoticed and the test passes (see notes) | ✅ both approaches: a test with an expectation registered before its first yield is joined (the automatic approach verifies a matching post-yield throw natively, since the whole `runBare()` runs inside the coroutine). _PHPUnit_ 9's `expectWarning()` family works after a yield as well: the converting error handler stays registered while _PHPUnit_ waits. An expectation registered only after the first yield is not seen: in the manual approach the Throwable errors the test; the automatic approach passes it, as plain _PHPUnit_ does |
| `expectUserDeprecationMessage()` / `expectUserDeprecationMessageMatches()`; `expectErrorLog()` | ✅ exact in both approaches, also when the deprecation is triggered or the line logged after a sleep/IO call: a test with such an expectation is joined at its first yield. Residuals: an expectation registered only after the first yield is never verified, so the test passes whether or not it is met; while the test waits, a matching deprecation or any `error_log()` call from another test in flight counts for it (see notes) | — (the methods do not exist on _PHPUnit_ 8/9; for 9's `expectDeprecation()` family see the row above) |
| `markTestSkipped()` / `markTestIncomplete()` | ✅ counted, listed and honored by `--fail-on-skipped`/`--fail-on-incomplete` as in blocking mode, also when called after the first yield or from a `Counit::defer()` cleanup; the JUnit report and the result cache carry the verdict. After a yield it is reported at the end of the run (see the notes on late verdicts) | ✅ both approaches: a skip or incomplete after the first yield is replayed into the run's `TestResult` through the public `addError()`, which classifies `SkippedTest`/`IncompleteTest` natively, and _JunitXmlCorrector_ writes the real `<skipped/>` elements. `--fail-on-skipped`/`--fail-on-incomplete` exist only on _PHPUnit_ 9 (exact there); late `S`/`I` progress characters trail the progress line |
| `#[Requires*]` preconditions | ✅ `#[RequiresClass]` (_PHPUnit_ 13.4+) included | ✅ (`@requires`) |
| `#[DoesNotPerformAssertions]`; `expectNotToPerformAssertions()` | ✅ method and class level; the call may sit in `setUp()` or at the top of the test body. For an assertion such a test performs after a yield, see the "did not perform any assertions" row of the incompatible table | ✅ (`@doesNotPerformAssertions`; method level only — _PHPUnit_ 8/9 itself ignores the class-level annotation) |
| `expectOutputString()` / `expectOutputRegex()` | ✅ exact in both approaches — match, mismatch and never-printed: the output of the test's coroutine is handed to _PHPUnit_, and a test with a registered expectation is joined at its first yield. Residual: an expectation registered only after the first yield is never verified: the test passes whatever it prints (see notes) | ✅ automatic approach: exact with full concurrency (the whole `runBare()` — buffer and verification included — runs inside the test's coroutine). Manual approach: the test's output is captured and replayed in `Counit::create()`/`createAndJoin()`, and a test with a registered expectation is joined (detected via the public `hasExpectationOnOutput()`). Residual (manual approach): an expectation registered only after the first yield is never verified |
| `#[Depends]` / `#[DependsExternal]` / `#[DependsOnClass]` | ✅ exact — dependents receive the producer's return value (deep and shallow clone variants included) and are skipped when it fails, even after a yield. The producer is joined; for `#[DependsOnClass]`, every test of that class. Manual approach: a producer that returns a value needs `Counit::createAndJoin()` (see notes) | ✅ (`@depends`, incl. `clone`/`shallowClone` and cross-class `Class::method` targets): the producer is joined; in the manual approach `Counit::create()` joins producers by itself. `@depends Class::class` requires _PHPUnit_ >= 9.3 (upstream limitation) |
| **Fixtures and hooks** | | |
| `setUp()`, `assertPreConditions()`, `setUpBeforeClass()` / `#[BeforeClass]` | ✅ run outside the coroutines: serialized, no speedup. For `tearDownAfterClass()` / `#[AfterClass]` see the incompatible table | ✅ — but `setUp()` and `assertPreConditions()` run *inside* the test's coroutine there (concurrent, with speedup); only the class-level hooks are serialized. A `setUp()` that aborts after its own yield falls into the deferred post-yield reporting |
| `tearDown()` / `#[After]` | ✅ automatic approach: run after the finished test body, and natively for a test whose `setUp()` threw or skipped. Manual approach: `tearDown()` runs at the body's first yield; register cleanup with `Counit::defer()` (see notes) | ✅ (`@after`) — fully native inside the coroutine, including when `setUp()` aborted |
| A `tearDown()` / `#[After]` hook that throws or skips | ✅ blocking's summary and exit code, under the rules the installed _PHPUnit_ applies: an error or failure errors or fails the test; a skip or incomplete fails it up to 12.5.42 / 13.4.5 and is a skip or incomplete as of 12.5.43 / 13.4.6 (see notes). Residuals: before 12.5.43 / 13.4.6, when both the body and a hook fail, the second failure is listed after the summary instead of counted; after a yield the verdict is reported at the end of the run | ✅ a hook throw after a yield is replayed through the public `addError()` — the test errors with blocking's summary and exit code 2, natively-in-effect (before a yield it errors natively as always); a hook **skip** is a genuine skip on _PHPUnit_ 8/9 — upstream semantics, exit code 0 — and 0.x honors it: natively before a yield, via the late-skip replay after one. Joined producers' hooks are fully native there too |
| `assertPostConditions()` / `#[PostCondition]` | ✅ exact in both approaches: every test of a class that overrides `assertPostConditions()` or has a `#[PostCondition]` method is joined at its first yield, so the phase follows the finished body and is skipped when the body failed. Other classes are not joined | ✅ automatic approach: exact with full concurrency (the whole `runBare()` runs inside the coroutine, so the phase follows the finished body). Manual approach: such a test is joined in `Counit::create()` — `@postCondition` annotations included, which exist only as of _PHPUnit_ 9.1 (below that, _PHPUnit_ invokes `assertPostConditions()` directly and the annotation is inert, blocking mode included) |
| **Test doubles** | | |
| Stubs (`createStub()`, `createMock()` without `expects()`) | ✅ never joined; their configuration survives every yield | ✅ automatic approach: full concurrency. Manual approach: any registered double joins its test at the first yield, because _PHPUnit_ 8/9 verify and reset every registered mock at that point (without the join a stub's `willReturn()` configuration would be stripped mid-body, post-yield calls returning null) |
| Mock `->expects(...)` verification | ✅ exact in both directions — an expectation satisfied, or violated, only after a yield: a test with a registered mock that carries an invocation-count rule (`once()`, `exactly()`, `never()`, `atLeast()`, …) is joined at its first yield. Residual: a mock created, or an `expects()` rule first configured, after the first yield is never verified, so a violation goes unnoticed (see notes) | ✅ automatic approach: correct verdicts with full concurrency (the whole `runBare()`, verification included, runs inside the coroutine); a violation or failed verification after a yield is replayed through the public `addFailure()`, with blocking's summary and exit code. Manual approach: a test with **any** registered test double is joined (`createStub()` included), since _PHPUnit_ 8/9 verify and reset every registered mock |
| Sealed test doubles; `withParameterSetsInOrder()` / `withParameterSetsInAnyOrder()` | ✅ exact (measured on _PHPUnit_ 13.4.8 and 13.5): a parameter-set expectation needs `expects()`, so its test is joined; a call a sealed double does not allow throws at call time and is reported like any failure after a yield. Not measured: the `requireSealedMockObjects` check (13.4) for a test that is not joined | — (test doubles cannot be sealed and have no parameter sets on _PHPUnit_ 8/9) |
| **Test outcomes and diagnostics** | | |
| Exit code as the pass/fail signal | ✅ authoritative: a failure after a yield gives a non-zero exit code | ✅ |
| A test failure or error after the first yield | ✅ blocking's summary, listings (message, location, data set), `FAILURES!`/`ERRORS!`, exit code and JUnit `<failure>`/`<error>` elements, for a body assertion or exception and for a `Counit::defer()` cleanup; reported at the end of the run. Residuals: a failed `assert()` (`AssertionError`) counts one assertion less than in blocking mode (not re-measured); `transformException()` is not applied to an error thrown after the first yield: the listing shows the original exception; the shared residuals of late verdicts (see notes). A failure or error that cannot be replayed is printed after the summary and forces a non-zero exit code | ⚠️ blocking's summary, listings and exit code for a failure or error (a post-yield error exits 2), the automatic approach's post-yield mock violations and converted diagnostics included: each deferred verdict is replayed through the public `TestResult::addFailure()`/`addError()`, and _JunitXmlCorrector_ writes the `<failure>`/`<error>`/`<skipped>` elements with recomputed aggregates. Residual: a late error's listing prints an unfiltered stack trace (and late failure/skip listings gain a couple of counit frames). A _PHPUnit_ warning (`addWarning()`, a deprecated assertion method) of an automatic-approach test that yielded is reported as a warning, exit code unchanged; in the manual approach a warning added after the first yield is not reported |
| A deprecation, warning or notice triggered after the first yield | ✅ exact summary counts, `--display-*` listings, baseline, `#[IgnoreDeprecations]`, `@`-suppression and `--fail-on-deprecation`/`-warning`/`-notice` exit codes, in both approaches. A post-yield `E_USER_ERROR` errors the test (exit code 2). Residual: the test's own progress marker stays `.` (see notes) | ✅ both approaches: _counit_'s delegating handler hands each post-yield diagnostic to _PHPUnit_'s own converting handler, which throws the exact `Error\*` exception at the trigger site; the aborted body's Throwable is reported as a late error (see the row above), so the `ERRORS!` summary, the listings and exit code 2 match blocking. Pre-yield conversion and `@`-suppression stay native; a run with every `convert*ToExceptions` setting off converts nothing, as in blocking |
| Risky check "This test does not define a code coverage target" (`requireCoverageMetadata`) | ✅ exact summary, risky listing and `--fail-on-risky` exit code, without a join. Residuals: for a test that fails, errors, skips or goes incomplete only after its first yield, the `R` progress marker printed at that yield stays, and TeamCity and Open Test Reporting output received the verdict when it was emitted (not measured) | ⚠️ `forceCoversAnnotation` (_PHPUnit_ 9; no effect on 8.0): a test without `@covers` that fails, errors, skips or goes incomplete only after its first yield is flagged risky as well, and a yielding test without assertions is listed with both risky messages |
| Risky check "This test does not contribute to code coverage" (`--require-coverage-contribution`) | ✅ (_PHPUnit_ 13.2+) exact while code coverage is collected: every test is then joined, so the coverage window _PHPUnit_ checks spans the whole test and only a test that executes no covered line is reported. The run is serialized (STDERR notice). A run that collects no coverage is not joined: _PHPUnit_ does not check there | — (introduced in _PHPUnit_ 13.2) |
| `onNotSuccessfulTest()` | ✅ called once for every test that fails, errors, skips or goes incomplete, also after the first yield, in both approaches. Residual: inside a call for a verdict reached after a yield, `status()` reports the test as passed | ✅ called in both approaches with the real Throwable, for a failure, error, skip or incomplete: natively inside the coroutine in the automatic approach; by _counit_, once per test, in the manual approach, where what the hook throws becomes the verdict |
| **Running tests: selection and execution control** | | |
| Test selection: `--filter`, `--testsuite`, `--group` | ✅ `#[Group]` and `--exclude-group` included; as of _PHPUnit_ 13.2 also test IDs (`--run-test-id`, `--test-id-filter-file`, `--list-test-ids`) | ✅ |
| `--order-by` (start order); `#[TestDox]` naming | ✅ `duration-descending` (_PHPUnit_ 13.2+) and `--random-seed` (13.5) included | ✅ |
| `--fail-on-risky` / `--fail-on-incomplete` / `--fail-on-skipped` | ✅ | ✅ |
| `--stop-on-*` | ✅ exact for all nine options and, as of _PHPUnit_ 13.2, their threshold forms: the run stops where blocking stops, with the same summary and exit code. While one is active every test is joined: the run is serialized (STDERR notice) | ✅ the seven `--stop-on-*` flags of _PHPUnit_ 8/9: every test is joined while one is active (the state is read from the first test's `TestResult` via fail-soft reflection — that branch has no configuration seam) |
| Process isolation | ✅ exact for `#[RunInSeparateProcess]`, `#[RunTestsInSeparateProcesses]` and `--process-isolation`, also through the Composer bin proxy (`vendor/bin/counit`). No speedup: an isolated test runs blocking in its child process and holds the whole run while it does | ✅ (annotations) also through `vendor/bin/counit`: the script registers itself in the exclude list under both of its _PHPUnit_ spellings (`__PHPUNIT_ISOLATION_EXCLUDE_LIST` as of _PHPUnit_ 9.3, `__PHPUNIT_ISOLATION_BLACKLIST` since 8.0.0). This matters more there: _PHPUnit_ 8/9 default `preserveGlobalState` to **true**, and without the registration any isolated test run through the bin proxy makes the child re-run the whole suite, recursively. An isolated test that also carries `@backupGlobals` / `@backupStaticAttributes` takes its snapshot in the child and is not joined |
| `#[BackupGlobals]` / `#[BackupStaticProperties]` / `#[WithEnvironmentVariable]` | ✅ exact — the `backupGlobals`/`backupStaticProperties` configuration, the `Exclude*FromBackup` attributes and `--strict-global-state` included. Such a test waits for the tests in flight, then runs joined; when the configuration backs up every test, the run is serialized (STDERR notice) | ✅ (annotations `@backupGlobals`/`@backupStaticAttributes`; `#[WithEnvironmentVariable]` does not exist on _PHPUnit_ 8/9): such a test waits for the tests in flight, then runs joined, so its snapshot/restore pair does not span — and revert — other tests' global writes. No serialized-run STDERR notice on 0.x |
| `--enforce-time-limit` | ✅ same verdicts as plain _PHPUnit_ (risky, `--fail-on-risky` honored) in both approaches, `--default-time-limit` and `#[Small]`/`#[Medium]`/`#[Large]` included. Every test is joined while the option is active: serialized run, STDERR notice. Needs the `pcntl` extension, as under plain _PHPUnit_; without it nothing is enforced and no test is joined. A test waiting in a hooked sleep or IO call is aborted at its limit, as in blocking mode (Swoole 6.1+; on Swoole 5.1 when the call returns, with the same verdict). Residual: a body that catches `Swoole\Coroutine\CanceledException` and goes on is not flagged, and one that catches `\Throwable` sees that class instead of _PHPUnit_'s exception (see notes) | ✅ (with `@small`/`@medium`/`@large` annotations) every test is joined, so _PHPUnit_ 8/9's `pcntl_alarm()` guard over `runBare()` times and reports natively; the risky verdict carries php-invoker's "Execution aborted" message, and the aborted test is flagged risky twice there (the abort plus its missing assertions). A test inside a hooked sleep or IO call at its limit is aborted when that call returns, not at the limit |
| `--repeat` / `--retry`; `#[Repeat]` / `#[Retry]` | ✅ exact (_PHPUnit_ 13.3+), `failureThreshold` included. The options join every test: serialized run, STDERR notice. The attributes join only their own test; a `#[Retry]` test also waits for the tests in flight before its first attempt. Not measured: a coroutine that a failed attempt started itself and left running into the next attempt | ⚠️ `--repeat` runs in blocking mode there — correct, but without speedup; `--retry` and the attributes do not exist on _PHPUnit_ 8/9 |
| **Reports, caches and CLI plumbing** | | |
| Code coverage: the aggregate report | ✅ exact lines, methods, classes and percentages for `--coverage-text`/`-html`/`-clover`/`-cobertura`/`-php`, with full concurrency. For per-test data see the incompatible table | ✅ exact, via the public `TestResult::getCodeCoverage()`; _PHPUnit_ 8/9 honor coverage annotations (unlike 10+), so a `@coversNothing` test contributes nothing there — in blocking mode too — and _PHPUnit_ 8 spells the filter option `--whitelist` |
| Result cache; `--order-by=defects` / `--order-by=duration` | ✅ (the test-run history as of _PHPUnit_ 13.3) verdicts reported after a yield are recorded as defects, and the recorded times are each test's measured wall-clock duration (approximate under concurrency); `--do-not-record-test-run-history` is honored. Residual: where _PHPUnit_ records no duration for a skipped test (the test-run history), a test skipped after its first yield has a 0-second entry, where blocking keeps the duration an earlier run measured, or none | ✅ exact there with no re-persist needed: the deferred-verdict replays notify the cache extension's listener adapter like native verdicts, and the cache persists only after _counit_'s hook — the defect maps match blocking (only the key order of `defects` differs); the times are overwritten with measured wall-clock durations before that persist (blocking _PHPUnit_ 8/9 record skipped tests' times too, so none are excluded). _PHPUnit_ 8 serializes the cache as an object where 9 writes JSON — corrected identically |
| TestDox output (`--testdox`, `--testdox-summary`, `--testdox-html`, `--testdox-text`) | ✅ exact rows, verdicts and diagnostics reported after a yield included. Residuals: a diagnostic a test triggers after its first yield while another test is being joined marks the joined test's row; the details under a row can carry _counit_ frames | ⚠️ a test with a failure, error, skip, incomplete or risky verdict reported after its first yield shows ✔, and the closing summary of non-successful tests lists each such verdict under the name of the last test that ran. Summary line, listings and exit code are exact |
| Compact output (`--compact`) | ✅ (_PHPUnit_ 13.2+) the `--- FAILURE:`/`--- ERROR:` records, the summary line and the exit code match a blocking run, verdicts reported after a yield included (ordered by completion, with _counit_ frames). The `--- OUTPUT:` record follows the unexpected-output row of the incompatible table | — (introduced in _PHPUnit_ 13.2) |

## Incompatible features

| Feature | Counit 1.x | Counit 0.x |
|---|---|---|
| **Writing tests** | | |
| The assertion total a run reports | ⚠️ exact, with two exceptions: assertions a test performs while a class-level hook (`setUpBeforeClass()`, `tearDownAfterClass()`, `#[BeforeClass]`, `#[AfterClass]`) waits on a sleep/IO call of its own are missing from the total, and a failed `assert()` after the first yield counts one assertion less (not re-measured; see notes) | ⚠️ same exception: assertions other tests perform while a `setUpBeforeClass()` / `tearDownAfterClass()` sleeps or does network IO are missing from the total; verdicts and the exit code are unaffected |
| `exit()` called from a test | ⚠️ a non-zero exit code in both modes, by different routes: plain _PHPUnit_ ends the run at once ("Premature end of PHP process", exit code 2, no summary); under _counit_ that one test errors (`Swoole\ExitException`), the other tests still run and the summary is printed (`ERRORS!`, exit code 2) | ⚠️ plain _PHPUnit_ 8/9 end silently with the test's exit status and no summary; under _counit_ the test errors with `Swoole\ExitException`, the remaining tests run, and the run exits with code 2 |
| **Fixtures and hooks** | | |
| `tearDownAfterClass()` / `#[AfterClass]` | ⚠️ run once the class's last test has **started**, not finished: tests of the class still waiting on a sleep/IO call resume after them (see notes) | ⚠️ same (`@afterClass` included), in both approaches: tests of the class still in flight see the torn-down fixture |
| **Test outcomes and diagnostics** | | |
| Risky check "This test did not perform any assertions" | ⚠️ exact for a test that never yields, and for one whose yields _counit_ can observe (`sleep()`/`usleep()` in a namespaced test class, `Counit::sleep()`): reported at the end of the run, with the risky listing, `Risky: N` and the `--fail-on-risky` exit code of a blocking run. A test resumed at a yield _counit_ cannot observe (hooked network/DB IO, a fully-qualified `\sleep()`, a test class in the global namespace) is **not reported**. The mirror check ("… is not expected to perform assertions but performed N assertions") follows the same rule | ⚠️ same rule (the mirror check reads "annotated with `@doesNotPerformAssertions` but performed N assertions" there): the late verdicts are handed to the public `TestResult::addFailure()`, and their `R` progress character trails the progress line. A manual-approach test without an assertion credit that errors or skips only after its first yield is flagged as well |
| Risky check "… did not remove its own error/exception handlers" | ⚠️ exact for a test that never yields and for one whose yields _counit_ can observe, without a join; a handler a test registers survives its own yields. For a test with a yield _counit_ cannot observe (see notes), _PHPUnit_'s own check at the first yield stands: a handler that is registered before that yield is reported, also when the test removes it afterwards, and one registered after it is not reported | — the check does not exist on _PHPUnit_ 8/9 |
| Output a test prints after its first yield without an output expectation | ⚠️ exact while `--disallow-test-output` is active: every test is joined, so the run is serialized (STDERR notice). Without the option the output is printed in one batch when the body ends and written to JUnit's `system-out`, but not reported as unexpected output: no risky verdict, and it is absent from the Open Test Reporting log and from the compact output's `--- OUTPUT:` record; with `--json` (_PHPUnit_ 13.5) it precedes the JSON document on STDOUT, which then does not parse | ⚠️ never reported; in the automatic approach the post-yield stray output is swallowed by the coroutine-local buffer rather than printed |
| **Running tests: selection and execution control** | | |
| `--timeout` | ⚠️ (_PHPUnit_ 13.4+, a time limit for the whole run; needs the `pcntl` extension and Swoole 6.1+) exact when the limit passes while a test's body runs or between two tests: every test is joined (serialized run, STDERR notice), and a test still running at the limit is aborted there, also in a hooked sleep or IO call, in both approaches. Its `finally` blocks, `Counit::defer()` cleanups and `tearDown()` run, no further test starts, and the run ends with _PHPUnit_'s message, summary and exit code 124. Differences: a hooked sleep or IO call in `setUp()`, a before-class hook or a data provider is not interrupted — the run ends when the call returns, and on _PHPUnit_ 13.5 the watchdog kills it five seconds after the limit (exit code 137, no summary); on _PHPUnit_ 13.5 an aborted test that runs on for more than two seconds (slow cleanup, or it catches the abort) gets its summary only when it ends, followed by a _PHPUnit_ crash block and exit code 255, where blocking mode stops two seconds after the limit with 124; the body is aborted with `Swoole\Coroutine\CanceledException`, so one that catches that class and goes on is reported as passed; the aborted test's stack trace shows _counit_'s join | — (introduced in _PHPUnit_ 13.4) |
| `SIGINT` (Ctrl+C) | ⚠️ (needs the `pcntl` extension and Swoole 6.1+; measured on _PHPUnit_ 13.4.8 and 13.5) the run ends as soon as in blocking mode, with "Test execution was interrupted by a signal.", its summary and the same exit code (130 as of _PHPUnit_ 13.5): the sleep each test is in is ended once and the test continues from there; a test in IO finishes it first, as in blocking mode. Differences: tests run concurrently, so every test already started is reported (`Tests: 4` where blocking mode reports `Tests: 3`; identical while a run-level join such as `--stop-on-*` is active); a **second** `SIGINT` does not end the process at once — in a concurrent run it ends when the tests in flight have finished, with a _PHPUnit_ crash block and exit code 255; in a joined run it ends at once, with the running test reported as an error (`Swoole\ExitException`) and exit code 2 on _PHPUnit_ 13.4, or a crash block and exit code 255 on 13.5 | ✅ _PHPUnit_ 8/9 install no handler: the process is killed at once without a summary, with and without _counit_ |
| **Reports, caches and CLI plumbing** | | |
| Per-test assertion counts and durations in `--log-junit` | ⚠️ counts are exact when the test's yields are observable; a yield _counit_ cannot observe leaves that test's count too low, never another test's too high. Verdict elements and the testsuite aggregates are exact. Durations are each test's measured wall-clock time: approximate under concurrency, of blocking's magnitude | ⚠️ same counts (exact for observable yields, own count too low otherwise); JUnit **verdicts** and **durations** are corrected there too. A test without a coroutine that waits on the coroutine _PHPUnit_ runs on (a fully-qualified `\usleep()`) is undercounted the same way |
| Open Test Reporting log (`--log-otr`) | ❌ not corrected: each test that yields without being joined is written with the count, duration and `SUCCESSFUL` status it had at its first yield, and a verdict reported later is an extra entry after the suites have closed. `--log-events-text` likewise lists the events of such a verdict after `Test Runner Execution Finished` (see notes) | — (does not exist on _PHPUnit_ 8/9) |
| TeamCity output (`--teamcity`, `--log-teamcity`) | ⚠️ every message of a blocking run is written (plus, not measured, the risky message of a verdict _counit_ withdraws, see notes), but a test is closed by `testFinished` at its first yield: the `testFailed` or `testIgnored` of a later verdict follows at the end of the stream, after the `testSuiteFinished` messages, and each `duration` is the time to the first yield. A consumer that attaches a message to the open test, such as an IDE, can show such a test as passed. Summary and exit code are exact | ⚠️ same messages as plain, but a late `testFailed` / `testIgnored` follows the `testSuiteFinished` of its class, a late skip gets a second `testStarted` / `testFinished` pair, durations are the time to the first yield, and a late skip adds its assertion credit to the summary total |
| Result of the test run in JSON format (`--json`, `--log-json`) | ⚠️ (_PHPUnit_ 13.5) `tests.passed` also counts the tests that failed, errored, skipped or went incomplete only after their first yield; the other counts under `tests`, the summary and the exit code are exact. Such a verdict lacks its `phase` field, and the error of a `tearDown()` that ran after a yield is recorded twice | — (introduced in _PHPUnit_ 13.5) |
| Code coverage: per-test data | ⚠️ wrong by construction: which test a covered line is credited to depends on whose coverage window was open when the line ran. Affects `--coverage-xml`'s per-test data, `--coverage-jsonl`'s `tests.jsonl`, the covering-test counts in the Clover, Cobertura and HTML reports, and `#[CoversClass]`/`#[CoversFunction]` filtering of concurrent tests | ⚠️ same |
| Invocations that run no tests | ⚠️ `--version`, `--help`, the `--list-*` commands, `--show-effective-configuration`, unknown options, a missing test file or configuration: same output and exit code as plain _PHPUnit_. A bail-out found only after the XML configuration is loaded (malformed XML, a missing bootstrap file, a nonexistent test-suite directory; see notes for _PHPUnit_ 13.5) keeps its message but ends with _PHPUnit_'s crash block and exit code 255, where blocking exits 2 | ✅ byte-identical output and exit codes without pre-flight routing: nothing re-classifies a bail-out on _PHPUnit_ 8/9, so _counit_ unwraps the status of the intercepted `Swoole\ExitException` (a missing test file fatals upstream on _PHPUnit_ 8.0 — in plain _PHPUnit_ and _counit_ alike) |

## Feature notes

What every ⚠️/❌ entry above means in practice, the caveats behind some of the ✅ ones, and a few that hold for
every test.

Statements about _PHPUnit_ 13.5 describe an unreleased version, measured on its development branch.

### What holds for every row

* **Verdicts reported after a yield.** _PHPUnit_ takes a test as finished when its body first yields, so a test it
  has marked as passed can still fail, error, skip, go incomplete or turn out risky. _counit_ waits for every test
  to finish and then reports such a verdict through _PHPUnit_'s own events: the summary counts, the listings, the
  exit code, the JUnit report, the result cache and the TestDox output are those of a blocking run. These late
  verdicts share a few residuals, stated here once:
  * Their progress markers (`F`/`E`/`S`/`I`/`R`) are appended after the progress line instead of interleaved into
    it. The deprecations, notices and warnings triggered while the remaining tests finish share one marker there
    (`D`, `N` or `W`, the most severe; default progress output only).
  * Their entries sort at the end of their listing section, ordered by completion, and their stack traces can carry
    a couple of _counit_ frames on top of the test's own.
  * Inside the test, `status()` keeps saying "passed".
  * `--stop-on-*` cannot react to them. This never shows: an active `--stop-on-*` option joins every test.
  * A failure or error that cannot be reported this way (changed _PHPUnit_ internals, or no test object in scope)
    is printed in a block after the summary and forces a non-zero exit code. A skip or incomplete that cannot be
    reported is listed on STDERR and the exit code stays as it is, since plain _PHPUnit_ exits 0 for it. Either
    way, the exit code of _counit_ is the authoritative pass/fail signal.
* **Corrections that read _PHPUnit_ internals.** The late reports and the corrections of the JUnit report, the
  result cache, the TestDox rows, the progress markers and the withdrawn risky verdicts reach into _PHPUnit_
  internals. Should a future release change them, that output stays as _PHPUnit_ wrote it at the first yield and
  _counit_ says so once (`counit notice:` on STDERR; silence it with _COUNIT_SILENCE_TEARDOWN_NOTICE=1_). The run
  is never failed for it.
* **Outputs that are written while the run is going** have recorded the test as passed by then, and are not
  corrected:
  * The Open Test Reporting log (`--log-otr`) is streamed to its file: every test is written with the assertion
    count, the duration and the `SUCCESSFUL` status it had at its first yield, and a later verdict lands as an
    extra entry after the suites have closed, in a shape that depends on the _PHPUnit_ release (a `finished`
    element without an id up to 13.0; a second `started`/`finished` pair outside its suite as of 13.4, the last of
    which is never finished). This holds for a test that yields without being joined. Do not rely on it under
    Swoole.
  * TeamCity messages (`--teamcity`, `--log-teamcity`) are written when their event arrives, so a late
    `testFailed`/`testIgnored` follows the `testFinished` that closed the test at its first yield. The log file
    could be rewritten, but the terminal form, which is what IDEs read, could not; the two are kept alike.
  * `--log-events-text` lists the late events after `Test Runner Execution Finished`.
  * _PHPUnit_ 13.5's JSON result (`--json`, `--log-json`) counts a test as passed at its first yield and does not
    learn that a later verdict belongs to it, so `tests.passed` is too high by the number of such tests. Read
    `tests.failed`, `tests.errored` and the exit code instead.
* **Yields _counit_ cannot observe.** Per-test accounting (the JUnit assertion counts, the "did not perform any
  assertions" check, the handler-leak checks) follows each test across the coroutine switches _counit_ sees:
  `sleep()`/`usleep()` called in a namespaced test class, `Counit::sleep()`, and a test's start and end. A test
  resumed anywhere else — hooked network or database IO, a fully-qualified `\sleep()`, a test class in the global
  namespace — has a tally that cannot be trusted, and Swoole offers PHP code no way to watch every switch. For such
  a test the JUnit count can be too low (never another test's too high), the "did not perform any assertions" check
  is not reported for it, and the handler check falls back to _PHPUnit_'s own at the first yield. With Swoole's
  preemptive scheduler enabled this accounting is switched off altogether.
* **The assertion total** at the end of a run matches _PHPUnit_'s, with two exceptions: the one described under
  class-level hooks below, and a failed `assert()` after the first yield, which counts one assertion less (not
  re-measured in this review). The per-test `assertions` attributes of the JUnit report are corrected before the report
  is written. A test that runs without a coroutine and waits on the one _PHPUnit_ runs on (a manual-approach test
  that polls a child process, say) does not get the assertions other tests perform meanwhile.
* **Code coverage.** Code a test runs after its first yield executes outside that test's coverage window. _counit_
  opens one more window around the wait at the end of the run, and the aggregate report is a union over all
  windows, so lines, methods, classes and percentages match a blocking run. Per-test *attribution* is wrong by
  construction: lines collected in that last window are credited to a synthetic `counit-drain` id, and lines a
  coroutine runs while a joined test's window is open are credited to that test (and subject to its
  `#[CoversClass]`/`#[CoversFunction]` filtering). Do not rely on `--coverage-xml`'s per-test data, on
  `--coverage-jsonl`'s `tests.jsonl`, or on the numbers that count covering tests (`count`/`hits` in the Clover and
  Cobertura reports, the HTML report's "covered by" lists).
* **Risky checks that _PHPUnit_ runs at the first yield.** Three checks run when the test still looks passed:
  * "This test does not define a code coverage target" (`requireCoverageMetadata`), which blocking mode skips for a
    test that failed, errored, skipped, went incomplete or performed no assertions; and "This test did not perform
    any assertions" for a manual-approach test that requests no assertion credit, which blocking mode skips for a
    test that errored, skipped or went incomplete. When a test reaches such an outcome only after its first yield,
    _counit_ withdraws the surplus verdict at the end of the run: the summary, the risky listing, the exit code,
    the TestDox rows and the result cache match a blocking run, and no test is joined for it. The `R` progress
    marker printed at the first yield stays, and TeamCity and Open Test Reporting output received the verdict
    when it was emitted (not measured). Before
    _PHPUnit_ 12.5.43 / 13.4.6 neither check treats an exception of a registered failure type as a failure, and
    _counit_ leaves the verdict of such a test in place there, as blocking mode reports it too.
  * "This test does not contribute to code coverage" (`--require-coverage-contribution`, _PHPUnit_ 13.2+) cannot be
    decided afterwards: the lines a test covers after its first yield are collected in whichever window is open
    then, mixed with other tests' lines. So every test is joined while the option is active and code coverage is
    collected: the window _PHPUnit_ checks then spans the whole test, and the run is serialized (STDERR notice).
* **`exit()` in a test.** Swoole turns an `exit()` inside a coroutine into an exception. Under plain _PHPUnit_ the
  whole run ends at once with "Premature end of PHP process"; under _counit_ the test that called it errors with
  `Swoole\ExitException` and the run goes on to its summary. Both exit with code 2.
* **Invocations that run no tests** are routed to plain blocking _PHPUnit_ when _PHPUnit_'s own CLI parser and
  configuration-file finder identify them, and are identical to it then. A bail-out that _PHPUnit_ only reaches
  after loading the XML configuration ends with its message, _PHPUnit_'s crash block and exit code 255. _PHPUnit_
  13.5 refuses to start a run in two more cases with that residual: a cache directory that cannot be created or
  written to, and `--timeout` without the `pcntl` extension (both exit with code 2 under plain _PHPUnit_).
* Cleanup that destroys state **other** tests read (truncating shared tables, flushing caches) is incompatible with
  concurrent execution no matter where it runs — give each test disjoint state (see _Helper::getNewKey()_) or run
  that test class under plain _PHPUnit_.

### Tests that are joined

_PHPUnit_ verifies several things the moment the test method invocation returns — under _counit_, the body's first
yield, which is too early. Where _counit_ can tell at that moment that a verification is pending, it *joins* the
test: the invocation returns only when the body has finished, with its real return value or Throwable. A joined
test gets no concurrency of its own; every other test still overlaps with it, including while it waits. No
assertion credit is applied to a joined test (so one that performs no assertions is risky, as under _PHPUnit_),
and in the automatic approach its _tearDown()_/_#[After]_ hooks are handed back to _PHPUnit_, which runs them
natively.

What is registered only **after** the first yield is invisible at the join decision; each bullet says what happens
then. In the manual approach _counit_ identifies the test by the caller of _Counit::create()_: a call made from a
helper object rather than from the test method itself is not joined. Several detections read _PHPUnit_'s internal
state. Should a future _PHPUnit_ release change it, _counit_ prints a notice once (`counit notice:` on STDERR) and
that feature degrades to verification at the first yield.

* **_#[Depends]_ and its variants.** When anything in the run depends on a test (the reverse dependency graph is
  built up front from _PHPUnit_'s own metadata), that producer is joined; for _#[DependsOnClass]_, every test of
  the depended-on class. Notes:
  * A _#[Depends]_ chain runs in its blocking-mode duration; everything else is unaffected.
  * A joined producer's throwing _tearDown()_ errors it exactly as under blocking _PHPUnit_ (and skips its
    dependents). _tearDownCoroutine()_ is not handed back: it still runs inside the coroutine right after the body.
  * In the manual approach, a producer computing its return value inside _Counit::create()_ loses it (the
    callable's result is only available if it finishes before its first yield). Use _Counit::createAndJoin()_ for
    such producers: it runs the callable in a coroutine, waits for it, and returns its value or rethrows its
    failure, while other tests' coroutines keep running. (On the 0.x line, _Counit::create()_ itself joins such
    producers when called directly from the depended-on test method; _Counit::createAndJoin()_ exists there as
    well.)
  * A producer with a data provider passes _NULL_ to its dependents — under plain _PHPUnit_ too.
* **_expectException()_ and its friends.** A test with a registered expectation is joined, so _PHPUnit_ verifies
  the real Throwable; a _tearDown()_ throwing the very class the test expects errors the test instead of satisfying
  the expectation. An expectation declared only after the first yield is never verified: the exception, when
  thrown, is reported as the test's error at the end of the run, and a test whose expected exception never comes
  passes (measured on _PHPUnit_ 13.4.6). Declare expectations before the first sleep/IO call.
* **_expectUserDeprecationMessage()_, _expectUserDeprecationMessageMatches()_ and _expectErrorLog()_.** A test with
  such an expectation is joined. Notes:
  * _PHPUnit_ collects deprecations and captures the error log process-wide. While an expecting test waits, a
    deprecation with the expected message, or any `error_log()` call, made by another test still in flight lands in
    its window: it can satisfy the expectation, and such a log line does not reach the regular error log.
  * An expectation registered only after the first yield is never verified: the test passes whether or not the
    expectation is met. Register expectations before the first sleep/IO call.
* **Mock `->expects(...)` expectations.** A test that has registered a mock carrying an invocation-count rule is
  joined, so an expectation satisfied only after a yield passes and one violated after it fails; a violation
  mid-body throws at call time. Stubs and mocks without such a rule are not verified by _PHPUnit_ and are not
  joined. A mock created — or an `expects()` rule first configured — only after the first yield is never verified.
  Create and configure mocks before the first sleep/IO call. In those shapes _PHPUnit_'s "no expectations were
  configured" notice can also fire earlier than in blocking mode.
* **_expectOutputString()_ and _expectOutputRegex()_.** Swoole gives every coroutine its own output-buffer stack,
  while _PHPUnit_ opens the test's buffer on the coroutine it runs on. _counit_ captures the output of the test's
  coroutine and replays it into _PHPUnit_'s buffer: at once for a body that never yields, after the join for a test
  with a registered expectation (and for a test joined for any other reason). Notes:
  * An expectation must be registered — or `getActualOutputForAssertion()`/`getActualOutput()` first called —
    before the first yield. An expectation registered after it is never verified: the test passes whatever it
    prints, and the output goes to the terminal. A retrieval after a yield returns `''` (both measured on
    _PHPUnit_ 13.4.6). Both are exact under `--disallow-test-output`, which joins every test.
  * A joined body that leaves its own `ob_start()` open (or closes a buffer that is not its own) gets _PHPUnit_'s
    native "did not close its own output buffers" verdict; a non-joined test's mismatch is contained to its
    coroutine.
* **Output without an expectation.** The output of a test that yields and is not joined reaches the terminal in
  one batch when its body ends. _counit_ writes it into the JUnit report's `system-out` element for that test;
  _PHPUnit_'s unexpected-output event is not emitted for it, so there is no risky verdict and the Open Test
  Reporting log, the compact output's `--- OUTPUT:` record and the unexpected-output annotation do not carry it.
  With _PHPUnit_ 13.5's `--json` it precedes the JSON document on STDOUT, which then does not parse. All of it is
  exact under `--disallow-test-output`, which joins every test.
* **_assertPostConditions()_ and _#[PostCondition]_ methods.** _PHPUnit_ derives the test's verdict from whether
  these hooks throw, so they cannot be moved into the coroutine the way _tearDown()_ is. A class that overrides
  _assertPostConditions()_ (in a parent class too) or has a _#[PostCondition]_ method has every one of its tests
  joined: the phase follows the finished body, is skipped when the body failed, and a throwing hook fails, errors
  or skips the test natively. Notes:
  * A class customizing nothing is not joined. An *empty* override still joins.
  * `assertPreConditions()` / `#[PreCondition]` need nothing: _PHPUnit_ invokes them before the test's coroutine
    exists.
  * In the manual approach the detection is caller-based, like the _expectException()_ one: a _Counit::create()_
    call made from a helper object rather than the test method itself is not joined.
* **`#[BackupGlobals]`, `#[BackupStaticProperties]`, `#[WithEnvironmentVariable]`** and the
  `backupGlobals`/`backupStaticProperties` configuration. Global state is process-wide, so the join has a second
  half: before _PHPUnit_ takes the test's snapshot, every test in flight is waited for. The snapshot/restore pair
  then has the exclusive window blocking _PHPUnit_ gets for free. Notes:
  * A suite with no backup requests is unaffected. When the *configuration* backs up every test
    (`backupGlobals="true"`, `--globals-backup`, or the static-properties equivalent), the whole run is serialized —
    announced once on STDERR; silence it with _COUNIT_SILENCE_TEARDOWN_NOTICE=1_.
  * `--strict-global-state` flags exactly the tests blocking _PHPUnit_ flags, since both of its comparison
    snapshots bracket the same exclusive window.
  * The resolution mirrors _PHPUnit_'s own, quirk included: a method-level attribute beats a class-level one, and
    `#[BackupGlobals(false)]` merely declines to force backup on — it cannot override a configuration-level `true`.
  * A process-isolated test needs none of this: isolation skips the snapshot machinery, and
    `#[WithEnvironmentVariable]` still applies inside the child. Such a test is neither joined nor preceded by the
    wait: tests in flight when it starts stay in flight.
* **`#[Repeat]` and `#[Retry]`** (_PHPUnit_ 13.3+). _PHPUnit_ reads a repetition's or attempt's verdict the moment
  it returns, so the attributed test is joined. _PHPUnit_ also discards everything recorded during an attempt it
  retries — which would include the assertions and diagnostics of other tests running at that time — so a
  `#[Retry]` test first waits for the tests in flight. The `--repeat`/`--retry` options do the same for every test
  and so serialize the run (STDERR notice).
* **Run-wide options that join every test:** `--stop-on-*`, `--repeat`, `--retry`, `--timeout`,
  `--enforce-time-limit` (with the `pcntl` extension), `--disallow-test-output`,
  `--require-coverage-contribution` (while code coverage is collected) and a backup-everything configuration. The
  run is then serialized: _PHPUnit_'s semantics at _PHPUnit_'s speed. One notice on STDERR says so; silence it
  with _COUNIT_SILENCE_TEARDOWN_NOTICE=1_.
* **`--enforce-time-limit`.** _PHPUnit_ times a limited test with a `pcntl_alarm()`/`SIGALRM` guard around the
  whole test, so every test is joined while the option is active: the timer measures the real duration and reports
  a timeout natively (risky verdict, exact message, `--fail-on-risky` honored). Notes:
  * Enforcement needs the `pcntl` extension in both modes. Without it nothing is enforced and _PHPUnit_ reports
    one warning ("The pcntl extension is required for enforcing time limits"), under plain _PHPUnit_ and under
    _counit_ alike (measured on _PHPUnit_ 13.4). _counit_ does not join the tests then either: the run keeps its
    concurrency and prints no serialized-run notice (from the code).
  * A test that waits in a hooked sleep or IO call when its limit is exceeded is aborted there, as in blocking mode
    (measured: 1 second instead of the 20 its sleep takes). That needs Swoole 6.1 or newer; on Swoole 5.1 the
    timeout is thrown when the call returns, so the verdict is the same but the test runs as long as its sleep. At
    the exact boundary — a `sleep(N)` under an N-second limit — the outcome is as flaky as under blocking
    _PHPUnit_. Choose limits with margin.
  * The body is aborted with `Swoole\Coroutine\CanceledException`. A body that catches that class and goes on is
    not flagged, where plain _PHPUnit_ reports it risky; a body that catches `\Throwable` sees that class instead
    of _PHPUnit_'s own exception.
  * On the 0.x line the risky verdict carries php-invoker's "Execution aborted after N seconds" message rather
    than _PHPUnit_'s "This test was aborted" wording, and _PHPUnit_ 8/9 count an aborted test's abort and its
    missing assertions as two risky entries.
* **Signals while a run waits** (`--timeout`, `--enforce-time-limit`, `SIGINT`). A run over its `--timeout` ends
  at the limit with exit code 124, a test over its `--enforce-time-limit` is aborted at its limit, and Ctrl+C ends
  a run at once, as under plain _PHPUnit_. PHP runs a signal handler only when PHP code runs, and with every
  coroutine suspended none does; so the waits _counit_ owns (the joins and the wait at the end of the run) wake up
  every 50 ms, _PHPUnit_'s handler runs, and its effect is applied. Notes:
  * An exceeded time limit aborts the joined test: its coroutine is cancelled with an exception at the call it
    waits in, so `finally` blocks, `tearDownCoroutine()`, `Counit::defer()` cleanups and `tearDown()` run and the
    rest of the body does not; _PHPUnit_ receives its own time-limit exception. Callables started with
    `CoroutineGroup::run()` are aborted with the test. A test waiting in hooked IO is aborted at the limit too,
    where blocking mode waits for the call to return.
  * `SIGINT` ends, once, the sleep each suspended test is in; IO is left alone. In a concurrent run every test
    already started is reported, so the summary can count more tests than blocking mode's.
  * Not covered:
    * a hooked sleep or IO call outside a test's coroutine (`setUp()`, a before-class hook, a data provider) is
      not interrupted: the run ends when the call returns, and _PHPUnit_ 13.5's watchdog kills a run that has not
      reacted five seconds after its `--timeout` (exit code 137, no summary);
    * coroutines a test starts with `go()` directly are not aborted with it and are waited for at the end of the
      run;
    * the exception the body sees is `Swoole\Coroutine\CanceledException`, so a body that catches exactly that
      class and goes on is not reported as aborted;
    * on _PHPUnit_ 13.5 a test that outlives its abort by more than two seconds ends the run late, with a crash
      block and exit code 255 where blocking mode exits 124;
    * a second `SIGINT` does not end the process at once: in a concurrent run it ends when the tests in flight
      have finished, with a crash block and exit code 255; in a joined run it ends at once, with exit code 2 on
      _PHPUnit_ 13.4 and a crash block and exit code 255 on 13.5.
  * Needs the `pcntl` extension (without it _PHPUnit_ installs no handler) and Swoole 6.1 or newer. On Swoole 5.1,
    which pairs with _PHPUnit_ 12.5 only, a test over its `--enforce-time-limit` is aborted when the sleep/IO call
    it is in returns.

### Process isolation

Tests using _PHPUnit_'s process isolation (_#[RunInSeparateProcess]_, _#[RunTestsInSeparateProcesses]_,
`--process-isolation`) behave and are counted exactly as under _PHPUnit_, but gain nothing from this package:
_PHPUnit_ runs each in a child process, which is plain non-coroutine PHP. Such a test also holds the entire run for
as long as its child takes, since _PHPUnit_'s wait for the child does not yield. Measured downstream: a 17-test
isolated class inside a concurrent run took 11.2s, versus 2.2s for the same tests de-isolated. Mixing a few
isolated tests into a suite is fine; running a whole suite under `--process-isolation` defeats the purpose of
_counit_.

This holds through the Composer bin proxy too. For an isolated test that preserves global state
(_#[PreserveGlobalState(true)]_, not the default), _PHPUnit_ replays the parent's included files into the child,
entry script excepted. The `counit` script registers its own path in `$GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST']`
(merging with entries registered by others), so that a run started through `vendor/bin/counit` does not re-execute
the whole entry script inside the child. The Composer autoloader and _counit_'s own classes still reach the child,
where everything falls back to plain blocking _PHPUnit_ behavior.

### Hooks

* **After-test hooks, automatic approach.** _counit_ takes _tearDown()_ and _#[After]_ methods over from _PHPUnit_
  and runs them inside the test's coroutine, right after the test body finishes, pass or fail. _tearDown()_
  therefore observes a finished test body, as under plain _PHPUnit_. Differences that remain:
  * The hooks run after _PHPUnit_ has already reported the test. Ordering relative to the test body is preserved;
    ordering relative to the run's output is not.
  * A Throwable from such a hook is a late verdict (see above). Its outcome follows whichever rules the installed
    _PHPUnit_ applies, which changed in patch releases: up to 12.5.42 / 13.4.5 a skip or `markTestIncomplete()` in
    _tearDown()_ fails the test (and, before 12.5.40 / 13.4.3, does not stop the remaining hooks); as of 12.5.43 /
    13.4.6 it is reported as a skip or an incomplete, and a hook's outcome is ignored when the test body did not
    pass (a hook failure or error still counts when the body skipped the test); as of 13.5 such a skip or
    incomplete also triggers a _PHPUnit_ deprecation, which is reported too. The releases before 12.5.43 / 13.4.6
    count a test twice when both its body and a hook fail; _counit_ reports one verdict per test and lists the
    second failure in the block printed after the summary, which still forces a failing exit code.
  * When _setUp()_ — or another before-test hook — throws or skips, the body never runs and no coroutine exists:
    _PHPUnit_ runs the after-test hooks natively, with its exact blocking semantics. The same goes for a body that
    finishes before its first yield, and for a joined test.
  * The takeover reaches into _PHPUnit_ internals; should a future _PHPUnit_ release change them, _counit_ leaves
    _PHPUnit_'s own (too early) hook timing untouched and prints a notice, once per class; silence it with
    _COUNIT_SILENCE_TEARDOWN_NOTICE=1_.
* **After-test hooks, manual approach.** _counit_ is not in charge of the test lifecycle there, so _tearDown()_
  runs at the body's first yield. A _tearDown()_ that throws there is recorded while the body still looks passed,
  so a body that then fails after its yield counts the test twice (an error and a failure), where _PHPUnit_ ignores
  the _tearDown()_ Throwable of a test whose body already failed. Register cleanup with _Counit::defer(callable)_
  inside the callback passed to _Counit::create()_ instead; deferred callbacks run inside the coroutine, in reverse
  registration order, once the body finishes — and at the same point in blocking mode. The automatic approach
  additionally offers the _tearDownCoroutine()_ hook (declared on _Deminy\Counit\TestCase_), which runs right
  after the test body, before the relocated _tearDown()_/_#[After]_ hooks and before deferred callbacks.
* **Class-level hooks** — _setUpBeforeClass()_, _tearDownAfterClass()_, _#[BeforeClass]_ and _#[AfterClass]_
  methods — run on the coroutine _PHPUnit_ itself runs on, between two tests. Two differences from plain _PHPUnit_
  follow, in both approaches:
  * _tearDownAfterClass()_ and _#[AfterClass]_ methods run as soon as the class's last test has reached its first
    yield, while tests of the class may still be waiting on a sleep/IO call. A fixture these hooks destroy (a
    shared connection, a temporary table) is gone when those tests resume, and they fail where plain _PHPUnit_
    passes them. Release per-test state in _tearDown()_ (automatic approach) or _Counit::defer()_ instead, which
    run after the finished body, and keep class-level fixtures alive until the run ends.
  * While a class-level hook waits on a sleep/IO call of its own — a connection opened in _setUpBeforeClass()_,
    for instance — tests still in flight keep running. The assertions they perform in that window are missing from
    the run's reported total: _PHPUnit_ has already read the assertion counter for the previous test and resets it
    for the next one. Verdicts and the exit code are unaffected.

### Outcomes and diagnostics

* **_markTestSkipped()_ / _markTestIncomplete()_ after the first yield** is a late verdict (see above), also when
  signalled from a `Counit::defer()` cleanup: the `Skipped:`/`Incomplete:` counts, the `--display-skipped`/
  `--display-incomplete` listings and the `--fail-on-skipped`/`--fail-on-incomplete` exit codes are exact, the
  JUnit report gets the real `<skipped/>` element and the result cache records the skip. A skip issued before the
  first yield is fully native.
* **_#[DoesNotPerformAssertions]_ and _expectNotToPerformAssertions()_** (the latter when called in _setUp()_ or at
  the top of the test body) are supported in both approaches. Two limits:
  * A test declaring it performs no assertions but performing one only after a sleep/IO yield is flagged risky
    ("This test is not expected to perform assertions but performed 1 assertion") at the end of the run — provided
    its yields are observable; otherwise it stays silent. Run totals stay exact either way, and a *failing* late
    assertion still fails the run.
  * In a mixed suite, delayed assertions from *other* tests may land in such a test's counting window and flag it
    risky occasionally (not re-measured in this review).
* **The risky check "This test did not perform any assertions".** _PHPUnit_ decides it from the count it reads at
  the body's first yield, when a still-running body may yet assert; _counit_ therefore credits one assertion up
  front and settles the question itself:
  * A test that finishes before its first yield declines the credit, so _PHPUnit_ reaches the verdict natively, at
    the right moment (`--stop-on-risky` works).
  * A yielding test that performed no assertions is reported at the end of the run through _PHPUnit_'s own risky
    event, as a late verdict — when _counit_ can prove its count (see "Yields _counit_ cannot observe").
  * Tests _PHPUnit_ already flagged itself, tests that declared they perform no assertions, and tests that
    errored, skipped or went incomplete are exempt, mirroring blocking _PHPUnit_'s own gates.
    `--do-not-report-useless-tests` disables all of it, as under _PHPUnit_.
* **The error/exception-handler checks** ("… did not remove its own error/exception handlers"). The two handler
  stacks are process-global under Swoole, and _PHPUnit_ compares and restores them at the body's first yield.
  _counit_ supplies the isolation Swoole does not: the handlers a coroutine has pushed are lifted off the shared
  stack when it suspends and put back when it resumes. A handler therefore survives its test's own yields, is not
  on the stack while other tests run, and whatever a coroutine still holds when it finishes is its leak — reported
  with _PHPUnit_'s wording against the right test: natively for a test that never yielded, as a late risky verdict
  otherwise. No test is joined for it. The cost is well under a microsecond per yield (not re-measured in this
  review). Notes:
  * A coroutine that reaches a yield _counit_ cannot observe keeps its handlers on the shared stack. _PHPUnit_
    then finds and removes them at the first yield and reports the test, also when the test would have removed
    them itself; a handler registered after that yield is not reported (measured on _PHPUnit_ 13.4.6).
  * A handler put back after a yield sits on whatever base the shared stack has at that moment, so an error it
    declines can fall through differently than under blocking _PHPUnit_.
* **Deprecations, warnings and notices triggered after the first yield.** _PHPUnit_'s own converting error handler
  is disabled at the body's first yield. While the coroutine _PHPUnit_ runs on is suspended — the only time test
  coroutines run — _counit_ registers a handler of its own that hands every diagnostic to _PHPUnit_'s `ErrorHandler`
  at trigger time, on the triggering coroutine's call stack. Attribution (data sets included), `@`-suppression,
  the baseline, `#[IgnoreDeprecations]`, `#[WithoutErrorHandler]`, the deprecation source filters and the
  issue-trigger classification are therefore _PHPUnit_'s own. Notes:
  * A post-yield `E_USER_ERROR` makes that handler throw, as in blocking mode: the body is aborted and the test is
    reported as errored at the end of the run, with blocking's summary and exit code 2.
  * The per-test `D`/`W`/`N` progress marker is printed at the test's first yield and stays a `.` for a later
    diagnostic; late diagnostics sort at the end of their listing section.
