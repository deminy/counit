---
name: counit-release
description: >
  Use when asked to tag, publish or release a new version of counit, or to write its CHANGELOG.md entry: the 1.x
  series (branch `master`), the 0.3.x series (branch `0.x`), or both at once (e.g. "release 1.1.7 and 0.3.6",
  "prepare the next 0.x release", "tag a new 1.x release"). It writes the CHANGELOG.md entries, pushes them, creates
  and pushes the tags and publishes the GitHub releases. Tags and releases are public and effectively irreversible,
  so this is for maintainers only.
argument-hint: "[versions or series, e.g. \"1.1.7 0.3.6\", \"1.x\", \"0.x\"; empty = both series]"
disable-model-invocation: true
allowed-tools: Bash(git:*), Bash(gh:*), Bash(python3:*), Bash(date:*), Read, Edit, Write
---

# counit release

Releases one or both of counit's release series:

| Series | Branch | Tag form | GitHub "Latest" |
|---|---|---|---|
| 1.x | `master` | `1.Y.Z` | yes |
| 0.3.x | `0.x` | `0.3.Z` | no |

A release is three things, done in this order: an entry in `CHANGELOG.md`, a git tag, and a GitHub release whose
body is that entry. `CHANGELOG.md` and this skill exist only on `master`, and the file covers both series, so the
whole workflow runs from a checkout of `master`; the `0.x` branch is only read (as `origin/0.x`), never checked out.

## Input

`$ARGUMENTS` names what to release, in any of these forms, separately or combined:

- an exact version: `1.1.7`, `0.3.6` (no `v` prefix; a version starting with `1.` belongs to `master`, one starting
  with `0.` to `0.x`);
- a series: `1.x` or `master`, `0.x` or `0.3.x`. The version is then the next patch release after the series'
  newest tag (`1.1.6` → `1.1.7`). Propose a minor release instead (`1.2.0`) when the series gained a user-facing
  feature or changed its supported PHPUnit/PHP range, and let the user decide in the Step 3 confirmation;
- nothing: consider both series, and release each one that has something to release (Step 2).

Pre-releases (`-rc1`, `-beta`) are not supported: stop if one is asked for.

## Rules for the whole run

- **Every Bash call runs in a fresh shell**: variables do not survive between calls. The blocks below use
  placeholders (`1.1.7`, `0.3.6`, `1.1.6`, `0.3.5`); substitute the real values in every block.
- **Stop on failure.** If a check or a command fails, stop, say which step failed and why (prefix the message with
  `ERROR:`), and do not work around it. Never use `--force` on a push, never move or delete a pushed tag, never edit
  or delete a published release without the user explicitly asking for exactly that.
- **Two confirmations.** Wait for the user's explicit go-ahead after Step 3 (before anything is committed) and
  after Step 5 (before any tag is pushed). Approval of one does not cover the other.
- Never include the user's e-mail address or other personal data in a changelog entry or a release body.

## Step 1 — Preconditions

```bash
git fetch origin --tags --force
git status --short                                        # must print nothing
git rev-parse --abbrev-ref HEAD                           # must print: master
git rev-list --left-right --count origin/master...master  # must print: 0 0
git rev-list --left-right --count origin/0.x...0.x        # must print: 0 0 (only when releasing 0.x)
```

`--force` matters: without it a local tag that `origin` has moved stays stale. If the working tree is dirty, the
branch is not `master`, or a branch differs from its `origin` counterpart, stop and tell the user what to push,
pull or commit first.

Then CI must be green on the commit each release will be cut from, for all five workflows (Unit Tests,
Compatibility Tests, Static Analysis, Coding Style Checks, Syntax Checks):

```bash
gh run list --branch master --limit 15 --json workflowName,conclusion,status,headSha,event \
  --jq '.[] | "\(.headSha[0:7]) \(.event) \(.workflowName): \(.status) \(.conclusion)"'
git rev-parse --short origin/master
```

Repeat with `--branch 0.x` and `origin/0.x` when releasing 0.x. Read the newest run of each workflow for the
branch's head commit. A failed or missing run is a hard stop; a run still in progress means wait and check again,
not proceed. (The changelog commit of Step 4 changes only `CHANGELOG.md`; its own CI runs are not waited for.)

## Step 2 — What each release contains

For each series under consideration, find its newest tag and the commits since:

```bash
git tag --list '1.*' --sort=-v:refname | head -1          # previous 1.x release, e.g. 1.1.6
git log --oneline --no-merges 1.1.6..origin/master
git diff --stat 1.1.6 origin/master -- src counit composer.json README.md docs

git tag --list '0.*' --sort=-v:refname | head -1          # previous 0.x release, e.g. 0.3.5
git log --oneline --no-merges 0.3.5..origin/0.x
git diff --stat 0.3.5 origin/0.x -- src counit composer.json README.md docs
```

Read the full message of every commit that touches `src/`, `counit`, `composer.json`, `README.md` or `docs/`
(`git show --stat <hash>`); commit subjects alone are not enough to describe a change to users.

A series **has something to release** when at least one commit since its previous tag changes what a consumer gets:
code under `src/`, the `counit` script, `composer.json`, or user-facing documentation. Commits that only touch
`.github/`, `tests/`, `dockerfiles/`, `docker-compose.yml`, `CLAUDE.md`, `.claude/` or `CHANGELOG.md` do not make a
release on their own, and neither do minor documentation updates (see "What to leave out" in Step 3). If a series the user named explicitly has nothing to release, say so and ask whether to skip
it; if the series was only implied (empty input), skip it and say so in the Step 3 summary.

Then check that the version is free, for each version to release:

```bash
git ls-remote origin "refs/tags/1.1.7"        # must print nothing
git rev-parse -q --verify "refs/tags/1.1.7"   # must print nothing
gh release view 1.1.7 --json tagName          # must fail with "release not found"
grep -n '^## 1.1.7 - ' CHANGELOG.md            # must print nothing (see below)
```

- A remote tag or a published release for the version: stop. It is already released.
- A local tag that is not on `origin`: debris of an interrupted run. Tell the user and ask before deleting it.
- A `CHANGELOG.md` entry that already exists (an interrupted run, or one the user wrote): keep it, show it in
  Step 3 instead of drafting a new one, and skip Step 4 for it if it is already pushed.

## Step 3 — Draft the CHANGELOG.md entries

Read the two or three newest entries of each series in `CHANGELOG.md` first and match them: the conventions below
describe that file, and the file wins where they disagree.

**Placement.** Entries are `## X.Y.Z - YYYY-MM-DD` sections, newest first within a series, the date being today
(`date +%F`). All 1.x entries come first, then all 0.x entries: a new 1.x entry goes directly above the newest
`## 1.` heading (below the file's introduction), a new 0.x entry directly above the newest `## 0.` heading.

**Shape of an entry**, wrapped at 120 columns:

```markdown
## 1.1.7 - 2026-12-04

Bug-fix release for the 1.x series: <the one or two things this release is about>. Supported versions are unchanged
(~12.5.24 on PHP >= 8.3, ~13.0 on PHP >= 8.4.1), and no test needs changing. **Upgrade if <who is affected>**:
<what goes wrong without it>.

### Bug fixes

- **<What now works, or what was wrong, in the user's terms>.** <One to three sentences: the symptom, when it
  happens, what changed.> (abc1234)

### Changes

- **<Lead phrase>.** <Explanation.> (def5678, 0123abc)

**Full changelog**: https://github.com/deminy/counit/compare/1.1.6...1.1.7
```

- **Opening paragraph**: the kind of release (`Bug-fix`, `Feature`, `Documentation`, `Maintenance` release) and
  the series (`for the 1.x series`, `for the PHPUnit 8/9 maintenance series`), what it is about, the supported
  versions (copy the current wording from the series' newest entry, and say so when the range changed), whether
  tests or consumer projects need changing, and, when it matters, a bold `**Upgrade if ...**` sentence naming who
  is affected. An `**Upgrade note.**` paragraph follows when the release can change the outcome of a run that used
  to pass.
- **Sections**, in this order, only those with entries: `### Added`, `### Bug fixes`, `### Changes`,
  `### Housekeeping`.
- **Bullets**: a bold lead phrase, then plain sentences written for someone who uses counit, not someone who
  maintains it: the visible symptom and the conditions, not the internal mechanism. End with the short hashes of
  the commits that made the change, in parentheses; the hashes are the series branch's own commits.
- **Concise**: the entry is a short summary of the release for users, highlighting the most important changes and
  bug fixes, not a list of every commit. The newest entries (1.1.5 and later) are the model, not the long
  0.3.0/1.1.0 ones. One bullet per user-visible change; fold follow-up commits into the bullet of the change they
  belong to.
- **What to leave out**: documentation updates (`README.md`, `docs/`, docblocks), unit-test changes, the
  development environment (Docker, `dockerfiles/`, `docker-compose.yml`, local tooling), CI and workflow changes,
  `CLAUDE.md`, `.claude/`, and other minor changes (wording, refactorings, style fixes). Include one only when it is
  significant to users, e.g. a documented behavior that was wrong or a newly tested Swoole series; it then goes
  under `### Housekeeping` in one line. Never mention internal reviews, review reports or files under `temp/`.
- **A 0.x entry that ports a 1.x change** may defer to it (`as in 1.1.5`, `same change as 1.1.3`) instead of
  repeating the explanation, and says `mirroring 1.1.7` in its opening paragraph when the whole release is a port.
  It still lists its own branch's commit hashes.
- **The compare link** runs from the series' previous tag to the new one.

Keep code in backticks, and do not start a wrapped continuation line with `-`, `#` or a number followed by a
period: Markdown turns it into a list item or a heading, and `release_notes.py` then no longer joins it to its
paragraph.

Insert the entries into `CHANGELOG.md` with the Edit tool, then check what the release bodies will look like:

```bash
git diff -- CHANGELOG.md
python3 .claude/skills/counit-release/release_notes.py 1.1.7
python3 .claude/skills/counit-release/release_notes.py 0.3.6
```

`release_notes.py` prints an entry as its GitHub release body: paragraphs and list items unwrapped onto single
lines (GitHub renders a line break inside a release body as a line break) and `###` headings raised to `##`.

**First confirmation.** Show the user, for each release: the version, the branch and commit it will be tagged at,
the previous release it is compared with, and the entry. Name any series that was skipped and why. Wait for the
go-ahead; apply requested edits and show the result again until the user approves. Nothing has been committed yet.

## Step 4 — Commit and push the changelog

```bash
git add CHANGELOG.md
git commit -m "Add the 1.1.7 and 0.3.6 release notes"     # one version: "Add the 1.1.7 release notes"
git push origin master
git rev-list --left-right --count origin/master...master   # must print: 0 0
```

End the commit message with the attribution line this session's instructions call for, if any. Commit only
`CHANGELOG.md`. If the push is rejected, stop: someone else pushed to `master`, and the preconditions of Step 1 no
longer hold.

## Step 5 — Create the tags

Tags are lightweight (no `-a`, no message) and carry no `v` prefix, like every existing tag:

```bash
git tag 1.1.7 origin/master    # the changelog commit of Step 4, so the tag contains its own entry
git tag 0.3.6 origin/0.x       # the head of the 0.x branch; CHANGELOG.md does not exist there
git log -1 --format='%h %s' 1.1.7
git log -1 --format='%h %s' 0.3.6
```

When only 0.x is released, the changelog commit still lands on `master` and no 1.x tag is created.

**Second confirmation.** Show the two `git log` lines and the release bodies (`release_notes.py`) once more and
wait for the go-ahead before pushing: a pushed tag is picked up by Packagist within minutes and cannot be taken
back.

## Step 6 — Push the tags and publish the releases

```bash
git push origin 1.1.7 0.3.6
git ls-remote origin "refs/tags/1.1.7" "refs/tags/0.3.6"   # one line each, at the commits of Step 5
```

Write each release body to a file in the session's scratch directory, outside the repository (never inside the
working tree), then publish. The title is the version. Publish 0.x first, so the 1.x release is the newer one:

```bash
python3 .claude/skills/counit-release/release_notes.py 0.3.6 > "<scratch>/0.3.6.md"
python3 .claude/skills/counit-release/release_notes.py 1.1.7 > "<scratch>/1.1.7.md"
gh release create 0.3.6 --verify-tag --title 0.3.6 --notes-file "<scratch>/0.3.6.md" --latest=false
gh release create 1.1.7 --verify-tag --title 1.1.7 --notes-file "<scratch>/1.1.7.md" --latest
```

Hard rules:

- A 0.x release is always `--latest=false`; a 1.x release is always `--latest`. The "Latest" badge belongs to the
  newest 1.x release.
- Never pass `--prerelease` or `--draft`.
- Always pass `--verify-tag`: without it `gh` creates a tag of its own when the expected one is missing.

Then verify:

```bash
gh release list --limit 4
gh api repos/deminy/counit/releases/latest --jq .tag_name   # must print the newest 1.x version
```

If the latest release is not the newest 1.x version (possible after a 0.x-only release), report it and ask before
changing anything: fixing it means editing a published release (`gh release edit <1.x version> --latest`).

If `gh release create` fails with HTTP 403, the token in use lacks the "Contents: write" permission for
`deminy/counit` (`gh auth status` shows which token that is). The tag is already pushed and is harmless without a
release: leave it, report the failure, and re-run this step alone once the user has fixed the token.

## Step 7 — Report

Report, per release: the tag and the commit it points to, the release URL, and the previous release it was compared
with. Add the changelog commit pushed in Step 4, the result of the latest-release check, any series that was
skipped, and anything that did not match the conventions above.

Packagist picks the new tags up on its own through the GitHub hook; nothing needs to be done there.

## Interrupted runs

Every step is safe to re-run, and Step 2's checks say where a previous run stopped:

| State found | Continue at |
|---|---|
| Entry in the working tree only | Step 3 (show it, confirm) |
| Entry committed, not pushed | Step 4 (push) |
| Entry pushed, no tag | Step 5 |
| Local tag, not on `origin` | Step 5's confirmation, after checking it points at the right commit |
| Tag on `origin`, no release | Step 6, the `gh release create` commands only |
| Release published | nothing left for that version |
