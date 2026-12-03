#!/usr/bin/env python3
"""Print the GitHub release notes for one version, taken from its CHANGELOG.md entry.

Usage: release_notes.py <version> [path/to/CHANGELOG.md]

The entry's body (everything under its "## <version> - <date>" heading) is printed with
 - each paragraph and list item unwrapped onto a single line (CHANGELOG.md wraps at 120
   columns; GitHub renders a line break inside a release body as a line break), and
 - "###" section headings raised to "##" (the release page has no version heading above them).

Exits 1, printing nothing to stdout, when the version has no entry.
"""
import re
import sys


def main() -> int:
    if len(sys.argv) < 2 or not re.fullmatch(r"\d+\.\d+\.\d+", sys.argv[1]):
        print("usage: release_notes.py <X.Y.Z> [CHANGELOG.md]", file=sys.stderr)
        return 2
    version = sys.argv[1]
    path = sys.argv[2] if len(sys.argv) > 2 else "CHANGELOG.md"
    with open(path, encoding="utf-8") as handle:
        text = handle.read()

    match = re.search(
        r"^## " + re.escape(version) + r" - \d{4}-\d{2}-\d{2}\n(.*?)(?=^## |\Z)", text, re.S | re.M
    )
    if match is None:
        print(f"no CHANGELOG.md entry for {version}", file=sys.stderr)
        return 1

    lines: list[str] = []
    in_code = False
    for line in match.group(1).strip("\n").split("\n"):
        fence = line.lstrip().startswith("```")
        starts_block = fence or in_code or re.match(r"\s*([-*] |\d+\. |#|>|\*\*Full changelog\*\*)", line)
        continues = (
            lines
            and line.strip()
            and lines[-1].strip()
            and not starts_block
            and not lines[-1].startswith("#")
            and not lines[-1].lstrip().startswith("```")
        )
        if continues:
            lines[-1] += " " + line.strip()
        else:
            lines.append(re.sub(r"^###(?=\s)", "##", line) if not in_code else line)
        if fence:
            in_code = not in_code

    print("\n".join(lines).strip())
    return 0


if __name__ == "__main__":
    sys.exit(main())
