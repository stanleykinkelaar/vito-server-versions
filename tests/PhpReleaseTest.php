<?php

use App\Facades\SSH;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Console\WatchPhpCommand;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Plugin;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpRelease;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\PhpWatch;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

require_once __DIR__.'/page.php';

uses(TestCase::class, RefreshDatabase::class);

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

function watchOn(TestCase $test): void
{
    PhpWatch::save($test->server, true);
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

test('the command polls the servers only during a planned release, unless forced', function () {
    runWatch();
    Http::fake([PhpRelease::FEED => Http::response('<feed xmlns="http://www.w3.org/2005/Atom"/>')]);
    SSH::fake(RELEASE_NONE);
    watchOn($this);
    PhpRelease::plan($this->plan);

    $this->travelTo(CarbonImmutable::parse('2026-12-17 13:50', 'UTC'));
    $this->artisan('server-versions:watch-php')->doesntExpectOutput($this->server->name.': none')->assertSuccessful();
    $this->artisan('server-versions:watch-php --force')->expectsOutput($this->server->name.': none')->assertSuccessful();

    $this->travelTo(CarbonImmutable::parse('2026-12-17 14:01', 'UTC'));
    $this->artisan('server-versions:watch-php')->expectsOutput($this->server->name.': none')->assertSuccessful();

    $this->travelTo(CarbonImmutable::parse('2026-12-17 20:31', 'UTC'));
    $this->artisan('server-versions:watch-php')->doesntExpectOutput($this->server->name.': none')->assertSuccessful();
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

test('php.net being down plans nothing', function () {
    runWatch();
    Http::fake([PhpRelease::FEED => Http::response('', 503)]);
    SSH::fake(RELEASE_NONE);
    watchOn($this);
    $this->travelTo(CarbonImmutable::parse('2026-12-17 07:40', 'UTC'));

    $this->artisan('server-versions:watch-php')->assertSuccessful();
    expect(PhpRelease::planned())->toBeNull();
});

test('the overview explains how php updates work and plans and cancels a release', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-17 08:00', 'UTC'));
    $this->user->update(['timezone' => 'Europe/Amsterdam']);
    watchOn($this);

    page($this->actingAs($this->user)
        ->get(route('server-versions.index')))
        ->assertSee('How PHP updates work')
        ->assertSee('No release is announced at the moment.')
        ->assertSee('Plan one by hand')
        ->assertSee('Installs on: '.$this->server->name.'.', false);

    $this->actingAs($this->user)
        ->post(route('server-versions.php-release'), [...$this->plan])
        ->assertSessionHas('success', 'PHP release planned for Thursday 17 December 2026, 14:00–14:30 UTC.');

    expect(PhpRelease::planned())->toMatchArray([...$this->plan, 'source' => 'manual']);

    page($this->actingAs($this->user)
        ->get(route('server-versions.index')))
        ->assertSee('Next: Thursday 17 December 2026, 14:00–14:30 UTC')
        ->assertSee('(15:00–21:30 Europe/Amsterdam, including the follow-up)')
        ->assertSee('Cancel this release');

    $this->actingAs($this->user)
        ->post(route('server-versions.php-release'), [...$this->plan, 'date' => '2026-12-16'])
        ->assertSessionHas('error', 'That time slot is already over.');

    $this->actingAs($this->user)
        ->delete(route('server-versions.php-release.cancel'))
        ->assertSessionHas('success');

    expect(PhpRelease::planned())->toBeNull();
});
