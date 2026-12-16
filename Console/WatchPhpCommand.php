<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console;

use App\Models\Server;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use Illuminate\Console\Command;
use Throwable;

/**
 * Scheduled every ten minutes by the plugin. Only servers with PHP release watch turned on are polled.
 */
class WatchPhpCommand extends Command
{
    protected $signature = 'server-versions:watch-php';

    protected $description = 'Start Update PHP on servers whose PHP repository has new packages (PHP release watch)';

    public function handle(): int
    {
        $servers = Server::query()
            ->whereNotNull('feature_data')
            ->get()
            ->filter(fn (Server $server): bool => PhpWatch::settings($server)['enabled']);

        foreach ($servers as $server) {
            try {
                $this->line($server->name.': '.PhpWatch::check($server));
            } catch (Throwable $e) {
                // An unreachable server must not stop the others; the next poll tries again.
                report($e);
                $this->warn($server->name.': failed: '.$e->getMessage());
            }
        }

        return self::SUCCESS;
    }
}
