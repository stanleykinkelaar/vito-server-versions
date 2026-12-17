<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support;

use App\Facades\Notifier;
use App\Models\Server;
use App\Models\ServerLog;
use App\Notifications\GenericNotification;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Polls the PHP repository on a server and starts Update PHP as soon as new PHP packages appear,
 * within a daily time window. Outside the window nothing happens; Nightly PHP updates covers that.
 * During a planned PHP release (see PhpRelease) the daily window does not apply.
 *
 * Settings live in the server's feature_data, so they need no migration.
 */
final class PhpWatch
{
    public const string LOG_TYPE = 'server-versions-php-watch';

    /** After starting an update, the watch leaves the server alone this long, so one release starts one update. */
    private const int COOLDOWN_SECONDS = 3600;

    /** During a planned release the next batch of packages (other PHP versions, extensions) should follow soon. */
    private const int RELEASE_COOLDOWN_SECONDS = 600;

    /**
     * @return array{enabled: bool, from: string, until: string, timezone: string}
     */
    public static function settings(Server $server): array
    {
        $saved = $server->feature_data['server-versions']['php_watch'] ?? [];

        return [
            'enabled' => (bool) ($saved['enabled'] ?? false),
            'from' => (string) ($saved['from'] ?? '07:00'),
            'until' => (string) ($saved['until'] ?? '23:00'),
            'timezone' => (string) ($saved['timezone'] ?? 'Europe/Amsterdam'),
        ];
    }

    /**
     * @param  array{enabled: bool, from: string, until: string, timezone: string}  $settings
     */
    public static function save(Server $server, array $settings): void
    {
        $data = $server->feature_data ?? [];
        $data['server-versions']['php_watch'] = $settings;
        $server->feature_data = $data;
        $server->save();
    }

    /**
     * @param  array{enabled: bool, from: string, until: string, timezone: string}  $settings
     */
    public static function inWindow(array $settings, CarbonImmutable $now): bool
    {
        $time = $now->setTimezone($settings['timezone'])->format('H:i');

        if ($settings['from'] === $settings['until']) {
            return true;
        }

        // A window such as 22:00–06:00 runs past midnight.
        return $settings['from'] < $settings['until']
            ? $time >= $settings['from'] && $time < $settings['until']
            : $time >= $settings['from'] || $time < $settings['until'];
    }

    /**
     * Checks one server and returns what happened: disabled, outside-window, cooldown, no-repository, busy, none or started.
     */
    public static function check(Server $server, ?CarbonImmutable $now = null): string
    {
        $now ??= CarbonImmutable::now();
        $settings = self::settings($server);
        $release = PhpRelease::active($now);

        if (! $settings['enabled']) {
            return 'disabled';
        }
        if (! $release && ! self::inWindow($settings, $now)) {
            return 'outside-window';
        }
        if (Cache::has(self::cooldownKey($server))) {
            return 'cooldown';
        }

        /** @var view-string $script */
        $script = 'vito-server-versions::php-watch';

        // No log type: a poll every few minutes would bury the server's logs. Only a find is logged.
        $output = $server->ssh()->exec(view($script), timeout: 120);

        $result = match (true) {
            str_contains($output, "== PHP repository\nmissing") => 'no-repository',
            str_contains($output, '== Busy') => 'busy',
            default => null,
        };

        if ($result === null) {
            $packages = self::upgradable($output);
            $result = $packages === [] ? 'none' : 'started';

            if ($packages !== []) {
                self::start($server, $packages, $release);
            }
        }

        Cache::put(self::lastKey($server), ['at' => $now->toIso8601String(), 'result' => $result], 86400 * 7);

        return $result;
    }

    /**
     * @return array{at: string, result: string}|null
     */
    public static function last(Server $server): ?array
    {
        return Cache::get(self::lastKey($server));
    }

    /**
     * @return array<int, string>
     */
    private static function upgradable(string $output): array
    {
        $section = substr($output, (int) strpos($output, '== Upgradable'));

        preg_match_all('/^(php\S*?)\/\S+ (\S+) /m', $section, $matches, PREG_SET_ORDER);

        return array_map(fn (array $match): string => $match[1].' '.$match[2], $matches);
    }

    /**
     * @param  array<int, string>  $packages
     */
    private static function start(Server $server, array $packages, bool $release): void
    {
        Cache::put(self::cooldownKey($server), true, $release ? self::RELEASE_COOLDOWN_SECONDS : self::COOLDOWN_SECONDS);

        $message = 'New PHP packages on '.$server->name.': '.implode(', ', array_slice($packages, 0, 8))
            .(count($packages) > 8 ? ' (+'.(count($packages) - 8).' more)' : '')
            .'. Update PHP started automatically by the PHP release watch'.($release ? ' during the planned PHP release' : '').'.';

        ServerLog::log($server, self::LOG_TYPE, $message);

        dispatch(new UpdatePhpJob($server))->onQueue('ssh');

        try {
            Notifier::send($server, new GenericNotification($message));
        } catch (Throwable $e) {
            // Without notification channels there is nobody to tell; the server log has it.
            report($e);
        }
    }

    private static function cooldownKey(Server $server): string
    {
        return 'server-versions:php-watch:cooldown:'.$server->id;
    }

    private static function lastKey(Server $server): string
    {
        return 'server-versions:php-watch:last:'.$server->id;
    }
}
