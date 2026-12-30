<?php

use App\Enums\ServerStatus;
use App\Facades\SSH;
use App\Models\Server;
use App\Models\User;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console\CheckVersionsCommand;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\CheckVersionsJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Plugin;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Upstream;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

require_once __DIR__.'/page.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('local');
    Storage::fake(config('core.logs_disk'));
    Cache::flush();
    $this->travelTo(CarbonImmutable::parse('2026-12-31 12:00:00', 'UTC'));

    (new Plugin)->boot();
    foreach (RegisterViews::get() as $name => $path) {
        View::addNamespace($name, $path);
    }
});

function fakeUpstream(array $other = []): void
{
    $releases = fn (array $rows): array => ['result' => ['releases' => array_map(
        fn (array $row): array => ['name' => $row[0], 'eolFrom' => $row[1], 'latest' => ['name' => $row[2]]], $rows,
    )]];

    Http::preventStrayRequests();
    Http::fake([...[
        Upstream::URL.'php/' => Http::response($releases([['8.4', '2028-12-31', '8.4.29'], ['8.3', '2027-12-31', '8.3.38'], ['8.1', '2025-12-31', '8.1.34']])),
        Upstream::URL.'nodejs/' => Http::response($releases([['24', '2028-04-30', '24.24.0'], ['22', '2027-04-30', '22.30.0']])),
        Upstream::URL.'mysql/' => Http::response($releases([['8.4', '2032-04-30', '8.4.9'], ['8.0', '2026-04-30', '8.0.46']])),
        Upstream::URL.'ubuntu/' => Http::response($releases([['24.04', '2029-05-31', '24.04.4']])),
        Upstream::URL.'debian/' => Http::response($releases([['12', '2028-06-30', '12.15']])),
    ], ...$other]);
}

function php(string $minor, ?string $package): array
{
    return ['minor' => $minor, 'version' => $minor.'.1', 'cli' => null, 'fpm' => $package, 'fpm_status' => 'active'];
}

test('release lines get their newest patch and end of life', function () {
    fakeUpstream();
    Upstream::refresh();
    $upstream = Upstream::load();

    expect($upstream->php(php('8.4', '8.4.27-1+ubuntu24.04.1+deb.sury.org+1'))->latest)->toBe('8.4.29')
        ->and($upstream->php(php('8.1', null))->ended())->toBeTrue()
        ->and($upstream->software('Node', 'v22.11.0')->latest)->toBe('22.30.0')
        ->and($upstream->software('Node', 'v22.11.0')->endsSoon())->toBeTrue()
        ->and($upstream->software('Node', 'v24.1.0')->endsSoon())->toBeFalse()
        ->and($upstream->os('Ubuntu 24.04.3 LTS')->ended())->toBeFalse()
        ->and($upstream->os('Debian GNU/Linux 12 (bookworm)')->latest)->toBe('12.15')
        ->and($upstream->software('nginx', '1.24.0'))->toBeNull();
});

test('packages the distribution backports fixes to are not judged by upstream', function () {
    fakeUpstream();
    Upstream::refresh();

    expect(Upstream::load()->php(php('8.3', '8.3.6-0ubuntu0.24.04.13')))->toBeNull()
        ->and(Upstream::load()->software('MySQL', '8.0.43-0ubuntu0.24.04.1'))->toBeNull()
        ->and(Upstream::load()->software('MySQL', '8.0.43')->ended())->toBeTrue();
});

test('one product that fails keeps its old data and the others are still read', function () {
    Exceptions::fake();
    Storage::disk('local')->put('server-versions/upstream.json', json_encode(['PHP' => ['8.4' => ['latest' => '8.4.1', 'eol' => null]]]));
    fakeUpstream([Upstream::URL.'php/' => Http::response('', 500)]);

    Upstream::refresh();

    expect(Upstream::load()->php(php('8.4', null))->latest)->toBe('8.4.1')
        ->and(Upstream::load()->software('Node', 'v22.1.0')->latest)->toBe('22.30.0');
});

test('upstream is read once a day, and never by a page', function () {
    fakeUpstream();
    page($this->actingAs($this->user)->get('/installed-versions'));
    Http::assertNothingSent();

    Upstream::refresh();
    Upstream::refresh();
    Http::assertSentCount(5);
});

test('the pages show what is behind upstream or at its end of life', function () {
    fakeUpstream();
    SSH::fake(file_get_contents(__DIR__.'/fixtures/check-output.txt'));

    (new CheckVersionsJob($this->server))->handle();

    page($this->actingAs($this->user)->get('/installed-versions'))
        ->assertSee('Newest: 8.4.29')
        ->assertSee('Newest: 22.30.0')
        ->assertSee('ends 30 Apr 2027');
    page($this->actingAs($this->user)->get('/servers/'.$this->server->id.'/installed-versions'))
        ->assertSee('8.3.38')
        ->assertSee('31 Dec 2028');
});

test('a check older than two days is marked old', function () {
    $report = fn (string $at) => Report::parse('', 1, CarbonImmutable::parse($at, 'UTC'));

    expect($report('2026-12-30 07:30')->stale())->toBeFalse()
        ->and($report('2026-12-29 07:30')->stale())->toBeTrue();
});

test('every server that is ready is checked each morning', function () {
    Bus::fake();
    $this->server->update(['status' => ServerStatus::READY]);
    Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->user->current_project_id, 'status' => ServerStatus::DISCONNECTED]);

    app(ConsoleKernel::class)->registerCommand(app(CheckVersionsCommand::class));
    $this->artisan('server-versions:check')->assertSuccessful();

    Bus::assertDispatchedTimes(CheckVersionsJob::class, 1);
    Bus::assertDispatched(CheckVersionsJob::class, fn (CheckVersionsJob $job) => $job->server->is($this->server) && $job->queue === 'ssh');
});

test('check all covers only servers the user may update', function () {
    Bus::fake();
    $stranger = User::factory()->create();
    $stranger->ensureHasDefaultProject();

    $this->actingAs($stranger)->post('/installed-versions/check')->assertSessionHas('success', 'No servers to check.');
    Bus::assertNothingDispatched();

    $this->actingAs($this->user)->post('/installed-versions/check')->assertSessionHas('success');
    Bus::assertDispatchedTimes(CheckVersionsJob::class, 1);
});
