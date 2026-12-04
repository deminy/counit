---
name: compatibility-review
description: >
  Use for a full review of counit's PHPUnit compatibility, row by row through `docs/compatibility.md`,
  e.g. "run the compatibility review", "review every item of the compatibility matrix", "check counit against the
  latest PHPUnit". The session that runs it leads a team of up to ten teammates: row reviewers look for a better
  implementation of each compatible feature and for a way to make each incompatible one compatible, and make
  those changes; an upstream scout checks what PHPUnit added, removed or deprecated and what that needs from
  counit; a pool of reviewers checks every change the others make, in parallel, and one integrator applies the
  accepted ones and resolves conflicts. It updates `docs/compatibility.md` with the findings and makes it clearer
  and more concise. It leaves the result uncommitted in the working tree, with a report under
  `temp/researches/`. It does not commit, push, tag or release unless the request says so. This is a long,
  token-heavy run (several teammates, many Docker test runs) that occupies the session; it is for maintainers.
---

You lead a review of counit's compatibility with PHPUnit. You coordinate a team; you do not do the row reviews
yourself. Your own work is the inventory, the briefs, keeping the teammates out of each other's way, deciding what
follows from their findings, and the final report.

Read `CLAUDE.md` at the repository root in full before anything else, and have every teammate do the same. It
defines the two branches, the dual-mode constraint (every change must behave correctly with and without Swoole),
the three remedies (join, late reporting, correction), the rules for relying on PHPUnit internals, how to run the
suites, and the rule that the matrix tables of `docs/compatibility.md` are identical on both branches. Nothing in
this file overrides it.

# Ground rules

- **Work on the branch that is checked out** (`git branch --show-current`): `master` (1.x, PHPUnit ~12.5.24 ||
  ~13.0) or `0.x` (0.3.x, PHPUnit ~8.0 || ~9.0). Never switch branches, create branches or create git worktrees
  during the run; the other branch is handled as patches (Phase 5).
- **Do not commit, push, tag or release** unless the request explicitly asks for it. The result is an
  uncommitted working tree plus a report.
- **You are the team lead, and every teammate is spawned by you.** This skill runs in the session's main
  conversation, so you are `team-lead`: the teammates' reports reach you directly, and you answer them directly.
  Do not hand the lead's role to a subagent: its teammates would be nested, their reports would reach this
  session and not their lead, and every one would need forwarding. If you find yourself running this as a
  subagent, stop and tell the caller to invoke the skill in the main conversation.
- **Teammates do not spawn teammates.** A teammate that needs help, or finds work outside its brief, tells you;
  you spawn the fresh teammate.
- **Teammates run on the current model.** Spawn every teammate without a model override, so it inherits yours.
- **Every spawn prompt and every follow-up message to a teammate must end with this line, verbatim:**

  > When finished, deliver your complete report by calling `SendMessage` with `to: "team-lead"` — do NOT rely on your final plain-text message.

  A teammate's final plain-text message reaches nobody. If a report goes missing, recover it from the teammate's
  transcript before re-running its work.
- **"No change" is a valid result.** Most rows have been reworked several times already, and each class's docblock
  records the alternatives that were rejected and why. A row reviewer that confirms the current implementation and
  explains why nothing better exists has done its job. A change needs evidence (see "What counts as better").
- A brief is all a teammate knows. Give it: its rows (quoted from the document), the files to start from, what is
  already known or was rejected, where to work, how to verify, what to deliver, and the delivery line above.
- **Reports travel as messages.** A teammate cannot write report files; it puts its whole report in the delivery
  message and does not try to write one. You save each report to `temp/compat-review/<name>/report.md` when it
  arrives, and answer with your review points while the teammate still has its context.

# Keeping the run short

In the first run of this review every author had delivered after ninety minutes, and the run then waited more
than as long again for one reviewer working through eight patch sets one after another, at about half an hour
each. The rules below come from that run:

- **Nothing waits in a queue behind one teammate.** Review is done by a pool, in parallel (Phase 4); the integrator
  only applies what was reviewed. A follow-up goes to a fresh teammate at once, not to the queue of a busy one.
- **Up to ten teammates run at a time.** The tests sleep more than they compute, so the limit is memory, not CPU:
  check `docker info` and stay near one running container per teammate (about 0.5 GB each).
- **Prepare shared tooling once** (Phase 0). Teammates do not write their own comparison scripts, build their own
  images or install their own copies of each PHPUnit release.
- **No duplicate fixes.** Before fixing anything outside its own rows, or any gap that has no row, a teammate
  sends you one line and waits for your go-ahead; you keep the claims in `temp/compat-review/claims.md`.
- **Authors verify what the reviewer would otherwise find**: the floor releases, both approaches, both modes
  (Phase 2, step 5). A defect found in review costs a round trip.
- **Authors do not edit shared text.** `docs/compatibility.md`, `CLAUDE.md`, `CHANGELOG.md` and the pinned
  compatibility total (`OK (N tests, M assertions)`) are written once, at the end, from the authors' proposals.
  Patches that all touch the same table rows are merged by hand, one at a time.
- **Scope can be narrowed by the request**: one group of rows, the upstream scout alone, or verification of the
  claims without changes. Do only what was asked.

# Where teammates work

Teammates must never edit the main working tree, and must not run tests through the shared Compose containers'
mount of it while others are working: parallel edits and runs there corrupt each other's results.

Each teammate gets a private copy under `temp/` (git-excluded), named after it:

```bash
NAME=rows-hooks            # the teammate's name
rsync -a --delete --exclude .git --exclude temp --exclude .phplint.cache ./ "temp/compat-review/$NAME/work/"
rsync -a --delete "temp/compat-review/$NAME/work/" "temp/compat-review/$NAME/base/"   # pristine, for the diff
```

The copy includes `vendor/`, so it tests the PHPUnit release installed in the main tree. Tests run in one-off
containers on the images the Compose stack has built, attached to its network (needed for the `automatic` and
`manual` suites, which use MySQL, Redis and the web container):

```bash
docker run --rm --network counit_default -v "$(pwd)/temp/compat-review/$NAME/work:/var/www" -w /var/www \
  counit-swoole ./counit --testsuite compatibility      # counit + Swoole
docker run --rm --network counit_default -v "$(pwd)/temp/compat-review/$NAME/work:/var/www" -w /var/www \
  counit-php ./vendor/bin/phpunit --testsuite compatibility   # plain PHPUnit, no Swoole
```

Other PHPUnit releases, other Swoole series and the comparison scripts come from the shared kit (Phase 0), mounted
read-only; a teammate does not install or build its own.

A teammate delivers its change as a patch plus a report, one patch per independent change:

```bash
cd temp/compat-review/$NAME && diff -ruN --exclude vendor --exclude composer.lock base work > change.patch
```

Only the integrator (Phase 4) applies patches to the main working tree.

Timing-sensitive tests (time limits, `--timeout`, sleep-based ordering) can fail when several teammates load the
machine at once. A teammate re-runs such a failure on a quiet machine before reporting it, and the final
verification runs after every other teammate has gone idle.

# Phase 0 — Baseline and shared kit

Spawn one teammate, `kit`, as your first action, and run the baseline yourself while it works. The first wave
starts as soon as the baseline is green; the kit's parts are announced to the team as they become ready.

The kit lives in `temp/compat-review/kit/` and is reused if a previous run left it (check versions, do not rebuild):

- `vendor-<release>/`: one installed `vendor/` per PHPUnit release the branch's CI tests (newest and floor of each
  line, see `CLAUDE.md`), plus the development branch of the next minor release on `master`. A teammate tests a
  release by mounting it over its copy's `vendor/` (`-v kit/vendor-12.5.24:/var/www/vendor:ro`).
- Images, one per PHP version the releases need, with and without Swoole, each with bash, `pcntl` and `pcov`; one
  per further Swoole series. Record `php -v` and `php --ri swoole` of each in `kit/images.txt`: a release candidate
  of Swoole is not the series' stable release.
- `cmp.sh <copy> <phpunit arguments>`: plain PHPUnit without Swoole against counit + Swoole, printing both summary
  lines and exit codes, and a diff of the listings.
- `steps.sh <copy> [--release <release>] [--mode swoole|plain] [--step <regex>]`: the steps of the copy's own
  `.github/workflows/compatibility_tests.yml`, extracted from the YAML and run as GitHub runs them.
- `verify.sh <copy>`: the three suites in both modes with their exact summary lines, every workflow step, the
  notice check, PHPStan and php-cs-fixer; `--matrix` repeats suites and steps on every `vendor-<release>/`, the
  releases in parallel.

Baseline:

1. `git status --short` must be empty apart from files the request told you to expect; otherwise stop and ask.
2. Bring the stack up (`docker compose up -d --build`, then `composer install -n` in the `swoole` container if
   `vendor/` is missing or belongs to the other branch) and run the three suites, with and without Swoole. They must
   give the summaries in `CLAUDE.md`'s "Expected results" table, with no `counit notice:` line. If the baseline is
   not green, stop and report: a review on a broken baseline cannot tell its own regressions from old ones.
3. Record the baseline in `temp/compat-review/baseline.md`: branch, commit, PHP, Swoole and PHPUnit versions, the
   six summary lines.

# Phase 1 — Inventory and team

Read `docs/compatibility.md` in full: the "Compatible features" table, the "Incompatible features" table, and the
"Feature notes" below them. Every table row is one item. List the items in `temp/compat-review/inventory.md` with
the row's group, its verdict in the current branch's column, and the classes that implement it (from `CLAUDE.md`'s
architecture section and a search of `src/`).

Spawn the first wave in one message, so the teammates run concurrently:

- **Row reviewers, six to eight**, each owning at most six rows that share code, so no two reviewers touch the
  same classes. Start from the document's groups and split the large ones by implementing class:
  - writing tests and expectations; fixtures and hooks; test doubles;
  - late verdicts (failures, errors, skips); risky checks, output and diagnostics;
  - selection and ordering; joins and execution control (time limits, isolation, global state, repeat/retry);
  - reports and caches (JUnit, TestDox, history, coverage); CLI plumbing and other log formats.
  Every row of both tables must have exactly one owner. A reviewer with twelve rows took twice as long as one
  with six, and the run waited for it.
- **One upstream scout** (Phase 3).
- **One integrator** (Phase 4), spawned now so it can read the code and the couplings between the reviewers'
  classes while the others work, and kept for the whole run.

Reviewers of the pool (Phase 4) are spawned as patch sets arrive.

# Phase 2 — Row reviews

Brief for a row reviewer, per row it owns:

1. **Establish the truth first.** Write or reuse a fixture (existing ones are in `tests/regression/` and
   `tests/unit/compatibility/`) and compare plain PHPUnit with counit + Swoole: summary line, listings, exit code,
   and the report formats the row is about. If the row's claim is wrong in either direction (a ✅ that diverges, a
   ⚠️/❌ that in fact matches), that is a finding in itself, whatever else follows.
2. **For a compatible row (✅): is there a better implementation?** Read the implementing classes and their
   docblocks, including the rejected alternatives. Look for: a public PHPUnit seam replacing a reflective one; a
   per-test join replacing a run-level join; a join that is no longer needed; a residual in the feature notes that
   can be removed; duplicated logic that an existing helper covers; code for PHPUnit releases the branch no longer
   supports.
3. **For an incompatible row (⚠️/❌): can it be made compatible?** Start from the row's feature note and the
   docblocks, which say why it is the way it is. A fix that was tried and rejected needs new evidence to be
   proposed again (a new PHPUnit seam, a constraint that no longer holds). If full compatibility is out of reach,
   look for a narrower residual and say exactly what remains.
4. **Make the change** in the private copy when it meets "What counts as better", with a test that pins it: a
   regression fixture plus the step in `.github/workflows/compatibility_tests.yml` that asserts its exact output
   (preferred: it leaves the pinned compatibility total alone), or a compatibility test. Do not edit
   `docs/compatibility.md`, `CLAUDE.md` or `CHANGELOG.md`: put the proposed row, feature note and changelog line
   in the report.
5. **Verify before delivering**, with the kit: `verify.sh --matrix` on the copy (three suites in both modes, every
   workflow step, on the newest and the floor release of each line); the new fixtures in both approaches
   (automatic and manual) where the feature exists in both; a deliberate break of each reflected internal, to see
   the notice and the fallback. State in the report what was not run. A change that touches a class another
   reviewer owns names that class at the top of the report.
6. **Deliver early and in pieces**: send each finished patch with its part of the report as soon as it is
   verified, so its review starts while you work on the next row. The report gives, per row, the verdict
   (confirmed / claim was wrong / improved / made compatible / no better way found), the evidence (commands and the
   lines that prove it), what was rejected and why, and what remains.
7. **A change that fails the bar on one point** (it costs concurrency, it can overcount in a corner) is delivered
   as a candidate, named `candidate-*.patch`, with the trade-off stated. Candidates are reviewed but not
   integrated; the user decides.

## What counts as better

A change is made only if all of these hold; otherwise the row is reported as "no better way found", with the reason:

- It keeps plain-PHPUnit results exact: the same summary line, listings, exit code and reports as before, or
  closer to plain PHPUnit where they differed. Tests and CI assert exact summary lines, not just exit codes.
- It behaves correctly with and without Swoole, on every supported PHPUnit release of the branch.
- The Swoole series older than 6.1 are the exceptions to "every supported Swoole series": their support is
  optional (5.1 and 6.0 on `master`, and 4.8 and 5.0 as well on `0.x`; PHP decides which a branch can load). When a change works on Swoole 6.1 and newer and getting it
  to work on one of the older series becomes a blocking issue, do not drop or hold the change for that: leave that
  series on the old behavior (fail-soft, no crash, no false verdict), say so at the top of the report with what fails there and why, and the lead lists it
  in the final report. The maintainers can then drop that series in a new major or minor release. They would
  prefer not to, so try an ordinary fix for it first and skip it only when it blocks. Swoole 4.8 is the only series
  for PHP 7 and for the PHPUnit 8.0.x/9.0.x floor releases, so a change skipped for 4.8 has no Swoole run on those:
  say that too, and verify it there in blocking mode.
- The supported Swoole series are listed under the version table in `README.md` (the same table on both
  branches; its "Swoole (optional)" column gives each line's oldest series: `6.0+`, `5.1+`, `4.8+`) and in `CLAUDE.md`'s "Branches and versions" table. A newer
  6.x or 7.x series is therefore claimed before anyone tested it: the kit builds an image for every supported
  series that has one for the branch's PHP versions, every stable series released since the last review included, and the review checks the column, the README text naming
  the supported and the tested series, and the workflows against what it measured. A series the review finds
  unsupportable, or a new one it verified, is proposed in the report as a change to them.
- The review does not drop support for a Swoole series or a PHP version; that is the maintainers' decision and a
  new major or minor release. When the request says a version is dropped, the docs teammate updates, on both
  branches: the version table in `README.md` (the PHP and "Swoole (optional)" columns and the sentence naming the
  tested series), `CLAUDE.md` (the "Branches and versions" table and every other place that names the version),
  the workflows' matrices and `composer.json`; you update this skill where it names the version or carries a rule
  about it, and the kit stops building that version's images. `CLAUDE.md` has the full list. Like the other shared text, authors do
  not edit `README.md`; the docs teammate does, at the end.
- It does not cost concurrency that runs have today. In particular, no new run-level join for a flag that is common
  in CI (`--fail-on-risky` was rejected for that reason).
- Every access to a PHPUnit internal stays fail-soft and announces a fallback once through `Helper::notice()`;
  version-specific behavior is gated through `Helper::phpunitIncludes()` (on `master`).
- It is simpler, more robust against PHPUnit changes, or removes a documented difference. A rewrite that is merely
  different, or that moves complexity around, is not an improvement.
- It is pinned by a test that fails without it.

# Phase 3 — Upstream scout

Brief for the scout: find what PHPUnit has added, removed, deprecated or changed that the matrix does not cover
yet, and what each needs from counit.

- **Sources**: PHPUnit's own change logs (`ChangeLog-<series>.md` in `sebastianbergmann/phpunit`, one per series)
  for every series the branch supports, the change log of the next unreleased series, its `DEPRECATIONS.md`, and
  the diff of `--help` output between the oldest and newest supported release. On `master` also the development
  branches of 13.x and 14: a breaking change announced there should be known before it ships. On `0.x` the lines
  are closed apart from security releases, so the scout mostly confirms nothing changed.
- **Range**: from the releases the previous reviews covered (see the newest reports under `temp/researches/` and
  the "after-test hook rule generations" and Swoole notes in `CLAUDE.md`) to today's newest release, patch releases
  included: PHPUnit has changed behavior counit mirrors in patch releases.
- **For each new or changed option, attribute, configuration setting, event or verdict rule**: is it affected by a
  test body that yields at its first sleep/IO? Prove it with a fixture, plain PHPUnit against counit + Swoole, on
  the release that introduced it. For each removal or deprecation: does counit use it (`src/`, `counit`,
  `phpunit.xml.dist`, the test suites, the workflows)?
- **Deliver in two steps.** First, within about fifteen minutes, a triage list read from the change logs and
  `--help` alone: every candidate gap in one line, unproven. You use it to record claims before row reviewers
  stumble on the same gaps. Then each finding as it is proven, one message per finding or small group: feature,
  PHPUnit version, plain result, counit result, verdict, what it needs, the fixture, and the proposed row and
  feature note (a new ✅ row for a feature that already works, a ⚠️/❌ row for one that does not). The scout
  documents and proves; it does not implement fixes, and it does not edit `docs/compatibility.md`.
- A finding measured on an unreleased PHPUnit branch says so, with the commit. A fix that can only be verified
  there is prepared and held, not integrated.

**Spawn a follow-up teammate for each proven finding as it arrives**: one per new ⚠️/❌ item (or per group of
items sharing code), briefed like a row reviewer of an incompatible row and given the scout's fixture, to make it
compatible or to narrow and document what remains. Do the same for any existing row the scout found broken by a
new PHPUnit release, and for any compatibility issue a row reviewer reported outside its own rows. Give the item
to the row's owner only if that owner is idle; otherwise to a fresh teammate, with the owner's classes named.

# Phase 4 — Review and integration

Review runs in parallel; integration is serial and short. Two roles:

**Reviewers, a pool.** Spawn a fresh reviewer for each patch as it is delivered (one reviewer may take two small
patches of one author); never the patch's author. A reviewer works in its own copy, made from a snapshot of the
main working tree at that moment, so it sees the changes already integrated. Its brief:

1. **Review independently.** Read the patch against the code, not against its author's reasoning. Reproduce the
   claimed before and after from the author's fixtures: the "before" on the snapshot, the "after" with the patch.
   Check it against "What counts as better" and against `CLAUDE.md`'s rules.
2. **Probe what the author did not test**, with fixtures of your own: the other approach, the other mode, the
   floor releases, tests that never yield, joined tests, data-provider tests, process isolation, and the patch
   together with the already-integrated changes that share its classes. Authors verify; reviewers look for the
   case nobody listed. Do not repeat the author's full verification: spot-check it.
3. **Verdict**: accept, accept with changes (the reviewer makes them, pins them with a test and says what they
   were), or reject with the reason and what would change the verdict. A rejected patch goes back to its author
   through you, at most twice; after that the row is reported as unresolved, with both positions. Two different
   fixes for one row go to one reviewer, who picks one and records why.
4. **Deliver** the verdict and the patch rebased onto its snapshot, with `kit/verify.sh` green on the installed
   release and the touched steps green on the floors.

**The integrator** is the only teammate that changes the main working tree. It does not repeat reviews. Per
accepted patch, in the order the verdicts arrive:

1. Apply it (`patch -p1 --dry-run` first). When it conflicts with a change integrated since the reviewer's
   snapshot, the integrator resolves the conflict itself: it decides from the evidence which behavior is right,
   combines the two when both are right, and re-runs both changes' fixtures. When one patch breaks another row's
   claim, it picks one, records why, and tells you so the losing author's report can be closed.
2. Run the `compatibility` suite with and without Swoole and the fixtures of every integrated change that shares
   code with the new one. Nothing more per patch.
3. Watch what no single reviewer can see: the couplings between classes of different owners (end-of-run order,
   the join predicate, the coroutine wrapper, the terms of the assertion-total correction). Two patches that each
   add a term or a between-tests drain get one combined fixture.

**Final verification**, once every patch is integrated, held or rejected and every other teammate is idle:
`kit/verify.sh --matrix` on the main tree: all three suites with and without Swoole (the summaries in `CLAUDE.md`,
recomputed for tests that were added); every workflow step in both modes, on the newest release and on each
line's floor release, the releases in parallel; the newest step set once on each further Swoole series; no
`counit notice:` line in a clean run; PHPStan and php-cs-fixer clean.

# Phase 5 — The document, and the other branch

Two teammates work here side by side, both started before integration ends: `docs` when the first verdicts are
in, `port` in the first wave, where it measures the other branch's cells and then ports each patch that applies as
it is integrated. Neither waits for the last patch; each takes the later ones as they land. Only the copy of the
matrix tables and `CLAUDE.md` to the other branch waits: it is done once, by script, after the final verification.

`docs` is the only teammate that edits `docs/compatibility.md`, `CLAUDE.md` and the pinned compatibility total,
in a copy; the integrator applies its patch last. It works from the proposed rows and notes in the reports, the
reviewers' verdicts, and your list of what is held. It edits the document as a whole:

- **Accuracy**: every row's verdict and wording match what the reviews measured; every ⚠️/❌ row has a feature note
  and every feature note belongs to a row; rows made compatible move to the "Compatible features" table; new rows
  from Phase 3 are in the right group, ordered from the most to the least widely used feature.
- **Clarity and concision**: the first column is the feature's name only, qualifiers go in the verdict cells; a
  verdict cell states the outcome first and the mechanism briefly, the detail belongs in the feature note; say
  each thing once (shared residuals are stated once in the notes, not per row); remove history ("used to", "once",
  "before the fix") that a reader choosing whether to rely on a feature does not need. Do not remove a caveat to
  make the text shorter.
- **Both columns**: a row carries a `Counit 1.x` and a `Counit 0.x` cell. Change the other branch's cell only with
  evidence measured on that branch's code; otherwise leave it as it is and list it as open.

A held or candidate change is documented as the tree behaves without it.

**The rewritten document gets its own reviewer**, never its author: it compares the new text with the committed
one sentence by sentence for caveats that were lost and are still true, checks every verdict and number against
the reports, and checks the table shape, anchors and that each ⚠️/❌ row has a note. A rewrite by one author loses
caveats (the first run lost nine on one branch and three on the other, and stated one exit code wrongly). The
same check applies to the other branch's feature notes.

The matrix tables must end up identical on both branches, and code changes may need porting. Since the run never
switches branches, `port` prepares the other branch's part as patches:

```bash
OTHER=0.x   # or master
mkdir -p temp/compat-review/other-branch/base && git archive "origin/$OTHER" | tar -x -C temp/compat-review/other-branch/base
rsync -a temp/compat-review/other-branch/base/ temp/compat-review/other-branch/work/
```

In that copy: replace the two matrix tables with the current branch's, adapt the feature notes that the changed
rows need (they are written from that branch's perspective), and port each integrated code change that applies
there, following "Porting between `master` and `0.x`" in `CLAUDE.md`. Verify in the copy with that branch's images
and PHPUnit releases (the copy needs its own `composer install`), and deliver
`temp/compat-review/other-branch/change.patch`. If `CLAUDE.md` itself needed a change, the same change goes into
this patch, so the file stays byte-identical on both branches. State clearly which ports were verified and which
were only prepared.

# Phase 6 — Report

Write `temp/researches/<today>-compatibility-review.md`, modelled on the newest reports in that folder:

- scope, branch, baseline versions, the team and who owned what;
- a table with one line per row of the document: owner, verdict (confirmed / claim was wrong / improved / made
  compatible / narrowed / no better way found / unresolved), and the change, if any;
- the upstream findings and what was done about each;
- for every integrated change: files, the test that pins it, the evidence; for every rejected patch: why;
- conflicts and how the integrator resolved them; candidates and held patches, with the trade-off of each;
- the final verification results, with the exact summary lines;
- what is left: unresolved rows, unverified ports, follow-ups, and the other-branch patch waiting to be applied.

Then stop the teammates that are still idle, and report to the user: what changed in the working tree (the list
of files), where the report and the other-branch patch are, and what needs a decision. Say plainly what was
verified and what was not. Do not describe the working tree as ready to commit if any final-verification step
failed or was skipped.
