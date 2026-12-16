set -eu
export DEBIAN_FRONTEND=noninteractive LC_ALL=C
# Vito restarts the workers itself afterwards, so needrestart only lists what it would restart.
export NEEDRESTART_MODE=l

installed_php() {
  dpkg-query -W -f='${db:Status-Abbrev} ${Package} ${Version}\n' 'php*' 2>/dev/null | awk '$1 == "ii" { print $2 " " $3 }'
}

echo "== Before"
installed_php
before=$(installed_php)
if [ -z "$before" ]; then
  echo "No PHP packages are installed."
  exit 1
fi

echo "== apt-get update"
sudo -E apt-get update -o Acquire::AllowReleaseInfoChange::Label=true

echo "== Upgrade"
# Only packages that are already installed, so no new PHP version or extension is ever added.
# shellcheck disable=SC2046
sudo -E apt-get install -y --only-upgrade \
  -o Dpkg::Options::=--force-confdef -o Dpkg::Options::=--force-confold \
  $(echo "$before" | awk '{ print $1 }')

echo "== FPM"
failed=0
for d in /etc/php/*/; do
  v=$(basename "$d")
  case "$v" in [0-9]*.[0-9]*) ;; *) continue ;; esac
  systemctl list-unit-files "php$v-fpm.service" >/dev/null 2>&1 || continue
  systemctl is-enabled --quiet "php$v-fpm" 2>/dev/null || continue
  # A reload re-executes the FPM master, so the new binary serves requests without dropping any.
  sudo systemctl reload "php$v-fpm" 2>/dev/null || sudo systemctl restart "php$v-fpm"
  sleep 1
  if systemctl is-active --quiet "php$v-fpm"; then
    echo "php$v-fpm: active"
  else
    echo "php$v-fpm: $(systemctl is-active "php$v-fpm" || true)"
    failed=1
  fi
done

echo "== After"
after=$(installed_php)
echo "$after"

echo "== Changed"
changed=$(printf '%s\n' "$after" | grep -cvxF "$before" || true)
echo "Packages upgraded:$changed"
for d in /etc/php/*/; do
  v=$(basename "$d")
  case "$v" in [0-9]*.[0-9]*) ;; *) continue ;; esac
  if command -v "php$v" >/dev/null 2>&1; then "php$v" -v 2>/dev/null | head -1 || true; fi
done

exit $failed
