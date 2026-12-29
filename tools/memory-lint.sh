#!/usr/bin/env sh

# SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
# SPDX-License-Identifier: AGPL-3.0-or-later

# Keep the knowledge store findable (MEMORY.md + .claude/memory/, see CLAUDE.md "Knowledge store"):
#   - every index line links a file under .claude/memory/ that exists,
#   - every file under .claude/memory/ has exactly one index line,
#   - an index line is at most 200 characters (a pointer with keywords, not content),
#   - every file carries front matter with name (= file name), description, metadata.type and
#     metadata.stand.
# Runs in make ci, also on memory-only branches — the store grew unchecked before (2026-12-28:
# 164 index lines, 89 without a file, the longest 1.261 characters).

set -eu

index="MEMORY.md"
dir=".claude/memory"
max=200
errors=0
lines=0

fail() {
    printf 'memory-lint: %s\n' "$1" >&2
    errors=$((errors + 1))
}

[ -f "$index" ] || {
    fail "$index fehlt"
    exit 1
}

# Index lines are list items starting with a Markdown link. The here-document keeps the loop in
# this shell, so `errors` survives it.
while IFS= read -r line; do
    lines=$((lines + 1))
    target=$(printf '%s\n' "$line" | sed -nE 's/^- \[[^]]*\]\(([^)]*)\).*/\1/p')
    case "$target" in
    "$dir"/*.md)
        [ -f "$target" ] || fail "Indexzeile ohne Datei: $target"
        ;;
    *)
        fail "Indexzeile verweist nicht auf $dir/*.md: $(printf '%s' "$line" | cut -c1-80)"
        ;;
    esac
    length=$(printf '%s' "$line" | LC_ALL=C.UTF-8 wc -m)
    [ "$length" -le "$max" ] || fail "Indexzeile mit $length Zeichen (max. $max): $target"
done <<EOF
$(grep -E '^- \[' "$index" || true)
EOF

for file in "$dir"/*.md; do
    [ -e "$file" ] || continue
    count=$(grep -cF "]($file)" "$index" || true)
    [ "$count" -ne 0 ] || fail "Datei ohne Indexzeile: $file"
    [ "$count" -le 1 ] || fail "Datei mit $count Indexzeilen: $file"

    if [ "$(sed -n 1p "$file")" != "---" ]; then
        fail "kein Frontmatter: $file"
        continue
    fi
    frontmatter=$(sed -n '2,/^---$/p' "$file")
    name=$(basename "$file" .md)
    printf '%s\n' "$frontmatter" | grep -qE "^name: $name\$" || fail "name fehlt oder ungleich Dateiname: $file"
    printf '%s\n' "$frontmatter" | grep -qE '^description: .+' || fail "description fehlt: $file"
    printf '%s\n' "$frontmatter" | grep -qE '^  type: (user|feedback|project|reference)$' || fail "metadata.type fehlt oder unbekannt: $file"
    printf '%s\n' "$frontmatter" | grep -qE '^  stand: [0-9]{4}-[0-9]{2}-[0-9]{2}$' || fail "metadata.stand (JJJJ-MM-TT) fehlt: $file"
done

if [ "$errors" -gt 0 ]; then
    printf 'memory-lint: %s Fehler\n' "$errors" >&2
    exit 1
fi
printf 'memory-lint: %s Indexzeilen, alle Dateien verlinkt\n' "$lines"
