<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs;

use App\Models\Server;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Upstream;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs a version check in the background. It is read-only, so it doesn't wait for Vito's per-server lock.
 */
class CheckVersionsJob implements ShouldQueue
{
    use Queueable;

    public int $timeout = 300;

    public int $tries = 1;

    public function __construct(public Server $server) {}

    public function handle(): void
    {
        Upstream::refresh();

        Report::run($this->server);
    }
}
