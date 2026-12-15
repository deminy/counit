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
overlap with it. A run is *serialized* when every test is joined. A *late verdict* is one
reached after the test's first yield and reported at the end of the run (see "What holds for every row").

Rows are grouped by area — writing tests, fixtures and hooks, test doubles, outcomes and diagnostics, execution
control, and reporting — and, within each area, ordered from the most widely used feature to the most niche one,
so the entries a typical suite depends on come first.


## Compatible features

| Feature | Counit 1.x | Counit 0.x |
|---|---|---|
| **Writing tests** | | |
| Test discovery and naming | ✅ `test*` methods and `#[Test]` | ✅ (`@test`) |
| Assertions (`assert*()`) | ✅ exact; for the total a run reports, see the incompatible table | ✅ exact |
| `#[DataProvider]` / `#[TestWith]` | ✅ providers run serialized, at collection time; `#[DataProviderExternal]`, `#[TestWithJson]` and `#[DataProviderClosure]` (_PHPUnit_ 13.1+) included | ✅ (`@dataProvider`) |
| `expectException()` and friends | ✅ exact in both approaches: match, mismatch and never-thrown; message, code and object variants. A test with an expectation registered before its first yield is joined; one registered later is verified when the body ends (a late verdict) | ✅ both approaches: a test with an expectation registered before its first yield is joined (the automatic approach verifies a matching post-yield throw natively, since the whole `runBare()` runs inside the coroutine). _PHPUnit_ 9's `expectWarning()` family works after a yield as well: the converting error handler stays registered while _PHPUnit_ waits. An expectation registered only after the first yield is verified when the last of the test's coroutines finishes, in both approaches |
| `expectUserDeprecationMessage()` / `expectUserDeprecationMessageMatches()`; `expectErrorLog()` | ✅ exact in both approaches, also for a deprecation triggered or a line logged after a yield: joined when registered before the first yield, verified when the body ends otherwise. Residuals: a late `expectErrorLog()` is not verified before _PHPUnit_ 13.3; a matching deprecation or any `error_log()` call of another test in flight counts for a waiting test (see notes) | — (the methods do not exist on _PHPUnit_ 8/9; for 9's `expectDeprecation()` family see the row above) |
| `markTestSkipped()` / `markTestIncomplete()` | ✅ counted, listed and honored by `--fail-on-skipped`/`--fail-on-incomplete`, also after the first yield or from a `Counit::defer()` cleanup (a late verdict) | ✅ both approaches: a skip or incomplete after the first yield is replayed into the run's `TestResult` through the public `addError()`, which classifies `SkippedTest`/`IncompleteTest` natively, and _JunitXmlCorrector_ writes the real `<skipped/>` elements. `--fail-on-skipped`/`--fail-on-incomplete` exist only on _PHPUnit_ 9 (exact there); late `S`/`I` progress characters trail the progress line |
| `#[Requires*]` preconditions | ✅ `#[RequiresClass]` (_PHPUnit_ 13.4+) included | ✅ (`@requires`) |
| `#[DoesNotPerformAssertions]`; `expectNotToPerformAssertions()` | ✅ method and class level; the call may sit in `setUp()` or at the top of the body. Assertions other tests perform while _PHPUnit_ waits inside such a test do not flag it. For an assertion the test itself performs after a yield, see the "did not perform any assertions" row of the incompatible table | ✅ both approaches (`@doesNotPerformAssertions`; method level only — _PHPUnit_ 8/9 itself ignores the class-level annotation). A test that waits on IO while other tests assert is not reported for their assertions; for the residuals see the "did not perform any assertions" row of the incompatible table |
| `expectOutputString()` / `expectOutputRegex()` | ✅ exact in both approaches: match, mismatch and never-printed. Joined when registered before the first yield; compared when the body ends otherwise. Residual: `getActualOutputForAssertion()` first called after a yield returns `''` | ✅ automatic approach: exact with full concurrency (the whole `runBare()` — buffer and verification included — runs inside the test's coroutine). Manual approach: the test's output is captured and replayed in `Counit::create()`/`createAndJoin()`, and a test with a registered expectation is joined (detected via the public `hasExpectationOnOutput()`). An expectation registered only after the first yield is verified when the last of the test's coroutines finishes; `setOutputCallback()` is not applied to it |
| `#[Depends]` / `#[DependsExternal]` / `#[DependsOnClass]` | ✅ exact: dependents get the producer's return value (clone variants included) and are skipped when it fails, even after a yield. The producer is joined; for `#[DependsOnClass]`, every test of that class. Manual approach: a producer that returns a value needs `Counit::createAndJoin()` | ✅ (`@depends`, incl. `clone`/`shallowClone` and cross-class `Class::method` targets): the producer is joined; in the manual approach `Counit::create()` joins producers by itself. `@depends Class::class` requires _PHPUnit_ >= 9.3 (upstream limitation). A joined producer's assertion-count risky checks are decided from its own assertions, so a producer without assertions is risky and its dependents are skipped, as in blocking mode. Residual: when any test starts a Swoole coroutine of its own or uses `CoroutineGroup` during the joined test's window, the window is left as it is |
| **Fixtures and hooks** | | |
| `setUp()`, `assertPreConditions()`, `setUpBeforeClass()` / `#[BeforeClass]` | ✅ run outside the coroutines: serialized, no speedup. For `tearDownAfterClass()` / `#[AfterClass]` see the incompatible table | ✅ — but `setUp()` and `assertPreConditions()` run *inside* the test's coroutine there (concurrent, with speedup); only the class-level hooks are serialized. A `setUp()` that aborts after its own yield falls into the deferred post-yield reporting |
| `tearDown()` / `#[After]` | ✅ automatic approach: run after the finished body and its `Counit::defer()` cleanups, in both modes; natively for a test whose `setUp()` threw or skipped. Manual approach: `tearDown()` runs at the body's first yield; register cleanup with `Counit::defer()` | ✅ (`@after`) — fully native inside the coroutine, including when `setUp()` aborted |
| A `tearDown()` / `#[After]` hook that throws or skips | ✅ blocking's summary and exit code, under the rules the installed _PHPUnit_ applies: an error or failure errors or fails the test; a skip or incomplete fails it up to 12.5.42 / 13.4.5 and is a skip or incomplete as of 12.5.43 / 13.4.6. Residual: before 12.5.43 / 13.4.6, when both the body and a hook fail, the second failure is listed after the summary instead of counted | ✅ a hook throw after a yield is replayed through the public `addError()` — the test errors with blocking's summary and exit code 2, natively-in-effect (before a yield it errors natively as always); a hook **skip** is a genuine skip on _PHPUnit_ 8/9 — upstream semantics, exit code 0 — and 0.x honors it: natively before a yield, via the late-skip replay after one. Joined producers' hooks are fully native there too |
| `assertPostConditions()` / `#[PostCondition]` | ✅ exact in both approaches: every test of a class that overrides `assertPostConditions()` or has a `#[PostCondition]` method is joined, so the phase follows the finished body and is skipped when the body failed | ✅ automatic approach: exact with full concurrency (the whole `runBare()` runs inside the coroutine, so the phase follows the finished body). Manual approach: such a test is joined in `Counit::create()` — `@postCondition` annotations included, which exist only as of _PHPUnit_ 9.1 (below that, _PHPUnit_ invokes `assertPostConditions()` directly and the annotation is inert, blocking mode included) |
| **Test doubles** | | |
| Stubs (`createStub()`, `createMock()` without `expects()`) | ✅ never joined; their configuration survives every yield. The "no expectations were configured" notice and `#[AllowMockObjectsWithoutExpectations]` behave as in blocking mode | ✅ automatic approach: full concurrency. Manual approach: any registered double joins its test at the first yield, because _PHPUnit_ 8/9 verify and reset every registered mock at that point (without the join a stub's `willReturn()` configuration would be stripped mid-body, post-yield calls returning null) |
| Mock `->expects(...)` verification | ✅ exact, for an expectation satisfied or violated before or after a yield: a test with a mock that carries an invocation-count rule at its first yield is joined; a mock created, or first given `expects()`, later is verified when the body ends (a late verdict) | ✅ automatic approach: correct verdicts with full concurrency (the whole `runBare()`, verification included, runs inside the coroutine); a violation or failed verification after a yield is replayed through the public `addFailure()`, with blocking's summary and exit code. Manual approach: a test with **any** registered test double is joined (`createStub()` included), since _PHPUnit_ 8/9 verify and reset every registered mock. A mock created only after the first yield is verified when the last of the test's coroutines finishes. A mock created in `tearDown()` is not verified, as under _PHPUnit_; one the callable creates while `tearDown()` itself waits on IO is not verified either |
| Sealed test doubles; `withParameterSetsInOrder()` / `withParameterSetsInAnyOrder()` | ✅ exact, also for a double sealed after the first yield and for the `requireSealedMockObjects` check (_PHPUnit_ 13.4+), which judges a mock as it is when the body ends. A call a sealed double does not allow fails at call time | — (test doubles cannot be sealed and have no parameter sets on _PHPUnit_ 8/9) |
| **Test outcomes and diagnostics** | | |
| Exit code as the pass/fail signal | ✅ authoritative: a failure after a yield gives a non-zero exit code | ✅ |
| A test failure or error after the first yield | ✅ blocking's summary, listings, `FAILURES!`/`ERRORS!`, exit code and JUnit elements, for an assertion, an exception, a failed `assert()` statement and a `Counit::defer()` cleanup; `transformException()` is applied. Reported at the end of the run (a late verdict). Residuals: when a `transformException()` override itself throws, the original error is reported, where _PHPUnit_ counts the test as passed; in the manual approach under Swoole a listing lacks the line of the `Counit::create()` call, as for every failure there | ⚠️ blocking's summary, listings and exit code for a failure or error (a post-yield error exits 2), the automatic approach's post-yield mock violations and converted diagnostics included: each deferred verdict is replayed through the public `TestResult::addFailure()`/`addError()`, and _JunitXmlCorrector_ writes the `<failure>`/`<error>`/`<skipped>` elements with recomputed aggregates. A failed `assert()` statement is a failure with its assertion counted, as in blocking mode. Late verdicts are listed after the natively reported ones, in the order the tests started; their listings carry no _counit_ frames, like every other trace of a run; in the manual approach under Swoole they also lack the line of the `Counit::create()` call, as every failure there does. A _PHPUnit_ warning (`addWarning()`, a deprecated assertion method) added after the first yield is reported as a warning in both approaches, exit code unchanged. Residual: on _PHPUnit_ releases whose own conversion does not chain the original error (9.0.2 measured), the late listing shows it under "Caused by" where blocking mode does not |
| A deprecation, warning or notice triggered after the first yield | ✅ exact counts, `--display-*` listings, baseline, `#[IgnoreDeprecations]`, `@`-suppression, the self/direct/indirect classification and the `--fail-on-*` exit codes, in both approaches and for any callable given to `Counit::create()`, `createAndJoin()` or `CoroutineGroup`. A post-yield `E_USER_ERROR` errors the test. The test's progress marker trails the progress line. Residual: while a manual-approach test that registered an error handler of its own waits for a `CoroutineGroup` in the test method, the other tests' diagnostics go to that handler and are not recorded | ✅ both approaches: _counit_'s delegating handler hands each post-yield diagnostic to _PHPUnit_'s own converting handler, which throws the exact `Error\*` exception at the trigger site; the aborted body's Throwable is reported as a late error (see the row above), so the `ERRORS!` summary, the listings and exit code 2 match blocking. Pre-yield conversion and `@`-suppression stay native; a run with every `convert*ToExceptions` setting off converts nothing, as in blocking. Also exact when a test starts a coroutine of its own (`go()`) that sleeps through `Counit::sleep()` |
| An error handler registered before a test | ✅ a handler from a bootstrap script, an extension, `auto_prepend_file` or `setUpBeforeClass()` is called for what a test triggers after its first yield as under the installed _PHPUnit_ (which forwards to it as of 13.2). Residual: while such a handler waits on network IO, the diagnostics of other tests are neither passed to it nor counted | not measured |
| An error or exception handler a test registers itself | ✅ survives the test's own yields, observed or not, and is not active while other tests run. For the leak check and the residuals see the handler-check row of the incompatible table | ⚠️ not kept, in both approaches: _PHPUnit_ 8/9 restore the error handler when `runBare()` returns, which under _counit_ is the test's first yield, so a handler registered before that yield is removed there. A later warning is converted by _PHPUnit_ and errors the test, and the test's own `restore_error_handler()` removes another handler. With a handler set in `setUp()` and restored in `tearDown()`, a warning a test triggers after its first yield reaches another test's handler (automatic approach) or no handler at all, unconverted (manual approach). Register the handler after the last yield (measured safe), or do not yield while it is registered. A handler set with `set_exception_handler()` survived a yield in the probe |
| Risky check "This test does not define a code coverage target" (`requireCoverageMetadata`) | ✅ exact summary, risky listing and `--fail-on-risky` exit code, without a join; a verdict reached at the first yield is withdrawn when the test then fails, errors, skips or goes incomplete. Residual: the `R` progress marker of a withdrawn verdict stays, and so does its TeamCity message | ⚠️ `forceCoversAnnotation` (_PHPUnit_ 9; no effect on 8.0): a test without `@covers` that fails, errors, skips or goes incomplete only after its first yield is flagged risky as well, and a yielding test without assertions is listed with both risky messages |
| Risky check "This test executed code that is not listed as code to be covered or used" (`--strict-coverage`) | ✅ reported for the test that ran the unlisted code, never for another one, without a join. Residual: not reported for code a test runs after a wait _counit_ cannot observe while other tests are in flight | not measured |
| Risky check "This test does not contribute to code coverage" (`--require-coverage-contribution`) | ✅ (_PHPUnit_ 13.2+) exact. While the option is active and coverage is collected every test is joined: the run is serialized (STDERR notice) | — (introduced in _PHPUnit_ 13.2) |
| `onNotSuccessfulTest()` | ✅ called once for every test that fails, errors, skips or goes incomplete, also after the first yield, in both approaches. Residuals: inside a call for a late verdict `status()` reports the test as passed; a manual-approach test that fails in its coroutine and then natively gets two calls | ✅ called in both approaches with the real Throwable, for a failure, error, skip or incomplete: natively inside the coroutine in the automatic approach; by _counit_, once per test, in the manual approach, where what the hook throws becomes the verdict |
| **Running tests: selection and execution control** | | |
| Test selection: `--filter`, `--testsuite`, `--group` | ✅ the `--exclude-*` forms, `#[Group]` and `--test-files-file` included; as of _PHPUnit_ 13.2 also test IDs (`--run-test-id`, `--test-id-filter-file`, `--list-test-ids`) | ✅ |
| `--order-by` (start order); `#[TestDox]` naming | ✅ `--random-order`, `--reverse-order`, `--ignore-dependencies`, `duration-descending` (_PHPUnit_ 13.2+) and `--random-seed` (13.5) included | ✅ |
| `--fail-on-*` / `--do-not-fail-on-*` | ✅ risky, incomplete, skipped, the issue kinds and `--fail-on-all-issues` | ✅ |
| `--stop-on-*` | ✅ exact for all nine options and, as of _PHPUnit_ 13.2, their threshold forms. While one is active every test is joined: the run is serialized (STDERR notice) | ✅ the seven `--stop-on-*` flags of _PHPUnit_ 8/9: every test is joined while one is active (the state is read from the first test's `TestResult` via fail-soft reflection — that branch has no configuration seam) |
| Process isolation | ✅ exact for `#[RunInSeparateProcess]`, `#[RunTestsInSeparateProcesses]` and `--process-isolation`, also through `vendor/bin/counit`. No speedup: an isolated test runs blocking in its child and holds the whole run meanwhile | ✅ (annotations) also through `vendor/bin/counit`: the script registers itself in the exclude list under both of its _PHPUnit_ spellings (`__PHPUNIT_ISOLATION_EXCLUDE_LIST` as of _PHPUnit_ 9.3, `__PHPUNIT_ISOLATION_BLACKLIST` since 8.0.0). This matters more there: _PHPUnit_ 8/9 default `preserveGlobalState` to **true**, and without the registration any isolated test run through the bin proxy makes the child re-run the whole suite, recursively. An isolated test that also carries `@backupGlobals` / `@backupStaticAttributes` takes its snapshot in the child and is not joined |
| `#[BackupGlobals]` / `#[BackupStaticProperties]` / `#[WithEnvironmentVariable]` | ✅ exact, the configuration settings, the `Exclude*FromBackup` attributes and `--strict-global-state` included. Such a test waits for the tests in flight, then runs joined; a configuration that backs up every test serializes the run (STDERR notice) | ✅ (annotations `@backupGlobals`/`@backupStaticAttributes`; `#[WithEnvironmentVariable]` does not exist on _PHPUnit_ 8/9): such a test waits for the tests in flight, then runs joined, so its snapshot/restore pair does not span — and revert — other tests' global writes. No serialized-run STDERR notice on 0.x. What the tests in flight assert while a backed-up test waits for them is not counted as that test's |
| `--enforce-time-limit` | ✅ _PHPUnit_'s verdicts in both approaches, `--default-time-limit` and `#[Small]`/`#[Medium]`/`#[Large]` included; needs `pcntl`, as under _PHPUnit_ (without it nothing is enforced and no test is joined). Every test is joined: serialized run, STDERR notice. Only the test bodies run in a coroutine (Swoole 6.3.1+ disables `pcntl` inside the scheduler): a hooked call in a hook or a data provider blocks, and one on a connection a body opened is fatal; a coroutine or `Swoole\Timer` a test leaves behind is never resumed, and a limit that runs out in one is the test's "aborted" verdict. A body waiting in a hooked sleep or IO call is aborted at its limit (Swoole 6.1+; on 5.1 when the call returns). Residuals: a wait in `setUp()` is not interrupted, the verdict comes when it ends; a body that catches `Swoole\Coroutine\CanceledException` and goes on is not flagged | ✅ (with `@small`/`@medium`/`@large` annotations) every test is joined, so _PHPUnit_ 8/9's `pcntl_alarm()` guard over `runBare()` times and reports natively; the risky verdict carries php-invoker's "Execution aborted" message, and the aborted test is flagged risky twice there (the abort plus its missing assertions). A test inside a hooked sleep or IO call at its limit is aborted when that call returns, not at the limit. Only `runBare()` runs in a coroutine (Swoole 6.3.1+ disables `pcntl` inside the scheduler): class-level hooks, data providers and the manual approach's code outside `Counit::create()` run outside any coroutine, and a coroutine or `Swoole\Timer` a test leaves behind is never resumed; a limit that runs out in one is the test's "aborted" verdict |
| `--repeat` / `--retry`; `#[Repeat]` / `#[Retry]` | ✅ exact (_PHPUnit_ 13.3+), `failureThreshold` included. The options join every test: serialized run, STDERR notice. The attributes join only their own test; a `#[Retry]` test first waits for the tests in flight | ⚠️ `--repeat` runs in blocking mode there — correct, but without speedup; `--retry` and the attributes do not exist on _PHPUnit_ 8/9 |
| **Reports, caches and CLI plumbing** | | |
| Code coverage: the aggregate report | ✅ exact lines, methods, classes and percentages in every report format, with full concurrency; coverage targets (`#[CoversClass]`, `#[CoversNothing]`, …) and late verdicts are honored. Residual: lines a test runs after a wait _counit_ cannot observe can be filtered with several tests' targets: more lines than _PHPUnit_ reports; fewer only for a coroutine that belongs to no test (see notes) | ✅ exact, via the public `TestResult::getCodeCoverage()`; _PHPUnit_ 8/9 honor coverage annotations (unlike 10+), so a `@coversNothing` test contributes nothing there — in blocking mode too — and _PHPUnit_ 8 spells the filter option `--whitelist` |
| Result cache; `--order-by=defects` / `--order-by=duration` | ✅ (the test-run history as of _PHPUnit_ 13.3) late verdicts are recorded as defects; the times are each test's measured wall-clock duration (approximate under concurrency); `--do-not-record-test-run-history` is honored. Residual: a test skipped after its first yield that has no earlier duration gets a 0-second entry where blocking writes none | ✅ exact there with no re-persist needed: the deferred-verdict replays notify the cache extension's listener adapter like native verdicts, and the cache persists only after _counit_'s hook — the defect maps match blocking (only the key order of `defects` differs); the times are overwritten with measured wall-clock durations before that persist (blocking _PHPUnit_ 8/9 record skipped tests' times too, so none are excluded). _PHPUnit_ 8 serializes the cache as an object where 9 writes JSON — corrected identically |
| TestDox output (`--testdox`, `--testdox-summary`, `--testdox-html`, `--testdox-text`) | ✅ exact rows, `#[TestDoxFormatter]` and late verdicts and diagnostics included. Residual: a diagnostic a test triggers after its first yield while another test is being joined marks the joined test's row instead of its own (a joined test that fails keeps its ✘) | ⚠️ a test with a failure, error, skip, incomplete or risky verdict reported after its first yield shows ✔, and the closing summary of non-successful tests lists each such verdict under the name of the last test that ran. Summary line, listings and exit code are exact |
| Compact output (`--compact`) | ✅ (_PHPUnit_ 13.2+) the `--- FAILURE:`/`--- ERROR:` records, the summary line and the exit code match a blocking run, late verdicts included. The `--- OUTPUT:` record follows the unexpected-output row of the incompatible table | — (introduced in _PHPUnit_ 13.2) |
| Baseline (`--generate-baseline`, `--use-baseline`, `--ignore-baseline`) | ✅ exact, issues triggered after a yield included | — (introduced in _PHPUnit_ 10) |
| Invocations that run no tests | ✅ `--version`, `--help`, the `--list-*` commands, `--show-effective-configuration`, unknown options, a missing test file or configuration, and a bail-out _PHPUnit_ reaches only after loading the XML configuration (malformed XML, a missing bootstrap file or test directory, no test selected, an unusable cache directory): _PHPUnit_'s output and exit code. Residuals on _PHPUnit_ 13.5: see notes | ✅ byte-identical output and exit codes without pre-flight routing: nothing re-classifies a bail-out on _PHPUnit_ 8/9, so _counit_ unwraps the status of the intercepted `Swoole\ExitException` (a missing test file fatals upstream on _PHPUnit_ 8.0 — in plain _PHPUnit_ and _counit_ alike). Limits: _counit_'s own exit-code and stream handling recognises full option names only (not `--conf`, `--stde`, `--fail-on-ri`); in a run with no configuration at all the extension is not registered, so a late warning is reported through the script's fallback and exits 1 where _PHPUnit_ exits 0 |

## Incompatible features

| Feature | Counit 1.x | Counit 0.x |
|---|---|---|
| **Writing tests** | | |
| The assertion total a run reports | ⚠️ exact, with one exception: assertions a test performs while a class-level hook (`setUpBeforeClass()`, `tearDownAfterClass()`, `#[BeforeClass]`, `#[AfterClass]`) waits on a sleep/IO call of its own are missing from the total | ⚠️ same exception: assertions other tests perform while a `setUpBeforeClass()` / `tearDownAfterClass()` sleeps or does network IO are missing from the total; verdicts and the exit code are unaffected |
| `exit()` called from a test | ⚠️ in a test body, a coroutine it starts or a `Counit::defer()` cleanup the run ends as under plain _PHPUnit_: same message ("Premature end of PHP process"), same exit code, no summary. Differences: tests already started have printed their progress markers, the exiting test's `finally` blocks run first, and tests in flight are abandoned without their cleanups. In `setUp()`, `tearDown()` or another hook that test still errors (`Swoole\ExitException`) and the run goes on to its summary, exit code 2. For a class-level hook, a data provider or a bootstrap script see notes | ⚠️ in a test body or a coroutine it starts the run ends as under plain _PHPUnit_ 8/9: silently, with the status given to `exit()` and no summary; in the automatic approach also in `setUp()` and `tearDown()`. Differences: tests already started have printed their progress markers, in the automatic approach the exiting test's `finally` blocks and `tearDown()` run first, and tests in flight are abandoned without their cleanups. In the manual approach an `exit()` in `setUp()` or `tearDown()` still errors that test (`Swoole\ExitException`) and the run goes on to its summary, exit code 2 |
| **Fixtures and hooks** | | |
| `tearDownAfterClass()` / `#[AfterClass]` | ⚠️ run once the class's last test has **started**, not finished: tests of the class still waiting on a sleep/IO call resume after them | ⚠️ same (`@afterClass` included), in both approaches: tests of the class still in flight see the torn-down fixture |
| **Test outcomes and diagnostics** | | |
| Risky check "This test did not perform any assertions" | ⚠️ exact for a test that never yields and for one whose yields _counit_ can observe (`sleep()`/`usleep()` in a namespaced test class, `Counit::sleep()`): a late verdict. A test resumed at a yield _counit_ cannot observe (hooked network/DB IO, `\sleep()`, a test class in the global namespace) is **not reported**; neither is one whose `setUp()` waited at such a yield while another test ran. A test that starts a coroutine of its own with `go()` or `Swoole\Coroutine::create()` is not reported either: what that coroutine asserts cannot be attributed. The members of a `CoroutineGroup` count for the test that runs the group. The mirror check ("… is not expected to perform assertions but performed N assertions") follows the same rule | ⚠️ same rule (the mirror check reads "annotated with `@doesNotPerformAssertions` but performed N assertions" there): the late verdicts are handed to the public `TestResult::addFailure()`, and their `R` progress character trails the progress line. Residuals: when _counit_ cannot tell whose assertion it was, a true verdict is not reported; a manual-approach test whose `setUp()` waits on IO is not reported for "did not perform any assertions"; a manual-approach test without an assertion credit that errors or skips only after its first yield is flagged as well |
| Risky check "… did not remove its own error/exception handlers" | ⚠️ exact, without a join, for a test that never yields and for handlers registered and removed across any yield, in the body or in `setUp()`/`tearDown()`; a joined test is judged by _PHPUnit_ itself. Differences: a handler registered after a yield _counit_ cannot observe and never removed is reported only when no other test can have registered it; while _PHPUnit_ itself waits on IO (in `setUp()` or a class-level hook), a test holding a handler across hooked IO runs without it, and both tests can be reported; a handler registered for selected error levels can be called for every level; more in the notes | — the check does not exist on _PHPUnit_ 8/9 |
| Output a test prints after its first yield without an output expectation | ⚠️ exact while `--disallow-test-output` is active: every test is joined, so the run is serialized (STDERR notice). Without the option the output is printed in one batch when the body ends (on STDERR with `--stderr`, not at all with `--no-output`) and written to JUnit's `system-out`, but not reported as unexpected output: no risky verdict, and it is absent from the Open Test Reporting log and the compact output's `--- OUTPUT:` record; with `--json` (_PHPUnit_ 13.5) it precedes the JSON document on STDOUT, which then does not parse | ⚠️ never reported; in the automatic approach the post-yield stray output is swallowed by the coroutine-local buffer rather than printed; in the manual approach it is printed on the stream the run prints to (STDERR with `--stderr` or `stderr="true"`) |
| **Running tests: selection and execution control** | | |
| `--timeout` | ⚠️ (_PHPUnit_ 13.4+; needs `pcntl` and Swoole 6.1+) exact when the limit passes while a test's body runs or between two tests: every test is joined (serialized run, STDERR notice) and only the test bodies run in a coroutine, as with `--enforce-time-limit`; a test still running at the limit is aborted there, also in a hooked sleep or IO call, its cleanup runs, and the run ends with _PHPUnit_'s message, summary and exit code 124. Differences: a hooked sleep or IO call in `setUp()`, a before-class hook or a data provider is not interrupted (on _PHPUnit_ 13.5 the watchdog kills the run five seconds after the limit, exit code 137, no summary); on _PHPUnit_ 13.5 an aborted test that runs on for more than two seconds delays the end of the run until it ends, where blocking mode stops two seconds after the limit; a body that catches `Swoole\Coroutine\CanceledException` and goes on is reported as passed | — (introduced in _PHPUnit_ 13.4) |
| `SIGINT` (Ctrl+C) | ⚠️ (needs `pcntl` and Swoole 6.1+; _PHPUnit_ handles `SIGINT` as of 13.2; measured on 13.4.6, 13.4.8 and 13.5) the run ends as soon as in blocking mode, with "Test execution was interrupted by a signal.", its summary and the same exit code (130 as of _PHPUnit_ 13.5), and a second `SIGINT` ends the process at once, with _PHPUnit_'s exit code. Differences: tests run concurrently, so every test already started is reported (`Tests: 4` where blocking mode reports `Tests: 3`; identical in a serialized run); after a second `SIGINT` a concurrent run prints no "Premature end of PHP process" line before _PHPUnit_ 13.5, and a run whose `setUp()` sleeps ends when that sleep does | ✅ _PHPUnit_ 8/9 install no handler: the process is killed at once without a summary, with and without _counit_ |
| **Reports, caches and CLI plumbing** | | |
| Per-test assertion counts and durations in `--log-junit` | ⚠️ counts are exact when the test's yields are observable; a yield _counit_ cannot observe leaves that test's count too low, never another test's too high. Assertions made by `CoroutineGroup` members are counted for the test; those of a coroutine started with `go()` are not. Verdict elements and the testsuite aggregates are exact. Durations are each test's measured wall-clock time: approximate under concurrency | ⚠️ same counts (exact for observable yields, own count too low otherwise); JUnit **verdicts** and **durations** are corrected there too. A test without a coroutine that waits on the coroutine _PHPUnit_ runs on (a fully-qualified `\usleep()`) is undercounted the same way. An assertion made right after an unobservable resume is credited to no test (the run total keeps it); in one shape (another test asserting between two unobservable yields) a waiting test's number can still be one too high |
| Open Test Reporting log (`--log-otr`) | ⚠️ (_PHPUnit_ 12.5.40+, 13.4.3+) rewritten after the run: one entry per test with its real result, reported issues, count and duration. Residuals: not corrected on earlier releases or for a log that is not a regular file (notice); counts share the JUnit residual; a test joined while another test's diagnostic arrived has no count or resource usage; a withdrawn risky issue stays; suite times, memory and CPU figures are the concurrent run's; entry ids have gaps | — (does not exist on _PHPUnit_ 8/9) |
| TeamCity output (`--teamcity`, `--log-teamcity`) | ⚠️ every message of a blocking run is written, but a test is closed by `testFinished` at its first yield: the `testFailed` or `testIgnored` of a late verdict follows at the end of the stream, after the `testSuiteFinished` messages, and each `duration` is the time to the first yield. A consumer that attaches a message to the open test, such as an IDE, can show such a test as passed. A risky verdict _counit_ withdraws keeps its `testFailed`, so a test skipped after its first yield can show as failed. Summary and exit code are exact | ⚠️ same messages as plain, but a late `testFailed` / `testIgnored` follows the `testSuiteFinished` of its class, a late skip gets a second `testStarted` / `testFinished` pair, durations are the time to the first yield, and a late skip adds its assertion credit to the summary total |
| Result of the test run in JSON format (`--json`, `--log-json`) | ⚠️ (_PHPUnit_ 13.5) `tests.passed` also counts the tests that failed, errored, skipped or went incomplete only after their first yield; the other counts under `tests`, the summary and the exit code are exact. Such a verdict lacks its `phase` field, and the error of a `tearDown()` that ran after a yield is recorded twice | — (introduced in _PHPUnit_ 13.5) |
| Code coverage: per-test data | ⚠️ exact for tests whose yields _counit_ can observe when the suite declares coverage metadata (or `--strict-coverage` is set), and in a serialized run; otherwise a line is credited to the test whose coverage window was open, or to a synthetic `counit-drain` id. Affects `--coverage-xml`'s per-test data, `--coverage-jsonl`'s `tests.jsonl` and the covering-test counts in the Clover, Cobertura and HTML reports | ⚠️ wrong by construction: which test a covered line is credited to depends on whose coverage window was open when the line ran |

## Feature notes

What every ⚠️ entry above means in practice, the caveats behind some of the ✅ ones, and a few that hold for every
test. Each residual is stated once: in "What holds for every row" when it is shared, under its feature otherwise.

Statements about _PHPUnit_ 13.5 describe an unreleased version, measured on its development branch.

### What holds for every row

* **Late verdicts.** _PHPUnit_ takes a test as finished when its body first yields, so a test it has marked as
  passed can still fail, error, skip, go incomplete or turn out risky. _counit_ waits for every test to finish and
  then reports such a verdict through _PHPUnit_'s own events: the summary counts, the listings, the exit code, the
  JUnit report, the result cache and the TestDox output are those of a blocking run. Late verdicts share these
  residuals:
  * Their progress markers follow the progress line instead of being interleaved into it: one marker per test (its
    most severe status, `D`/`N`/`W` for a diagnostic included), in the order the tests started, on one line that
    is not wrapped or counted. A test with a diagnostic before its first yield and a more severe one after it gets
    two markers. A joined test's marker is printed in place.
  * Their entries are listed after the verdicts _PHPUnit_ reported during the run, in the order the tests started,
    so the numbering of a mixed listing differs from a blocking run's. Their stack traces carry no
    _counit_ frames, like every other trace of a run; in the manual approach under Swoole a trace lacks the line
    of the `Counit::create()`, `Counit::createAndJoin()` or `CoroutineGroup` call -- also for a failure before the
    first yield and in a time-limited run: the callable runs on a coroutine's own call stack.
  * Inside the test, `status()` keeps saying "passed".
  * `--stop-on-*` cannot react to them. This never shows: an active `--stop-on-*` option joins every test.
  * A failure or error that cannot be reported this way (changed _PHPUnit_ internals, or no test object in scope)
    is printed in a block after the summary and forces a non-zero exit code. A skip or incomplete that cannot be
    reported is listed on STDERR and the exit code stays as it is, since plain _PHPUnit_ exits 0 for it. Either
    way, the exit code of _counit_ is the authoritative pass/fail signal.
* **Corrections that read _PHPUnit_ internals.** The late reports and the corrections of the JUnit report, the
  Open Test Reporting log, the result cache, the TestDox rows, the progress markers, the withdrawn risky verdicts
  and the code-coverage data reach into _PHPUnit_ internals. Should a future release change them, that output
  stays as _PHPUnit_ wrote it at the first yield and _counit_ says so once (`counit notice:` on STDERR; silence it
  with _COUNIT_SILENCE_TEARDOWN_NOTICE=1_). The run is never failed for it.
* **Outputs that are written while the run is going** have recorded the test as passed by then:
  * The Open Test Reporting log (`--log-otr`) is rewritten after the run on _PHPUnit_ 12.5.40+ and 13.4.3+ (see its
    row). On earlier releases every test that yields without being joined is written with the count, duration and
    `SUCCESSFUL` status it had at its first yield, and a later verdict is an extra entry after the suites have
    closed (without an id up to 13.0; a second `started`/`finished` pair as of 13.4, the last one never
    finished). Do not rely on the log there.
  * TeamCity messages (`--teamcity`, `--log-teamcity`) are written when their event arrives, so a late
    `testFailed`/`testIgnored` follows the `testFinished` that closed the test at its first yield. The log file
    could be rewritten, but the terminal form, which is what IDEs read, could not; the two are kept alike.
  * `--log-events-text` lists the late events after `Test Runner Execution Finished`, and `--debug` prints the
    events in the concurrent run's order.
  * _PHPUnit_ 13.5's JSON result (`--json`, `--log-json`) counts a test as passed at its first yield and does not
    learn that a later verdict belongs to it, so `tests.passed` is too high by the number of such tests. Read
    `tests.failed`, `tests.errored` and the exit code instead.
* **Yields _counit_ cannot observe.** Per-test accounting (the JUnit assertion counts, the assertion-count risky
  checks, the handler-leak checks, code coverage) follows each test across the coroutine switches _counit_ sees:
  `sleep()`/`usleep()` called in a namespaced test class, `Counit::sleep()`, and a test's start and end. A test
  resumed anywhere else — hooked network or database IO, a fully-qualified `\sleep()`, a test class in the global
  namespace — has a tally that cannot be trusted, and Swoole offers PHP code no way to watch every switch. For such
  a test the JUnit count can be too low (never another test's too high) and the assertion-count risky checks are
  not reported; what it means for handlers and for coverage is said in their notes. Hooked socket IO yields only
  when the reply is not ready yet, so these numbers can vary from run to run. With Swoole's preemptive scheduler
  enabled this accounting is switched off altogether.
* **Coroutines a test starts itself** (`go()`, `Swoole\Coroutine::create()`) are outside _counit_'s accounting;
  start them with `Counit::create()` or `CoroutineGroup` instead, whose coroutines are the test's own. For a raw
  coroutine:
  * A coroutine a test starts itself with `go()` or `Swoole\Coroutine::create()` is never observed: its assertions
    are attributed to no test, so the test's JUnit count can be too low and the "did not perform any assertions"
    check is not reported for it. The members of a `CoroutineGroup` are observed like the test's own coroutine.
    A `Swoole\Timer` callback is such a coroutine too; a test whose only assertion one makes can still be
    reported for performing none (not measured).
  * _PHPUnit_ finds the test a diagnostic belongs to on the call stack, so the coroutine must run a closure
    created in the test method. With any other callable, a deprecation, warning or notice (or a call to a mock
    with a `with()` rule) before the coroutine's first yield ends the run with a fatal error (`Uncaught
    NoTestCaseObjectOnCallStackException`, "Premature end of PHP process", no summary). After its first yield,
    what the coroutine triggers is printed raw by PHP and not counted.
  * Such a coroutine may sleep through `Counit::sleep()` or a sleep shim. What it triggers itself is still printed
    raw, and it kills the run in the way described above if it fires while _PHPUnit_'s own handler is active and
    no test is on its call stack: a static closure, in a manual-approach test, while the coroutine _PHPUnit_ runs
    on waits where _counit_ cannot observe it (`\usleep()`).
  * It is not aborted with its test at a time limit, not finished with a `#[Retry]` attempt, and is waited for at
    the end of the run. A test that returns without waiting for it gets _PHPUnit_'s own verdict at that moment.
* **The assertion total** at the end of a run matches _PHPUnit_'s, with the one exception described under
  class-level hooks below. The per-test `assertions` attributes of the JUnit report are corrected before the
  report is written. A test that runs without a coroutine and waits on the one _PHPUnit_ runs on (a
  manual-approach test that polls a child process, say) does not get the assertions other tests perform meanwhile.
* **Risky verdicts _PHPUnit_ reaches at the first yield** for a test that then fails, errors, skips or goes
  incomplete ("does not define a code coverage target"; "did not perform any assertions" for a manual-approach
  test without an assertion credit; "is not expected to perform assertions" for assertions that were another
  test's) are withdrawn at the end of the run: the summary, the risky listing, the exit code, the TestDox rows and
  the result cache match a blocking run, and no test is joined for it. The `R` progress marker printed at the
  first yield stays, the Open Test Reporting log keeps the issue, and TeamCity keeps its `testFailed` message.
  Before _PHPUnit_ 12.5.43 / 13.4.6 the first two checks do not treat an exception of a registered failure type as
  a failure, and _counit_ leaves the verdict of such a test in place there, as blocking mode reports it too.
* **`exit()`.** Swoole turns an `exit()` inside a coroutine into an exception. In a test (its body, a
  `Counit::defer()` cleanup, `setUp()` or `tearDown()`, either approach), plain _PHPUnit_ ends the whole run at
  once ("Premature end of PHP process", exit code 2; on 13.0 the status given to `exit()`). Under _counit_ an
  `exit()` in the body, in a coroutine the test starts or in a cleanup does the same, with the same message and
  exit code, and without a summary or reports. What differs: tests that had already started have printed their
  progress markers (and TeamCity lines); the exiting test's own `finally` blocks run first; the other tests in
  flight are abandoned without their `finally` blocks and cleanups; and a coroutine started outside any test has
  no test to name, so the process ends with the status given and no message. In `setUp()`, `tearDown()` or
  another after-test hook the test still errors with `Swoole\ExitException` and the run goes on to its summary,
  exit code 2. For an `exit()` in
  `tearDown()`, plain _PHPUnit_ 12.5 and 13.0 end silently with the status given (measured on 12.5.24, 12.5.45 and
  13.0.6; 13.4.6, 13.4.8 and 13.5 print the message and exit 2). Elsewhere the exit code can differ:
  * `exit(N)` in a data provider or `setUpBeforeClass()`: _counit_ exits 2, plain _PHPUnit_ exits N (2 on 13.5);
  * `exit(N)` in a bootstrap script: _counit_ reports "Error in bootstrap script: Swoole\ExitException" and exits
    2, plain _PHPUnit_ ends silently with N (13.5: a "Premature end" message and 2);
  * `exit(N)` in an extension: _counit_ exits 1, plain _PHPUnit_ N (2 on 13.5).

  An `exit()` in a process-isolated test is identical: the child is plain PHP.
* **Ending the run from inside the scheduler** (a second `SIGINT`, a bail-out of _PHPUnit_'s own). _counit_ leaves
  the scheduler and exits with the status _PHPUnit_ asked for. Suspended tests are not resumed, so their `finally`
  blocks and cleanups do not run, as with a plain `exit()`. Swoole 6.3.0 on PHP 8.5 aborts a process that ends
  while a coroutine waits in a curl request (exit code 134, `Assertion failed: !co`; a Swoole defect that any
  process end triggers, a fatal error included). With Swoole 6.3, _counit_ therefore first aborts the tests that
  wait in a curl request, as it aborts a test over a time limit: their `finally` blocks and `tearDown()` run, also
  for requests made from `CoroutineGroup` callables and from that cleanup. The abort remains for a request made in
  `setUp()`, in a test that does not run in a _counit_ coroutine, in a coroutine the test started itself, for a
  test that answers each aborted request with another one more than eight times, and for any fatal error.
  Swoole 5.1 and 6.0 built without `--enable-swoole-curl` (the default of a PECL build) can crash instead, with
  exit code 134 or 139, when the process ends while a test waits in a curl request. That is a defect of Swoole's
  own, which a plain Swoole script shows as well: at shutdown the request's socket can be freed before its
  client, and both free the same buffer. Whether it happens depends on the objects the run created before, so
  it comes and goes with unrelated changes to a suite. _counit_ does not prevent it; Swoole 6.1 and newer do not
  have it.
* **Invocations that run no tests** are routed to plain blocking _PHPUnit_ when _PHPUnit_'s own CLI parser and
  configuration-file finder identify them. A bail-out _PHPUnit_ only reaches after loading the XML configuration
  happens inside the scheduler, where Swoole intercepts `exit()`; _counit_ removes the crash report _PHPUnit_
  prints for it and restores the exit code. Two residuals on _PHPUnit_ 13.5, both ending with the message,
  _PHPUnit_'s crash block and exit code 255 where plain exits 2: such a bail-out under
  `zend.exception_ignore_args=On` (with a `counit notice:`), and `--timeout` without the `pcntl` extension.
* Cleanup that destroys state **other** tests read (truncating shared tables, flushing caches) is incompatible with
  concurrent execution no matter where it runs — give each test disjoint state (see _Helper::getNewKey()_) or run
  that test class under plain _PHPUnit_.
* **Memory.** Without Swoole _counit_ uses the same memory as _PHPUnit_. With Swoole it keeps a few KB of
  bookkeeping per test until the end of the run, and a test that waits on `sleep()` or IO stays suspended, at
  about 40 KB each (close to half of it its output buffer), until the end of the run or the next joined test. A
  run with several thousand such tests in flight at once therefore needs a higher `memory_limit` than PHP's
  default of 128 MB. Measured with trivial tests (_PHPUnit_ 13.4, PHP 8.5, Swoole 6.3, result cache off): the
  default is reached at about 2,700 tests that wait, at 13,000 to 17,000 tests that never wait, and at 21,000 to
  27,000 tests under plain _PHPUnit_.

### Tests that are joined

_PHPUnit_ verifies several things the moment the test method invocation returns — under _counit_, the body's first
yield, which is too early. Where _counit_ can tell at that moment that a verification is pending, it *joins* the
test: the invocation returns only when the body has finished, with its real return value or Throwable. A joined
test gets no concurrency of its own; every other test still overlaps with it, including while it waits. No
assertion credit is applied to a joined test (so one that performs no assertions is risky, as under _PHPUnit_),
and in the automatic approach its _tearDown()_/_#[After]_ hooks are handed back to _PHPUnit_, which runs them
natively.

**What is registered only after the first yield** (an expectation, a mock) is invisible at the join decision.
_counit_ verifies it when the body ends, inside the test's coroutine, by _PHPUnit_'s own rules and in its order:
error log, exception, deprecations, mocks, output, then the after-test hooks. A failed verification is a late
verdict; nothing is verified for a body that failed, and what `tearDown()` registers is not verified, as under
_PHPUnit_. When a manual-approach test runs several coroutines, verification waits for the last of them, except
that an expected exception is verified by the coroutine it ends.

In the manual approach _counit_ identifies the test by the caller of _Counit::create()_: a call made from a helper
object rather than from the test method itself is not joined. Several detections read _PHPUnit_'s internal state.
Should a future _PHPUnit_ release change it, _counit_ prints a notice once (`counit notice:` on STDERR) and that
feature degrades to verification at the first yield.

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
  the expectation. Residuals of an expectation registered after the first yield, both in the manual approach: a
  `Counit::defer()` cleanup that throws after the body's expected exception is still reported (_PHPUnit_ lets the
  body's Throwable win); and a nested `Counit::create()` that throws before the outer body registers the
  expectation passes, where blocking mode, which runs it first, errors.
* **_expectUserDeprecationMessage()_, _expectUserDeprecationMessageMatches()_ and _expectErrorLog()_.** Notes:
  * _PHPUnit_ collects deprecations and captures the error log process-wide. While an expecting test waits, a
    deprecation with the expected message, or any `error_log()` call, made by another test still in flight counts
    for it: it can satisfy the expectation, and such a log line does not reach the regular error log. This holds
    for a joined test and for a late `expectErrorLog()` alike.
  * Before _PHPUnit_ 13.3 (12.5, 13.0 to 13.2) an `expectErrorLog()` registered after the first yield is not
    verified: _PHPUnit_ captured every test's log there and stopped at the first yield. Register it before the
    first sleep/IO call.
* **Mock `->expects(...)` expectations.** A test that has registered a mock carrying an invocation-count rule
  (`once()`, `exactly()`, `never()`, `atLeast()`, …) is joined, so an expectation satisfied only after a yield
  passes and one violated after it fails; a violation mid-body throws at call time and counts its assertion.
  Stubs and mocks without such a rule are not verified by _PHPUnit_ and are not joined. Notes:
  * For a mock created, first given `expects()`, or sealed after the first yield, the "no expectations were
    configured" notice and the `requireSealedMockObjects` check are raised when the body ends, so their markers
    trail the progress line.
  * In the automatic approach, when the body ends while a nested `Counit::create()` coroutine is still in flight,
    the verification runs when that coroutine ends, after the after-test hooks; a mock created in `tearDown()` is
    then verified too, which _PHPUnit_ never does.
* **_expectOutputString()_ and _expectOutputRegex()_.** Swoole gives every coroutine its own output-buffer stack,
  while _PHPUnit_ opens the test's buffer on the coroutine it runs on. _counit_ captures the output of the test's
  coroutine and replays it into _PHPUnit_'s buffer: at once for a body that never yields, after the join for a test
  with a registered expectation (and for a test joined for any other reason). Notes:
  * `getActualOutputForAssertion()`/`getActualOutput()` first called after a yield returns `''`. It is exact under
    `--disallow-test-output`, which joins every test.
  * _PHPUnit_ 13.0 skips `tearDown()` after a failed output expectation; for one registered after the first yield
    _counit_ runs it.
  * A joined body that leaves its own `ob_start()` open (or closes a buffer that is not its own) gets _PHPUnit_'s
    native "did not close its own output buffers" verdict; a non-joined test's mismatch is contained to its
    coroutine.
* **Output without an expectation.** The output of a test that yields and is not joined is printed in one batch
  when its body ends, on the stream the run prints to: STDERR with `--stderr` or `stderr="true"`, nothing with
  `--no-output`. _counit_ writes it into the JUnit report's `system-out` element for that test; _PHPUnit_'s
  unexpected-output event is not emitted for it, so there is no risky verdict and the Open Test Reporting log, the
  `--debug` trace and the unexpected-output annotation do not carry it. With `--compact` it is printed without
  the `--- OUTPUT:` header, and it is not passed through _PHPUnit_'s control-character sanitizer. With _PHPUnit_
  13.5's `--json` it precedes the JSON document on STDOUT, which then does not parse. All of it is exact under
  `--disallow-test-output`, which joins every test.
* **_assertPostConditions()_ and _#[PostCondition]_ methods.** _PHPUnit_ derives the test's verdict from whether
  these hooks throw, so they cannot be moved into the coroutine the way _tearDown()_ is. A class that overrides
  _assertPostConditions()_ (in a parent class too) or has a _#[PostCondition]_ method has every one of its tests
  joined: the phase follows the finished body, is skipped when the body failed, and a throwing hook fails, errors
  or skips the test natively. Notes:
  * A class customizing nothing is not joined. An *empty* override still joins.
  * `assertPreConditions()` / `#[PreCondition]` need nothing: _PHPUnit_ invokes them before the test's coroutine
    exists.
* **`#[BackupGlobals]`, `#[BackupStaticProperties]`, `#[WithEnvironmentVariable]`** and the
  `backupGlobals`/`backupStaticProperties` configuration. Global state is process-wide, so the join has a second
  half: before _PHPUnit_ takes the test's snapshot, every test in flight is waited for. The snapshot/restore pair
  then has the exclusive window blocking _PHPUnit_ gets for free. Notes:
  * A suite with no backup requests is unaffected. When the *configuration* backs up every test
    (`backupGlobals="true"`, `--globals-backup`, or the static-properties equivalent), the whole run is serialized.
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
  `#[Retry]` test first waits for the tests in flight. A coroutine an attempt starts with `Counit::create()` is
  finished with the attempt.
* **Run-wide options that join every test:** `--stop-on-*`, `--repeat`, `--retry`, `--timeout`,
  `--enforce-time-limit` (with the `pcntl` extension), `--disallow-test-output`,
  `--require-coverage-contribution` (while code coverage is collected) and a backup-everything configuration. The
  run is then serialized: _PHPUnit_'s semantics at _PHPUnit_'s speed. One notice on STDERR says so; silence it
  with _COUNIT_SILENCE_TEARDOWN_NOTICE=1_.
* **`--enforce-time-limit`.** _PHPUnit_ times a limited test with a `pcntl_alarm()`/`SIGALRM` guard around the
  whole test, so every test is joined while the option is active: the timer measures the real duration and reports
  a timeout natively (risky verdict, exact message, `--fail-on-risky` honored). Notes:
  * Without the `pcntl` extension nothing is enforced and _PHPUnit_ reports one warning ("The pcntl extension is
    required for enforcing time limits"), under plain _PHPUnit_ and under _counit_ alike (measured on 13.4).
    _counit_ does not join the tests then: the run keeps its concurrency and prints no serialized-run notice
    (from the code).
  * A body that waits in a hooked sleep or IO call when its limit is exceeded is aborted there, as in blocking
    mode (measured: 1 second instead of the 20 its sleep takes). At the exact boundary — a `sleep(N)` under an
    N-second limit — the outcome is as flaky as under blocking _PHPUnit_. Choose limits with margin.
  * A wait in `setUp()` is not interrupted: the verdicts are the same, but the test takes as long as that wait
    (measured: 28 seconds against 5 for a 12-second sleep under a 1-second limit).
  * On the 0.x line the risky verdict carries php-invoker's "Execution aborted after N seconds" message rather
    than _PHPUnit_'s "This test was aborted" wording, and _PHPUnit_ 8/9 count an aborted test's abort and its
    missing assertions as two risky entries.
* **Time-limited runs** (`--enforce-time-limit`, also as `enforceTimeLimit="true"`, and `--timeout`, with the `pcntl`
  extension). _PHPUnit_ arms and handles time limits with `pcntl_signal()` and `pcntl_alarm()`, which Swoole 6.3.1
  and newer disable while a coroutine scheduler runs. In such a run _counit_ runs _PHPUnit_ outside the scheduler
  and gives each test body a scheduler of its own (in the manual approach, each `Counit::create()` and
  `Counit::createAndJoin()` call), on every Swoole series alike. The run is serialized anyway, so no concurrency is
  lost. Differences, in such a run only:
  * `setUp()`, `tearDown()`, the other test hooks, the class-level hooks and the data providers run outside any
    coroutine: hooked calls there block, and a Swoole coroutine API called there (`Swoole\Coroutine::sleep()`) ends
    the process with a fatal error.
  * A hooked connection opened in a test body cannot be used outside one: a lazily opened static connection
    queried in a later `setUp()` or in `tearDownAfterClass()` ends the process with Swoole's fatal error "API must
    be called in the coroutine". A connection opened outside a body and used in one works.
  * The scheduler ends with the test body (in the manual approach, with the `Counit::create()` call or the
    `CoroutineGroup` call): a coroutine (`go()`) or a `Swoole\Timer` the test leaves behind is never resumed, so
    what it would assert or print later is lost. In other runs it goes on while later tests run, and the run
    waits for it at the end.
  * A test body whose coroutines all wait for something that cannot come errors with "The test never finished"
    instead of hanging the run.
  * A limit that runs out while a coroutine the test started itself (`go()`) runs PHP code, or while _counit_'s
    bookkeeping after the body does, makes the test risky as aborted, as in blocking mode, and its scheduler ends
    there: the rest of the body does not run.
  * On _PHPUnit_ 13.5, a test that catches the `--timeout` abort and goes on is stopped by _PHPUnit_'s watchdog
    process, not by its two-second grace period, which starts only when the body ends (from the code).
* **Signals while a run waits** (`--timeout`, `--enforce-time-limit`, `SIGINT`). PHP runs a signal handler only
  when PHP code runs, and with every coroutine suspended none does; so the waits _counit_ owns (the joins and the
  wait at the end of the run) wake up every 50 ms, _PHPUnit_'s handler runs, and its effect is applied. This needs
  the `pcntl` extension (without it _PHPUnit_ installs no handler) and Swoole 6.1 or newer; on an older Swoole
  (5.1 and 6.0; of the two only 6.0 pairs with _PHPUnit_ 13) a test over its `--enforce-time-limit` is aborted when
  the sleep/IO call it is in returns, and `--timeout` and `SIGINT` take effect only then as well. Notes:
  * An exceeded time limit aborts the joined test: its coroutine is cancelled with an exception at the call it
    waits in, so `finally` blocks, `tearDownCoroutine()`, `Counit::defer()` cleanups and `tearDown()` run and the
    rest of the body does not; _PHPUnit_ receives its own time-limit exception. Callables started with
    `CoroutineGroup::run()` are aborted with the test. A test waiting in hooked IO is aborted at the limit too,
    where blocking mode waits for the call to return. The aborted test's stack trace shows _counit_'s join.
  * The exception the body sees is `Swoole\Coroutine\CanceledException`: a body that catches that class and goes
    on is not reported as aborted, and one that catches `\Throwable` sees that class instead of _PHPUnit_'s own
    exception.
  * A hooked sleep or IO call outside a test's coroutine (`setUp()`, a before-class hook, a data provider) is not
    interrupted: the run ends when the call returns, and _PHPUnit_ 13.5's watchdog kills a run that has not
    reacted five seconds after its `--timeout` (exit code 137, no summary).
  * On _PHPUnit_ 13.5 a test that outlives its `--timeout` abort by more than two seconds (slow cleanup, or it
    catches the abort) ends the run only when it ends, with the summary, exit code 124 and _PHPUnit_'s line "The
    test run did not end within 2 seconds after the time limit …"; blocking mode stops two seconds after the
    limit, with the same summary and exit code.
  * _PHPUnit_ handles `SIGINT` as of 13.2 (measured on 13.4.6, 13.4.8 and 13.5; a release without the handler,
    13.0.6 for one, leaves the signal to kill the process, with and without _counit_). _counit_ registers
    _PHPUnit_'s handler before the scheduler starts, where Swoole 6.3.1+ still allows it, so a `SIGINT` while
    _PHPUnit_ loads its configuration already counts as the first one. _PHPUnit_'s own registration is then
    refused with a warning that _counit_ drops, except for an error handler the bootstrap script registered: it
    receives the warning (`pcntl_signal()` "has been disabled for security reasons"), and one that throws for
    warnings ends the run before any test runs. One `SIGINT` ends, once, the sleep each suspended test is in; IO is
    left alone. In a concurrent run every test
    already started is reported, so the summary can count more tests than blocking mode's.
  * A second `SIGINT` ends the process at once with _PHPUnit_'s exit code (2; 130 as of 13.5, with "Test
    execution was interrupted by a second signal and ended at once."). A serialized run is identical to blocking
    mode. A concurrent run prints no "Premature end of PHP process when running …" line before 13.5, since no one
    test is the running one, and ends a test that waits in hooked IO at once, where blocking mode waits for the IO
    to return. While `setUp()` sleeps on the coroutine _PHPUnit_ runs on, the process ends when that sleep ends;
    when the signal arrives while `setUp()` computes, the test errors with `Swoole\ExitException` (13.4.8; on
    13.5 the run ends with a crash block and exit code 255). A body that catches `\Throwable` swallows the exit.
    See "Ending the run from inside the scheduler" above for what does not run.

### Process isolation

Tests using _PHPUnit_'s process isolation (_#[RunInSeparateProcess]_, _#[RunTestsInSeparateProcesses]_,
`--process-isolation`) behave and are counted exactly as under _PHPUnit_, but gain nothing from this package:
_PHPUnit_ runs each in a child process, which is plain non-coroutine PHP. Such a test also holds the entire run for
as long as its child takes, since _PHPUnit_'s wait for the child does not yield. Measured downstream: a 17-test
isolated class inside a concurrent run took 11.2s, versus 2.2s for the same tests de-isolated. Mixing a few
isolated tests into a suite is fine; running a whole suite under `--process-isolation` defeats the purpose of
_counit_. The tests in flight during such a wait are recorded with longer durations, so `--order-by=duration` can
order near-equal tests differently.

This holds through the Composer bin proxy too. For an isolated test that preserves global state
(_#[PreserveGlobalState(true)]_, not the default), _PHPUnit_ replays the parent's included files into the child,
entry script excepted. The `counit` script registers its own path in `$GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST']`
(merging with entries registered by others), so that a run started through `vendor/bin/counit` does not re-execute
the whole entry script inside the child. The Composer autoloader and _counit_'s own classes still reach the child,
where everything falls back to plain blocking _PHPUnit_ behavior.

### Hooks

* **After-test hooks, automatic approach.** _counit_ takes _tearDown()_ and _#[After]_ methods over from _PHPUnit_
  and runs them inside the test's coroutine, once the test body has finished, pass or fail. The order is that of
  blocking mode: the body, _tearDownCoroutine()_ (a hook declared on _Deminy\Counit\TestCase_), the
  _Counit::defer()_ cleanups in reverse registration order, then _tearDown()_/_#[After]_. Differences that remain:
  * The hooks run after _PHPUnit_ has already reported the test. Ordering relative to the test body is preserved;
    ordering relative to the run's output is not.
  * A Throwable from such a hook is a late verdict. Its outcome follows whichever rules the installed _PHPUnit_
    applies, which changed in patch releases: up to 12.5.42 / 13.4.5 a skip or `markTestIncomplete()` in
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
    _PHPUnit_'s own (too early) hook timing untouched and prints a notice, once per class.
* **After-test hooks, manual approach.** _counit_ is not in charge of the test lifecycle there, so _tearDown()_
  runs at the body's first yield. A _tearDown()_ that throws there is recorded while the body still looks passed,
  so a body that then fails after its yield counts the test twice (an error and a failure), where _PHPUnit_ ignores
  the _tearDown()_ Throwable of a test whose body already failed. Register cleanup with _Counit::defer(callable)_
  inside the callback passed to _Counit::create()_ or _Counit::createAndJoin()_ instead: deferred callbacks run in
  reverse registration order once the body finishes, with and without Swoole, and one registered by a cleanup runs
  too. A _Counit::defer()_ call outside such a callback (in _setUp()_, say) never runs.
* **`Counit::defer()` cleanups that throw.** In the automatic approach and in _Counit::createAndJoin()_ a
  cleanup's Throwable is the test method's own: it can satisfy `expectException()`, and it is dropped when the
  body already failed. In a manual-approach _Counit::create()_ whose body yielded, it is a late verdict of its
  own, listed as "(deferred cleanup)", also when the body failed.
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

* **_#[DoesNotPerformAssertions]_ and _expectNotToPerformAssertions()_.** A test declaring it performs no
  assertions but performing one only after a sleep/IO yield is flagged risky ("This test is not expected to
  perform assertions but performed 1 assertion") at the end of the run, provided its yields are observable. Notes:
  * Assertions other tests perform while _PHPUnit_ waits inside such a test (its joined body, a `setUp()` that
    sleeps) do not flag it. When that wait is one _counit_ cannot observe (IO in `setUp()`), _PHPUnit_'s own
    verdict for them stands, and an assertion of a coroutine another test started itself can flag it too.
  * The check stays silent when the test's assertions were counted while another test was between two yields
    _counit_ cannot observe. Run totals stay exact either way, and a *failing* late assertion still fails the run.
  * For a joined test the number in the message counts the assertions other tests performed while it ran.
  * Manual approach: `expectNotToPerformAssertions()` called after the first yield gives "did not perform any
    assertions" where blocking mode gives the mirror message; the risky count is the same.
* **The risky check "This test did not perform any assertions".** _PHPUnit_ decides it from the count it reads at
  the body's first yield, when a still-running body may yet assert; _counit_ therefore credits one assertion up
  front and settles the question itself:
  * A test that finishes before its first yield declines the credit, so _PHPUnit_ reaches the verdict natively, at
    the right moment (`--stop-on-risky` works).
  * A yielding test that performed no assertions is reported at the end of the run through _PHPUnit_'s own risky
    event, as a late verdict — when _counit_ can prove its count (see "Yields _counit_ cannot observe" and
    "Coroutines a test starts itself").
  * Tests _PHPUnit_ already flagged itself, tests that declared they perform no assertions, and tests that
    errored, skipped or went incomplete are exempt, mirroring blocking _PHPUnit_'s own gates.
    `--do-not-report-useless-tests` disables all of it, as under _PHPUnit_.
  * A manual-approach test that asserts only after a yield must pass an assertion credit to `Counit::create()`;
    without one _PHPUnit_'s own verdict at the first yield stands.
* **Handlers a test registers, and the checks "… did not remove its own error/exception handlers".** The two
  handler stacks are process-global under Swoole, and _PHPUnit_ compares and restores them at the body's first
  yield. _counit_ supplies the isolation Swoole does not: the handlers a test holds are lifted off the shared stack
  when it suspends and put back when it resumes, whatever the yield. A handler therefore survives its test's own
  yields, is not active while other tests run, and whatever a test still holds when it finishes is its leak —
  reported with _PHPUnit_'s wording against the right test: natively for a test that never yielded or is joined,
  as a late risky verdict otherwise. A handler registered in `setUp()`/`#[Before]` and removed in
  `tearDown()`/`#[After]` belongs to the body in the automatic approach. No test is joined for it; the cost is a
  few microseconds per yield. Residuals:
  * A handler registered after a yield _counit_ cannot observe and never removed is reported only when no other
    test can have registered it.
  * While _PHPUnit_ itself waits where _counit_ cannot observe it (IO in `setUp()` or in a class-level hook), a
    test that holds a handler across hooked IO runs without it, and both tests can be reported.
  * The error-level mask is not kept: a handler registered for selected levels only
    (`set_error_handler($handler, E_USER_WARNING)`) receives every level, from the body's start when it was
    registered in `setUp()`, after the first yield when the body registered it.
  * A test that restores more handlers than it registered takes another waiting test's handler: that test
    fails, and diagnostics triggered afterwards can be missing from the counts. A handler put back after a yield sits on whatever base the shared stack has then, so an error it
    declines can fall through differently than under blocking _PHPUnit_.
  * A `#[Retry]` test with more than one attempt: a handler its `setUp()` registered receives nothing after the
    body's first yield.
  * Manual approach, test not joined: a handler removed in `tearDown()` is removed at the body's first yield,
    since `tearDown()` runs there; remove it in a `Counit::defer()` cleanup.
  * `set_error_handler()` can return a stand-in closure as the "previous handler".
  * While a test waits for the members of a `CoroutineGroup`, a member that removes a handler from below the
    test's own is not reported ("removed error handlers other than its own").
* **Deprecations, warnings and notices triggered after the first yield.** _PHPUnit_'s own converting error handler
  is disabled at the body's first yield. While the coroutine _PHPUnit_ runs on is suspended — the only time test
  coroutines run — _counit_ registers a handler of its own that hands every diagnostic to _PHPUnit_'s `ErrorHandler`
  at trigger time, on the triggering coroutine's call stack. Attribution (data sets included), `@`-suppression,
  the baseline, `#[IgnoreDeprecations]`, `#[WithoutErrorHandler]`, the deprecation source filters and the
  issue-trigger classification are therefore _PHPUnit_'s own. Notes:
  * A post-yield `E_USER_ERROR` makes that handler throw, as in blocking mode: the body is aborted and the test is
    reported as errored at the end of the run, with blocking's summary and exit code 2.
  * _PHPUnit_ finds the test on the call stack, so _counit_ puts it there for every coroutine it starts, whatever
    the callable (a first-class callable, a callable array, an invokable object, a static closure), also when
    `Counit::create()` is called from a helper object. For coroutines a test starts itself see "What holds for
    every row".
  * A coroutine that a helper object, a static closure or a callable of another object starts with
    `Counit::create()` or `Counit::createAndJoin()` belongs to the test on the call stack: its assertions count
    for that test in `--log-junit`, and so do the lines it covers and the handlers it leaves. It is not joined or
    verified for the test: a failure after its first yield is printed after the summary (the exit code is
    non-zero), a skip after it is lost, an expectation only it meets fails, and a manual-approach test whose only
    assertions it makes is still reported for performing none.
  * This holds when the test found on the call stack is the one whose code is running. A closure of another
    test's object (kept in a static property, say) that starts the coroutine leaves it without a test: its
    assertions are missing from the calling test's `--log-junit` count, and see "Code coverage" for its lines.
  * A manual-approach test that runs a `CoroutineGroup` in the test method itself waits for the members on the
    coroutine _PHPUnit_ runs on. The other tests' coroutines resume during that wait, and _counit_'s handler
    is registered for it as for any other wait. Not when that test has registered an error handler of its own
    first: the members run on its behalf and their errors are that handler's, as in blocking mode, so the other
    tests' diagnostics reach that handler too and are not recorded.
* **An error handler registered before a test** (a bootstrap script, an extension, `auto_prepend_file`,
  `setUpBeforeClass()`). As of 13.2 _PHPUnit_ forwards every error to such a handler and then records it; before
  that, and under `#[WithoutErrorHandler]`, the handler is the only one and _PHPUnit_ records nothing. _counit_
  keeps both behaviors after a test's first yield: the handler in place when the test was prepared receives what
  the test triggers, with the error-reporting level it would see, also when _PHPUnit_ has moved on to another
  class. Residuals:
  * A handler that waits on hooked IO: PHP switches user handlers off process-wide while one runs, so what other
    coroutines trigger during that wait is neither forwarded nor, on 13.2+, counted.
  * Before 13.2, or under `#[WithoutErrorHandler]`, a handler registered for selected error levels is called for
    every level after the test's first yield (from the code, not measured).
  * On Swoole before 6.3 the level a handler observes for an `@`-suppressed error can differ from plain
    _PHPUnit_'s. _PHPUnit_ 13.2.0 to 13.2.3 forward without restoring the level (fixed in 13.2.4).
  * A `#[Retry]` test with more than one attempt keeps the old behavior: the handler is not called after the first
    yield.
* **Code coverage.** Code a test runs after its first yield executes outside the coverage window _PHPUnit_ opened
  for it. _counit_ cuts the collected data wherever it sees a coroutine switch, keeps each stretch for the test
  that ran it, and adds it at the end of the run with that test's own coverage targets and final verdict; while
  _PHPUnit_ itself waits (a join, a class-level hook that sleeps, the end of the run) it keeps its own window
  open. Notes:
  * **The ownership rule.** A stretch of code is credited to one test only when no other test's code can have run
    in it: every other test was suspended where _counit_ can see it or had ended, or Swoole's event loop did not
    turn during the stretch. Otherwise its lines are filtered with the coverage targets of every test that may
    have run them, and no `--strict-coverage` verdict is reached for them. So while tests wait where _counit_
    cannot observe them (hooked IO, `\usleep()`), the aggregate report can show more lines than _PHPUnit_'s, never
    fewer (measured on a suite of six tests on curl, MySQL and Redis with three targets: 10 of 17 lines against
    9), and a true `--strict-coverage` verdict for code run after such a wait is missed; no test is reported for
    code it did not run. One measured exception to "never fewer": a coroutine that belongs to no test (started
    through a closure of another test's object, see "Deprecations, warnings and notices") loses the lines it
    runs after its first yield (3 of 9 lines against 6).
  * **This attribution needs coverage metadata.** It is on when any test of the loaded suite (before `--filter`)
    has a `Covers…`/`Uses…` attribute, or `requireCoverageMetadata` or `--strict-coverage` is set. Without any of
    them all executed lines count, as _PHPUnit_ does for tests without metadata, with one difference: a test that
    skips, goes incomplete or errors only after its first yield still contributes the lines it ran (measured: 6
    of 9 lines against 1). One coverage attribute anywhere in the suite, or `--strict-coverage`, removes it.
  * While a class-level hook waits where _counit_ cannot observe it, the lines tests in flight run are not
    collected.
  * A file target outside `<source>`, which _PHPUnit_ 13.4 ignores with a warning, is not ignored for a test whose
    data is added at the end of the run.
  * Branch and path coverage are collected in one window around the wait at the end of the run and are not
    attributed per test; they were not measured, and neither was Xdebug (all measurements used pcov).
  * Per-test data is exact under the same conditions (observable yields, attribution on) and in a serialized run;
    the lines of a nested `Counit::createAndJoin()` body can be listed under `counit-drain`. Otherwise do not rely
    on `--coverage-xml`'s per-test data, on `--coverage-jsonl`'s `tests.jsonl`, or on the numbers that count
    covering tests (`count`/`hits` in the Clover and Cobertura reports, the HTML report's "covered by" lists).
  * The cost is about 0.1 ms per cut, two cuts per observed yield, only while coverage is collected and
    attribution is on; a test alone in flight is never cut.
  * "This test does not contribute to code coverage" (`--require-coverage-contribution`, _PHPUnit_ 13.2+) is
    decided by _PHPUnit_ from its own window, so every test is joined while the option is active and coverage is
    collected.
