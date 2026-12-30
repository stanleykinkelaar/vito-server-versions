<?php

use App\Plugins\RegisterNavigationItem;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\Check;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\NightlyPhp;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\PhpWatchAction;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Actions\UpdatePhp;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Plugin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Exceptions;
use Tests\TestCase;

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    $features = config('server.features') ?? [];
    Arr::forget($features, 'server-versions');
    config(['server.features' => $features]);

    Exceptions::fake();
});

test('booting twice registers the feature and actions once without reporting', function () {
    (new Plugin)->boot();
    (new Plugin)->boot();

    Exceptions::assertNothingReported();

    $features = config('server.features');

    expect($features)->toHaveKey('server-versions')
        ->and($features['server-versions']['label'])->toBe('Installed versions')
        ->and(array_keys($features['server-versions']['actions']))->toBe(['check', 'update-php', 'nightly-php', 'php-watch'])
        ->and($features['server-versions']['actions']['check']['handler'])->toBe(Check::class)
        ->and($features['server-versions']['actions']['update-php']['handler'])->toBe(UpdatePhp::class)
        ->and($features['server-versions']['actions']['nightly-php']['handler'])->toBe(NightlyPhp::class);
});

test('boot adds the actions when the cached config has the feature without actions', function () {
    config(['server.features.server-versions' => [
        'label' => 'Installed versions',
        'description' => 'Show exact versions of PHP, nginx, Redis, Node and pending updates',
    ]]);

    (new Plugin)->boot();

    Exceptions::assertNothingReported();

    expect(array_keys(config('server.features.server-versions.actions')))->toBe(['check', 'update-php', 'nightly-php', 'php-watch'])
        ->and(config('server.features.server-versions.actions.check.handler'))->toBe(Check::class);
});

test('boot adds the new actions when the config was cached by an older version of the plugin', function () {
    config(['server.features.server-versions' => [
        'label' => 'Installed versions',
        'description' => 'Show exact versions of PHP, nginx, Redis, Node and pending updates',
        'actions' => [
            'check' => [
                'label' => 'Check versions',
                'handler' => Check::class,
                'form' => [],
            ],
        ],
    ]]);

    (new Plugin)->boot();

    Exceptions::assertNothingReported();

    expect(array_keys(config('server.features.server-versions.actions')))->toBe(['check', 'update-php', 'nightly-php', 'php-watch']);
});

test('boot changes nothing when the cached config has the feature and all actions', function () {
    config(['server.features.server-versions' => [
        'label' => 'Installed versions',
        'description' => 'Show exact versions of PHP, nginx, Redis, Node and pending updates',
        'actions' => [
            'check' => [
                'label' => 'Check versions',
                'handler' => Check::class,
                'form' => [],
            ],
            'update-php' => [
                'label' => 'Update PHP',
                'handler' => UpdatePhp::class,
                'form' => [],
            ],
            'nightly-php' => [
                'label' => 'Nightly PHP updates',
                'handler' => NightlyPhp::class,
                'form' => [],
            ],
            'php-watch' => [
                'label' => 'PHP release watch',
                'handler' => PhpWatchAction::class,
                'form' => [],
            ],
        ],
    ]]);

    $before = config('server.features');

    (new Plugin)->boot();

    Exceptions::assertNothingReported();

    expect(config('server.features'))->toBe($before);
});

test('boot adds the pages to the main and server menus, once', function () {
    config(['plugins.navigation_items' => []]);

    (new Plugin)->boot();
    (new Plugin)->boot();

    Exceptions::assertNothingReported();

    expect(collect(config('plugins.navigation_items'))->map(fn (array $item) => [$item['location'], $item['url']])->all())->toBe([
        'server-versions' => ['main', '/installed-versions'],
        'server-versions-server' => ['server', '/servers/{server}/installed-versions'],
    ]);
})->skip(! class_exists(RegisterNavigationItem::class), 'Menu items need Vito 4.4.0');
