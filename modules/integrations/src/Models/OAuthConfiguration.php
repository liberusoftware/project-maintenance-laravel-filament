<?php

namespace Liberu\Foundation\Integrations\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Liberu\Foundation\Organizations\Traits\IsTenantModel;

/**
 * @property int $id
 * @property int|null $team_id
 * @property int|null $user_id
 * @property string $service_name
 * @property string|null $account_name
 * @property string|null $client_id
 * @property string|null $client_secret
 * @property string|null $access_token
 * @property string|null $refresh_token
 * @property Carbon|null $token_expires_at
 * @property array<string, mixed>|null $additional_settings
 * @property bool $is_active
 */
class OAuthConfiguration extends Model
{
    use HasFactory;
    use IsTenantModel;

    protected $table = 'oauth_configurations';

    protected $hidden = ['client_secret', 'access_token', 'refresh_token'];

    protected $fillable = [
        'user_id',
        'service_name',
        'client_id',
        'client_secret',
        'additional_settings',
        'is_active',
        'account_name',
        'access_token',
        'refresh_token',
        'token_expires_at',
    ];

    protected $casts = [
        'client_secret' => 'encrypted',
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'additional_settings' => 'array',
        'is_active' => 'boolean',
    ];

    public static function getConfig($serviceName)
    {
        return self::where('service_name', $serviceName)->first();
    }
}
