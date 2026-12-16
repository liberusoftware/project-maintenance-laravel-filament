<?php

declare(strict_types=1);

namespace Liberu\Foundation\RolesPermissions\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Liberu\Foundation\RolesPermissions\Contracts\PrivilegedActor;
use Liberu\Foundation\RolesPermissions\Enums\Role;
use Liberu\Foundation\RolesPermissions\Services\AnyTeamRoleLookup;
use Spatie\Permission\Traits\HasRoles;

class User extends Authenticatable implements PrivilegedActor
{
    use HasRoles;

    protected $table = 'users';

    protected string $guard_name = 'web';

    protected $guarded = [];

    public static function factory(): object
    {
        return new class()
        {
            private static int $counter = 0;

            /**
             * @param  array<string, mixed>  $attributes
             */
            public function create(array $attributes = []): User
            {
                self::$counter++;

                return User::query()->create(array_merge([
                    'name' => 'User '.self::$counter,
                    'email' => 'user-'.self::$counter.'@example.test',
                    'password' => 'secret',
                ], $attributes));
            }
        };
    }

    public function teams(): BelongsToMany
    {
        return $this->belongsToMany(Team::class, 'team_user', 'user_id', 'team_id')
            ->withPivot('role');
    }

    public function ownsTeam(Model $team): bool
    {
        return (int) $team->getAttribute('user_id') === (int) $this->getKey();
    }

    public function belongsToTeam(Model $team): bool
    {
        return $this->ownsTeam($team)
            || $this->teams()->where('teams.id', $team->getKey())->exists();
    }

    public function authorizationIdentifier(): int|string
    {
        return $this->getKey();
    }

    public function authorizationType(): string
    {
        return $this->getMorphClass();
    }

    public function hasRoleInAnyTeam(string|array $roles): bool
    {
        return app(AnyTeamRoleLookup::class)->hasRoleInAnyTeam($this, $roles);
    }

    public function isSuperAdmin(): bool
    {
        return $this->hasRoleInAnyTeam(Role::SuperAdmin->value);
    }
}
