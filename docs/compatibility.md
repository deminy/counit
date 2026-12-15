# Compatibility with PHPUnit

_Part of the [counit](../README.md) documentation._

_Counit_ is designed as a drop-in companion to _PHPUnit_, not a replacement. In short:

* When the Swoole extension is not enabled, unit tests written for _PHPUnit_ and/or _counit_ run in _PHPUnit_ and/or
  _counit_ in exactly the same way, without any changes: every _counit_ API falls back to plain blocking behavior.
* Unit tests written for _counit_ run in _PHPUnit_ without any issue, **with or without** the Swoole extension
  loaded: _counit_'s coroutine behavior activates only inside the coroutine scheduler that the _counit_ runner itself
  starts, which plain _PHPUnit_ never does — a loaded-but-idle Swoole extension changes nothing.

The two matrices below therefore describe the one remaining combination: running tests **under the _counit_ runner
with Swoole enabled** — the fast, concurrent mode this package exists for. This is the 0.x line, so the _Counit
0.x_ column describes the branch you are on; the _Counit 1.x_ column (the current line, for _PHPUnit_
~12.5.24/~13.0, which uses attributes instead of annotations and a different internal architecture) is included for
reference only. The feature notes describe the 0.x line and cover every ⚠️/❌ entry of the _Counit 0.x_ column; a
"(see notes)" in a _Counit 1.x_ cell refers to the feature notes of the 1.x line's document (on the `master`
branch).

The rows are placed by their 1.x verdict, so that both lines share the same tables: on 0.x, a failure or error
after the first yield, an error handler a test registers itself, `forceCoversAnnotation`, `--repeat` and TestDox
output are ⚠️ entries of the compatible table, and `SIGINT` is a ✅ entry of the incompatible one.

Legend: ✅ behaves as under plain _PHPUnit_, apart from the residuals its cell names; ⚠️ works, with documented
differences; ❌ do not rely on it under Swoole. Details for every ⚠️/❌ entry are in [Feature notes](#feature-notes).
In the cells, a test is *joined* when _counit_ waits for its body to finish before handing control back to
_PHPUnit_: the test is then verified natively and gets no concurrency of its own, while the other tests still
overlap with it. A run is *serialized* when every test is joined.

> **Prerequisite: everything below assumes PHPUnit extension `Deminy\Counit\CounitExtension` is registered** in your
> _phpunit.xml_ / _phpunit.xml.dist_ — see [Register the PHPUnit extension](../README.md#register-the-phpunit-extension)
> (on this line the element is `<extension class="…"/>`, not the 1.x `<bootstrap class="…"/>`). The extension is what
> waits for every coroutine to drain before the summary is taken, and it is therefore what makes the reported time, the
> assertion totals, and the late failure/skip/incomplete/risky replays described here hold at all. Without it,
> _PHPUnit_ prints its summary mid-run: the reported time can understate the truth by orders of magnitude, and
> assertion totals are neither correct nor consistent between a full run and the same tests run in isolation. A run
> that creates a coroutine without it registered says so once on STDERR (silenced by
> _COUNIT_SILENCE_TEARDOWN_NOTICE=1_), so the divergence is announced rather than silent. Read the
> ✅ entries below as "✅, with the extension registered".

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

What every ⚠️/❌ entry above means in practice on the 0.x line, the caveats behind some of the ✅ ones, and a few
that hold for every test. Everything here is about _PHPUnit_ 8/9 and their annotations; the _Counit 1.x_ cells
summarize how the current line differs.

The two approaches differ more on this line than on 1.x. In the **automatic approach** the whole `runBare()` —
_setUp()_, the test method, _tearDown()_, mock verification and post-conditions — runs inside the test's coroutine,
so most of _PHPUnit_'s per-test logic sees a finished body with full concurrency kept. In the **manual approach**
`runBare()` is _PHPUnit_'s own and only the callback passed to _Counit::create()_ runs in a coroutine: everything
_PHPUnit_ does after the test method returns happens at the callback's first yield.

### What holds for every row

* **Verdicts reported after a yield.** _PHPUnit_ takes a test as finished when control first comes back to it, so a
  test it has marked as passed can still fail, error, skip, go incomplete or turn out risky. _counit_ waits for
  every test to finish and then hands each such verdict to the run's `TestResult` through its public `addFailure()`
  / `addError()` / `addWarning()` methods: the summary counts, the listings, the exit code, the JUnit report and the
  result cache are those of a blocking run. These late verdicts share a few residuals, stated here once:
  * Their progress characters (`F`/`E`/`W`/`S`/`I`/`R`) trail the progress line instead of being interleaved into
    it.
  * Their entries follow the natively reported ones in each listing section, in the order the tests started. A
    late error is listed in _PHPUnit_'s format (class, message, filtered trace). Their stack traces carry no
    _counit_ frames, like every other trace of a run; in the manual approach under Swoole a trace lacks the line
    of the `Counit::create()`, `Counit::createAndJoin()` or `CoroutineGroup` call -- also for a failure before the
    first yield and in a time-limited run: the callable runs on a coroutine's own call stack.
  * `--stop-on-*` cannot react to them. This never shows: an active `--stop-on-*` option joins every test.
  * TestDox and TeamCity output have recorded the test as passed by then (see below).
  * A failure or error that cannot be handed to _PHPUnit_ is printed in a block after the summary and forces a
    non-zero exit code. A skip or incomplete that cannot be handed over is listed on STDERR and the exit code stays
    as it is, since plain _PHPUnit_ exits 0 for it. Either way, the exit code of _counit_ is the authoritative
    pass/fail signal.
* **_PHPUnit_ warnings** (`addWarning()`, which every deprecated assertion and expectation method calls) are thrown
  as one `PHPUnit\Framework\Warning` at the end of `runBare()`. In the automatic approach the warning of a test
  that yielded is a late verdict and is reported as a warning, exit code unchanged. In the manual approach
  `runBare()` has checked the test's warnings by the callback's first yield, so _counit_ collects a warning added
  after it (`$this->addWarning()`, a deprecated assertion method) when the last of the test's coroutines finishes
  and reports it the same way: the summary counts it and `--fail-on-warning` sees it. (A test that had already
  added a warning before the yield is a warning already and is not reported a second time.)
* **Corrections that read _PHPUnit_ internals.** Several join decisions and the corrections of the JUnit report and
  the result cache reach into _PHPUnit_ internals. Should a future release change them, that feature keeps the
  behavior _PHPUnit_ gives it at the first yield and _counit_ says so once (`counit notice:` on STDERR; silence it
  with _COUNIT_SILENCE_TEARDOWN_NOTICE=1_). The run is never failed for it.
* **Yields _counit_ cannot observe.** Per-test accounting (the JUnit assertion counts, the "did not perform any
  assertions" check) follows each test across the coroutine switches _counit_ sees: `sleep()`/`usleep()` called in
  a namespaced test class, `Counit::sleep()`, and a test's start and end. A test resumed anywhere else — hooked
  network or database IO, a fully-qualified `\sleep()`, a test class in the global namespace — has a tally that
  cannot be trusted: its JUnit count can be too low, and neither the "did not perform any assertions" check nor its
  `@doesNotPerformAssertions` mirror is reported for it. An assertion made right after such a resume is credited to
  no test instead of to whichever test held the counter last, so a test that waits on IO is not blamed for its
  neighbours' assertions; the assertion is then missing from its own test's JUnit count (the run total keeps it).
  One shape still reads one too high: a test that waits while another test asserts between two unobservable yields
  of its own.
* **The assertion total** at the end of a run matches _PHPUnit_'s, with two exceptions: the one described under
  class-level hooks below, and a late skip in a run with TeamCity output (see there). The per-test `assertions`
  attributes of the JUnit report (`--log-junit`, the only _PHPUnit_ 8/9 output with per-test counts) are corrected
  before the report is written, as are its verdict elements, aggregates and durations; a duration is the test's
  measured wall-clock time, approximate under concurrency. A test that runs without a coroutine and waits on the one
  _PHPUnit_ runs on (a fully-qualified `\usleep()` in a test that never calls _Counit::create()_) is undercounted like
  a test with an unobservable yield. Only the report is corrected: inside the run an assertion performed after a yield
  still counts for whichever test _PHPUnit_ has open at that moment, so anything else that reads a per-test count (a
  listener, `getNumAssertions()`) sees the uncorrected number.
* **Code coverage.** Code a test runs after its first yield executes outside that test's coverage window. _counit_
  opens one more window around the wait at the end of the run, so the aggregate report matches a blocking run.
  Per-test *attribution* is wrong by construction: lines collected in that last window are credited to a synthetic
  `counit-drain` id, and lines a coroutine runs while another test's window is open are credited to that test. Do
  not rely on per-test coverage data or on the numbers that count covering tests.
* **`forceCoversAnnotation`** (_PHPUnit_ 9; the setting has no effect on 8.0). The risky check "This test does not
  have a @covers annotation but is expected to have one" runs at the first yield, when the test still looks
  passed. A test without `@covers` that fails, errors, skips or goes incomplete only afterwards is flagged risky as
  well, where blocking mode exempts it, and a yielding test without assertions is listed with both risky messages.
  With `--fail-on-risky` that can fail a run plain _PHPUnit_ passes; annotate such tests (`@covers` or
  `@coversNothing`).
* **TestDox output** is written when each test is first reported. A test whose failure, error, skip, incomplete or
  risky verdict is reported late shows ✔, and the closing summary of non-successful tests lists each such verdict
  under the name of the last test that ran. The summary line, the listings and the exit code are exact.
* **TeamCity output** (`--teamcity`, `--log-teamcity`) carries the messages of a blocking run, but a test is closed by
  `testFinished` at its first yield: a late `testFailed`/`testIgnored` follows the `testSuiteFinished` of its class, a
  late skip gets a second `testStarted`/`testFinished` pair, and each `duration` is the time to the first yield. In
  such a run a late skip also adds its assertion credit to the summary's assertion total.
* **`exit()` in a test.** Swoole turns an `exit()` inside a coroutine into an exception. Plain _PHPUnit_ 8/9 end at
  once with the status given to `exit()` (0 for a message, which is printed) and print no summary. Under
  _counit_ an `exit()` in a test body or in a coroutine the test starts does the same; in the automatic approach,
  whose coroutine runs the whole test, so does one in `setUp()` or `tearDown()`. What differs: the tests that had
  started before the `exit()` have printed their progress markers; in the automatic approach the exiting test's
  `finally` blocks and `tearDown()` run before the process ends, where plain _PHPUnit_ runs neither; and the
  tests in flight are abandoned, so their `finally` blocks and `tearDown()` do not run. In the manual approach
  `setUp()` and `tearDown()` run outside the test's coroutine: an `exit()` there still makes that test error with
  `Swoole\ExitException`, the remaining tests run, and the run exits with code 2. An `exit()` in a class-level
  hook, a data provider or a bootstrap script is not handled either. Swoole 6.3.0 on PHP 8.5 aborts a process
  that ends while a coroutine waits in a curl request, so with Swoole 6.3 or newer _counit_ first cancels its
  coroutines that wait in one. Swoole 5.0, 5.1 and 6.0 built without `--enable-swoole-curl` (the default of a
  PECL build) can crash instead, with exit code 134 or 139, when the process ends while a test waits in a curl
  request. That is a defect of Swoole's own, which a plain Swoole script shows as well: at shutdown the
  request's socket can be freed before its client, and both free the same buffer. Whether it happens depends on
  the objects the run created before, so it comes and goes with unrelated changes to a suite. _counit_ does not
  prevent it; Swoole 4.8 and 6.1 or newer end with the status given.
* **`SIGINT` (Ctrl+C).** _PHPUnit_ 8/9 install no signal handler: the process is killed at once, without a
  summary, with and without _counit_.
* **Invocations that run no tests** (`--version`, `--help`, unknown options, a missing configuration) print what
  plain _PHPUnit_ prints and exit with its code. A missing test file is a fatal error on _PHPUnit_ 8.0, with and
  without _counit_.
* **What the `counit` script reads itself.** _PHPUnit_ 8/9 expose some run-level settings through no public
  accessor, so the script reads them from the command line and from the `<phpunit>` element of the XML
  configuration _PHPUnit_ would load (an explicit `-c`/`--configuration` file or directory first, then
  `phpunit.xml` / `phpunit.xml.dist` in the working directory unless `--no-configuration` is given): the
  `--fail-on-*` family (`failOnRisky`, `failOnWarning`, and on the _PHPUnit_ 9 releases that support them
  `failOnIncomplete` and `failOnSkipped`), from which the script decides the exit code of every run under Swoole,
  and `--stderr` / `stderr="true"`, for the stream of late output. Limits:
  * Only full option names are recognised. An abbreviated long option, which _PHPUnit_'s parser accepts (`--conf`,
    `--stde`, `--fail-on-ri`), is not seen by _counit_'s own exit-code and stream handling.
  * In a run with no configuration at all the extension is not registered, so a late warning cannot be handed to
    _PHPUnit_: it is printed in the block after the summary and the run exits 1 where plain _PHPUnit_ exits 0.
* **Rows marked —** describe features _PHPUnit_ 8/9 do not have: `expectUserDeprecationMessage()` and
  `expectErrorLog()`, sealed test doubles and parameter sets, the error/exception-handler risky checks,
  `--require-coverage-contribution`, `--timeout`, `--retry` and the `#[Repeat]`/`#[Retry]` attributes, the compact
  output, the Open Test Reporting log and the JSON result.
* **Rows marked "not measured"** (an error handler registered before a test, the `--strict-coverage` risky
  check) have not been compared with plain _PHPUnit_ on this line; nothing is claimed for them.
* Cleanup that destroys state **other** tests read (truncating shared tables, flushing caches) is incompatible with
  concurrent execution no matter where it runs — give each test disjoint state (see _Helper::getNewKey()_) or run
  that test class under plain _PHPUnit_.
* **Memory.** Without Swoole _counit_ uses the same memory as _PHPUnit_. With Swoole it keeps a few KB of
  bookkeeping per test until the end of the run, and a test that waits on `sleep()` or IO stays suspended, at
  about 32 KB each (about half of it an output buffer), until the end of the run or the next joined test. A
  run with several thousand such tests in flight at once therefore needs a higher `memory_limit` than PHP's
  default of 128 MB. Measured with trivial tests (_PHPUnit_ 9.6, PHP 7.4, Swoole 4.8, result cache off; the
  same within a few percent on PHP 8.5 with Swoole 6.3): the default is reached at about 3,600 to 4,300 tests
  that wait, at 16,000 to 25,000 tests that never wait, and at 22,000 to 45,000 tests under plain _PHPUnit_.

### Tests that are joined

Where _PHPUnit_ reads something the moment `runBare()` returns to it — in the automatic approach the coroutine's
first yield, in the manual approach the callback's — and _counit_ can tell at that moment that it matters, the test
is *joined*: control returns only when the body has finished, with its real return value or Throwable. A joined
test gets no concurrency of its own; every other test still overlaps with it, including while it waits. No
assertion credit is applied to a joined test, so one that performs no assertions is risky, as under _PHPUnit_.

What is registered only **after** the first yield is invisible at the join decision; each bullet says what happens
then. In the manual approach _counit_ identifies the test by the caller of _Counit::create()_: a call made from a
helper object rather than from the test method itself is not joined.

* **`@depends`** (same-class, cross-class `Class::method`, and the `clone`/`shallowClone` options). When anything
  in the run depends on a test (the reverse dependency graph is built up front from _PHPUnit_'s own metadata), that
  producer is joined: dependents receive its real return value and are skipped when it fails or turns out risky,
  even when that happens only after a yield. Notes:
  * A `@depends` chain runs in its blocking-mode duration; everything else is unaffected.
  * In the manual approach _Counit::create()_ joins by itself when called directly from a test method something
    depends on, so computing into a by-reference variable inside the callback and returning it from the test
    method works. _Counit::createAndJoin()_ returns the callback's value (and rethrows its failure) directly.
  * The whole-class form (`@depends Class::class`) requires _PHPUnit_ >= 9.3; older versions warn that the target
    does not exist, with or without _counit_. A producer with a data provider passes _NULL_ to its dependents —
    under plain _PHPUnit_ too.
  * While _PHPUnit_ waits for a joined test, the other tests keep asserting into its counting window. When the
    joined test made no assertion of its own, _counit_ takes theirs out of the count before _PHPUnit_ reads it and
    adds them back to the run total: a producer without assertions is risky and its dependents are skipped, and one
    annotated `@doesNotPerformAssertions` is not reported, as in blocking mode. This holds for every joined test,
    not only for producers. It is done only when the count is provably foreign: when any test has started a Swoole
    coroutine of its own (`go()`) or used _CoroutineGroup_ since the joined test began, or a coroutine resumed
    where _counit_ cannot observe it, the window is left as it is: a joined test without assertions can then pass
    unflagged, and one annotated `@doesNotPerformAssertions` can be reported for its neighbours' assertions. A
    joined test that does assert keeps the whole window: its verdicts are right, but the number in the message of
    a `@doesNotPerformAssertions` test that asserts can include its neighbours'.
* **_expectException()_ and its friends**, _PHPUnit_ 9's `expectDeprecation()` / `expectNotice()` /
  `expectWarning()` / `expectError()` families included. A test with an expectation registered before its first
  yield is joined in both approaches: _PHPUnit_ keeps waiting with its converting error handler still registered,
  and match, mismatch and never-thrown report as in blocking mode. An expectation registered only after the first
  yield is not seen at the join decision. In the automatic approach that changes nothing: the verification runs
  inside the coroutine, after the body, and the test passes as under plain _PHPUnit_ (for _PHPUnit_ 9's deprecated
  `expectDeprecation()` families, with the _PHPUnit_ warning plain prints, reported as a late warning). In the
  manual approach _counit_ verifies it itself — a thrown Throwable in the coroutine that throws it, a missing one
  when the last of the test's coroutines finishes: match, mismatch and never-thrown are reported as late
  verdicts, with blocking's summary and exit code. Declaring expectations before
  the first sleep/IO call keeps the verification native. One difference on _PHPUnit_ 8.5/9.6: an `expectError()`
  registered that late counts one assertion fewer than natively, and a PHP `\Error` does not satisfy it.
* **_expectOutputString()_ and _expectOutputRegex()_.** Swoole gives every coroutine its own output-buffer stack.
  The automatic approach needs no join: _PHPUnit_'s buffer and its verification live inside the test's coroutine.
  In the manual approach _Counit::create()_ captures the callback's output, joins a test with a registered
  expectation and replays the output into _PHPUnit_'s buffer, so match, mismatch and never-printed report
  natively. Notes:
  * In the manual approach an expectation registered only after the callback's first yield is verified by
    _counit_ when the last of the test's coroutines finishes, and a mismatch is a late failure.
    `setOutputCallback()` is not applied to output verified that way. In a test with several coroutines the
    output is compared in the order they finish, and that of a coroutine that had finished before the expectation
    was registered has been printed already.
  * A joined body that leaves its own `ob_start()` open gets _PHPUnit_'s native "did not close its own output
    buffers" verdict.
* **_assertPostConditions()_ and `@postCondition` methods** (the annotation exists as of _PHPUnit_ 9.1). The
  automatic approach needs no join: the phase follows the finished body inside the coroutine. In the manual
  approach every test of a class that overrides _assertPostConditions()_ (in a parent class too) or has a
  `@postCondition` method is joined, so the phase follows the finished body and is skipped when the body failed. A
  class customizing nothing is not joined; `assertPreConditions()` / `@preCondition` need nothing.
* **Test doubles.** _PHPUnit_ 8/9 verify **and reset** every registered test double when the test method returns.
  The automatic approach needs no join: verification covers the finished body, and a violation after a yield is a
  late failure. In the manual approach a test with **any** registered double — a `createStub()` included — is
  joined at its first yield; a stub's `willReturn()` configuration would otherwise be stripped mid-body. A double
  created only after the callback's first yield is verified by _counit_ when the last of the test's coroutines
  finishes, and an unmet expectation is a late failure. Not covered: a double created in _tearDown()_ is not
  verified, as under _PHPUnit_, and neither is one the callback creates while _tearDown()_ itself waits on a
  sleep/IO call; Prophecy predictions registered after the first yield are not checked. Should _PHPUnit_'s
  mock-object registry become unreadable, the late verification is skipped and _counit_ says so once.
* **`@backupGlobals` and `@backupStaticAttributes`**, the matching configuration, the exclude lists and
  `--strict-global-state`. Global state is process-wide, so the join has a second half: before _PHPUnit_ takes the
  test's snapshot, every test in flight is waited for. The snapshot/restore pair then has the exclusive window
  blocking _PHPUnit_ gets for free. Notes:
  * A suite with no backup requests is unaffected. When the configuration backs up every test
    (`backupGlobals="true"`, `--globals-backup`, or the static-attributes equivalent), the whole run is serialized;
    no notice announces it on this line.
  * `--strict-global-state` flags exactly the tests blocking _PHPUnit_ flags, since both of its comparison
    snapshots bracket the same exclusive window.
  * A process-isolated test needs none of this: its snapshot is taken in the child. Such a test is neither joined
    nor preceded by the wait, and tests in flight when it starts stay in flight.
  * What the tests in flight assert while a backed-up test waits for them is not counted as that test's. For
    what other tests assert while it then runs joined, see the last note under `@depends`.
* **Run-wide options that join every test:** `--stop-on-*` (the seven flags of _PHPUnit_ 8/9) and
  `--enforce-time-limit`. The run is then serialized: _PHPUnit_'s semantics at _PHPUnit_'s speed. Each option says
  so once on STDERR; silence the notices with _COUNIT_SILENCE_TEARDOWN_NOTICE=1_.
* **Time limits in detail** (`--enforce-time-limit` with `--default-time-limit` and the
  `@small`/`@medium`/`@large` annotations).
  _PHPUnit_ 8/9 time a limited test with a `pcntl_alarm()`/`SIGALRM` guard around `runBare()` (package
  _phpunit/php-invoker_), so with every test joined the timer measures the real duration and reports a timeout
  natively: a risky verdict carrying "Execution aborted after N seconds", `--fail-on-risky` honored. Notes:
  * An aborted test that reached no assertion is flagged risky twice, as under plain _PHPUnit_ 8/9: the abort and
    its missing assertions.
  * Enforcement needs the `pcntl` extension in both modes. Without it plain _PHPUnit_ enforces nothing, and
    _counit_ joins nothing: the run keeps its concurrency. On _PHPUnit_ 8 it also needs the package
    _phpunit/php-invoker_ installed, which _PHPUnit_ 8 only suggests.
  * A body that never yields is aborted at its limit, exactly as under plain _PHPUnit_. A hooked sleep or IO call
    is not interrupted by `SIGALRM`: the timeout is thrown when the call returns. A test
    over its limit gets the same verdict as under plain _PHPUnit_, but is only aborted when that call ends
    (measured: 8 s instead of 1 s). At the exact boundary — a `sleep(N)` under an N-second limit — a test can pass
    under _counit_ where blocking mode, itself flaky at the boundary, sometimes aborts it. Choose limits with
    margin.
  * _PHPUnit_ arms and handles the limit with `pcntl_signal()` and `pcntl_alarm()`, which Swoole 6.3.1 and newer
    disable while a coroutine scheduler runs. So in such a run _counit_ runs _PHPUnit_ outside the scheduler and
    gives each test a scheduler of its own (the automatic approach's `runBare()`, and in the manual approach each
    `Counit::create()` and `Counit::createAndJoin()` call), on every Swoole series alike. Class-level hooks, data
    providers and the manual approach's code outside `Counit::create()` then run outside any coroutine: hooked
    calls there block, and a Swoole coroutine API called there ends the process with a fatal error. A hooked
    connection opened inside a test's scheduler and used outside one (a lazily opened static connection queried in
    `tearDownAfterClass()`) ends the process with Swoole's fatal error "API must be called in the coroutine".
    The scheduler ends with the test (in the manual approach, with the `Counit::create()` call or the
    `CoroutineGroup` call): a coroutine (`go()`) or a `Swoole\Timer` the test leaves behind is never resumed, so
    what it would assert or print later is lost; in other runs it goes on while later tests run. A test whose
    coroutines all wait for something that cannot come errors with "The test never finished" instead of hanging
    the run. A limit that runs out while a coroutine the test started itself (`go()`) runs PHP code, or while
    _counit_'s bookkeeping after the test does, makes the test risky as aborted, as in blocking mode, and its
    scheduler ends there: the rest of the test, its `tearDown()` included, does not run.
* **`--repeat`** runs in blocking mode, announced once on STDERR (this notice is not silenced by
  _COUNIT_SILENCE_TEARDOWN_NOTICE_): repeated passes reuse the same test objects,
  which cannot overlap with coroutines. The run is correct, without any speedup.

### Process isolation

Tests using _PHPUnit_'s process isolation (`@runInSeparateProcess`, `@runTestsInSeparateProcesses`,
`--process-isolation`) behave and are counted exactly as under _PHPUnit_, but gain nothing from this package:
_PHPUnit_ runs each in a child process, which is plain non-coroutine PHP. Such a test also holds the entire run for
as long as its child takes, since _PHPUnit_'s wait for the child does not yield. Mixing a few isolated tests into a
suite is fine; running a whole suite under `--process-isolation` defeats the purpose of _counit_.

This holds through the Composer bin proxy too. For an isolated test that preserves global state — the default on
_PHPUnit_ 8/9, so every isolated test without `@preserveGlobalState disabled` — _PHPUnit_ replays the parent's
included files into the child, entry script excepted. The `counit` script registers its own path in _PHPUnit_'s
isolation exclude list under both of its spellings (`$GLOBALS['__PHPUNIT_ISOLATION_EXCLUDE_LIST']` as of _PHPUnit_
9.3, `$GLOBALS['__PHPUNIT_ISOLATION_BLACKLIST']` before), merging with entries registered by others, so that a run
started through `vendor/bin/counit` does not re-execute the whole entry script inside the child — which would start a
run of its own there, recursively. This holds on PHP 7 as on PHP 8: Composer's bin proxy includes the binary
differently there, but _PHPUnit_ sees the same entry. The Composer autoloader and _counit_'s own classes still reach
the child, where everything falls back to plain blocking _PHPUnit_ behavior.

### Hooks

* **_setUp()_, _tearDown()_, `@before`/`@after`, automatic approach.** All of them run inside the test's coroutine,
  so _tearDown()_ observes a finished test body, as under plain _PHPUnit_, also when _setUp()_ aborted. A hook that
  throws or skips after a yield is a late verdict (see above); before a yield it is native.
* **_tearDown()_, manual approach.** _PHPUnit_ is in charge of the lifecycle there, so _tearDown()_ runs at the
  callback's first yield, possibly while the callback is still running. Put order-sensitive cleanup in a
  `try { ... } finally { ... }` block inside the callback instead. A _tearDown()_ that throws there is recorded
  while the body still looks passed, so a body that then fails after its yield counts the test twice (an error and
  a failure), where _PHPUnit_ ignores the _tearDown()_ Throwable of a test whose body already failed.
* **_onNotSuccessfulTest()_** is called once per test with the real Throwable, for a failure, error, skip or
  incomplete. In the automatic approach _PHPUnit_ calls it inside the coroutine. In the manual approach _counit_
  calls it for a verdict reached after the callback's first yield, and what the hook throws becomes the verdict,
  as under _PHPUnit_ 8/9; a hook that returns leaves the test passed. "Once" has two limits: a manual-approach
  test whose method throws by itself after _Counit::create()_ returned, and whose callback then throws after its
  yield, gets two calls (_PHPUnit_'s for the first Throwable, _counit_'s for the second) and both verdicts, where
  blocking mode only reaches the callback's; and a _Counit::create()_ call nested in an automatic-approach test is
  not covered, so its late Throwable is reported without the hook. A Prophecy `PredictionException` reaches the
  hook as it is, where _PHPUnit_ converts it to an `AssertionFailedError` first (not probed).
* **Class-level hooks** — _setUpBeforeClass()_, _tearDownAfterClass()_, `@beforeClass` and `@afterClass` methods —
  run on the coroutine _PHPUnit_ itself runs on, between two tests. Two differences from plain _PHPUnit_ follow, in
  both approaches:
  * _tearDownAfterClass()_ and `@afterClass` methods run as soon as the class's last test has reached its first
    yield, while tests of the class may still be waiting on a sleep/IO call. A fixture these hooks destroy (a
    shared connection, a temporary table) is gone when those tests resume, and they fail where plain _PHPUnit_
    passes them. Release per-test state in _tearDown()_ (automatic approach) or in the callback's `finally` block
    (manual approach), and keep class-level fixtures alive until the run ends.
  * While a class-level hook waits on a sleep/IO call of its own — a connection opened in _setUpBeforeClass()_,
    for instance — tests still in flight keep running. The assertions they perform in that window are missing from
    the run's reported total: _PHPUnit_ has already read the assertion counter for the previous test and resets it
    for the next one. Verdicts and the exit code are unaffected.

### Outcomes and diagnostics

* **_markTestSkipped()_ / _markTestIncomplete()_ after the first yield** is a late verdict (see above) in both
  approaches: the `Skipped:`/`Incomplete:` counts, the listings and the `--fail-on-skipped`/`--fail-on-incomplete`
  exit codes (_PHPUnit_ 9; the options do not exist on 8) are exact, the JUnit report gets the real `<skipped/>`
  element and the result cache records the skip. A skip issued before the first yield is fully native.
* **A failed `assert()` statement after the first yield** (`zend.assertions=1`) is a late failure and counts one
  assertion, as under _PHPUnit_, which converts the `AssertionError` outside `runBare()`. One difference in the
  listing: on _PHPUnit_ releases whose own conversion does not chain the original error (9.0.2 measured), the late
  listing shows it under "Caused by" where blocking mode does not.
* **`@doesNotPerformAssertions` and _expectNotToPerformAssertions()_** (the latter when called in _setUp()_ or at
  the top of the test body) are supported in both approaches. Notes:
  * A test declaring it performs no assertions but performing one only after a sleep/IO yield is flagged risky at
    the end of the run — provided its yields are observable; otherwise it stays silent. Run totals stay exact
    either way, and a *failing* late assertion still fails the run.
  * A test that waits on IO while other tests assert is not reported for their assertions. The price: a test
    that declares none but asserts while another test is inside a wait _counit_ cannot observe is not reported
    either, even when its own yields are observable; _counit_ cannot tell whose assertion it was.
  * A class-level `@doesNotPerformAssertions` is ignored by _PHPUnit_ 8/9 itself, with or without _counit_.
* **The risky check "This test did not perform any assertions".** _PHPUnit_ decides it from the count it reads at
  the first yield, when a still-running body may yet assert; _counit_ therefore credits one assertion up front and
  settles the question itself:
  * A test that finishes before its first yield declines the credit, so _PHPUnit_ reaches the verdict natively, at
    the right moment.
  * A yielding test that performed no assertions is reported at the end of the run, as a late verdict — when
    _counit_ can prove its count (see "Yields _counit_ cannot observe").
  * Tests _PHPUnit_ already flagged itself, tests that declared they perform no assertions and tests that did not
    pass are exempt, mirroring _PHPUnit_ 8/9's own gates. `--dont-report-useless-tests` disables all of it.
  * A manual-approach test that requests no assertion credit and errors or skips only after its first yield is
    flagged by _PHPUnit_ at that yield, where blocking mode exempts it. Pass the credit to _Counit::create()_.
  * A manual-approach test whose _setUp()_ waits on IO is not reported when it performs no assertions: its count
    cannot be proven.
  * For a joined test _PHPUnit_ decides the check itself, from the test's own assertions (see `@depends`).
* **Deprecations, warnings and notices triggered after the first yield.** _PHPUnit_ 8/9 convert them into
  exceptions through an error handler that is registered outside `runBare()` and removed at the first yield. While
  the coroutine _PHPUnit_ runs on is suspended — the only time test coroutines run — _counit_ registers a handler of
  its own that hands every diagnostic to _PHPUnit_'s converting handler: the exact `Error\*` exception is thrown at
  the trigger site and the test is reported as errored at the end of the run, with blocking's summary and exit
  code 2. The run's `convert*ToExceptions` settings and `@`-suppression stay _PHPUnit_'s own; as of
  _PHPUnit_ 9.5.10 no deprecation is converted unless `convertDeprecationsToExceptions` is on. Only the coroutine
  _PHPUnit_ runs on puts that handler on the stack: a coroutine a test starts itself (`go()`) that sleeps through
  _Counit::sleep()_ does not disturb it.
* **An error handler a test registers itself** (`set_error_handler()`) is not kept across a yield, in both
  approaches. _PHPUnit_ 8/9 restore the error handler when `runBare()` returns, which under _counit_ is the test's
  first yield, so a handler registered before that yield is removed there: a later warning is converted by
  _PHPUnit_ and errors the test, and the test's own `restore_error_handler()` then removes another handler. The
  1.x line isolates handlers per coroutine; that mechanism has not been ported. Measured on _PHPUnit_ 9.6.39 and
  8.0.6:
  * A handler registered in the test body and held across a yield: the test errors (exit code 2) where plain
    _PHPUnit_ passes it. A test that triggers a warning meanwhile is not affected, its warning is converted by
    _PHPUnit_ as usual (measured with observable yields in both tests).
  * A handler set in _setUp()_ and restored in _tearDown()_: a warning a test triggers after its first yield
    reaches another test's handler (automatic approach) or no handler at all, unconverted (manual approach), and
    the test fails where plain _PHPUnit_ passes it.
  * A handler registered after the test's last yield and restored before the body ends works as under plain
    _PHPUnit_. Do that, or do not yield while a handler is registered.
  * A handler set with `set_exception_handler()` survived a yield in the probe (in the test body; not measured in
    _setUp()_/_tearDown()_). The error-handler stack had its plain depth at the end of each run.
* **Output without an expectation.** The "test printed unexpected output" check (`--disallow-test-output`) is
  never reported for output a test prints after its first yield. In the automatic approach that output is
  swallowed by the coroutine's buffer; in the manual approach it is printed in one batch when the callback ends,
  on the stream the run prints to (STDERR with `--stderr` or `stderr="true"`, as plain _PHPUnit_'s test output).
