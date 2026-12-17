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
 * Installs announced PHP releases as soon as they are out. During a planned PHP release (see PhpRelease,
 * planned from php.net's announcements) it polls the PHP repository on each server that has it on, every
 * minute, and starts Update PHP as soon as new PHP packages appear. Outside a planned release it does
 * nothing; Nightly PHP updates picks up everything else.
 *
 * The setting lives in the server's feature_data, so it needs no migration.
 */
final class PhpWatch
{
    public const string LOG_TYPE = 'server-versions-php-watch';

    /** After starting an update the server is left alone this long, so the update can finish; packages that arrive later follow after it. */
    private const int COOLDOWN_SECONDS = 600;

    /**
     * Versions up to 0.4 also stored a daily time window; planned releases replaced it, so it is ignored.
     *
     * @return array{enabled: bool}
     */
    public static function settings(Server $server): array
    {
        $saved = $server->feature_data['server-versions']['php_watch'] ?? [];

        return ['enabled' => (bool) ($saved['enabled'] ?? false)];
    }

    public static function save(Server $server, bool $enabled): void
    {
        $data = $server->feature_data ?? [];
        $data['server-versions']['php_watch'] = ['enabled' => $enabled];
        $server->feature_data = $data;
        $server->save();
    }

    /**
     * Checks one server and returns what happened: disabled, no-release, cooldown, no-repository, busy, none or started.
     * With $force it polls outside a planned release too.
     */
    public static function check(Server $server, ?CarbonImmutable $now = null, bool $force = false): string
    {
        $now ??= CarbonImmutable::now();

        if (! self::settings($server)['enabled']) {
            return 'disabled';
        }
        if (! $force && ! PhpRelease::active($now)) {
            return 'no-release';
        }
        if (Cache::has(self::cooldownKey($server))) {
            return 'cooldown';
        }

        /** @var view-string $script */
        $script = 'vito-server-versions::php-watch';

        // No log type: a poll every minute would bury the server's logs. Only a find is logged.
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
                self::start($server, $packages);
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
    private static function start(Server $server, array $packages): void
    {
        Cache::put(self::cooldownKey($server), true, self::COOLDOWN_SECONDS);

        $message = 'New PHP packages on '.$server->name.': '.implode(', ', array_slice($packages, 0, 8))
            .(count($packages) > 8 ? ' (+'.(count($packages) - 8).' more)' : '')
            .'. Update PHP started automatically by the PHP release watch.';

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
