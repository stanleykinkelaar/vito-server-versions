<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console;

use App\Facades\Notifier;
use App\Models\Server;
use App\Notifications\GenericNotification;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Scheduled every minute by the plugin. Only servers with PHP release watch turned on are polled:
 * every ten minutes normally, every minute during a planned PHP release. Once an hour it reads
 * php.net's news feed and plans an announced security release.
 */
class WatchPhpCommand extends Command
{
    protected $signature = 'server-versions:watch-php {--force : Poll now, even when no poll is due}';

    protected $description = 'Start Update PHP on servers whose PHP repository has new packages (PHP release watch)';

    public function handle(): int
    {
        $now = CarbonImmutable::now();

        /** @var Collection<int, Server> $servers */
        $servers = Server::query()
            ->whereNotNull('feature_data')
            ->get()
            ->filter(fn (Server $server): bool => PhpWatch::settings($server)['enabled']);

        if ($servers->isEmpty()) {
            return self::SUCCESS;
        }

        $this->readFeed($servers, $now);

        if (! $this->option('force') && ! PhpRelease::active($now) && $now->minute % 10 !== 0) {
            return self::SUCCESS;
        }

        foreach ($servers as $server) {
            try {
                $this->line($server->name.': '.PhpWatch::check($server, $now));
            } catch (Throwable $e) {
                // An unreachable server must not stop the others; the next poll tries again.
                report($e);
                $this->warn($server->name.': failed: '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  Collection<int, Server>  $servers
     */
    private function readFeed(Collection $servers, CarbonImmutable $now): void
    {
        if (! Cache::add('server-versions:php-feed-read', true, 3600)) {
            return;
        }

        try {
            $plan = PhpRelease::readFeed($now);
        } catch (Throwable $e) {
            // php.net being slow or down only delays planning; the next hour tries again.
            report($e);

            return;
        }

        if ($plan === null) {
            return;
        }

        $starts = PhpRelease::starts($plan);
        $message = 'PHP release planned from php.net: '.$plan['title'].', '.$starts->format('l j F Y').' '.$plan['from'].'–'.$plan['until'].' '.$plan['timezone']
            .'. From then until '.PhpRelease::FOLLOW_UP_HOURS.' hours after, Vito checks for new PHP packages every minute and installs them on '
            .$servers->pluck('name')->implode(', ').'.';

        $this->line($message);

        foreach ($servers->unique('project_id') as $server) {
            try {
                Notifier::send($server->project, new GenericNotification($message));
            } catch (Throwable $e) {
                report($e);
            }
        }
    }
}
