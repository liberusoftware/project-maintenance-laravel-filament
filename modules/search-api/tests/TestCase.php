<?php

declare(strict_types=1);

namespace Liberu\Foundation\SearchApi\Tests;

use Liberu\Foundation\Search\SearchServiceProvider;
use Liberu\Foundation\SearchApi\Tests\Fixtures\SearchableUser;
use Liberu\PackageTestbench\PackageTestCase;
use Liberu\PackageTestbench\UsesTestUser;

abstract class TestCase extends PackageTestCase
{
    use UsesTestUser;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('search.models.user', SearchableUser::class);
        $app['config']->set('auth.providers.users.model', SearchableUser::class);
    }

    /**
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return array_values(array_unique([
            SearchServiceProvider::class,
            ...parent::getPackageProviders($app),
        ]));
    }
}
