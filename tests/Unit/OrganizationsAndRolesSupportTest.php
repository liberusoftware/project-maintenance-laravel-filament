<?php

use App\Models\User;
use Illuminate\Foundation\Auth\User as AuthUser;
use Liberu\Foundation\Organizations\Exceptions\TeamImportException;
use Liberu\Foundation\Organizations\Exceptions\TeamNotEmptyException;
use Liberu\Foundation\Organizations\Exceptions\TeamRestoreException;
use Liberu\Foundation\Organizations\Support\AccessContext;
use Liberu\Foundation\Organizations\Support\MembershipRolePolicy;
use Liberu\Foundation\Organizations\Support\NullTeamAuditLogger;
use Liberu\Foundation\Organizations\Support\NullTeamJobNotifier;
use Liberu\Foundation\RolesPermissions\Enums\Role;
use Liberu\Foundation\RolesPermissions\Policies\RolePolicy;
use Spatie\Permission\Models\Role as SpatieRole;

afterEach(function () {
    AccessContext::clear();
});

it('normalizes and validates assignable membership roles', function () {
    config()->set('organizations-teams.assignable_roles', ['admin', 'manager', 'super_admin', 'customer']);
    $policy = new MembershipRolePolicy();

    expect($policy->normalize('  Admin '))->toBe('admin')
        ->and($policy->normalize('   '))->toBeNull()
        ->and($policy->allows('admin'))->toBeTrue()
        ->and($policy->allows(' Manager '))->toBeTrue()
        ->and($policy->allows('super_admin'))->toBeFalse()
        ->and($policy->allows('customer'))->toBeFalse()
        ->and($policy->allows('unknown'))->toBeFalse()
        ->and($policy->allows(''))->toBeFalse();
});

it('manages AccessContext overrides and unauthenticated defaults', function () {
    AccessContext::clear();
    expect(AccessContext::restrictToOwnerId())->toBeNull()
        ->and(AccessContext::restrictedTerritoryIds())->toBeNull()
        ->and(AccessContext::shouldMaskFields())->toBeFalse();

    AccessContext::restrictTo(123);
    expect(AccessContext::restrictToOwnerId())->toBe(123);

    AccessContext::restrictTo(null);
    expect(AccessContext::restrictToOwnerId())->toBeNull();

    AccessContext::clear();
    expect(AccessContext::restrictToOwnerId())->toBeNull();
});

it('covers null team audit/notifier implementations and team exceptions', function () {
    $user = new User();
    (new NullTeamAuditLogger())->record('team.backup', 'desc', $user);
    (new NullTeamJobNotifier())->notify($user, 'Title', 'Body', true);

    expect(new TeamImportException('bad archive'))->toBeInstanceOf(RuntimeException::class)
        ->and(new TeamRestoreException('bad restore'))->toBeInstanceOf(RuntimeException::class)
        ->and(new TeamNotEmptyException('not empty'))->toBeInstanceOf(TeamRestoreException::class);
});

it('lists all Role enum values and delegates every RolePolicy ability', function () {
    expect(Role::values())->toBe([
        'super_admin',
        'admin',
        'manager',
        'sales_rep',
        'free',
        'customer',
    ]);

    $policy = new RolePolicy();
    $role = new SpatieRole();

    $abilities = [
        'viewAny' => ['roles-permissions.roles.view-any', []],
        'view' => ['roles-permissions.roles.view', [$role]],
        'create' => ['roles-permissions.roles.create', []],
        'update' => ['roles-permissions.roles.update', [$role]],
        'delete' => ['roles-permissions.roles.delete', [$role]],
        'deleteAny' => ['roles-permissions.roles.delete-any', []],
        'restore' => ['roles-permissions.roles.restore', [$role]],
        'forceDelete' => ['roles-permissions.roles.force-delete', [$role]],
        'forceDeleteAny' => ['roles-permissions.roles.force-delete-any', []],
        'restoreAny' => ['roles-permissions.roles.restore-any', []],
        'replicate' => ['roles-permissions.roles.replicate', [$role]],
        'reorder' => ['roles-permissions.roles.reorder', []],
    ];

    foreach ($abilities as $method => [$permission, $args]) {
        $allowedUser = Mockery::mock(AuthUser::class);
        $allowedUser->shouldReceive('can')->once()->with($permission)->andReturnTrue();

        $deniedUser = Mockery::mock(AuthUser::class);
        $deniedUser->shouldReceive('can')->once()->with($permission)->andReturnFalse();

        expect($policy->{$method}($allowedUser, ...$args))->toBeTrue()
            ->and($policy->{$method}($deniedUser, ...$args))->toBeFalse();
    }
});
