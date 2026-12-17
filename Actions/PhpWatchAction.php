<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Throwable;

class PhpWatchAction extends Action
{
    public function name(): string
    {
        return 'PHP release watch';
    }

    public function active(): bool
    {
        return true;
    }

    public function form(): ?DynamicForm
    {
        try {
            $settings = PhpWatch::settings($this->server);
            $last = PhpWatch::last($this->server);
            $release = PhpRelease::planned();
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $next = $release
            ? 'Next planned release: '.PhpRelease::starts($release)->format('l j F Y').', '.$release['from'].'–'.$release['until'].' '.$release['timezone'].'. '
            : 'No release is planned at the moment. ';

        return DynamicForm::make([
            DynamicField::make('about')
                ->alert()
                ->label($settings['enabled'] ? 'On' : 'Off')
                ->description('PHP announces its security releases a day ahead with a date and a time slot. Vito reads php.net\'s news every hour and plans them by itself. From the start of the slot until '.PhpRelease::FOLLOW_UP_HOURS.' hours after it, Vito checks this server\'s PHP repository every minute and starts Update PHP as soon as the new packages are in. Outside a planned release it does nothing; Nightly PHP updates picks up everything else. '
                    .$next
                    .($last ? 'Last check '.CarbonImmutable::parse($last['at'])->diffForHumans().': '.$last['result'].'.' : '')),
            DynamicField::make('enabled')
                ->checkbox()
                ->label('Install announced PHP releases on this server as soon as they are out')
                ->default($settings['enabled']),
        ]);
    }

    public function handle(Request $request): void
    {
        $enabled = $request->boolean('enabled');

        PhpWatch::save($this->server, $enabled);

        $request->session()->flash('success', $enabled
            ? 'PHP release watch is on for '.$this->server->name.'. Announced PHP releases are installed as soon as they are out.'
            : 'PHP release watch is off for '.$this->server->name.'.');
    }
}
