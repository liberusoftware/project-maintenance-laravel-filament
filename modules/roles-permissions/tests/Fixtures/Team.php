<?php

declare(strict_types=1);

namespace Liberu\Foundation\RolesPermissions\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class Team extends Model
{
    protected $table = 'teams';

    protected $guarded = [];

    public static function factory(): object
    {
        return new class()
        {
            private static int $counter = 0;

            /**
             * @param  array<string, mixed>  $attributes
             */
            public function create(array $attributes = []): Team
            {
                self::$counter++;

                return Team::query()->create(array_merge([
                    'name' => 'Team '.self::$counter,
                    'personal_team' => false,
                ], $attributes));
            }
        };
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'team_user', 'team_id', 'user_id')
            ->withPivot('role');
    }
}
