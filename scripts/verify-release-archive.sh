#!/usr/bin/env bash
# Compare a distribution archive with a source commit, file by file.
#
#   scripts/verify-release-archive.sh <archive.zip> <commit>
#
# Every file in the archive (top folder stripped) must exist in the commit with
# the same blob hash. Files that exist only in the commit (tests, scripts, CI)
# are allowed, because releases never ship them. Exit 0 = identical, 1 = differs,
# 2 = usage error. Read-only: the archive is extracted into a temporary folder.
set -euo pipefail
if [ $# -ne 2 ] || [ ! -f "$1" ]; then echo "usage: $0 <archive.zip> <commit>" >&2; exit 2; fi
archive=$1
commit=$2
repo=$(git rev-parse --show-toplevel)
git -C "$repo" rev-parse -q --verify "$commit^{commit}" >/dev/null || { echo "unknown commit: $commit" >&2; exit 2; }
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
unzip -q "$archive" -d "$tmp"
top=$(find "$tmp" -mindepth 1 -maxdepth 1 -type d | head -n 1)
[ -n "$top" ] || { echo "archive has no top folder" >&2; exit 2; }
same=0
bad=0
while IFS= read -r file; do
  rel=${file#"$top"/}
  want=$(git -C "$repo" rev-parse -q --verify "$commit:$rel" 2>/dev/null || true)
  have=$(git -C "$repo" hash-object --no-filters "$file")
  if [ -z "$want" ]; then echo "only in archive: $rel"; bad=$((bad + 1))
  elif [ "$want" != "$have" ]; then echo "differs: $rel"; bad=$((bad + 1))
  else same=$((same + 1)); fi
done < <(find "$top" -type f | sort)
echo "identical files: $same, mismatches: $bad"
[ "$bad" -eq 0 ]
