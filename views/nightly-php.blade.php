set -eu
file=/etc/apt/apt.conf.d/52vito-php-unattended-upgrades
@if ($enabled)
# Unattended upgrades only installs from the Ubuntu archive by default. This adds the PHP repositories
# Vito installs from (packages.sury.org and ppa:ondrej/php), so PHP patch releases arrive with the
# nightly unattended upgrade, just like Ubuntu's own security updates.
sudo tee "$file" >/dev/null <<'VITO_EOF'
// Managed by the Vito Server Versions plugin (Nightly PHP updates).
Unattended-Upgrade::Origins-Pattern {
        "origin=deb.sury.org";
        "origin=LP-PPA-ondrej-php";
};
VITO_EOF
@else
sudo rm -f "$file"
@endif
apt-config dump Unattended-Upgrade::Origins-Pattern 2>/dev/null || true
echo "== Nightly PHP updates"
if [ -f "$file" ]; then echo "on"; else echo "off"; fi
