<?php

declare(strict_types=1);

namespace Liberu\Foundation\JetstreamBridge\Tests;

use Liberu\PackageTestbench\PackageTestCase;
use Liberu\PackageTestbench\UsesTestUser;

abstract class TestCase extends PackageTestCase
{
    use UsesTestUser;
}
