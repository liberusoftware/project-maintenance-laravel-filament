<?php

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\Currency\Services\CurrencyPreferenceResolver;
use Liberu\Foundation\Organizations\Models\Team;
use Liberu\Foundation\Organizations\Services\CurrentTeamResolver;
use Liberu\Foundation\Organizations\Support\PortalCustomer;
use Liberu\Foundation\Organizations\Support\SchemaGraph;
use Liberu\Foundation\RolesPermissions\Enums\Role;
use Liberu\Foundation\RolesPermissions\Services\AnyTeamRoleLookup;
use Liberu\Foundation\RolesPermissions\Services\BreakGlass;
use Liberu\Foundation\RolesPermissions\Support\PermissionCatalog;
use Liberu\Foundation\RolesPermissions\Support\RolePermissionCatalog;
use Spatie\Permission\Models\Role as SpatieRole;
use Spatie\Permission\PermissionRegistrar;

it('resolves currency preferences across ordered scopes with fallback', function () {
    DB::table('currency_preferences')->insert([
        'scope_type' => 'team',
        'scope_id' => '10',
        'currency' => 'eur',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $resolver = new CurrencyPreferenceResolver();

    expect($resolver->resolve(['user' => null, 'team' => 10], 'gbp'))->toBe('EUR')
        ->and($resolver->resolve(['user' => 999, 'team' => 10], 'gbp'))->toBe('EUR')
        ->and($resolver->resolve(['user' => 999], 'gbp'))->toBe('GBP');
});

it('grants and checks active BreakGlass permissions', function () {
    $breakGlass = new BreakGlass();
    $future = new DateTimeImmutable('+1 hour');
    $past = new DateTimeImmutable('-1 minute');

    expect(fn () => $breakGlass->grant(1, 'billing.override', 'incident', $future, false))
        ->toThrow(RuntimeException::class);
    expect(fn () => $breakGlass->grant(1, 'billing.override', '   ', $future, true))
        ->toThrow(RuntimeException::class);
    expect(fn () => $breakGlass->grant(1, 'billing.override', 'incident', $past, true))
        ->toThrow(RuntimeException::class);

    $grantId = $breakGlass->grant(1, 'billing.override', 'Emergency incident #42', $future, true);

    expect($grantId)->toBeGreaterThan(0)
        ->and($breakGlass->active(1, 'billing.override'))->toBeTrue()
        ->and($breakGlass->active(1, 'other.permission'))->toBeFalse();

    DB::table('authorization_break_glass')
        ->where('id', $grantId)
        ->update(['revoked_at' => now()]);

    expect($breakGlass->active(1, 'billing.override'))->toBeFalse();
});

it('syncs PermissionCatalog and exposes RolePermissionCatalog options and presets', function () {
    PermissionCatalog::sync();
    // Second sync exercises the idempotent no-missing-permissions path.
    PermissionCatalog::sync();

    expect(PermissionCatalog::catalogPermissions())->toBeArray()
        ->and(RolePermissionCatalog::presets())->toHaveKeys(['sales', 'support', 'social_media', 'advertising'])
        ->and(RolePermissionCatalog::options(true))->toBeArray()->not->toBeEmpty()
        ->and(RolePermissionCatalog::options(false))->toBeArray()
        ->and(RolePermissionCatalog::preset('sales'))->toBeArray();
});

it('looks up roles across teams via AnyTeamRoleLookup', function () {
    $user = User::factory()->create();
    $team = Team::create([
        'user_id' => $user->id,
        'name' => 'Alpha Team',
        'personal_team' => true,
    ]);

    $lookup = new AnyTeamRoleLookup();
    expect($lookup->hasRoleInAnyTeam($user, []))->toBeFalse()
        ->and($lookup->hasRoleInAnyTeam($user, ['admin']))->toBeFalse();

    app(PermissionRegistrar::class)->setPermissionsTeamId($team->id);
    $role = SpatieRole::firstOrCreate([
        'name' => 'admin',
        'guard_name' => 'web',
        'team_id' => $team->id,
    ]);
    $user->assignRole($role);
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);

    expect($lookup->hasRoleInAnyTeam($user, 'admin'))->toBeTrue()
        ->and($lookup->hasRoleInAnyTeam($user, ['manager', 'admin']))->toBeTrue()
        ->and($lookup->hasRoleInAnyTeam($user, ['manager']))->toBeFalse();
});

it('resolves current teams for owners and active members', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $outsider = User::factory()->create();

    $team = Team::create([
        'user_id' => $owner->id,
        'name' => 'Operations',
        'personal_team' => false,
    ]);

    DB::table('team_user')->insert([
        'team_id' => $team->id,
        'user_id' => $member->id,
        'role' => 'manager',
        'status' => 'active',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $resolver = new CurrentTeamResolver();

    expect($resolver->resolve($owner, null))->toBeNull()
        ->and($resolver->resolve($owner, $team->id)?->id)->toBe($team->id)
        ->and($resolver->resolve($member, $team->id)?->id)->toBe($team->id)
        ->and($resolver->resolve($outsider, $team->id))->toBeNull();
});

it('resolves global portal customers without mutating team context', function () {
    expect(PortalCustomer::forEmail(null))->toBeNull()
        ->and(PortalCustomer::existsForEmail(''))->toBeFalse()
        ->and(PortalCustomer::existsForEmail('missing@example.test'))->toBeFalse();

    $user = User::factory()->create(['email' => 'portal-customer@example.test']);
    expect(PortalCustomer::forEmail('portal-customer@example.test'))->toBeNull();

    $customerRole = SpatieRole::firstOrCreate([
        'name' => Role::Customer->value,
        'guard_name' => 'web',
        'team_id' => null,
    ]);
    $tables = config('permission.table_names');
    $morphKey = config('permission.column_names.model_morph_key');
    $teamKey = config('permission.column_names.team_foreign_key');
    $roleKey = app(PermissionRegistrar::class)->pivotRole;

    DB::table($tables['model_has_roles'])->insert([
        $roleKey => $customerRole->id,
        'model_type' => $user->getMorphClass(),
        $morphKey => $user->getKey(),
        $teamKey => null,
    ]);

    expect(PortalCustomer::existsForEmail('portal-customer@example.test'))->toBeTrue()
        ->and(PortalCustomer::forEmail('portal-customer@example.test')?->getKey())->toBe($user->getKey());
});

it('introspects foreign-key edges via SchemaGraph and validates tracked themes via artisan', function () {
    $edges = SchemaGraph::edges(['nonexistent_table_xyz', 'webhook_deliveries']);

    expect($edges)->not->toHaveKey('nonexistent_table_xyz')
        ->and($edges['webhook_deliveries'] ?? [])->toHaveKey('endpoint_id', 'webhook_endpoints');

    $this->artisan('theme:validate')->assertSuccessful();
});
