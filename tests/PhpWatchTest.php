<?php

use App\Facades\SSH;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\PhpWatchAction;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console\WatchPhpCommand;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Plugin;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use Carbon\CarbonImmutable;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const WATCH_FOUND = "== PHP repository\nfound\n== Upgradable\nphp8.5-fpm/resolute 8.5.14-1+debsuryorg26.04.1+1 amd64 [upgradable from: 8.5.13-5+debsuryorg26.04.1+1]\nphp8.5-cli/resolute 8.5.14-1+debsuryorg26.04.1+1 amd64 [upgradable from: 8.5.13-5+debsuryorg26.04.1+1]\n";
const WATCH_NONE = "== PHP repository\nfound\n== Upgradable\n";

beforeEach(function () {
    Storage::fake(config('core.logs_disk'));
    Storage::fake('local');

    (new Plugin)->boot();

    foreach (RegisterViews::get() as $name => $path) {
        View::addNamespace($name, $path);
    }

    // 2026-12-17 15:40 in Amsterdam.
    $this->now = CarbonImmutable::parse('2026-12-17 14:40:00', 'UTC');
});

function enableWatch(TestCase $test, string $from = '07:00', string $until = '23:00'): void
{
    PhpWatch::save($test->server, ['enabled' => true, 'from' => $from, 'until' => $until, 'timezone' => 'Europe/Amsterdam']);
}

test('new php packages within the window start update php once', function () {
    SSH::fake(WATCH_FOUND);
    Bus::fake([UpdatePhpJob::class]);
    enableWatch($this);

    expect(PhpWatch::check($this->server, $this->now))->toBe('started')
        ->and(PhpWatch::check($this->server, $this->now->addMinutes(10)))->toBe('cooldown');

    Bus::assertDispatchedTimes(UpdatePhpJob::class, 1);
    SSH::assertExecutedContains('Dir::Etc::sourceparts');
    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => PhpWatch::LOG_TYPE]);
    expect(PhpWatch::last($this->server)['result'])->toBe('started');
});

test('a poll without new packages starts nothing and writes no server log', function () {
    SSH::fake(WATCH_NONE);
    Bus::fake([UpdatePhpJob::class]);
    enableWatch($this);

    expect(PhpWatch::check($this->server, $this->now))->toBe('none');

    Bus::assertNotDispatched(UpdatePhpJob::class);
    $this->assertDatabaseCount('server_logs', 0);
});

test('outside the window or when off the server is not polled', function () {
    SSH::fake(WATCH_FOUND);
    Bus::fake([UpdatePhpJob::class]);

    expect(PhpWatch::check($this->server, $this->now))->toBe('disabled');

    enableWatch($this, '07:00', '15:00');
    expect(PhpWatch::check($this->server, $this->now))->toBe('outside-window');

    Bus::assertNotDispatched(UpdatePhpJob::class);
    SSH::assertNotExecutedContains('apt-get update');
});

test('the window can run past midnight and is read in its own timezone', function () {
    $window = ['enabled' => true, 'from' => '22:00', 'until' => '06:00', 'timezone' => 'Europe/Amsterdam'];

    expect(PhpWatch::inWindow($window, CarbonImmutable::parse('2026-12-17 21:30', 'UTC')))->toBeTrue() // 22:30
        ->and(PhpWatch::inWindow($window, CarbonImmutable::parse('2026-12-17 04:00', 'UTC')))->toBeTrue() // 05:00
        ->and(PhpWatch::inWindow($window, CarbonImmutable::parse('2026-12-17 05:00', 'UTC')))->toBeFalse() // 06:00
        ->and(PhpWatch::inWindow([...$window, 'from' => '00:00', 'until' => '00:00'], CarbonImmutable::parse('2026-12-17 12:00', 'UTC')))->toBeTrue();
});

test('a busy apt or a server without the php repository is reported, not updated', function () {
    Bus::fake([UpdatePhpJob::class]);
    enableWatch($this);

    SSH::fake("== PHP repository\nfound\n== Busy\n");
    expect(PhpWatch::check($this->server, $this->now))->toBe('busy');

    SSH::fake("== PHP repository\nmissing\n");
    expect(PhpWatch::check($this->server, $this->now))->toBe('no-repository');

    Bus::assertNotDispatched(UpdatePhpJob::class);
});

test('the command polls only servers with the watch on', function () {
    // Vito registers plugin commands right after booting the plugins; here the plugin boots later.
    expect(RegisterCommand::get())->toContain(WatchPhpCommand::class);
    $this->app[ConsoleKernel::class]->registerCommand($this->app->make(WatchPhpCommand::class));

    Http::fake(['*' => Http::response('<feed xmlns="http://www.w3.org/2005/Atom"/>')]);
    SSH::fake(WATCH_NONE);
    $this->travelTo($this->now);
    enableWatch($this);

    $this->artisan('server-versions:watch-php')
        ->expectsOutput($this->server->name.': none')
        ->assertSuccessful();
});

test('the watch is scheduled every minute, once', function () {
    (new Plugin)->boot();

    $events = collect(app(Schedule::class)->events())
        ->filter(fn ($event): bool => str_contains($event->command ?? '', 'server-versions:watch-php'));

    expect($events)->toHaveCount(1)
        ->and($events->first()->expression)->toBe('* * * * *');
});

test('the php release watch action saves the window and validates it', function () {
    $url = route('server-features.action', ['server' => $this->server, 'feature' => 'server-versions', 'action' => 'php-watch']);

    $this->actingAs($this->user)
        ->post($url, ['enabled' => '1', 'from' => '08:00', 'until' => '22:30', 'timezone' => 'Europe/Amsterdam'])
        ->assertSessionHas('success', 'PHP release watch is on for '.$this->server->name.', between 08:00 and 22:30 (Europe/Amsterdam).');

    expect(PhpWatch::settings($this->server->refresh()))->toBe(['enabled' => true, 'from' => '08:00', 'until' => '22:30', 'timezone' => 'Europe/Amsterdam']);

    $this->actingAs($this->user)
        ->post($url, ['enabled' => '1', 'from' => '8', 'until' => '22:30', 'timezone' => 'Mars/Base'])
        ->assertSessionHas('error');

    expect(PhpWatch::settings($this->server->refresh())['from'])->toBe('08:00');

    $form = collect((new PhpWatchAction($this->server))->form()->toArray());
    expect($form->firstWhere('name', 'about')['label'])->toBe('On, between 08:00 and 22:30 (Europe/Amsterdam)');
});

test('turning the watch on keeps the server\'s other feature data', function () {
    $this->server->jsonUpdate('feature_data', 'security', ['root_login' => ['enabled' => false]]);

    enableWatch($this);

    expect($this->server->refresh()->feature_data['security']['root_login']['enabled'])->toBeFalse();
});
