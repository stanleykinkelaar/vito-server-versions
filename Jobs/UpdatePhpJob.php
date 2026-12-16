<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs;

use App\Actions\Worker\RestartAllWorkers;
use App\Enums\WorkerStatus;
use App\Models\Server;
use App\Models\ServerLog;
use App\Traits\UniqueQueue;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * Upgrades the installed PHP packages, reloads PHP-FPM, restarts the server's workers so queue
 * workers run the new binary too, and stores a fresh version check.
 *
 * It takes the same per-server lock as Vito's own SSH jobs, so it never runs during a server update.
 */
class UpdatePhpJob implements ShouldQueue
{
    use Queueable;
    use UniqueQueue;

    public const string LOG_TYPE = 'server-versions-update-php';

    public int $timeout = 900;

    public function __construct(public Server $server, public bool $restartWorkers = true) {}

    protected function lockSeconds(): int
    {
        return 900;
    }

    public function handle(): void
    {
        $this->run('server-'.$this->server->id, function (): void {
            /** @var view-string $script */
            $script = 'vito-server-versions::update-php';

            try {
                $this->server->ssh()->exec(view($script), self::LOG_TYPE, timeout: 600);
            } finally {
                Report::forget($this->server);
            }

            if ($this->restartWorkers && $this->hasWorkers()) {
                app(RestartAllWorkers::class)->restart($this->server);
            }

            try {
                Report::run($this->server);
            } catch (Throwable $e) {
                // The update itself succeeded; the versions page just shows the previous check.
                report($e);
            }
        });
    }

    public function failed(Throwable $e): void
    {
        Report::forget($this->server);

        ServerLog::log($this->server, self::LOG_TYPE.'-failed', $e->getMessage());
    }

    private function hasWorkers(): bool
    {
        return $this->server->workers()
            ->whereNull('component_id')
            ->whereNotIn('status', [WorkerStatus::CREATING, WorkerStatus::DELETING])
            ->exists();
    }
}
