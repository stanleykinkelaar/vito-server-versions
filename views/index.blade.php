@extends('vito-server-versions::layout', ['title' => 'Installed versions'])

@php
    $isBehind = fn (string $key, ?string $version): bool => $version !== null
        && isset($latest[$key])
        && version_compare(ltrim($version, 'v'), ltrim($latest[$key], 'v'), '<');
@endphp

@section('content')
    <nav class="crumbs">
        <a href="{{ url('/servers') }}">← Servers</a>
    </nav>

    <header>
        <div>
            <h1>Installed versions</h1>
            <div class="muted">
                All servers in {{ $project->name }}. A version marked <span class="badge warning">behind</span> is older than
                the newest one of the same software (or PHP minor version) on another server.
            </div>
        </div>
        @if ($canUpdatePhp)
            <div class="actions">
                @include('vito-server-versions::partials.update-php-button', [
                    'action' => url('/installed-versions/update-php'),
                    'confirm' => 'Update PHP on every server with PHP? PHP-FPM reloads and the workers restart, one server at a time per queue worker.',
                    'label' => 'Update PHP on all servers',
                    'class' => 'primary',
                ])
            </div>
        @endif
    </header>

    @if ($canUpdatePhp)
        <div class="card">
            <h2>
                Planned PHP release
                @if ($releaseActive)
                    <span class="badge ok">watching every minute</span>
                @elseif ($release)
                    <span class="badge">planned</span>
                @endif
            </h2>
            <div class="body">
                @if ($release)
                    <p>
                        <strong>{{ $releaseStarts->format('l j F Y') }}, {{ $release['from'] }}–{{ $release['until'] }} {{ $release['timezone'] }}</strong>
                        @if ($release['timezone'] !== $localTimezone)
                            <span class="muted">({{ $releaseStarts->setTimezone($localTimezone)->format('H:i') }} {{ $localTimezone }})</span>
                        @endif
                        ·
                        @if ($release['source'] === 'php.net' && $release['url'])
                            <a href="{{ $release['url'] }}" target="_blank" rel="noopener">{{ $release['title'] ?? 'php.net announcement' }}</a>
                        @else
                            <span class="muted">planned by hand</span>
                        @endif
                    </p>
                    <p class="muted">
                        From {{ $releaseStarts->setTimezone($localTimezone)->format('D H:i') }} until {{ $releaseEnds->setTimezone($localTimezone)->format('D H:i') }} ({{ $localTimezone }})
                        Vito checks the PHP repository every minute and starts Update PHP as soon as the new packages are in,
                        @if ($watched !== [])
                            on {{ implode(', ', $watched) }}.
                        @else
                            but no server has PHP release watch on. Turn it on under Features › Installed versions › PHP release watch.
                        @endif
                    </p>
                    <form method="POST" action="{{ url('/installed-versions/php-release') }}" data-busy="Cancelling…" data-confirm="Cancel the planned PHP release?">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="button small">Cancel</button>
                    </form>
                @else
                    <p class="muted">
                        None planned. Vito reads php.net's news every hour and plans an announced security release by itself.
                        You can also plan one here: from the start of the slot until {{ \App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease::FOLLOW_UP_HOURS }} hours after it, Vito checks for new PHP packages every
                        minute instead of every ten and installs them straight away
                        @if ($watched !== [])
                            on {{ implode(', ', $watched) }}.
                        @else
                            on servers with PHP release watch on (none yet).
                        @endif
                    </p>
                    <form method="POST" action="{{ url('/installed-versions/php-release') }}" class="form-row">
                        @csrf
                        <label>Date <input type="date" name="date" required value="{{ now()->format('Y-m-d') }}"></label>
                        <label>From <input type="time" name="from" required value="14:00"></label>
                        <label>Until <input type="time" name="until" required value="14:30"></label>
                        <label>Timezone <input type="text" name="timezone" required value="UTC" size="16"></label>
                        <button type="submit" class="button">Plan</button>
                    </form>
                @endif
            </div>
        </div>
    @endif

    <div class="card">
        @if ($servers->isEmpty())
            <div class="empty">This project has no servers.</div>
        @else
            <div class="table-wrap">
                <table>
                    <thead>
                    <tr>
                        <th>Server</th><th>OS</th><th>PHP</th><th>Web</th><th>Redis</th><th>Database</th><th>Node</th>
                        <th>Pending updates</th><th>Checked</th><th></th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach ($servers as ['server' => $server, 'report' => $report, 'canCheck' => $canCheck, 'hasPhp' => $hasPhp, 'watch' => $watch])
                        <tr>
                            <td>
                                <a href="{{ url('/servers/'.$server->id.'/installed-versions') }}">{{ $server->name }}</a>
                                <div class="muted mono">{{ $server->ip }}</div>
                            </td>
                            @if (! $report)
                                <td colspan="7" class="muted">Not checked yet</td>
                                <td>—</td>
                            @elseif (! $report->ok)
                                <td colspan="7"><span class="badge warning">Last check failed</span></td>
                                <td title="{{ $report->checkedAt->toDayDateTimeString() }}">{{ $report->checkedAt->diffForHumans() }}</td>
                            @else
                                <td>{{ $report->os ?? '—' }}</td>
                                <td class="mono">
                                    @forelse ($report->php as $php)
                                        <div>
                                            {{ $php['version'] ?? $php['minor'] }}
                                            @if ($isBehind('php:'.$php['minor'], $php['version']))
                                                <span class="badge warning">behind</span>
                                            @endif
                                        </div>
                                    @empty
                                        —
                                    @endforelse
                                </td>
                                @foreach ([['nginx', 'Caddy'], ['Redis'], ['MySQL', 'MariaDB', 'PostgreSQL'], ['Node']] as $names)
                                    <td class="mono">
                                        @php($found = false)
                                        @foreach ($names as $name)
                                            @if ($version = $report->version($name))
                                                @php($found = true)
                                                <div>
                                                    @if (count($names) > 1)<span class="muted">{{ $name }}</span>@endif
                                                    {{ $version }}
                                                    @if ($isBehind($name, $version))
                                                        <span class="badge warning">behind</span>
                                                    @endif
                                                </div>
                                            @endif
                                        @endforeach
                                        @unless ($found) — @endunless
                                    </td>
                                @endforeach
                                <td>
                                    @if (count($report->pendingPhp()) > 0)
                                        <span class="badge warning">{{ count($report->pendingPhp()) }} PHP</span>
                                    @endif
                                    @if ($report->securityCount() > 0)
                                        <span class="badge danger">{{ $report->securityCount() }} security</span>
                                    @endif
                                    @if (count($report->pending) > 0)
                                        <span class="badge">{{ count($report->pending) }} total</span>
                                    @else
                                        <span class="badge ok">none</span>
                                    @endif
                                    @if ($hasPhp && $report->nightlyPhp !== null)
                                        <div class="muted" style="font-size: 12px; margin-top: 4px">Nightly PHP updates {{ $report->nightlyPhp }}</div>
                                    @endif
                                    @if ($hasPhp && $watch['enabled'])
                                        <div class="muted" style="font-size: 12px">PHP release watch {{ $watch['from'] }}–{{ $watch['until'] }}</div>
                                    @endif
                                </td>
                                <td title="{{ $report->checkedAt->toDayDateTimeString() }}">{{ $report->checkedAt->diffForHumans() }}</td>
                            @endif
                            <td>
                                @if ($canCheck)
                                    <div class="actions">
                                        @include('vito-server-versions::partials.check-button', ['class' => 'small', 'label' => 'Check'])
                                        @if ($hasPhp)
                                            @include('vito-server-versions::partials.update-php-button', ['class' => 'small'])
                                        @endif
                                    </div>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>

    <p class="muted" style="font-size: 13px">
        Open a server for exact package versions. Each check connects over SSH and takes a few seconds per server.
        <strong>Update PHP</strong> refreshes the package lists, upgrades only the PHP packages that are installed, reloads
        PHP-FPM, restarts the workers and checks again; it runs in the background and takes a minute or two per server.
    </p>
@endsection
