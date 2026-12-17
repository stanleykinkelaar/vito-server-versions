<?php

use App\Facades\SSH;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console\WatchPhpCommand;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Plugin;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

const RELEASE_FOUND = "== PHP repository\nfound\n== Upgradable\nphp8.5-fpm/resolute 8.5.14-1+debsuryorg26.04.1+1 amd64 [upgradable from: 8.5.13-5+debsuryorg26.04.1+1]\n";
const RELEASE_NONE = "== PHP repository\nfound\n== Upgradable\n";

beforeEach(function () {
    Storage::fake(config('core.logs_disk'));
    Storage::fake('local');
    Http::preventStrayRequests();

    (new Plugin)->boot();

    foreach (RegisterViews::get() as $name => $path) {
        View::addNamespace($name, $path);
    }

    $this->plan = ['date' => '2026-12-17', 'from' => '14:00', 'until' => '14:30', 'timezone' => 'UTC'];
});

function watchOn(TestCase $test, string $from = '07:00', string $until = '09:00'): void
{
    PhpWatch::save($test->server, ['enabled' => true, 'from' => $from, 'until' => $until, 'timezone' => 'Europe/Amsterdam']);
}

function runWatch(): void
{
    // Vito registers plugin commands right after booting the plugins; here the plugin boots later.
    app(ConsoleKernel::class)->registerCommand(app(WatchPhpCommand::class));
}

test('the slot is read from php.net announcement text', function () {
    expect(PhpRelease::parse("The PHP security team announces upcoming security releases\n scheduled for Thursday, 17 December 2026, between 14:00 and\n 14:30 UTC."))
        ->toBe($this->plan)
        ->and(PhpRelease::parse('scheduled for December 17, 2026 between 9:00 and 9:30 UTC'))
        ->toBe(['date' => '2026-12-17', 'from' => '09:00', 'until' => '09:30', 'timezone' => 'UTC'])
        ->and(PhpRelease::parse('PHP 8.5.14 Released!'))->toBeNull();
});

test('fast polling runs from the start of the slot until the follow-up hours are over', function () {
    PhpRelease::plan($this->plan);

    expect(PhpRelease::active(CarbonImmutable::parse('2026-12-17 13:59', 'UTC')))->toBeFalse()
        ->and(PhpRelease::active(CarbonImmutable::parse('2026-12-17 14:00', 'UTC')))->toBeTrue()
        ->and(PhpRelease::active(CarbonImmutable::parse('2026-12-17 20:29', 'UTC')))->toBeTrue()
        ->and(PhpRelease::active(CarbonImmutable::parse('2026-12-17 20:30', 'UTC')))->toBeFalse()
        ->and(PhpRelease::planned(CarbonImmutable::parse('2026-12-17 20:30', 'UTC')))->toBeNull()
        ->and(PhpRelease::ends([...$this->plan, 'from' => '23:30', 'until' => '00:30'])->toDateTimeString())->toBe('2026-12-18 06:30:00');
});

test('during a planned release the daily window does not apply and the pause after an update is short', function () {
    SSH::fake(RELEASE_FOUND);
    Bus::fake([UpdatePhpJob::class]);
    watchOn($this); // 07:00–09:00 Amsterdam, so 15:05 Amsterdam is outside it.

    $now = CarbonImmutable::parse('2026-12-17 14:05', 'UTC');
    $this->travelTo($now);
    expect(PhpWatch::check($this->server, $now))->toBe('outside-window');

    PhpRelease::plan($this->plan);
    expect(PhpWatch::check($this->server, $now))->toBe('started');

    $this->travelTo($now->addMinutes(5));
    expect(PhpWatch::check($this->server, $now->addMinutes(5)))->toBe('cooldown');

    $this->travelTo($now->addMinutes(11));
    expect(PhpWatch::check($this->server, $now->addMinutes(11)))->toBe('started');

    Bus::assertDispatchedTimes(UpdatePhpJob::class, 2);
    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => PhpWatch::LOG_TYPE]);
});

test('the command polls every ten minutes, and every minute during a planned release', function () {
    runWatch();
    Http::fake([PhpRelease::FEED => Http::response('<feed xmlns="http://www.w3.org/2005/Atom"/>')]);
    SSH::fake(RELEASE_NONE);
    watchOn($this, '00:00', '00:00');

    $this->travelTo(CarbonImmutable::parse('2026-12-17 13:01', 'UTC'));
    $this->artisan('server-versions:watch-php')->doesntExpectOutput($this->server->name.': none')->assertSuccessful();

    $this->travelTo(CarbonImmutable::parse('2026-12-17 13:10', 'UTC'));
    $this->artisan('server-versions:watch-php')->expectsOutput($this->server->name.': none')->assertSuccessful();

    PhpRelease::plan($this->plan);
    $this->travelTo(CarbonImmutable::parse('2026-12-17 14:01', 'UTC'));
    $this->artisan('server-versions:watch-php')->expectsOutput($this->server->name.': none')->assertSuccessful();
});

test('an announced security release on php.net is planned once and the channels are told', function () {
    runWatch();
    Http::fake([PhpRelease::FEED => Http::response(file_get_contents(__DIR__.'/fixtures/php-feed.atom'))]);
    SSH::fake(RELEASE_NONE);
    watchOn($this);

    $this->travelTo(CarbonImmutable::parse('2026-12-17 07:45', 'UTC'));
    $this->artisan('server-versions:watch-php')
        ->expectsOutputToContain('PHP release planned from php.net: Upcoming Critical PHP Security Release, Thursday 17 December 2026 14:00–14:30 UTC')
        ->assertSuccessful();

    expect(PhpRelease::planned())->toMatchArray([...$this->plan, 'source' => 'php.net', 'url' => 'https://www.php.net/archive/2026.php#2026-12-16-1']);

    // Once an hour at most, and a cancelled plan is not planned again from the same announcement.
    PhpRelease::cancel();
    $this->travelTo(CarbonImmutable::parse('2026-12-17 08:50', 'UTC'));
    $this->artisan('server-versions:watch-php')->assertSuccessful();

    expect(PhpRelease::planned())->toBeNull();
    Http::assertSentCount(2);
});

test('an announcement that is over plans nothing', function () {
    Http::fake([PhpRelease::FEED => Http::response(file_get_contents(__DIR__.'/fixtures/php-feed.atom'))]);

    expect(PhpRelease::readFeed(CarbonImmutable::parse('2026-12-18 12:00', 'UTC')))->toBeNull();
});

test('php.net being down plans nothing and polling goes on', function () {
    runWatch();
    Http::fake([PhpRelease::FEED => Http::response('', 503)]);
    SSH::fake(RELEASE_NONE);
    watchOn($this);
    $this->travelTo(CarbonImmutable::parse('2026-12-17 07:40', 'UTC'));

    $this->artisan('server-versions:watch-php')->assertSuccessful();
    expect(PhpRelease::planned())->toBeNull();
});

test('a release is planned and cancelled from the overview page', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 08:00', 'UTC'));
    watchOn($this);

    $this->actingAs($this->user)
        ->post(route('server-versions.php-release'), [...$this->plan])
        ->assertSessionHas('success', 'PHP release planned for Thursday 17 December 2026, 14:00–14:30 UTC.');

    expect(PhpRelease::planned())->toMatchArray([...$this->plan, 'source' => 'manual']);

    $this->actingAs($this->user)
        ->get(route('server-versions.index'))
        ->assertOk()
        ->assertSee('Thursday 17 December 2026, 14:00–14:30 UTC')
        ->assertSee('(15:00 Europe/Amsterdam)')
        ->assertSee('on '.$this->server->name.'.', false);

    $this->actingAs($this->user)
        ->post(route('server-versions.php-release'), [...$this->plan, 'date' => '2026-12-16'])
        ->assertSessionHas('error', 'That time slot is already over.');

    $this->actingAs($this->user)
        ->delete(route('server-versions.php-release.cancel'))
        ->assertSessionHas('success');

    expect(PhpRelease::planned())->toBeNull();
});
