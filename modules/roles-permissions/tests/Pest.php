<?php

declare(strict_types=1);

use Liberu\Foundation\RolesPermissions\Tests\Fixtures\Team;
use Liberu\Foundation\RolesPermissions\Tests\Fixtures\User;
use Liberu\Foundation\RolesPermissions\Tests\TestCase;

if (! class_exists('Tests\\TestCase')) {
    class_alias(TestCase::class, 'Tests\\TestCase');
}

if (! class_exists('App\\Models\\User')) {
    class_alias(User::class, 'App\\Models\\User');
}

if (! class_exists('Liberu\\Foundation\\Organizations\\Models\\Team')) {
    class_alias(Team::class, 'Liberu\\Foundation\\Organizations\\Models\\Team');
}
