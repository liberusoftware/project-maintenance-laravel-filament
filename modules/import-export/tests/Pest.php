<?php

declare(strict_types=1);

use Illuminate\Foundation\Testing\RefreshDatabase;
use Liberu\PackageTestbench\PackageTestCase;

pest()->extend(PackageTestCase::class)->use(RefreshDatabase::class)->in('Feature');
