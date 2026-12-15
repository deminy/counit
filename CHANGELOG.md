# Changelog

All notable changes to _counit_ are documented here. Each entry mirrors the corresponding
[GitHub release](https://github.com/deminy/counit/releases); the hashes in parentheses identify the commits that made
each change.

Two release series are maintained in parallel: the **1.x** series (branch `master`) targets PHPUnit ~12.5.24 /
~13.0, while the **0.x** series (branch `0.x`) is the maintenance line for PHPUnit ~8.0 / ~9.0. Tags carry no `v`
prefix.

## 1.1.8 - 2026-12-15

Bug-fix release for the 1.x series: time limits work on Swoole 6.3.1. Supported versions are unchanged (~12.5.24 on
PHP >= 8.3, ~13.0 on PHP >= 8.4.1), and no test needs changing. **Upgrade if you run `--enforce-time-limit` or
`--timeout`**: on Swoole 6.3.1 they enforced nothing.

**Upgrade note.** In a time-limited run only the test bodies run in a coroutine: hooks and data providers run outside
one, and a coroutine or timer a test leaves behind is not resumed.

### Bug fixes

- **Time limits work on Swoole 6.3.1**, which disables the `pcntl` functions PHPUnit times tests with inside a
  coroutine scheduler. A time-limited run also no longer hangs on a coroutine a test leaves behind, or ends with
  "Uncaught TimeoutException" when a limit runs out outside the test body. (de9b93c, 31cfeac, 23e4231)
- **A coroutine that cannot be started fails the test**, instead of the test passing without its body or waiting
  forever. (14e7533)
- **A misused assertion credit is rejected without Swoole too.** (97d5db5)
- **`COUNIT_SILENCE_TEARDOWN_NOTICE=0` no longer silences notices**, nor does an empty value. (0ba2197)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.7...1.1.8

## 1.1.7 - 2026-12-04

Bug-fix release for the 1.x series: closes most of the remaining differences from plain PHPUnit for tests that fail,
skip, print or register expectations after their first yield, and supports Swoole 6.3 and PHPUnit 13.5. Supported
versions are unchanged (~12.5.24 on PHP >= 8.3, ~13.0 on PHP >= 8.4.1), and no test needs changing. **Upgrade if you
run Swoole 6.3 or PHPUnit 13.5**: with 1.1.6, Swoole 6.3 prints a deprecation, warning or notice from a test body a
second time, raw, and PHPUnit 13.5 loses assertions around process-isolated tests.

**Upgrade note.** A run that passed can now fail, where it only passed because counit missed something: mocks and
expectations a test sets up after its first yield are now verified, and a failed `assert()` statement after a yield
is counted. A test that calls `exit()` now ends the run, as under plain PHPUnit.

### Bug fixes

- **Diagnostics are no longer printed twice on Swoole 6.3**, and an `error_reporting()` level set in `setUp()` is no
  longer lost. (4d7626b)
- **PHPUnit 13.5.** Runs with process-isolated tests no longer come out short of assertions, and
  `--show-effective-configuration` no longer ends in a crash report with exit code 255. (a843ba2, bebefaf, 19de859)
- **A test that calls `exit()` ends the run**, with PHPUnit's "Premature end of PHP process" message and exit code.
  Before, the test errored with `Swoole\ExitException` and the run went on. (db4a03b, 783ae17)
- **Time limits and Ctrl+C take effect while a test waits.** `--timeout`, `--enforce-time-limit` and `SIGINT` now
  abort a test at the sleep or IO call it waits in, and a second `SIGINT` ends the run at once. Needs `ext-pcntl`
  and Swoole 6.1 or newer. (b349b5b, dd4ae65)
- **Mocks and expectations set up after the first yield are verified.** A mock created or configured after a yield
  was never verified, and an exception, output, deprecation or error-log expectation registered there was ignored or
  failed the test. (cf582bc, 43615d1, 260ca93, 0c2d760)
- **`#[Repeat]`, `#[Retry]` and `onNotSuccessfulTest()` work for a test that fails after its first yield.** (f485315,
  c6be6b5, 6dae728)
- **`Counit::defer()` cleanups run in blocking mode and inside `Counit::createAndJoin()`**, after the body and before
  `tearDown()`. (fbc83e3)
- **Assertion counts and "no assertions" risky checks are decided per test.** A failed `assert()` after a yield is
  counted, a test is no longer charged with a neighbour's assertions or reported for performing none when it asserts
  after a wait, and a process-isolated test with a backup attribute no longer loses other tests' assertions.
  (a614a53, 2b63005, f04e288, 7adfe70, ce816c1)
- **Error and exception handlers a test registers stay its own**: they no longer leak into other tests or earn a
  false "did not remove its own handlers" risky verdict. (edbdae5, 69eb01b, 4a6c323)
- **Diagnostics reach the right test** when `Counit::create()` or `CoroutineGroup` is given a static closure, a
  first-class callable or an invokable object, and when a test starts a coroutine of its own with `go()`. (fd25ca4,
  4ab6196, c74505c)
- **Code coverage after the first yield belongs to the test that ran it**, so `#[CoversClass]` filtering,
  `--strict-coverage` and `--require-coverage-contribution` judge the right test. (cee6cff, 45b1c61, 2825fa3,
  8bb38c8)
- **Reports and output show late results.** TestDox, the Open Test Reporting log and the JUnit report reflect what
  happened after a test's first yield, and late output honors `--stderr` and `--no-output`. (7adfe70, 85367c2,
  3a57773, 51e1915, 6e30a71)
- **Invocations that run no tests end as under PHPUnit**, instead of with "An error occurred inside PHPUnit" and exit
  code 255. (e3c9fdd, 93bccd4)
- **No abort on Swoole 6.3 when the run ends while a test waits in a curl request** (exit code 134 on PHP 8.5).
  (f86ea69)

### Changes

- **Late verdicts are listed in the order the tests started**, and the progress line matches a blocking run.
  (15d18ad, 1a76767, af576bb)
- **counit's own frames are left out of stack traces.** (d1d3838)
- **Swoole 5.1 and newer is supported** (6.0 and newer with PHPUnit 13); series older than 6.1 are optionally
  supported: a fix that cannot be made to work there may ship for Swoole 6.1 and newer only. (3220fd1, 470bed2,
  0dd3ac3, 1f1c454)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.6...1.1.7

## 1.1.6 - 2026-11-09

Bug-fix release for the 1.x series: follows PHPUnit's changed after-test hook rules (12.5.43 / 13.4.6) and prepares
for PHPUnit 13.5. Supported versions are unchanged (~12.5.24 on PHP >= 8.3, ~13.0 on PHP >= 8.4.1), and no test
needs changing. **Upgrade if your lock file resolves PHPUnit 12.5.43 / 13.4.6 or later**: with 1.1.5, a skip or
`markTestIncomplete()` in `tearDown()` / `#[After]` failed the test under Swoole, where PHPUnit now skips it.

### Bug fixes

- **After-test hook outcomes match PHPUnit's current rules**, whichever rules the installed version applies
  (12.5.40 / 13.4.3 and 12.5.43 / 13.4.6). (3e90fbe, 3eccbab)
- **A test body that never yields leaves its after-test hooks to PHPUnit.** Before, an expected exception could hide
  a `tearDown()` failure, and a joined test ran `tearDown()` twice. (3eccbab)
- **`--timeout` (PHPUnit 13.4+) works under Swoole.** While it is set, the run is serialized. (469a28a)
- **Exceptions registered with `registerFailureType()` are reported as failures after a yield**, not errors.
  (5b379a1)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.5...1.1.6

## 1.1.5 - 2026-10-06

Bug-fix release for the 1.x series: restores compatibility with PHPUnit 13.4 and prepares for PHPUnit 13.5. Supported
versions are unchanged (~12.5.24 on PHP >= 8.3, ~13.0 on PHP >= 8.4.1), and no test needs changing. **Upgrade if your
lock file resolves PHPUnit 13.4.0 or later**: with 1.1.4, every problem below went unnoticed, as runs still exited 0.

### Bug fixes

- **PHPUnit 13.4 compatibility.** With 1.1.4, Swoole runs silently fell back to blocking mode, `tearDown()` /
  `#[After]` and post-condition hooks ran while the test body was still running, and mock expectations were checked
  too early. All three work again. (dcec655)
- **JUnit report and test-run history on PHPUnit 13.5**: failures after a yield are no longer left out of the JUnit
  report, and assertions are counted correctly. (210e913)

### Changes

- **No more silent fallbacks.** When a PHPUnit internal counit depends on changes, the affected feature still falls
  back, but now says so in a one-line `counit notice:` on STDERR; `COUNIT_SILENCE_TEARDOWN_NOTICE=1` silences it.
  (210e913)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.4...1.1.5

## 1.1.4 - 2026-08-30

Feature release for the 1.x series: adds `CoroutineGroup` for testing coroutine-native code directly. Supported
versions are unchanged (~12.5.24 on PHP >= 8.3, ~13.0 on PHP >= 8.4.1), and no existing test or consumer project
needs changing.

### Added

- **`Deminy\Counit\CoroutineGroup`, a nesting-safe substitute for `Swoole\Coroutine\Scheduler`**, for tests that
  manage their own coroutines. `run(...$callables)` works under plain PHPUnit and counit, with or without Swoole;
  `runWithTimeout(float $seconds, ...$callables)` adds a bounded wait. See
  [`docs/coroutine-native-testing.md`](docs/coroutine-native-testing.md). (de8cd89, 81ddb96, 7717428, e78cd02,
  c218692, 772cb20)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.3...1.1.4

## 1.1.3 - 2026-08-29

Documentation release for the 1.x series. Supported versions are unchanged (~12.5.24 on PHP >= 8.3, ~13.0 on
PHP >= 8.4.1), and no test or consumer project needs changing.

### Changes

- **`TestCase` and `CounitExtension` are no longer marked `@internal`**, so PHPStan >= 2.1.13 and PhpStorm no longer
  report test suites that extend `Deminy\Counit\TestCase`. (60598f4)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.2...1.1.3

## 1.1.2 - 2026-08-28

Bug-fix release for the 1.x series. Supported versions are unchanged (~12.5.24 on PHP >= 8.3, ~13.0 on
PHP >= 8.4.1), and no test or consumer project needs changing.

### Bug fixes

- **Process-isolated tests no longer break when counit runs through its Composer bin proxy** (`vendor/bin/counit`).
  The child process re-executed counit's binary, and every such test errored with "Test was run in child process and
  ended unexpectedly". (ad211fc)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.1...1.1.2

## 1.1.1 - 2026-08-27

Diagnostics release for the 1.x series. The supported PHPUnit and PHP versions are unchanged (~12.5.24 on
PHP >= 8.3, ~13.0 on PHP >= 8.4.1), and no test needs changing.

**Upgrade note.** A run whose `phpunit.xml` does not register `CounitExtension` now prints one notice line on
STDERR. Exit codes are untouched, and `COUNIT_SILENCE_TEARDOWN_NOTICE=1` silences it.

### Added

- **A missing `CounitExtension` registration is announced.** Without the extension, a Swoole run reports wrong times
  and assertion totals while exiting 0; the notice names the
  `<extensions><bootstrap class="Deminy\Counit\CounitExtension"/></extensions>` element that fixes it. (bdf94f9)

### Changes

- **The README documents `CounitExtension` as required and installs with `^1.1`**; the old `~1.0.0` constraint
  pinned new installs to the previous line. (8fd6b81, 054cd4c)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.0...1.1.1

## 1.1.0 - 2026-08-27

A compatibility release: where a counit run used to diverge from a plain PHPUnit run, it now matches. Supported
versions are unchanged (~12.5.24 on PHP >= 8.3, ~13.0 on PHP >= 8.4.1) and no test needs changing. Feature-by-feature
detail lives in [`docs/compatibility.md`](docs/compatibility.md).

**Upgrade note.** Checks that used to stay silent under Swoole now report, so a suite that passed under 1.0.x may
legitimately fail under 1.1.0: a deprecation, warning, notice or skip after a test's first yield, and the "did not
perform any assertions" risky check, are all counted now, `--fail-on-*` included. `--enforce-time-limit`, the
global-state backup settings and the `--stop-on-*` family serialize the run in exchange for exact semantics.

### Added

- **Verdicts reached after a test's first yield are PHPUnit's own again**: failures, errors, skips, incompletes,
  risky verdicts and converted diagnostics show up in summaries, listings, exit codes and the JUnit report as in a
  blocking run. A post-yield `E_USER_ERROR` no longer kills the run. (6bf1ab5, 9cc1a3b, 88da440, 7fad7af, c78b4ad)
- **Expectations and test doubles work after a yield**: `expectException()` and friends,
  `expectOutputString()`/`expectOutputRegex()`, and mock `->expects(...)` verification, which used to silently pass
  a violated `never()`. (01f853c, 33c98b8, a1b0cb8)
- **The test lifecycle observes a finished body**: `tearDown()`/`#[After]` and post-condition hooks run after the
  body, and `tearDownCoroutine()` / `Counit::defer()` offer cleanup after it. (8caa214, 274dee1, 1db358c)
- **`#[Depends]` and its variants have exact semantics**, even after a yield. (1a64cb1, 94cd806, f5cbf24)
- **Runner options behave as documented**: `--enforce-time-limit`, the global-state backup attributes, the
  `--stop-on-*` family, `--repeat`/`--retry`, and invocations that run no tests. (c0acef9, ba76648, 889d637,
  49f32b9)
- **Reporting is accurate**: code coverage, the result cache and the JUnit report no longer lose what happens after
  a yield. (75b7c8e, 9f22e8b, d8d7ab1)

### Bug fixes

- **`--log-junit` combined with a post-yield skip killed the run** (exit code 255, zero-byte report). (e459567)
- **Only one failing repetition was reported under `--repeat`.** (4f3a90f, 4902866)
- **Assertions counted on the test object after its first yield were lost** from the run's total. (eb4b3f5)

### Changes

- **The two approaches are renamed** from "global" and "case by case" to **automatic** and **manual**. No PHP API
  changed. (9397f6d)

**Full changelog**: https://github.com/deminy/counit/compare/1.0.2...1.1.0

## 1.0.2 - 2026-07-27

Bug-fix release for the 1.0.x series. The supported PHPUnit and PHP versions are unchanged (~12.5.24 on PHP >= 8.3,
~13.0 on PHP >= 8.4.1).

### Bug fixes

- **Process-isolated tests no longer lose other tests' assertions.** The run still exited 0 but reported fewer
  assertions than a blocking run; an isolated test now blocks the run while its child process runs. (339f610)

**Full changelog**: https://github.com/deminy/counit/compare/1.0.1...1.0.2

## 1.0.1 - 2026-07-22

### Changes

- **Support PHPUnit ~12.5.24 on PHP >= 8.3**, alongside PHPUnit ~13.0 on PHP >= 8.4.1. Earlier PHPUnit 12 releases
  remain unsupported: they lack the `TestCase::invokeTestMethod()` hook counit relies on. (ddcbbbe)

**Full changelog**: https://github.com/deminy/counit/compare/1.0.0...1.0.1

## 1.0.0 - 2026-07-22

Major release: counit now targets **PHPUnit ~13.0** on **PHP >= 8.4.1**.

### Breaking changes

- **Requires PHP >= 8.4.1 and `phpunit/phpunit` ~13.0** (previously PHP >= 7.2 with PHPUnit ~8.0 || ~9.0). For older
  PHPUnit versions, stay on the [0.2.x release series](https://github.com/deminy/counit/releases/tag/0.2.2).
  `CounitExtension` is now registered with `<bootstrap class="..."/>` in `phpunit.xml`. (706f8e4)

### Bug fixes

- **A failure after a sleep or IO yield fails the run.** It was silently swallowed in the global style and crashed
  the process in the case-by-case style; it is now reported at the end of the run with exit code 1. (178a60d)
- **`expectException()` no longer crashes the process under the global style.** (eb4e725)

### Improvements

- **Exact assertion totals under Swoole**: the summary reports what a blocking PHPUnit run would, with no
  risky-test noise. (27c5e47)

**Full changelog**: https://github.com/deminy/counit/compare/0.2.1...1.0.0

## 0.3.7 - 2026-12-15

Bug-fix release for the PHPUnit 8/9 maintenance series, mirroring 1.1.8. Supported versions are unchanged
(PHPUnit ~8.0 / ~9.0 on PHP >= 7.2), and no test needs changing. **Upgrade if you run `--enforce-time-limit`.**

**Upgrade note.** In a time-limited run, class-level hooks, data providers and the manual approach's code outside
`Counit::create()` run outside any coroutine, and a coroutine or timer a test leaves behind is not resumed.

### Bug fixes

- **`--enforce-time-limit` works on Swoole 6.3.1**, as in 1.1.8. (14af18e, eab92bd, 377e312)
- **A coroutine that cannot be started fails the test**, as in 1.1.8. (1a5d76f)
- **A misused assertion credit is rejected without Swoole too**, as in 1.1.8. (2914a14)
- **`COUNIT_SILENCE_TEARDOWN_NOTICE=0` no longer silences notices**, as in 1.1.8. (62dc0b0)

**Full changelog**: https://github.com/deminy/counit/compare/0.3.6...0.3.7

## 0.3.6 - 2026-12-04

Bug-fix release for the PHPUnit 8/9 maintenance series: results that only become known after a test's first yield
now match plain PHPUnit more closely, mostly in the manual approach, and Swoole 6.3 is supported. Several fixes are
ports from 1.1.7. Supported versions are unchanged (PHPUnit ~8.0 / ~9.0 on PHP >= 7.2), and no test needs changing.
**Upgrade if you run Swoole 6.3 or use the manual approach** (`Counit::create()`).

**Upgrade note.** A run that passed can now fail, where it only passed because counit missed something: an
expectation or a mock a manual-approach test registers after its first yield is now verified, and a failed
`assert()` statement after a yield is a failure. A test that calls `exit()` now ends the run, as under plain PHPUnit.

### Bug fixes

- **`error_reporting()` levels survive on Swoole 6.3**, as in 1.1.7. (3b4a254)
- **A test that calls `exit()` ends the run** with the status given, as plain PHPUnit 8/9 do. Before, the test
  errored with `Swoole\ExitException` and the run went on. (ffe6598)
- **Manual approach: what a test registers after its first yield is verified**: an exception expectation, a mock or
  an output expectation registered there was ignored. (504c635, eee1fdc, 3878cac)
- **Manual approach: `onNotSuccessfulTest()` is called for a verdict reached after the first yield**, as in 1.1.7.
  (c192780)
- **A failed `assert()` statement after a yield is a failure**, not an error, and is counted. (b470203)
- **A late PHPUnit warning is a warning**, not an error with exit code 2. (5616fb0)
- **"No assertions" risky checks no longer blame a test for its neighbours' assertions**, and a process-isolated
  test with a backup annotation no longer loses other tests' assertions. (0515d23, d84b410, 11edfef)
- **Notices after a yield are reported when a test starts a coroutine of its own** with `go()`, as in 1.1.7.
  (421ad07)
- **Late output and the `--fail-on-*` exit code follow the configuration in use**, including `--stderr` and a
  configuration given as a directory. (9d037a1)

### Changes

- **Late verdicts are listed in the order the tests started**, a late error in PHPUnit's own format, and counit's
  own frames are left out of stack traces, as in 1.1.7. (f7152ae, a00e84e)
- **Swoole 4.8 and newer is supported**, as in 1.1.7; series older than 6.1 (4.8, 5.0, 5.1 and 6.0) are optionally
  supported. (e56d2a9, 1a78dd8)

**Full changelog**: https://github.com/deminy/counit/compare/0.3.5...0.3.6

## 0.3.5 - 2026-11-09

Bug-fix release for the PHPUnit 8/9 maintenance series. Supported versions are unchanged (PHPUnit ~8.0 / ~9.0 on
PHP >= 7.2), and no test needs changing. **Upgrade if you run PHP 7.2 or PHP 8.5.**

### Bug fixes

- **counit with Swoole works on PHP 7.2 again.** Every release since 0.3.0 died on the first test with "Call to
  undefined function Deminy\Counit\hrtime()". (600d026)
- **Manual-approach mock verification on PHP 8.5.** A deprecation leaked into the first manual-approach test's
  output or, with `convertDeprecationsToExceptions`, disabled mock verification. (600d026)

### Changes

- **No more silent fallbacks**, as in 1.1.5. (4b38495, 2126b78)

**Full changelog**: https://github.com/deminy/counit/compare/0.3.4...0.3.5

## 0.3.4 - 2026-08-30

Feature release for the PHPUnit 8/9 maintenance series, mirroring 1.1.4. Supported versions are unchanged
(PHPUnit ~8.0 / ~9.0 on PHP >= 7.2), and no existing test or consumer project needs changing.

### Added

- **`Deminy\Counit\CoroutineGroup`**, as in 1.1.4. (fcbfd44, 32de793)

**Full changelog**: https://github.com/deminy/counit/compare/0.3.3...0.3.4

## 0.3.3 - 2026-08-29

Documentation release for the PHPUnit 8/9 maintenance series, mirroring 1.1.3. Supported versions are unchanged
(PHPUnit ~8.0 / ~9.0 on PHP >= 7.2), and no test or consumer project needs changing.

### Changes

- **`TestCase` and `CounitExtension` are no longer marked `@internal`**, as in 1.1.3. (f4e340b)

**Full changelog**: https://github.com/deminy/counit/compare/0.3.2...0.3.3

## 0.3.2 - 2026-08-28

Bug-fix release for the PHPUnit 8/9 maintenance series, mirroring 1.1.2. Supported versions are unchanged
(PHPUnit ~8.0 / ~9.0 on PHP >= 7.2), and no test or consumer project needs changing.

### Bug fixes

- **Any process-isolated test hung the run when counit ran through its Composer bin proxy** (`vendor/bin/counit`),
  spawning child processes until killed. Same cause as in 1.1.2. (9c34927, 76b5fb2)

**Full changelog**: https://github.com/deminy/counit/compare/0.3.1...0.3.2

## 0.3.1 - 2026-08-27

Diagnostics release for the PHPUnit 8/9 maintenance series, mirroring 1.1.1. Supported versions are unchanged
(PHPUnit ~8.0 / ~9.0 on PHP >= 7.2), and no test needs changing.

**Upgrade note.** A run whose `phpunit.xml` does not register `CounitExtension` now prints one notice line on
STDERR. Exit codes are untouched, and `COUNIT_SILENCE_TEARDOWN_NOTICE=1` silences it.

### Added

- **A missing `CounitExtension` registration is announced**, as in 1.1.1; on this line the element is
  `<extensions><extension class="Deminy\Counit\CounitExtension"/></extensions>`. (d2742ec)

### Changes

- **The README documents `CounitExtension` as required and installs with `^0.3`**; the old `~0.2.0` constraint
  pinned new installs to the previous line. (9e01e12, 8243c5c)

**Full changelog**: https://github.com/deminy/counit/compare/0.3.0...0.3.1

## 0.3.0 - 2026-08-27

Feature release for the PHPUnit 8/9 maintenance series, bringing it in step with the 1.x line. Supported versions are
unchanged (PHPUnit ~8.0 / ~9.0 on PHP >= 7.2) and no test needs changing;
[`docs/compatibility.md`](docs/compatibility.md) has the feature-by-feature detail.

**Upgrade note.** Checks that used to stay silent under Swoole now report, so a suite that passed under 0.2.3 may
legitimately fail under 0.3.0: a deprecation, warning or notice after a test's first yield used to pass silently, and
post-yield failures, skips and risky verdicts are now reported instead of swallowed. `--enforce-time-limit`, the
`@backupGlobals` family and the `--stop-on-*` options serialize the run in exchange for exact semantics.

### Added

- **Verdicts reached after a test's first yield are recorded again**, so summaries, listings, exit codes and the
  JUnit report match a blocking run. (2f7e05f, 0a82d37, 1948bf5, ad8a249)
- **Expectations and test doubles work after a yield**: `expectException()` and friends, output expectations, and
  mock `->expects(...)` verification. (7bfa59f, 0b73966, 588d1a4)
- **`@depends` (all forms) has exact semantics.** (82b1bcc)
- **Runner options behave as documented**: `--enforce-time-limit`, `@backupGlobals` / `@backupStaticAttributes`,
  `@postCondition`, the `--stop-on-*` family, `--fail-on-*`, and invocations that run no tests. (d4f1a55, 004ef0b,
  5a4e8c3, 91f679b, 37d0b66, 634aa79)
- **Reporting is accurate**: code coverage, the result cache and the JUnit report no longer lose what happens after
  a yield. (6633661, 558b854, d47d7cc)
- **`@doesNotPerformAssertions` and `expectNotToPerformAssertions()`** are supported in both approaches. (4c73a4c)

### Bug fixes

- **A failing run could exit 0.** (99a24a2)
- **Every failing run exited 255 on PHPUnit 8.0.** (e6634ac)
- **Assertions counted on the test object after its first yield were lost** from the run's total. (b6f837f)
- **A late skip or `--repeat` could hang or corrupt shared test objects**; `--repeat` now runs in blocking mode.
  (ea54baa)

### Changes

- **The two approaches are renamed** to **automatic** and **manual**, as in 1.1.0. No PHP API changed. (e249a43)

**Full changelog**: https://github.com/deminy/counit/compare/0.2.3...0.3.0

## 0.2.3 - 2026-07-27

Maintenance release for the PHPUnit 8/9 series.

### Bug fixes

- **A test that runs in a separate process no longer hangs the run** under counit with Swoole. (2fa66b3)

### Improvements

- **Exact assertion totals under Swoole**: the summary reports what a blocking PHPUnit run would, and the global
  style no longer reports 0 assertions and flags every asserting test as risky. (798aa61, 70e7ce4)

**Full changelog**: https://github.com/deminy/counit/compare/0.2.2...0.2.3

## 0.2.2 - 2026-07-22

Maintenance release for the PHPUnit 8/9 series.

### Bug fixes

- **A failure after a sleep or IO yield fails the run** instead of crashing it (exit 255, no summary); it is reported
  at the end of the run with exit code 1. (10cd644)
- **`TestCase::tearDownAfterClass()` no longer calls `parent::setUpBeforeClass()`.** (58fe360)

### Improvements

- **Stable assertion totals in the case-by-case style**: STDIO and file operations are no longer hooked by Swoole.
  (910ed95)

**Full changelog**: https://github.com/deminy/counit/compare/0.2.1...0.2.2

## 0.2.1 - 2024-01-12

Maintenance release for PHPUnit 8 and 9 on PHP >= 7.2, with no backward-incompatible changes.

**Full changelog**: https://github.com/deminy/counit/compare/0.2.0...0.2.1

## 0.2.0 - 2021-09-29

### Changes

- Support two test case styles: the [_global_](https://github.com/deminy/counit/tree/0.2.0#the-global-style-recommended) style and the [_case-by-case_](https://github.com/deminy/counit/tree/0.2.0#the-case-by-case-style) style.

**Full changelog**: https://github.com/deminy/counit/compare/0.1.1...0.2.0

## 0.1.1 - 2021-09-23

### Changes

- Mark package _phpunit/phpunit_ as required explicitly.
- Fix the time reported by PHPUnit.

**Full changelog**: https://github.com/deminy/counit/compare/0.1.0...0.1.1

## 0.1.0 - 2021-09-22

First release.

**Full changelog**: https://github.com/deminy/counit/releases/tag/0.1.0
