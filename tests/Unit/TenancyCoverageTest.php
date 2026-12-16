<?php

use App\Models\User;
use Filament\Events\TenantSet;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\Organizations\Support\TenantContext as OrganizationsTenantContext;
use Liberu\Foundation\Organizations\Support\TenantModels;
use Liberu\Foundation\Tenancy\Http\Middleware\SetPermissionsTeamContext;
use Liberu\Foundation\Tenancy\Http\Middleware\SetTenantContext;
use Liberu\Foundation\Tenancy\Jobs\Middleware\RestoreTenantContext;
use Liberu\Foundation\Tenancy\Listeners\SwitchTeam;
use Liberu\Foundation\Tenancy\TenantContext;
use Spatie\Permission\PermissionRegistrar;

afterEach(function () {
    TenantContext::clear();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

it('sets, resolves, and clears tenant context state', function () {
    TenantContext::clear();
    expect(TenantContext::currentId())->toBeNull();

    TenantContext::set(42);
    expect(TenantContext::currentId())->toBe(42)
        ->and(OrganizationsTenantContext::currentId())->toBe(42);

    TenantContext::clear();
    expect(TenantContext::currentId())->toBeNull();

    $plainAuth = Mockery::mock(Authenticatable::class);
    expect(TenantContext::forUser(null))->toBeNull()
        ->and(TenantContext::forUser($plainAuth))->toBeNull();

    $team = new Team();
    $team->forceFill(['id' => 77]);

    $user = new User();
    $user->setRelation('currentTeam', $team);

    expect(TenantContext::forUser($user))->toBe(77);

    $userWithoutTeam = new User();
    $userWithoutTeam->setRelation('currentTeam', null);
    expect(TenantContext::forUser($userWithoutTeam))->toBeNull();
});

it('restores and clears tenant context in RestoreTenantContext job middleware', function () {
    $middleware = new RestoreTenantContext();
    $job = (object) ['tenantId' => 99];
    $seenDuringJob = null;

    $result = $middleware->handle($job, function (object $passed) use (&$seenDuringJob): string {
        $seenDuringJob = TenantContext::currentId();

        return 'done';
    });

    expect($result)->toBe('done')
        ->and($seenDuringJob)->toBe(99)
        ->and(TenantContext::currentId())->toBeNull();

    expect(function () use ($middleware, $job): void {
        $middleware->handle($job, function (): never {
            throw new RuntimeException('boom');
        });
    })->toThrow(RuntimeException::class, 'boom');

    expect(TenantContext::currentId())->toBeNull();
});

it('sets and terminates tenant and permissions team middleware', function () {
    $team = new Team();
    $team->forceFill(['id' => 55]);

    $user = new User();
    $user->setRelation('currentTeam', $team);

    $request = Request::create('/api/test', 'GET');
    $request->setUserResolver(static fn (): User => $user);

    $tenantMiddleware = new SetTenantContext();
    $response = $tenantMiddleware->handle($request, static fn (): Response => new Response('ok', 200));
    expect($response->getStatusCode())->toBe(200);
    $tenantMiddleware->terminate($request, $response);
    expect(TenantContext::currentId())->toBeNull();

    $permissionsMiddleware = new SetPermissionsTeamContext();
    $seenTeamId = null;
    $permissionsMiddleware->handle($request, function () use (&$seenTeamId): Response {
        $seenTeamId = app(PermissionRegistrar::class)->getPermissionsTeamId();

        return new Response('ok', 200);
    });
    expect($seenTeamId)->toBe(55);

    $permissionsMiddleware->terminate($request, new Response('ok', 200));
    expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull();
});

it('switches permissions team context on TenantSet events and ignores other events', function () {
    $listener = new SwitchTeam();

    $listener->handle(new stdClass());
    expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBeNull();

    $team = new Team();
    $team->forceFill(['id' => 88]);
    $user = new User();

    $listener->handle(new TenantSet($team, $user));
    expect(app(PermissionRegistrar::class)->getPermissionsTeamId())->toBe(88);
});

it('discovers instantiable tenant models via TenantModels', function () {
    $models = TenantModels::all();

    expect($models)->toBeArray()->not->toBeEmpty();
    foreach ($models as $modelClass) {
        expect(class_exists($modelClass))->toBeTrue();
    }
});
