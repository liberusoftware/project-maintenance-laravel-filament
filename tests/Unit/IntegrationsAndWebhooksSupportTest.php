<?php

use Liberu\Foundation\Integrations\Enums\SocialPlatform;
use Liberu\Foundation\Integrations\Support\SsrfGuard;
use Liberu\Foundation\Webhooks\Support\WebhookUrlPolicy;

it('enforces public HTTPS endpoints in SsrfGuard', function () {
    SsrfGuard::assertPublicHttps('https://1.1.1.1/oauth');
    SsrfGuard::assertPublicHttps('https://nonexistent.invalid/issuer');

    foreach ([
        'http://1.1.1.1/oauth',
        'not-a-url',
        'https://localhost/oidc',
        'https://sub.localhost/oidc',
        'https://127.0.0.1/oidc',
        'https://10.0.0.1/oidc',
        'https://192.168.1.1/oidc',
        'https://169.254.169.254/latest/meta-data',
        'https://[::1]/oidc',
    ] as $blocked) {
        expect(fn () => SsrfGuard::assertPublicHttps($blocked))
            ->toThrow(InvalidArgumentException::class);
    }
});

it('exposes labels, options, and values for every SocialPlatform', function () {
    $options = SocialPlatform::options();
    $values = SocialPlatform::values();

    expect($options)->toHaveCount(count(SocialPlatform::cases()))
        ->and($values)->toHaveCount(count(SocialPlatform::cases()))
        ->and($options[SocialPlatform::Twitter->value])->toBe('Twitter/X')
        ->and($options[SocialPlatform::GoogleBusiness->value])->toBe('Google Business');

    foreach (SocialPlatform::cases() as $platform) {
        expect($platform->label())->toBeString()->not->toBeEmpty()
            ->and($values)->toContain($platform->value);
    }
});

it('validates and pins public webhook destinations in WebhookUrlPolicy', function () {
    $policy = new class() extends WebhookUrlPolicy
    {
        /** @var array<string, list<string>> */
        public array $map = [];

        protected function addresses(string $host): array
        {
            return $this->map[$host] ?? [];
        }
    };

    $policy->map = [
        'hooks.example.com' => ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946'],
        'private.example.com' => ['10.0.0.5'],
        'mapped.example.com' => ['::ffff:127.0.0.1'],
        'missing.example.com' => [],
    ];

    $literalOptions = $policy->options('https://1.1.1.1/webhook');
    expect($literalOptions)->toBe([
        'allow_redirects' => false,
        'proxy' => '',
        'curl' => [],
    ]);

    $httpsOptions = $policy->options('https://hooks.example.com/events');
    expect($httpsOptions['allow_redirects'])->toBeFalse()
        ->and($httpsOptions['proxy'])->toBe('')
        ->and($httpsOptions['curl'][CURLOPT_RESOLVE])->toBe([
            'hooks.example.com:443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]',
        ]);

    $httpOptions = $policy->options('http://hooks.example.com/events');
    expect($httpOptions['curl'][CURLOPT_RESOLVE])->toBe([
        'hooks.example.com:80:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]',
    ]);

    $customPortOptions = $policy->options('https://hooks.example.com:8443/events');
    expect($customPortOptions['curl'][CURLOPT_RESOLVE])->toBe([
        'hooks.example.com:8443:93.184.216.34,[2606:2800:220:1:248:1893:25c8:1946]',
    ]);

    foreach ([
        'not-a-url',
        'ftp://hooks.example.com/events',
        'https://user:secret@1.1.1.1/events',
        'https://missing.example.com/events',
        'https://private.example.com/events',
        'https://mapped.example.com/events',
        'https://127.0.0.1/events',
        'https://169.254.169.254/events',
    ] as $invalid) {
        expect(fn () => $policy->options($invalid))->toThrow(InvalidArgumentException::class);
    }
});
