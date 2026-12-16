<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use Illuminate\Http\Request;
use Throwable;

class UpdatePhp extends Action
{
    public function name(): string
    {
        return 'Update PHP';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        $about = DynamicField::make('about')
            ->alert()
            ->label('Installs the newest patch release of every installed PHP package')
            ->description('Runs apt-get update, upgrades only the PHP packages that are already installed (never a new minor version), reloads PHP-FPM without dropping requests, then checks the versions again. The result is in Logs as "server-versions-update-php". ');

        try {
            $report = Report::latestFor($this->server);
        } catch (Throwable $e) {
            report($e);
            $report = null;
        }

        $fields = [$about];

        if ($report?->ok) {
            $pending = $report->pendingPhp();
            $fields[] = DynamicField::make('pending')
                ->alert()
                ->label($pending === []
                    ? 'No PHP updates pending at the last check ('.$report->checkedAt->diffForHumans().')'
                    : count($pending).' PHP '.(count($pending) === 1 ? 'package' : 'packages').' can be upgraded (last check '.$report->checkedAt->diffForHumans().')')
                ->description($pending === []
                    ? 'The check does not refresh the package lists; this update does, so a release from the last hours is still installed. '
                    : implode(', ', array_map(fn (array $update): string => $update['package'].' '.$update['available'], array_slice($pending, 0, 6))).(count($pending) > 6 ? ', …' : '').' ')
                ->link('Open installed versions', url('/servers/'.$this->server->id.'/installed-versions'));
        }

        $fields[] = DynamicField::make('restart_workers')
            ->checkbox()
            ->label('Restart this server\'s workers afterwards, so queue workers run the new PHP too')
            ->default(true);

        return DynamicForm::make($fields);
    }

    public function handle(Request $request): void
    {
        dispatch(new UpdatePhpJob($this->server, $request->boolean('restart_workers', true)))->onQueue('ssh');

        $request->session()->flash('success', 'Updating PHP on '.$this->server->name.'. This takes a minute; the result appears under Logs and on Installed versions.');
    }
}
