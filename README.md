# Server Versions plugin for VitoDeploy

Adds an **Installed versions** page to [VitoDeploy](https://vitodeploy.com) 4.x. It shows the exact
patch versions of the software on your servers and any pending updates for them, so you can answer "are we
affected by CVE X?" from Vito, and installs PHP security releases on one server or all of them in one click.

![The Installed versions page with three example servers, showing which versions are behind or at their end of life](docs/screenshot.png)

## What it reports

- OS release and kernel
- PHP: `php -v` per installed minor version (`/etc/php/X.Y`), the `phpX.Y-fpm` / `phpX.Y-cli` package versions and FPM status
- nginx / Caddy, Redis, MySQL / MariaDB / PostgreSQL, Node.js and Composer versions
- Pending `apt` updates for php, nginx, redis, mysql, mariadb and openssl/libssl packages
- Whether unattended upgrades is enabled, whether it also installs PHP updates, and when `apt update` last succeeded
- The newest patch of each PHP and Node.js version, and until when PHP, Node.js, MySQL, Ubuntu and Debian versions get
  security fixes, from [endoflife.date](https://endoflife.date). PHP and MySQL packages from the distribution itself are
  left out, because it backports fixes without changing the version number

## Installing PHP security releases

PHP from packages.sury.org or `ppa:ondrej/php`, which Vito installs, is **not** updated by Ubuntu's unattended
upgrades: those only trust the Ubuntu archive. The plugin covers that in three ways, explained on
`/installed-versions` under **How PHP updates work**:

1. **Announced security releases, as soon as they are out.** PHP announces its security releases a day ahead with
   a date and a time slot, e.g. *"scheduled for Thursday, 17 December 2026, between 14:00 and 14:30 UTC"*. Once an
   hour Vito reads [php.net's news feed](https://www.php.net/feed.atom) and plans such an announcement by itself.
   From the start of the slot until 6 hours after it, every server with **PHP release watch** on is checked every
   minute, and **Update PHP** starts as soon as new PHP packages are in its PHP repository.
2. **Everything else, at night.** With **Nightly PHP updates** on, other PHP updates (such as rebuilds of the
   repository's packages) arrive with the nightly unattended upgrade.
3. **Right now, by hand.** **Update PHP** on a server, or **Update PHP on all servers**.

On release day there is nothing to do.

### The actions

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
- **PHP release watch** (**Server > Features > Installed versions > PHP release watch**). On or off per server.
  Vito's scheduler runs `server-versions:watch-php` every minute. Once an hour it reads php.net's news feed; during
  a planned release it refreshes only the PHP repository's package list on each server with the watch on (one
  small request) and starts **Update PHP** when new PHP packages appear. After an update the server is left alone
  for ten minutes, so packages that arrive later (another PHP version, an extension) follow after it. Outside a
  planned release it connects to nothing. A find is logged as `server-versions-php-watch` and sent to the project's
  notification channels; empty polls leave no log. The setting is stored in the server's `feature_data`, so the
  plugin still needs no migration. `php artisan server-versions:watch-php --force` polls now.
- **Planned release.** There is one plan for all servers, stored in `storage/app/server-versions/php-release.json`.
  A plan from php.net is sent to the notification channels. On `/installed-versions` you can cancel it, or plan one
  by hand when none is planned. Each announcement is used once, so a cancelled plan stays cancelled.

## Where to see it

- **Installed versions in a server's menu** (`/servers/{id}/installed-versions`). Exact versions and package versions in tables, pending
  updates with security updates first, a link to the raw output, and a **Check now** button.
- **Installed versions in the main menu** (`/installed-versions`). Every server in the current project side by side.
  A version is marked *behind* when a newer patch is out (PHP and Node.js), or when another server runs a newer
  version of the same software. **Check all servers** runs a check on each of them.
- **Features dialog.** **Server > Features > Installed versions > Check versions** shows the last result before you
  run a new check, with links to both pages.

From Vito 4.4.0 on both pages are in Vito's menu. The release after 4.4.0 can also show plugin pages between its own menus;
until then a menu item opens the page by itself, with a link back. Vito 4.3 has no menu items for plugins, so
bookmark the address there.

Each check is stored as a server log named `server-versions-check` (**Server > Logs**) and summarised in a toast,
e.g. `PHP 8.4.27, 8.3.14 · nginx 1.24.0 · Redis 7.0.15 · Node v22.11.0 · 2 pending updates (1 security)`.
Every server is checked each morning at 07:30 (Vito's timezone), after Ubuntu's nightly upgrades. A check older than two
days is marked *old*.

Distribution packages often backport security fixes without changing the upstream version (e.g. Ubuntu's
`8.3.6-0ubuntu0.24.04.13`). When checking a CVE, compare against the package version, not only
the `php -v` version.

## Safety

The check is read-only. It runs as Vito's SSH user without `sudo`, does not run `apt update`, and writes nothing
to the server. **Update PHP** and **Nightly PHP updates** do change the server and use `sudo`; they only run when
someone with update rights on the server starts them. Missing software is skipped. The plugin has no
migrations.

Vito itself makes two kinds of outside requests for this plugin, both in the background and without anything about your
servers in them: release data from endoflife.date once a day, and php.net's news feed once an hour when a server has
**PHP release watch** on.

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
