<?php

use App\Models\User\User;
use App\Services\ClaudeService;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Spatie\Permission\Models\Role;

function healthFiles(int $children, ?int $opcacheMb): void
{
    $pool = tempnam(sys_get_temp_dir(), 'pool');
    file_put_contents($pool, "[mynine.uz]\npm = dynamic\npm.max_children = {$children}\n");
    $ini = tempnam(sys_get_temp_dir(), 'op');
    file_put_contents($ini, "zend_extension=opcache.so\n".($opcacheMb ? "opcache.memory_consumption={$opcacheMb}\n" : ''));
    config(['services.health.fpm_pool_file' => $pool, 'services.health.opcache_ini' => $ini]);
}

beforeEach(function () {
    Role::findOrCreate('SuperAdmin', 'web');
    User::factory()->create(['email' => 'owner@example.test'])->assignRole('SuperAdmin');
    Event::fake([MessageSending::class]);
});

test('a healthy server sends nothing', function () {
    healthFiles(6, 256);

    $this->artisan('health:check')->expectsOutput('OK')->assertSuccessful();
    Event::assertNotDispatched(MessageSending::class);
});

test('reset PHP tuning is mailed to the SuperAdmin once per 12 hours', function () {
    healthFiles(2, null);

    $this->artisan('health:check')->assertSuccessful();
    $this->artisan('health:check')->assertSuccessful();

    Event::assertDispatchedTimes(MessageSending::class, 2); // pool + opcache, not repeated by the second run
    Event::assertDispatched(MessageSending::class, fn ($e) => str_contains($e->message->getTextBody(), 'reset to 2')
        && $e->message->getTo()[0]->getAddress() === 'owner@example.test');
});

test('a Claude billing error is reported until a request succeeds', function () {
    config(['services.health.fpm_pool_file' => '', 'services.health.opcache_ini' => '']);
    Cache::put(ClaudeService::BILLING_ERROR_KEY, '400 Your credit balance is too low');

    $this->artisan('health:check --dry')->expectsOutputToContain('credit balance is too low')->assertSuccessful();
    Event::assertNotDispatched(MessageSending::class);

    Cache::forget(ClaudeService::BILLING_ERROR_KEY);
    $this->artisan('health:check')->expectsOutput('OK');
});
