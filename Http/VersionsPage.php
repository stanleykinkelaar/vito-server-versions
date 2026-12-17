<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Http;

use App\Models\Server;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

/**
 * Not named or built as a controller: Vito's architecture tests reserve both for App\Http\Controllers.
 */
class VersionsPage
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $servers = $user->currentProject->servers()
            ->orderBy('name')
            ->get()
            ->filter(fn (Server $server): bool => $user->can('view', $server))
            ->map(fn (Server $server): array => [
                'server' => $server,
                'report' => Report::latestFor($server),
                'canCheck' => $user->can('update', $server),
                'hasPhp' => $this->hasPhp($server),
                'watch' => PhpWatch::settings($server),
            ]);

        /** @var view-string $view */
        $view = 'vito-server-versions::index';

        $release = PhpRelease::planned();

        return view($view, [
            'project' => $user->currentProject,
            'servers' => $servers,
            'latest' => $this->latest($servers->pluck('report')->filter()->all()),
            'canUpdatePhp' => $servers->contains(fn (array $row): bool => $row['canCheck'] && $row['hasPhp']),
            'release' => $release,
            'releaseStarts' => $release ? PhpRelease::starts($release) : null,
            'releaseEnds' => $release ? PhpRelease::ends($release) : null,
            'releaseActive' => PhpRelease::active(),
            'followUpHours' => PhpRelease::FOLLOW_UP_HOURS,
            'phpServers' => $servers->filter(fn (array $row): bool => $row['hasPhp'])->pluck('server.name')->values()->all(),
            'watched' => $servers->filter(fn (array $row): bool => $row['hasPhp'] && $row['watch']['enabled'])->pluck('server.name')->values()->all(),
            'nightly' => $servers->filter(fn (array $row): bool => $row['hasPhp'] && $row['report']?->nightlyPhp === 'on')->pluck('server.name')->values()->all(),
            'localTimezone' => $user->timezone ?: 'UTC',
        ]);
    }

    /**
     * Plans the next PHP release. There is one plan for all servers, so only users who may update
     * a server with PHP can set it.
     */
    public function planRelease(Request $request): RedirectResponse
    {
        abort_unless($this->canPlan($request), 403);

        $validator = Validator::make($request->all(), [
            'date' => ['required', 'date_format:Y-m-d'],
            'from' => ['required', 'date_format:H:i'],
            'until' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'string', 'in:'.implode(',', DateTimeZone::listIdentifiers())],
        ]);

        if ($validator->fails()) {
            return back()->with('error', implode(' ', $validator->errors()->all()));
        }

        $plan = [
            'date' => (string) $request->input('date'),
            'from' => (string) $request->input('from'),
            'until' => (string) $request->input('until'),
            'timezone' => (string) $request->input('timezone'),
        ];

        if (PhpRelease::ends($plan)->isPast()) {
            return back()->with('error', 'That time slot is already over.');
        }

        PhpRelease::plan($plan);

        return back()->with('success', 'PHP release planned for '.PhpRelease::starts($plan)->format('l j F Y').', '.$plan['from'].'–'.$plan['until'].' '.$plan['timezone'].'.');
    }

    public function cancelRelease(Request $request): RedirectResponse
    {
        abort_unless($this->canPlan($request), 403);

        PhpRelease::cancel();

        return back()->with('success', 'Planned PHP release cancelled. Nightly PHP updates still picks it up.');
    }

    private function canPlan(Request $request): bool
    {
        $user = $request->user();

        return $user->currentProject->servers()
            ->get()
            ->contains(fn (Server $server): bool => $user->can('update', $server) && $this->hasPhp($server));
    }

    /**
     * Starts Update PHP on every server in the current project that has PHP and that the user may update.
     */
    public function updatePhp(Request $request): RedirectResponse
    {
        $user = $request->user();

        $servers = $user->currentProject->servers()
            ->orderBy('name')
            ->get()
            ->filter(fn (Server $server): bool => $user->can('update', $server) && $this->hasPhp($server));

        foreach ($servers as $server) {
            dispatch(new UpdatePhpJob($server, $request->boolean('restart_workers', true)))->onQueue('ssh');
        }

        return back()->with('success', $servers->isEmpty()
            ? 'No servers with PHP to update.'
            : 'Updating PHP on '.$servers->pluck('name')->implode(', ').'. This takes a minute or two per server; refresh this page to see the new versions.');
    }

    private function hasPhp(Server $server): bool
    {
        return $server->services()->where('type', 'php')->exists();
    }

    /**
     * The newest version of each software, and of each PHP minor version, across the given reports.
     *
     * @param  array<int, Report>  $reports
     * @return array<string, string>
     */
    private function latest(array $reports): array
    {
        $latest = [];
        $keep = function (string $key, ?string $version) use (&$latest): void {
            if ($version !== null && (! isset($latest[$key]) || version_compare(ltrim($version, 'v'), ltrim($latest[$key], 'v'), '>'))) {
                $latest[$key] = $version;
            }
        };

        foreach ($reports as $report) {
            foreach ($report->php as $php) {
                $keep('php:'.$php['minor'], $php['version']);
            }
            foreach ($report->software as $item) {
                $keep($item['name'], $item['version']);
            }
        }

        return $latest;
    }

    public function show(Request $request, Server $server): View
    {
        Gate::authorize('view', $server);

        /** @var view-string $view */
        $view = 'vito-server-versions::show';

        return view($view, [
            'server' => $server,
            'report' => Report::latestFor($server),
            'canCheck' => $request->user()->can('update', $server),
            'hasPhp' => $this->hasPhp($server),
            'watch' => PhpWatch::settings($server),
            'release' => PhpRelease::planned(),
            'releaseActive' => PhpRelease::active(),
        ]);
    }
}
