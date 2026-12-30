@extends('vito-server-versions::layout', ['title' => 'Installed versions · '.$server->name])

@section('content')
    @unless ($embedded)
    <nav class="crumbs">
        <a href="{{ url('/servers/'.$server->id) }}">← {{ $server->name }}</a>
        <span>·</span>
        <a href="{{ url('/installed-versions') }}">All servers</a>
    </nav>
    @endunless

    <header>
        <div>
            <h1>Installed versions</h1>
            <div class="muted">
                {{ $server->name }} · {{ $server->ip }}
                @if ($report)
                    · checked <span title="{{ $report->checkedAt->toDayDateTimeString() }}">{{ $report->checkedAt->diffForHumans() }}</span>
                    @if ($report->stale())
                        <span class="badge warning">old</span>
                    @endif
                @endif
            </div>
        </div>
        <div class="actions">
            @if ($report)
                <a class="button" href="{{ url('/servers/'.$server->id.'/logs/'.$report->logId) }}" target="_blank">Raw output</a>
            @endif
            @if ($canCheck && $hasPhp)
                @include('vito-server-versions::partials.update-php-button')
            @endif
            @if ($canCheck)
                @include('vito-server-versions::partials.check-button')
            @endif
        </div>
    </header>

    @if (! $report)
        <div class="card"><div class="empty">This server has not been checked yet.@if ($canCheck) Click <strong>Check now</strong>.@endif</div></div>
    @elseif (! $report->ok)
        <div class="notice warning">
            The last check failed. Open the raw output for details, or run the check again.
        </div>
    @else
        @if (count($report->pendingPhp()) > 0)
            <div class="notice warning">
                {{ count($report->pendingPhp()) }} PHP {{ \Illuminate\Support\Str::plural('package', count($report->pendingPhp())) }} can be upgraded.
                @if ($canCheck) Click <strong>Update PHP</strong> to install {{ count($report->pendingPhp()) === 1 ? 'it' : 'them' }}.@endif
            </div>
        @endif

        @if ($report->securityCount() > 0)
            <div class="notice warning">
                {{ $report->securityCount() }} security {{ \Illuminate\Support\Str::plural('update', $report->securityCount()) }} pending.
                <a href="{{ url('/servers/'.$server->id.'/security') }}">Open Security</a> to install all updates.
            </div>
        @endif

        <div class="card">
            <h2>System</h2>
            <dl class="grid" style="margin: 0">
                <div><dt>OS</dt><dd>{{ $report->os ?? '—' }} @include('vito-server-versions::partials.lifecycle', ['lifecycle' => $upstream->os($report->os)])</dd></div>
                <div><dt>Kernel</dt><dd class="mono">{{ $report->kernel ?? '—' }}</dd></div>
                <div>
                    <dt>Unattended upgrades</dt>
                    <dd>
                        @if ($report->unattendedUpgrades === 'enabled')
                            <span class="badge ok">enabled</span>
                        @else
                            <span class="badge warning">{{ $report->unattendedUpgrades ?? 'unknown' }}</span>
                        @endif
                    </dd>
                </div>
                <div><dt>Last apt update</dt><dd class="mono">{{ $report->lastAptUpdate ?? 'unknown' }}</dd></div>
                <div>
                    <dt>Vito's automatic updates</dt>
                    <dd>
                        <span class="badge {{ $server->auto_update ? 'ok' : '' }}">{{ $server->auto_update ? 'on' : 'off' }}</span>
                        <div class="muted small" style="font-weight: 400">
                            @if ($server->auto_update)
                                Installs every update, PHP included
                            @else
                                <a href="{{ url('/servers/'.$server->id.'/security') }}">Turn on in Security</a>
                            @endif
                        </div>
                    </dd>
                </div>
                @if ($hasPhp)
                    <div>
                        <dt>Nightly PHP updates</dt>
                        <dd>
                            @if ($report->nightlyPhp === 'on')
                                <span class="badge ok">on</span>
                            @else
                                <span class="badge {{ $server->auto_update ? '' : 'warning' }}">{{ $report->nightlyPhp ?? 'unknown' }}</span>
                                <div class="muted small" style="font-weight: 400"><a href="{{ url('/servers/'.$server->id.'/features') }}">Features</a> › Installed versions › Nightly PHP updates</div>
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt>PHP release watch</dt>
                        <dd>
                            @if ($watch['enabled'])
                                <span class="badge ok">on</span>
                                <div class="muted" style="font-size: 12px; font-weight: 400">
                                    @if ($releaseActive)
                                        Planned PHP release: checking every minute
                                    @elseif ($release)
                                        Next planned release {{ $release['date'] }} {{ $release['from'] }}–{{ $release['until'] }} {{ $release['timezone'] }}
                                    @else
                                        Installs announced PHP releases as soon as they are out
                                    @endif
                                </div>
                            @else
                                <span class="badge">off</span>
                                <div class="muted small" style="font-weight: 400"><a href="{{ url('/servers/'.$server->id.'/features') }}">Features</a> › Installed versions › PHP release watch</div>
                            @endif
                        </dd>
                    </div>
                @endif
            </dl>
        </div>

        <div class="card">
            <h2>PHP</h2>
            @if ($report->php === [])
                <div class="empty">No PHP versions found.</div>
            @else
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Version</th><th>Newest</th><th>Security fixes until</th><th>CLI package</th><th>FPM package</th><th>FPM</th></tr></thead>
                        <tbody>
                        @foreach ($report->php as $php)
                            @php($lifecycle = $upstream->php($php))
                            <tr>
                                <td class="mono">{{ $php['version'] ?? $php['minor'] }}</td>
                                <td class="mono">{{ $lifecycle?->latest ?? '—' }}</td>
                                <td>{{ $lifecycle?->endOfLife?->format('j M Y') ?? '—' }} @include('vito-server-versions::partials.lifecycle', ['dateShown' => true])</td>
                                <td class="mono">{{ $php['cli'] ?? '—' }}</td>
                                <td class="mono">{{ $php['fpm'] ?? '—' }}</td>
                                <td>
                                    @if ($php['fpm_status'] === 'active')
                                        <span class="badge ok">active</span>
                                    @elseif ($php['fpm_status'])
                                        <span class="badge">{{ $php['fpm_status'] }}</span>
                                    @else
                                        —
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="card">
            <h2>Software</h2>
            @if ($report->software === [])
                <div class="empty">None of the tracked software was found.</div>
            @else
                <table>
                    <thead><tr><th>Name</th><th>Version</th><th>Newest</th><th>Security fixes until</th></tr></thead>
                    <tbody>
                    @foreach ($report->software as $item)
                        @php($lifecycle = $upstream->software($item['name'], $item['version']))
                        <tr>
                            <td>{{ $item['name'] }}</td>
                            <td class="mono">{{ $item['version'] }}</td>
                            <td class="mono">{{ $lifecycle?->latest ?? '—' }}</td>
                            <td>{{ $lifecycle?->endOfLife?->format('j M Y') ?? '—' }} @include('vito-server-versions::partials.lifecycle', ['dateShown' => true])</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>

        <div class="card">
            <h2>Pending updates <span class="muted" style="font-weight: 400">php, nginx, redis, mysql, mariadb, openssl</span></h2>
            @if ($report->pending === [])
                <div class="empty">No pending updates.</div>
            @else
                <div class="table-wrap">
                    <table>
                        <thead><tr><th>Package</th><th>Installed</th><th>Available</th><th>Source</th></tr></thead>
                        <tbody>
                        @foreach ($report->pending as $update)
                            <tr>
                                <td>
                                    <span class="mono">{{ $update['package'] }}</span>
                                    @if ($update['security'])
                                        <span class="badge danger">security</span>
                                    @endif
                                </td>
                                <td class="mono">{{ $update['installed'] ?? '—' }}</td>
                                <td class="mono">{{ $update['available'] }}</td>
                                <td class="mono muted">{{ $update['source'] }}</td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <p class="muted" style="font-size: 13px">
            Distribution packages often backport security fixes without changing the upstream version. When checking a CVE,
            compare against the package version, not only the version PHP or nginx reports.
        </p>
    @endif
@endsection
