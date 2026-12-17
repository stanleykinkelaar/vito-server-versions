<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\Check;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\NightlyPhp;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\PhpWatchAction;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\UpdatePhp;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console\WatchPhpCommand;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Http\VersionsPage;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Route;
use Throwable;

class Plugin extends AbstractPlugin
{
    protected string $name = 'Server Versions';

    protected string $description = 'Shows the exact installed versions of PHP, nginx, Redis, Node and the OS, plus pending security updates, and installs PHP security releases in one click';

    /**
     * Vito disables a plugin that throws during boot, so registration failures are reported instead.
     *
     * Registrations live in config, so `php artisan optimize` writes them into the config cache
     * and the next boot starts with them already present. The feature and the action are each
     * registered only when missing, because the core registrars throw "already exists" otherwise.
     * They are checked independently since the cache can hold the feature without the action.
     * The routes are guarded too: they never throw, but `php artisan optimize` caches them as well,
     * and registering them again would list every route twice. RegisterViews needs no guard: it
     * overwrites its config key and never throws.
     */
    public function boot(): void
    {
        try {
            RegisterViews::make('vito-server-versions')
                ->path(__DIR__.'/views')
                ->register();

            $features = config('server.features') ?? [];

            if (! isset($features['server-versions'])) {
                RegisterServerFeature::make('server-versions')
                    ->label('Installed versions')
                    ->description('Show exact versions of PHP, nginx, Redis, Node and pending updates')
                    ->register();
            }

            $actions = config('server.features.server-versions.actions') ?? [];

            $register = [
                'check' => ['Check versions', Check::class],
                'update-php' => ['Update PHP', UpdatePhp::class],
                'nightly-php' => ['Nightly PHP updates', NightlyPhp::class],
                'php-watch' => ['PHP release watch', PhpWatchAction::class],
            ];

            foreach ($register as $action => [$label, $handler]) {
                if (! isset($actions[$action])) {
                    RegisterServerFeatureAction::make('server-versions', $action)
                        ->label($label)
                        ->handler($handler)
                        ->register();
                }
            }

            if (! in_array(WatchPhpCommand::class, RegisterCommand::get(), true)) {
                RegisterCommand::make(WatchPhpCommand::class)->register();
            }

            $this->schedule();

            if (! Route::has('server-versions.index')) {
                Route::middleware(['web', 'auth', 'has-project'])->group(function (): void {
                    Route::get('/installed-versions', [VersionsPage::class, 'index'])
                        ->name('server-versions.index');
                    Route::get('/servers/{server}/installed-versions', [VersionsPage::class, 'show'])
                        ->name('server-versions.show');
                    Route::post('/installed-versions/update-php', [VersionsPage::class, 'updatePhp'])
                        ->name('server-versions.update-php');
                    Route::post('/installed-versions/php-release', [VersionsPage::class, 'planRelease'])
                        ->name('server-versions.php-release');
                    Route::delete('/installed-versions/php-release', [VersionsPage::class, 'cancelRelease'])
                        ->name('server-versions.php-release.cancel');
                });

                // Names given after a route is added are only indexed on refresh, and Route::has() reads that index.
                Route::getRoutes()->refreshNameLookups();
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Plugins boot after the console kernel has defined its schedule, so the watch is added when the
     * schedule is resolved by schedule:run (or straight away if it already was). The container flag
     * keeps a second boot from scheduling it twice.
     */
    private function schedule(): void
    {
        if (app()->bound('server-versions.scheduled')) {
            return;
        }
        app()->instance('server-versions.scheduled', true);

        $add = function (Schedule $schedule): void {
            $schedule->command('server-versions:watch-php')
                // The command reads php.net once an hour and polls the servers only during a planned PHP release.
                ->everyMinute()
                ->withoutOverlapping(30)
                // SSH polls must not hold up Vito's own every-minute tasks such as backups.
                ->runInBackground();
        };

        if (app()->resolved(Schedule::class)) {
            $add(app(Schedule::class));
        } else {
            app()->afterResolving(Schedule::class, $add);
        }
    }
}
