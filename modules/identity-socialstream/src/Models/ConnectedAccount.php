<?php

namespace Liberu\Foundation\Identity\Socialstream\Models;

use App\Actions\Socialstream\UpdateConnectedAccount;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasTimestamps;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use JoelButcher\Socialstream\ConnectedAccount as SocialstreamConnectedAccount;
use JoelButcher\Socialstream\Events\ConnectedAccountCreated;
use JoelButcher\Socialstream\Events\ConnectedAccountDeleted;
use JoelButcher\Socialstream\Events\ConnectedAccountUpdated;
use JoelButcher\Socialstream\Socialstream;
use Liberu\Foundation\Identity\Socialstream\Database\Factories\ConnectedAccountFactory;

class ConnectedAccount extends SocialstreamConnectedAccount
{
    /** @use HasFactory<ConnectedAccountFactory> */
    use HasFactory;

    use HasTimestamps;

    protected static function newFactory(): ConnectedAccountFactory
    {
        return ConnectedAccountFactory::new();
    }

    /** @var list<string> */
    protected $hidden = ['token', 'secret', 'refresh_token'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'provider',
        'provider_id',
        'name',
        'nickname',
        'email',
        'avatar_path',
        'token',
        'secret',
        'refresh_token',
        'expires_at',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'created_at' => 'datetime',
        'expires_at' => 'datetime',
        'token' => 'encrypted',
        'secret' => 'encrypted',
        'refresh_token' => 'encrypted',
    ];

    /**
     * The event map for the model.
     *
     * @var array<string, class-string>
     */
    protected $dispatchesEvents = [
        'created' => ConnectedAccountCreated::class,
        'updated' => ConnectedAccountUpdated::class,
        'deleted' => ConnectedAccountDeleted::class,
    ];

    /**
     * Decrypt the stored OAuth token before applying Socialstream's refresh logic.
     */
    protected function token(): Attribute
    {
        return Attribute::make(
            get: function ($token) {
                if (is_string($token) && $token !== '') {
                    $token = $this->fromEncryptedString($token);
                }

                if (! Socialstream::refreshesOAuthTokens()) {
                    return $token;
                }

                if (! $token) {
                    return $token;
                }

                if ($this->canRefreshToken()) {
                    app(UpdateConnectedAccount::class)->updateRefreshToken($this);

                    return $this->getAttribute('token');
                }

                return $token;
            },
        );
    }
}
