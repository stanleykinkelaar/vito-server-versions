<?php

use App\Facades\SSH;
use App\Plugins\RegisterCommand;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\PhpWatchAction;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console\WatchPhpCommand;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Plugin;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease;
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

    // Today's release is planned; 14:40 UTC is within the slot's follow-up.
    PhpRelease::plan(['date' => '2026-12-17', 'from' => '14:00', 'until' => '14:30', 'timezone' => 'UTC']);
    $this->now = CarbonImmutable::parse('2026-12-17 14:40:00', 'UTC');
    $this->travelTo($this->now);
});

function enableWatch(TestCase $test): void
{
    PhpWatch::save($test->server, true);
}

test('new php packages during a planned release start update php, then the server is left alone for ten minutes', function () {
    SSH::fake(WATCH_FOUND);
    Bus::fake([UpdatePhpJob::class]);
    enableWatch($this);

    expect(PhpWatch::check($this->server, $this->now))->toBe('started');

    $this->travelTo($this->now->addMinutes(5));
    expect(PhpWatch::check($this->server, $this->now->addMinutes(5)))->toBe('cooldown');

    $this->travelTo($this->now->addMinutes(11));
    expect(PhpWatch::check($this->server, $this->now->addMinutes(11)))->toBe('started');

    Bus::assertDispatchedTimes(UpdatePhpJob::class, 2);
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

test('without a planned release or when off the server is not polled, unless forced', function () {
    SSH::fake(WATCH_NONE);
    Bus::fake([UpdatePhpJob::class]);

    expect(PhpWatch::check($this->server, $this->now))->toBe('disabled');

    enableWatch($this);
    PhpRelease::cancel();
    expect(PhpWatch::check($this->server, $this->now))->toBe('no-release');
    SSH::assertNotExecutedContains('apt-get update');

    expect(PhpWatch::check($this->server, $this->now, force: true))->toBe('none');
    SSH::assertExecutedContains('apt-get update');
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

test('the php release watch action turns it on and off', function () {
    $url = route('server-features.action', ['server' => $this->server, 'feature' => 'server-versions', 'action' => 'php-watch']);

    $this->actingAs($this->user)
        ->post($url, ['enabled' => '1'])
        ->assertSessionHas('success', 'PHP release watch is on for '.$this->server->name.'. Announced PHP releases are installed as soon as they are out.');

    expect(PhpWatch::settings($this->server->refresh()))->toBe(['enabled' => true]);

    $form = collect((new PhpWatchAction($this->server))->form()->toArray());
    expect($form->firstWhere('name', 'about')['label'])->toBe('On')
        ->and($form->firstWhere('name', 'about')['description'])->toContain('Next planned release: Thursday 17 December 2026, 14:00–14:30 UTC.');

    $this->actingAs($this->user)->post($url, [])->assertSessionHas('success', 'PHP release watch is off for '.$this->server->name.'.');

    expect(PhpWatch::settings($this->server->refresh()))->toBe(['enabled' => false]);
});

test('a daily window saved by an older version is ignored', function () {
    $this->server->jsonUpdate('feature_data', 'server-versions', ['php_watch' => ['enabled' => true, 'from' => '15:00', 'until' => '18:00', 'timezone' => 'Europe/Amsterdam']]);

    expect(PhpWatch::settings($this->server->refresh()))->toBe(['enabled' => true]);
});

test('turning the watch on keeps the server\'s other feature data', function () {
    $this->server->jsonUpdate('feature_data', 'security', ['root_login' => ['enabled' => false]]);

    enableWatch($this);

    expect($this->server->refresh()->feature_data['security']['root_login']['enabled'])->toBeFalse();
});
