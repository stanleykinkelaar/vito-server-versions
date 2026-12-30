@extends('vito-server-versions::layout', ['title' => 'Installed versions'])

@php
    $isBehind = fn (string $key, ?string $version): bool => $version !== null
        && isset($latest[$key])
        && version_compare(ltrim($version, 'v'), ltrim($latest[$key], 'v'), '<');
    $versionKey = \App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Http\VersionsPage::key(...);
@endphp

@section('content')
    @unless ($embedded)
        <nav class="crumbs">
            <a href="{{ url('/servers') }}">← Servers</a>
        </nav>
    @endunless

    <header>
        <div>
            <h1>Installed versions</h1>
            <div class="muted">
                All servers in {{ $project->name }}. Checked every morning. <span class="badge warning">behind</span> means a newer patch is out,
                or runs on another server.
            </div>
        </div>
        @if ($canCheckAny)
            <div class="actions">
                <form method="POST" action="{{ url('/installed-versions/check') }}" data-check>
                    @csrf
                    <button type="submit" class="button">Check all servers</button>
                </form>
                @if ($canUpdatePhp)
                @include('vito-server-versions::partials.update-php-button', [
                    'action' => url('/installed-versions/update-php'),
                    'confirm' => 'Update PHP on every server with PHP? PHP-FPM reloads and the workers restart, one server at a time per queue worker.',
                    'label' => 'Update PHP on all servers',
                    'class' => 'primary',
                ])
                @endif
            </div>
        @endif
    </header>

    @if ($release && $phpServers !== [])
        <div class="notice">
            <strong>PHP security release {{ $releaseActive ? 'now' : 'on '.$releaseStarts->format('l j F Y') }}, {{ $release['from'] }}–{{ $release['until'] }} {{ $release['timezone'] }}.</strong>
            @if ($watched !== [])
                Vito installs it on {{ implode(', ', $watched) }} as soon as the packages are out.
            @else
                No server has PHP release watch on, so nothing installs it right away.
            @endif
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
                                <td>
                                    {{ $report->os ?? '—' }}
                                    @include('vito-server-versions::partials.lifecycle', ['lifecycle' => $upstream->os($report->os)])
                                </td>
                                <td class="mono">
                                    @forelse ($report->php as $php)
                                        <div>
                                            {{ $php['version'] ?? $php['minor'] }}
                                            @if ($isBehind('php:'.$php['minor'], $php['version']))
                                                <span class="badge warning" title="Newest: {{ $latest['php:'.$php['minor']] }}">behind</span>
                                            @endif
                                            @include('vito-server-versions::partials.lifecycle', ['lifecycle' => $upstream->php($php)])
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
                                                    @if ($isBehind($key = $versionKey($name, $version), $version))
                                                        <span class="badge warning" title="Newest: {{ $latest[$key] }}">behind</span>
                                                    @endif
                                                    @include('vito-server-versions::partials.lifecycle', ['lifecycle' => $upstream->software($name, $version)])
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
                                    @if ($server->auto_update)
                                        <div class="muted small" style="margin-top: 4px">Vito installs all updates automatically</div>
                                    @elseif ($hasPhp && $report->nightlyPhp !== null)
                                        <div class="muted" style="font-size: 12px; margin-top: 4px">Nightly PHP updates {{ $report->nightlyPhp }}</div>
                                    @endif
                                    @if ($hasPhp && $watch['enabled'])
                                        <div class="muted" style="font-size: 12px">PHP release watch on</div>
                                    @endif
                                </td>
                                <td title="{{ $report->checkedAt->toDayDateTimeString() }}">
                                    {{ $report->checkedAt->diffForHumans() }}
                                    @if ($report->stale())
                                        <span class="badge warning">old</span>
                                    @endif
                                </td>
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

    @if ($phpServers !== [])
        <details class="card">
            <summary>How PHP updates work</summary>
            <div class="steps">
                <div>
                    <h3>
                        1. Announced security releases
                        @if ($releaseActive)
                            <span class="badge ok">checking every minute</span>
                        @elseif ($release)
                            <span class="badge">planned</span>
                        @endif
                    </h3>
                    <p>
                        PHP announces its security releases a day ahead, with a date and a time slot. Vito reads
                        <a href="https://www.php.net/" target="_blank" rel="noopener">php.net</a> every hour and plans them by itself.
                        From the start of the slot until {{ $followUpHours }} hours after it, Vito checks every minute and installs
                        the new PHP packages as soon as they are out.
                    </p>
                    @if ($release)
                        <p>
                            <strong>Next: {{ $releaseStarts->format('l j F Y') }}, {{ $release['from'] }}–{{ $release['until'] }} {{ $release['timezone'] }}</strong>
                            @if ($release['timezone'] !== $localTimezone)
                                <span class="muted">({{ $releaseStarts->setTimezone($localTimezone)->format('H:i') }}–{{ $releaseEnds->setTimezone($localTimezone)->format('H:i') }} {{ $localTimezone }}, including the follow-up)</span>
                            @endif
                            <br>
                            @if ($release['source'] === 'php.net' && $release['url'])
                                <a href="{{ $release['url'] }}" target="_blank" rel="noopener">{{ $release['title'] ?? 'php.net announcement' }}</a>
                            @else
                                <span class="muted">Planned by hand.</span>
                            @endif
                        </p>
                    @else
                        <p class="muted">No release is announced at the moment.</p>
                    @endif
                    <p class="muted">
                        @if ($watched !== [])
                            Installs on: {{ implode(', ', $watched) }}.
                        @else
                            No server has it on yet.
                        @endif
                        Per server: Features › Installed versions › PHP release watch.
                    </p>
                    @if ($canUpdatePhp)
                        @if ($release)
                            <form method="POST" action="{{ url('/installed-versions/php-release') }}" data-busy="Cancelling…" data-confirm="Cancel the planned PHP release? Vito will not install it as soon as it is out; Nightly PHP updates still picks it up.">
                                @csrf
                                @method('DELETE')
                                <button type="submit" class="button small">Cancel this release</button>
                            </form>
                        @else
                            <details>
                                <summary>Plan one by hand</summary>
                                <form method="POST" action="{{ url('/installed-versions/php-release') }}" class="form-row">
                                    @csrf
                                    <label>Date <input type="date" name="date" required value="{{ now()->format('Y-m-d') }}"></label>
                                    <label>From <input type="time" name="from" required value="14:00"></label>
                                    <label>Until <input type="time" name="until" required value="14:30"></label>
                                    <label>Timezone <input type="text" name="timezone" required value="UTC" size="12"></label>
                                    <button type="submit" class="button">Plan</button>
                                </form>
                            </details>
                        @endif
                    @endif
                </div>
                <div>
                    <h3>2. Everything else, at night</h3>
                    <p>
                        Other PHP updates, such as rebuilds of the PHP repository's packages, are installed with the nightly
                        unattended upgrade. PHP-FPM restarts by itself.
                    </p>
                    <p class="muted">
                        @if ($nightly !== [])
                            On: {{ implode(', ', $nightly) }}.
                        @else
                            No server has it on yet.
                        @endif
                        Per server: Features › Installed versions › Nightly PHP updates.
                    </p>
                </div>
                <div>
                    <h3>3. Right now, by hand</h3>
                    <p>
                        <strong>Update PHP</strong> in a server's row, or <strong>Update PHP on all servers</strong> at the top,
                        refreshes the package lists, upgrades only the installed PHP packages, reloads PHP-FPM, restarts the
                        workers and checks again. It takes a minute or two per server.
                    </p>
                </div>
            </div>
        </details>
    @endif

    <p class="muted" style="font-size: 13px">
        Open a server for exact package versions. Newest versions and end-of-life dates come from
        <a href="https://endoflife.date" target="_blank" rel="noopener">endoflife.date</a>.
    </p>
@endsection
