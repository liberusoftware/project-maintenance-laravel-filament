<?php

declare(strict_types=1);

namespace Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Liberu\CRM\EmailProductivity\Models\EmailTracking;

class EmailTrackingFactory extends Factory
{
    protected $model = EmailTracking::class;

    public function definition(): array
    {
        return [
            'tracking_id' => (string) Str::uuid(),
        ];
    }
}
