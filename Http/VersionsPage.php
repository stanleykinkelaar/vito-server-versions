<?php

declare(strict_types=1);

namespace App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Http;

use App\Models\Server;
use App\Models\Service;
use App\Plugins\PluginPage;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\CheckVersionsJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Upstream;
use DateTimeZone;
use Illuminate\Contracts\Support\Responsable;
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
    public function index(Request $request): View|Responsable
    {
        $user = $request->user();

        $upstream = Upstream::load();

        $servers = $user->currentProject->servers()
            ->with('services')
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

        $release = PhpRelease::planned();

        /** @var view-string $view */
        $view = 'vito-server-versions::index';

        return $this->page($view, 'Installed versions', [
            'project' => $user->currentProject,
            'servers' => $servers,
            'latest' => $this->latest($servers->pluck('report')->filter()->all(), $upstream),
            'upstream' => $upstream,
            'canCheckAny' => $servers->contains(fn (array $row): bool => $row['canCheck']),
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
     * Starts a version check on every server in the current project that the user may update.
     */
    public function check(Request $request): RedirectResponse
    {
        $user = $request->user();

        $servers = $user->currentProject->servers()
            ->orderBy('name')
            ->get()
            ->filter(fn (Server $server): bool => $user->can('update', $server));

        foreach ($servers as $server) {
            dispatch(new CheckVersionsJob($server))->onQueue('ssh');
        }

        return back()->with('success', $servers->isEmpty()
            ? 'No servers to check.'
            : 'Checking '.$servers->pluck('name')->implode(', ').'. This takes a few seconds per server; refresh this page to see the result.');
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
        return $server->services->contains(fn (Service $service): bool => $service->type === 'php');
    }

    /**
     * The newest version of each software across the given reports, and of each PHP minor version and Node major
     * version also what its makers have released.
     *
     * @param  array<int, Report>  $reports
     * @return array<string, string>
     */
    private function latest(array $reports, Upstream $upstream): array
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
                $keep('php:'.$php['minor'], $upstream->php($php)?->latest);
            }
            foreach ($report->software as $item) {
                $keep(self::key($item['name'], $item['version']), $item['version']);
                if ($item['name'] === 'Node') {
                    $keep(self::key('Node', $item['version']), $upstream->software('Node', $item['version'])?->latest);
                }
            }
        }

        return $latest;
    }

    /**
     * Node 22 is not behind because another server runs Node 24: both are maintained side by side.
     */
    public static function key(string $name, string $version): string
    {
        return $name === 'Node' ? $name.':'.Upstream::line($name, $version) : $name;
    }

    /**
     * Vito can show plugin pages between its own menus since the release after 4.4.0.
     *
     * @param  view-string  $view
     * @param  array<string, mixed>  $data
     */
    private function page(string $view, string $title, array $data): View|Responsable
    {
        $embedded = class_exists(PluginPage::class);
        $data['embedded'] = $embedded;

        return $embedded ? PluginPage::make($view, $data)->title($title) : view($view, $data);
    }

    public function show(Request $request, Server $server): View|Responsable
    {
        Gate::authorize('view', $server);

        /** @var view-string $view */
        $view = 'vito-server-versions::show';

        return $this->page($view, 'Installed versions - '.$server->name, [
            'server' => $server,
            'report' => Report::latestFor($server),
            'upstream' => Upstream::load(),
            'canCheck' => $request->user()->can('update', $server),
            'hasPhp' => $this->hasPhp($server),
            'watch' => PhpWatch::settings($server),
            'release' => PhpRelease::planned(),
            'releaseActive' => PhpRelease::active(),
        ]);
    }
}
