<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\Exceptions\SSHError;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use Illuminate\Http\Request;
use Throwable;

/**
 * Lets unattended-upgrades install PHP patch releases from the PHP repository every night.
 *
 * Ubuntu's unattended-upgrades only trusts the Ubuntu archive, so PHP from packages.sury.org or
 * ppa:ondrej/php, which Vito installs, is otherwise never updated unless someone runs an update.
 */
class NightlyPhp extends Action
{
    public const string LOG_TYPE = 'server-versions-nightly-php';

    public function name(): string
    {
        return 'Nightly PHP updates';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        try {
            $current = Report::latestFor($this->server)?->nightlyPhp;
        } catch (Throwable $e) {
            report($e);
            $current = null;
        }

        return DynamicForm::make([
            DynamicField::make('about')
                ->alert()
                ->label(match ($current) {
                    'on' => 'Currently on',
                    'off' => 'Currently off',
                    default => 'Current state unknown: run Check versions first',
                })
                ->description('When on, the nightly unattended upgrade also installs PHP patch releases from the PHP repository, not only Ubuntu\'s own updates. PHP-FPM restarts by itself when its package is upgraded; needrestart restarts services such as Supervisor. Only installed packages are upgraded, never a new minor version. '),
            DynamicField::make('enabled')
                ->checkbox()
                ->label('Install PHP patch releases nightly')
                ->default($current === 'on'),
        ]);
    }

    public function handle(Request $request): void
    {
        $enabled = $request->boolean('enabled');

        /** @var view-string $script */
        $script = 'vito-server-versions::nightly-php';

        try {
            $this->server->ssh()->exec(view($script, ['enabled' => $enabled]), self::LOG_TYPE, timeout: 60);
        } catch (SSHError $e) {
            $request->session()->flash('error', $e->getLog()?->getContent(30) ?? $e->getMessage());

            return;
        } catch (Throwable $e) {
            report($e);
            $request->session()->flash('error', 'Changing nightly PHP updates failed: '.$e->getMessage());

            return;
        } finally {
            Report::forget($this->server);
        }

        try {
            Report::run($this->server);
        } catch (Throwable $e) {
            report($e);
        }

        $request->session()->flash('success', 'Nightly PHP updates are now '.($enabled ? 'on' : 'off').' for '.$this->server->name.'.');
    }
}
