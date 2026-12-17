<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions;

use App\DTOs\DynamicField;
use App\DTOs\DynamicForm;
use App\ServerFeatures\Action;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use Carbon\CarbonImmutable;
use DateTimeZone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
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
        } catch (Throwable $e) {
            report($e);

            return null;
        }

        $state = DynamicField::make('about')
            ->alert()
            ->label($settings['enabled']
                ? 'On, between '.$settings['from'].' and '.$settings['until'].' ('.$settings['timezone'].')'
                : 'Off')
            ->description('Every ten minutes Vito refreshes only the PHP repository\'s package list on this server. When new PHP packages appear within the time window, it starts Update PHP by itself (once per hour at most) and logs it as "'.PhpWatch::LOG_TYPE.'". Outside the window, Nightly PHP updates picks the release up. During a planned PHP release (php.net announcements are planned by themselves; see Installed versions) Vito checks every minute and ignores the window. '
                .($last ? 'Last poll '.CarbonImmutable::parse($last['at'])->diffForHumans().': '.$last['result'].'. ' : ''));

        return DynamicForm::make([
            $state,
            DynamicField::make('enabled')
                ->checkbox()
                ->label('Install new PHP releases automatically within the time window')
                ->default($settings['enabled']),
            DynamicField::make('from')->text()->label('From')->default($settings['from'])->placeholder('07:00')->third(),
            DynamicField::make('until')->text()->label('Until')->default($settings['until'])->placeholder('23:00')->third(),
            DynamicField::make('timezone')->text()->label('Timezone')->default($settings['timezone'])->third(),
        ]);
    }

    public function handle(Request $request): void
    {
        $validator = Validator::make($request->all(), [
            'from' => ['required', 'date_format:H:i'],
            'until' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'string', 'in:'.implode(',', DateTimeZone::listIdentifiers())],
        ]);

        if ($validator->fails()) {
            $request->session()->flash('error', implode(' ', $validator->errors()->all()));

            return;
        }

        $settings = [
            'enabled' => $request->boolean('enabled'),
            'from' => (string) $request->input('from'),
            'until' => (string) $request->input('until'),
            'timezone' => (string) $request->input('timezone'),
        ];

        PhpWatch::save($this->server, $settings);

        $request->session()->flash('success', $settings['enabled']
            ? 'PHP release watch is on for '.$this->server->name.', between '.$settings['from'].' and '.$settings['until'].' ('.$settings['timezone'].').'
            : 'PHP release watch is off for '.$this->server->name.'.');
    }
}
