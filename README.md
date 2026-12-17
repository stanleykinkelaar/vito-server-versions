# Server Versions plugin for VitoDeploy

Adds an **Installed versions** server feature to [VitoDeploy](https://vitodeploy.com) 4.x. It shows the exact
patch versions of the software on your servers and any pending updates for them, so you can answer "are we
affected by CVE X?" from Vito, and installs PHP security releases on one server or all of them in one click.

![Screenshot](docs/screenshot.png)
<!-- Screenshot placeholder: add docs/screenshot.png -->

## What it reports

- OS release and kernel
- PHP: `php -v` per installed minor version (`/etc/php/X.Y`), the `phpX.Y-fpm` / `phpX.Y-cli` package versions and FPM status
- nginx / Caddy, Redis, MySQL / MariaDB / PostgreSQL, Node.js and Composer versions
- Pending `apt` updates for php, nginx, redis, mysql, mariadb and openssl/libssl packages
- Whether unattended upgrades is enabled, whether it also installs PHP updates, and when `apt update` last succeeded

## Installing PHP security releases

PHP from packages.sury.org or `ppa:ondrej/php`, which Vito installs, is **not** updated by Ubuntu's unattended
upgrades: those only trust the Ubuntu archive. The plugin adds two actions for that.

- **Update PHP** (**Server > Features > Installed versions > Update PHP**, or the **Update PHP** button on both
  pages). Runs in the background on Vito's `ssh` queue, under the same per-server lock as Vito's own SSH jobs:
  1. `apt-get update`, then `apt-get install --only-upgrade` for the PHP packages that are already installed, so it
     never adds a new PHP version or extension;
  2. reloads every enabled `phpX.Y-fpm` (a reload re-executes the FPM master, so no requests are dropped) and fails
     when one is not active afterwards;
  3. restarts the server's workers, so queue workers run the new PHP binary too (can be turned off in the dialog);
  4. runs a new version check.

  The output is stored as a server log named `server-versions-update-php`.
- **Update PHP on all servers** on `/installed-versions` starts the same update on every server in the project that
  has PHP and that you may update.
- **Nightly PHP updates** (**Server > Features > Installed versions > Nightly PHP updates**). Writes
  `/etc/apt/apt.conf.d/52vito-php-unattended-upgrades`, which adds the origins `deb.sury.org` and
  `LP-PPA-ondrej-php` to unattended-upgrades, so PHP patch releases arrive with the nightly unattended upgrade.
  PHP-FPM restarts by itself when its package is upgraded and needrestart restarts services such as Supervisor.
  Turning it off removes the file. The check shows whether it is on.

- **PHP release watch** (**Server > Features > Installed versions > PHP release watch**). Vito's scheduler runs
  `server-versions:watch-php` every minute; every ten minutes it polls each server that has the watch on: it
  refreshes only the PHP repository's package list (one small request) and, when new PHP packages appear within the
  server's time window (default 07:00–23:00 Europe/Amsterdam), starts **Update PHP** by itself, at most once an hour
  per server. A find is logged as `server-versions-php-watch` and sent to the project's notification channels; empty
  polls leave no log. Outside the window nothing is polled and Nightly PHP updates picks the release up. Settings are
  stored in the server's `feature_data`, so the plugin still needs no migration.
- **Planned PHP release** (on `/installed-versions`). PHP announces its security releases a day ahead with a date and
  a time slot, e.g. *"scheduled for Thursday, 17 December 2026, between 14:00 and 14:30 UTC"*. Once an hour the watch
  reads [php.net's news feed](https://www.php.net/feed.atom) and plans such an announcement by itself; you can also
  plan or cancel one by hand. From the start of the slot until 6 hours after it, servers with the watch on are
  polled every minute, regardless of their daily window, and the pause after an update is ten minutes instead of an
  hour, so packages that arrive later (another PHP version, an extension) follow quickly. There is one plan for all
  servers, stored in `storage/app/server-versions/php-release.json`. A plan from php.net is sent to the notification
  channels too.

On release day of a critical PHP security release, with PHP release watch on there is nothing to do: the release is
planned from php.net's announcement, and the update starts within a minute of the PHP repository publishing the
packages. Without the watch, wait until the repository has them and click **Update PHP on all servers** (it
refreshes the package lists itself).

## Where to see it

- **Per server: `/servers/{id}/installed-versions`.** Exact versions and package versions in tables, pending
  updates with security updates first, a link to the raw output, and a **Check now** button.
- **All servers: `/installed-versions`.** Every server in the current project side by side. A version is marked
  *behind* when another server runs a newer patch of the same software or PHP minor version. Each row has a
  **Check** button.
- **Features dialog.** **Server > Features > Installed versions > Check versions** shows the last result before you
  run a new check, with links to both pages.

Vito 4.x has no plugin hook for menu items or pages in its own interface, so both pages are standalone pages
outside Vito's sidebar. Bookmark `/installed-versions` for quick access.

Each check is stored as a server log named `server-versions-check` (**Server > Logs**) and summarised in a toast,
e.g. `PHP 8.4.27, 8.3.14 · nginx 1.24.0 · Redis 7.0.15 · Node v22.11.0 · 2 pending updates (1 security)`.
The pages show the latest check; nothing runs on a schedule.

Distribution packages often backport security fixes without changing the upstream version (e.g. Ubuntu's
`8.3.6-0ubuntu0.24.04.13`). When checking a CVE, compare against the package version, not only
the `php -v` version.

## Safety

The check is read-only. It runs as Vito's SSH user without `sudo`, does not run `apt update`, and writes nothing
to the server. **Update PHP** and **Nightly PHP updates** do change the server and use `sudo`; they only run when
someone with update rights on the server starts them. Missing software is skipped. The plugin has no migrations and makes no network calls
from Vito.

## Installation

1. Copy or clone this repository to `app/Vito/Plugins/Stanleykinkelaar/VitoServerVersions` on your Vito instance.
2. As the `vito` user, in the Vito directory:

   ```bash
   composer dump-autoload -o && php artisan optimize:clear && php artisan optimize
   ```

3. Go to **Admin > Plugins > Discover**, install **Server Versions**, then enable it in the **Installed** tab.
4. Open a server, go to **Features**, and choose **Installed versions > Actions > Check versions**, or open
   `/installed-versions` and click **Check** per server.

To remove it, disable and uninstall it in **Admin > Plugins** (this deletes the plugin directory), then run the
same three commands again.

## Documentation

You can find everything about Plugin development [here](https://vitodeploy.com/docs/plugins)

## Discovery

To make your plugin discoverable by the Vito app, add `vitodeploy-plugin` topic to your repository on GitHub.
