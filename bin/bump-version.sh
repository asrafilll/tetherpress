#!/usr/bin/env bash
# Sets the plugin version everywhere it is written down.
#
# Usage: bin/bump-version.sh 1.2.3
#
# Updates: plugin header Version and TETHERPRESS_VERSION (tetherpress.php),
# readme.txt Stable tag, _doing_it_wrong() version strings in src/, package.json
# "version" (if present), and CHANGELOG.md (Unreleased becomes the new version,
# with a fresh empty Unreleased section above it). Prints any other place that
# still mentions the old version so you can check it by hand.
set -euo pipefail
cd "$(dirname "$0")/.."

NEW=${1:-}
if ! [[ "$NEW" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?$ ]]; then
	echo "Usage: $0 X.Y.Z" >&2
	exit 1
fi
OLD=$(sed -n 's/^[ *]*Version:[[:space:]]*\([^[:space:]]*\).*/\1/p' tetherpress.php | head -1)
[ -n "$OLD" ] || { echo "Could not read the current Version from tetherpress.php" >&2; exit 1; }
TODAY=$(date -u +%Y-%m-%d)
echo "Bumping $OLD -> $NEW"

OLD="$OLD" NEW="$NEW" TODAY="$TODAY" python3 - <<'PY'
import os, re, json, pathlib

old, new, today = os.environ["OLD"], os.environ["NEW"], os.environ["TODAY"]
q = re.escape(old)

def edit(path, fn):
    p = pathlib.Path(path)
    if not p.exists():
        return
    before = p.read_text()
    after = fn(before)
    if after != before:
        p.write_text(after)
        print(f"  updated {path}")

# Plugin header and constant.
edit("tetherpress.php", lambda s: re.sub(
    r"(define\(\s*'TETHERPRESS_VERSION',\s*')[^']*(')", rf"\g<1>{new}\g<2>",
    re.sub(r"^(\s*\*\s*Version:\s*)\S+", rf"\g<1>{new}", s, count=1, flags=re.M)))

# readme.txt Stable tag.
edit("readme.txt", lambda s: re.sub(r"^(Stable tag:\s*)\S+", rf"\g<1>{new}", s, count=1, flags=re.M))

# _doing_it_wrong( ..., 'OLD' ) calls in PHP sources.
for php in pathlib.Path("src").rglob("*.php"):
    edit(str(php), lambda s: re.sub(
        r"(_doing_it_wrong\([^;]*?')" + q + r"('\s*\))", rf"\g<1>{new}\g<2>", s, flags=re.S))

# package.json "version".
def pkg(s):
    data = json.loads(s)
    if "version" not in data or data["version"] == new:
        return s
    return re.sub(r'("version"\s*:\s*")[^"]*(")', rf"\g<1>{new}\g<2>", s, count=1)
edit("package.json", pkg)

# CHANGELOG.md: Unreleased -> new version, plus a fresh Unreleased section.
def changelog(s):
    if re.search(r"^## \[" + re.escape(new) + r"\]", s, flags=re.M):
        print(f"  CHANGELOG.md already has a {new} section")
        return s
    m = re.search(r"^## \[Unreleased\][^\n]*\n", s, flags=re.M)
    section = f"## [Unreleased]\n\n## [{new}] - {today}\n"
    if m:
        rest = re.sub(r"^\n*Planned as [^\n]*\n", "", s[m.end():], count=1)
        s = s[:m.start()] + section + rest
    else:
        first = re.search(r"^## \[", s, flags=re.M)
        at = first.start() if first else len(s)
        s = s[:at] + section + "\n### Changed\n\n- Describe the changes in this release.\n\n" + s[at:]
    repo = "https://github.com/asrafilll/tetherpress"
    s = re.sub(r"^\[Unreleased\]:.*$", f"[Unreleased]: {repo}/compare/v{new}...HEAD", s, flags=re.M)
    if not re.search(r"^\[" + re.escape(new) + r"\]:", s, flags=re.M):
        link = f"[{new}]: {repo}/compare/v{old}...v{new}"
        if re.search(r"^\[Unreleased\]:.*$", s, flags=re.M):
            s = re.sub(r"^(\[Unreleased\]:.*)$", r"\1\n" + link, s, count=1, flags=re.M)
        else:
            s = s.rstrip("\n") + f"\n\n[Unreleased]: {repo}/compare/v{new}...HEAD\n{link}\n"
    return s
edit("CHANGELOG.md", changelog)
PY

# readme.txt needs a changelog entry for the new version (written by hand, in plain words).
if ! grep -q "^= $NEW =" readme.txt; then
	echo "Reminder: add a '= $NEW =' entry under == Changelog == (and == Upgrade Notice ==) in readme.txt."
fi

echo "Other places that still mention $OLD (check by hand):"
grep -rnF "$OLD" . \
	--include='*.php' --include='*.js' --include='*.json' --include='*.txt' --include='*.md' \
	--exclude-dir=vendor --exclude-dir=node_modules --exclude-dir=dist --exclude-dir=build \
	--exclude-dir=.git --exclude-dir=languages --exclude=CHANGELOG.md --exclude=readme.txt \
	--exclude=composer.lock --exclude=package-lock.json || echo "  none"
echo "Next: bin/make-pot.sh, review the diff, commit."
