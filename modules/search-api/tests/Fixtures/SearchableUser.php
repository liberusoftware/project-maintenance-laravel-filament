<?php

declare(strict_types=1);

namespace Liberu\Foundation\SearchApi\Tests\Fixtures;

use Illuminate\Database\Eloquent\Factories\Factory;
use Laravel\Sanctum\HasApiTokens;
use Liberu\Foundation\Search\Concerns\Searchable;
use Liberu\PackageTestbench\TestUser;
use Liberu\PackageTestbench\TestUserFactory;

final class SearchableUser extends TestUser
{
    use HasApiTokens;
    use Searchable;

    protected $table = 'users';

    protected static function newFactory(): Factory
    {
        return new class() extends TestUserFactory
        {
            protected $model = SearchableUser::class;
        };
    }

    public function getProfilePhotoUrlAttribute(): string
    {
        return 'https://example.test/avatars/'.$this->getKey().'.png';
    }
}
