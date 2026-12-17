<?php

declare(strict_types=1);

namespace Liberu\Foundation\Webhooks\Support {
    final class WebhookUrlPolicyTestState
    {
        public static ?bool $curlLoaded = null;

        /** @var list<array<string, mixed>>|false|null */
        public static array|false|null $dnsRecords = null;
    }

    if (! function_exists(__NAMESPACE__.'\\extension_loaded')) {
        function extension_loaded(string $extension): bool
        {
            if ($extension === 'curl' && WebhookUrlPolicyTestState::$curlLoaded !== null) {
                return WebhookUrlPolicyTestState::$curlLoaded;
            }

            return \extension_loaded($extension);
        }
    }

    if (! function_exists(__NAMESPACE__.'\\dns_get_record')) {
        function dns_get_record(string $hostname, int $type = DNS_ANY, ?array &$authoritative_name_servers = null, ?array &$additional_records = null, bool $raw = false): array|false
        {
            if (WebhookUrlPolicyTestState::$dnsRecords !== null) {
                return WebhookUrlPolicyTestState::$dnsRecords;
            }

            return \dns_get_record($hostname, $type);
        }
    }
}

namespace {
    use Illuminate\Support\Facades\Http;
    use Liberu\Foundation\Webhooks\Actions\DeliverWebhook;
    use Liberu\Foundation\Webhooks\Actions\QueueWebhook;
    use Liberu\Foundation\Webhooks\Actions\RegisterEndpoint;
    use Liberu\Foundation\Webhooks\Actions\RotateEndpointSecret;
    use Liberu\Foundation\Webhooks\Models\WebhookDelivery;
    use Liberu\Foundation\Webhooks\Models\WebhookEndpoint;
    use Liberu\Foundation\Webhooks\Support\RetrySchedule;
    use Liberu\Foundation\Webhooks\Support\SigningSecretVault;
    use Liberu\Foundation\Webhooks\Support\WebhookUrlPolicy;
    use Liberu\Foundation\Webhooks\Support\WebhookUrlPolicyTestState;

    beforeEach(function (): void {
        $this->artisan('migrate');
        WebhookUrlPolicyTestState::$curlLoaded = null;
        WebhookUrlPolicyTestState::$dnsRecords = null;
    });

    afterEach(function (): void {
        WebhookUrlPolicyTestState::$curlLoaded = null;
        WebhookUrlPolicyTestState::$dnsRecords = null;
    });

    it('registers, queues, delivers, and rotates webhook endpoints', function (): void {
        Http::fake(['https://8.8.8.8/*' => Http::response('accepted', 202)]);

        $endpoint = app(RegisterEndpoint::class)->handle('owner-1', 'https://8.8.8.8/hooks', ['post.created'], 'initial-secret');
        expect($endpoint)->toBeInstanceOf(WebhookEndpoint::class)
            ->and(app(SigningSecretVault::class)->open($endpoint->signing_secret))->toBe('initial-secret');

        expect(app(QueueWebhook::class)->handle('00000000-0000-0000-0000-000000000001', 'post.created', ['post_id' => '1']))->toBe(1)
            ->and(app(QueueWebhook::class)->handle('00000000-0000-0000-0000-000000000001', 'post.created', ['post_id' => '1']))->toBe(0);

        $delivery = WebhookDelivery::query()->firstOrFail();
        expect(app(DeliverWebhook::class)->handle($delivery)->status)->toBe('delivered')
            ->and($delivery->refresh()->attempts)->toBe(1)
            ->and($delivery->endpoint)->toBeInstanceOf(WebhookEndpoint::class);

        $newSecret = app(RotateEndpointSecret::class)->handle($endpoint->refresh());
        expect($newSecret)->toHaveLength(64)
            ->and(app(SigningSecretVault::class)->open($endpoint->refresh()->signing_secret))->toBe($newSecret);
    });

    it('marks delivery failed when delivery throws an exception', function (): void {
        $endpoint = app(RegisterEndpoint::class)->handle('owner-1', 'https://127.0.0.1/hooks', ['post.created'], 'secret');
        app(QueueWebhook::class)->handle('00000000-0000-0000-0000-000000000002', 'post.created', ['post_id' => '2']);
        $delivery = WebhookDelivery::query()->where('event_id', '00000000-0000-0000-0000-000000000002')->firstOrFail();

        $result = app(DeliverWebhook::class)->handle($delivery);

        expect($result->status)->toBe('failed')
            ->and($result->response_excerpt)->toContain('public IP')
            ->and($result->next_attempt_at)->not->toBeNull();
    });

    it('uses bounded exponential retry delays', function (): void {
        $schedule = app(RetrySchedule::class);

        expect($schedule->seconds(0))->toBe(30)
            ->and($schedule->seconds(2))->toBe(60)
            ->and($schedule->seconds(20))->toBe(61440);
    });

    it('rejects invalid endpoint registration and empty events', function (): void {
        expect(fn () => app(RegisterEndpoint::class)->handle('owner-1', 'ftp://example.test/hooks', ['post.created']))
            ->toThrow(InvalidArgumentException::class, 'The webhook URL is invalid.');

        expect(fn () => app(RegisterEndpoint::class)->handle('owner-1', 'https://8.8.8.8/hooks', []))
            ->toThrow(InvalidArgumentException::class, 'At least one webhook event is required.');
    });

    it('enforces webhook url policy for invalid urls, dns resolution, private ips, and curl availability', function (): void {
        $policy = new WebhookUrlPolicy();

        expect(fn () => $policy->options('https://user:pass@8.8.8.8/hook'))
            ->toThrow(InvalidArgumentException::class, 'The webhook URL is invalid.');

        WebhookUrlPolicyTestState::$dnsRecords = [];
        expect(fn () => $policy->options('https://hooks.example.test/receive'))
            ->toThrow(InvalidArgumentException::class, 'The webhook host could not be resolved.');

        WebhookUrlPolicyTestState::$dnsRecords = [
            ['ip' => '8.8.8.8'],
            ['ipv6' => '2606:4700:4700::1111'],
        ];
        $options = $policy->options('https://hooks.example.test/receive');
        expect($options['curl'][CURLOPT_RESOLVE][0])->toBe('hooks.example.test:443:8.8.8.8,[2606:4700:4700::1111]');

        expect(fn () => $policy->options('https://[::ffff:127.0.0.1]/hook'))
            ->toThrow(InvalidArgumentException::class, 'Webhook destinations must use public IP addresses.');

        WebhookUrlPolicyTestState::$curlLoaded = false;
        expect(fn () => $policy->options('https://8.8.8.8/hook'))
            ->toThrow(RuntimeException::class, 'Secure webhook delivery requires the cURL extension.');
    });
}
