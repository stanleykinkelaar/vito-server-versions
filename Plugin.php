<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions;

use App\Plugins\AbstractPlugin;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterNavigationItem;
use App\Plugins\RegisterServerFeature;
use App\Plugins\RegisterServerFeatureAction;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\Check;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\NightlyPhp;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\PhpWatchAction;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\UpdatePhp;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console\CheckVersionsCommand;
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

            foreach ([WatchPhpCommand::class, CheckVersionsCommand::class] as $command) {
                if (! in_array($command, RegisterCommand::get(), true)) {
                    RegisterCommand::make($command)->register();
                }
            }

            $this->schedule();
            $this->navigation();

            // The newest route: a route list cached by an older version of the plugin lacks it.
            if (! Route::has('server-versions.check-all')) {
                Route::middleware(['web', 'auth', 'has-project'])->group(function (): void {
                    Route::get('/installed-versions', [VersionsPage::class, 'index'])
                        ->name('server-versions.index');
                    Route::get('/servers/{server}/installed-versions', [VersionsPage::class, 'show'])
                        ->name('server-versions.show');
                    Route::post('/installed-versions/check', [VersionsPage::class, 'check'])
                        ->name('server-versions.check-all');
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
     * Menu items exist since Vito 4.4.0. Vito empties the list on every boot, so nothing is cached here.
     */
    private function navigation(): void
    {
        if (! class_exists(RegisterNavigationItem::class) || isset(RegisterNavigationItem::get()['server-versions'])) {
            return;
        }

        // After Servers (100) in the main menu, and after Security (250) in the server menu.
        RegisterNavigationItem::make('server-versions')
            ->label('Installed versions')
            ->url('/installed-versions')
            ->icon('package-check')
            ->order(110)
            ->register();

        RegisterNavigationItem::make('server-versions-server')
            ->label('Installed versions')
            ->url('/servers/{server}/installed-versions')
            ->icon('package-check')
            ->order(260)
            ->server()
            ->register();
    }

    /**
     * Plugins boot after the console kernel has defined its schedule, so the commands are added when the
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

            // After Ubuntu's own nightly upgrades, which run between 06:00 and 07:00.
            $schedule->command('server-versions:check')->dailyAt('07:30');
        };

        if (app()->resolved(Schedule::class)) {
            $add(app(Schedule::class));
        } else {
            app()->afterResolving(Schedule::class, $add);
        }
    }
}
