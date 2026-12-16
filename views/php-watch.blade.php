set -eu
export LC_ALL=C
# Refreshes only the PHP repository's package list, so a poll is one small If-Modified-Since request.
parts=$(mktemp -d)
trap 'rm -rf "$parts"' EXIT
for f in /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources; do
  [ -f "$f" ] || continue
  grep -qE 'packages\.sury\.org/php|ppa\.launchpad(content)?\.net/ondrej/php' "$f" || continue
  cp "$f" "$parts/"
done
echo "== PHP repository"
if [ -z "$(ls -A "$parts")" ]; then
  echo "missing"
  exit 0
fi
echo "found"
if ! sudo apt-get update -qq -o Dir::Etc::sourcelist=/dev/null -o Dir::Etc::sourceparts="$parts" -o APT::Get::List-Cleanup=0 >/dev/null 2>&1; then
  # Usually the nightly apt run holding the lock; the next poll tries again.
  echo "== Busy"
  exit 0
fi
echo "== Upgradable"
apt list --upgradable 2>/dev/null | grep -E '^php' || true
