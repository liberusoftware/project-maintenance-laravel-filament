<?php

declare(strict_types=1);

namespace Liberu\Foundation\Integrations\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Auth\User;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property string $platform
 * @property array<string, mixed>|null $connection_details
 * @property Carbon|null $last_synced
 */
class AccountingIntegration extends Model
{
    use HasFactory;

    protected $fillable = [
        'user_id',
        'platform',
        'connection_details',
        'last_synced',
    ];

    protected $casts = [
        'connection_details' => 'array',
        'last_synced' => 'datetime',
    ];

    public function user()
    {
        /** @var class-string<Model> $userModel */
        $userModel = config('auth.providers.users.model', User::class);

        return $this->belongsTo($userModel);
    }
}
