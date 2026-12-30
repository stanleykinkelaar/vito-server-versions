<?php

use App\Enums\WorkerStatus;
use App\Facades\SSH;
use App\Jobs\Worker\RestartAllJob;
use App\Models\Project;
use App\Models\Server;
use App\Models\Worker;
use App\Plugins\RegisterViews;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Jobs\UpdatePhpJob;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Plugin;
use App\Vito\Plugins\Stanleykinkelaar\VitoServerVersions\Support\Report;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Tests\TestCase;

require_once __DIR__.'/page.php';

uses(TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    Storage::fake(config('core.logs_disk'));

    (new Plugin)->boot();

    foreach (RegisterViews::get() as $name => $path) {
        View::addNamespace($name, $path);
    }

    $this->output = file_get_contents(__DIR__.'/fixtures/check-output.txt');
});

function featureAction(Server $server, string $action): string
{
    return route('server-features.action', ['server' => $server, 'feature' => 'server-versions', 'action' => $action]);
}

test('the update php action queues the update on the ssh queue', function () {
    Bus::fake();

    $this->actingAs($this->user)
        ->post(featureAction($this->server, 'update-php'), ['restart_workers' => '1'])
        ->assertRedirect()
        ->assertSessionHas('success');

    Bus::assertDispatched(UpdatePhpJob::class, fn (UpdatePhpJob $job): bool => $job->server->is($this->server)
        && $job->restartWorkers
        && $job->queue === 'ssh');
});

test('the update php action can leave the workers alone', function () {
    Bus::fake();

    $this->actingAs($this->user)
        ->post(featureAction($this->server, 'update-php'), ['restart_workers' => '0']);

    Bus::assertDispatched(UpdatePhpJob::class, fn (UpdatePhpJob $job): bool => ! $job->restartWorkers);
});

test('the update upgrades only installed php packages, restarts the workers and checks again', function () {
    SSH::fake($this->output);
    Bus::fake([RestartAllJob::class]);

    Worker::factory()->create(['server_id' => $this->server->id, 'status' => WorkerStatus::RUNNING]);

    (new UpdatePhpJob($this->server))->handle();

    SSH::assertExecutedContains('apt-get install -y --only-upgrade');
    SSH::assertExecutedContains('systemctl reload "php$v-fpm"');
    SSH::assertExecutedContains('apt list --upgradable');

    Bus::assertDispatched(RestartAllJob::class);

    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => UpdatePhpJob::LOG_TYPE]);
    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => Report::LOG_TYPE]);
});

test('the update does not restart workers when the server has none or when asked not to', function () {
    SSH::fake($this->output);
    Bus::fake([RestartAllJob::class]);

    (new UpdatePhpJob($this->server))->handle();

    Worker::factory()->create(['server_id' => $this->server->id, 'status' => WorkerStatus::RUNNING]);
    (new UpdatePhpJob($this->server, restartWorkers: false))->handle();

    Bus::assertNotDispatched(RestartAllJob::class);
});

test('a failed update is logged and does not restart workers', function () {
    SSH::fake()->execWillFail();
    Bus::fake([RestartAllJob::class]);

    Worker::factory()->create(['server_id' => $this->server->id, 'status' => WorkerStatus::RUNNING]);

    dispatch_sync(new UpdatePhpJob($this->server));

    Bus::assertNotDispatched(RestartAllJob::class);
    $this->assertDatabaseHas('server_logs', ['server_id' => $this->server->id, 'type' => UpdatePhpJob::LOG_TYPE.'-failed']);
});

test('update php on all servers queues every server with php that the user may update', function () {
    Bus::fake();

    $withoutPhp = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => $this->user->current_project_id]);
    $otherProject = Server::factory()->create(['user_id' => $this->user->id, 'project_id' => Project::factory()->create()->id]);
    $otherProject->services()->create(['type' => 'php', 'name' => 'php', 'version' => '8.4']);

    $this->actingAs($this->user)
        ->from(url('/installed-versions'))
        ->post(url('/installed-versions/update-php'), ['restart_workers' => '1'])
        ->assertRedirect(url('/installed-versions'))
        ->assertSessionHas('success', fn (string $message): bool => str_contains($message, $this->server->name));

    Bus::assertDispatchedTimes(UpdatePhpJob::class, 1);
    Bus::assertDispatched(UpdatePhpJob::class, fn (UpdatePhpJob $job): bool => $job->server->is($this->server));
    Bus::assertNotDispatched(UpdatePhpJob::class, fn (UpdatePhpJob $job): bool => $job->server->is($withoutPhp) || $job->server->is($otherProject));
});

test('guests cannot update php on all servers', function () {
    Bus::fake();

    $this->post(url('/installed-versions/update-php'))->assertRedirect();

    Bus::assertNotDispatched(UpdatePhpJob::class);
});

test('nightly php updates writes and removes the unattended-upgrades drop-in', function () {
    SSH::fake($this->output);

    $this->actingAs($this->user)
        ->post(featureAction($this->server, 'nightly-php'), ['enabled' => '1'])
        ->assertSessionHas('success', 'Nightly PHP updates are now on for '.$this->server->name.'.');

    SSH::assertExecutedContains('"origin=deb.sury.org";');
    SSH::assertExecutedContains('"origin=LP-PPA-ondrej-php";');

    SSH::fake($this->output);

    $this->actingAs($this->user)
        ->post(featureAction($this->server, 'nightly-php'), ['enabled' => '0'])
        ->assertSessionHas('success', 'Nightly PHP updates are now off for '.$this->server->name.'.');

    SSH::assertExecutedContains('sudo rm -f "$file"');
});

test('the report reads the nightly php state and the pending php packages', function () {
    $report = Report::parse($this->output."== Nightly PHP updates\noff\n", 1, CarbonImmutable::now());

    expect($report->nightlyPhp)->toBe('off')
        ->and(array_column($report->pendingPhp(), 'package'))->toBe(['php8.4-fpm']);

    expect(Report::fromArray([...$report->toArray(), 'nightly_php' => null])->nightlyPhp)->toBeNull();

    $cachedBeforeUpgrade = $report->toArray();
    unset($cachedBeforeUpgrade['nightly_php']);
    expect(Report::fromArray($cachedBeforeUpgrade)->nightlyPhp)->toBeNull();
});

test('the pages offer update php for servers with php', function () {
    SSH::fake($this->output."== Nightly PHP updates\noff\n");

    $this->actingAs($this->user)
        ->post(featureAction($this->server, 'check'))
        ->assertSessionHas('success');

    page($this->actingAs($this->user)
        ->get(url('/installed-versions')))
        ->assertSee('Update PHP on all servers')
        ->assertSee('/servers/'.$this->server->id.'/features/server-versions/update-php', false)
        ->assertSee('1 PHP')
        ->assertSee('Nightly PHP updates off');

    page($this->actingAs($this->user)
        ->get(url('/servers/'.$this->server->id.'/installed-versions')))
        ->assertSee('1 PHP package can be upgraded.')
        ->assertSee('Nightly PHP updates');
});

test('the dialogs show what update php and nightly php updates will do', function () {
    SSH::fake($this->output."== Nightly PHP updates\non\n");
    Report::run($this->server);

    $actions = config('server.features.server-versions.actions');

    $update = (new $actions['update-php']['handler']($this->server))->form()->toArray();
    $nightly = (new $actions['nightly-php']['handler']($this->server))->form()->toArray();

    expect(collect($update)->firstWhere('name', 'pending')['label'])->toStartWith('1 PHP package can be upgraded')
        ->and(collect($update)->firstWhere('name', 'restart_workers')['default'])->toBeTrue()
        ->and(collect($nightly)->firstWhere('name', 'about')['label'])->toBe('Currently on')
        ->and(collect($nightly)->firstWhere('name', 'enabled')['default'])->toBeTrue();
});
