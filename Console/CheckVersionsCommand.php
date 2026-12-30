<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console;

use App\Enums\ServerStatus;
use App\Models\Server;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\CheckVersionsJob;
use Illuminate\Console\Command;

/**
 * Scheduled every morning by the plugin, after the nightly updates.
 */
class CheckVersionsCommand extends Command
{
    protected $signature = 'server-versions:check';

    protected $description = 'Check the installed versions on every server, in the background';

    public function handle(): int
    {
        foreach (Server::query()->where('status', ServerStatus::READY)->get() as $server) {
            dispatch(new CheckVersionsJob($server))->onQueue('ssh');
        }

        return self::SUCCESS;
    }
}
