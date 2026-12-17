<?php

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Liberu\Foundation\Integrations\Models\Webhook;
use Liberu\Foundation\Integrations\Models\WebhookDelivery as IntegrationWebhookDelivery;
use Liberu\Foundation\Integrations\Services\WebhookService;
use Liberu\Foundation\Webhooks\Actions\DeliverWebhook;
use Liberu\Foundation\Webhooks\Actions\QueueWebhook;
use Liberu\Foundation\Webhooks\Actions\RegisterEndpoint;
use Liberu\Foundation\Webhooks\Actions\RotateEndpointSecret;
use Liberu\Foundation\Webhooks\Models\WebhookDelivery;
use Liberu\Foundation\Webhooks\Support\RetrySchedule;
use Liberu\Foundation\Webhooks\Support\SigningSecretVault;
use Liberu\Foundation\Webhooks\Support\WebhookSigner;
use Liberu\Foundation\Webhooks\Support\WebhookUrlPolicy;

it('registers, rotates, queues, and delivers foundation webhooks', function () {
    $vault = new SigningSecretVault();
    $register = new RegisterEndpoint($vault);

    expect(fn () => $register->handle('team:1', 'ftp://invalid.test', ['asset.created']))
        ->toThrow(InvalidArgumentException::class, 'URL');
    expect(fn () => $register->handle('team:1', 'https://hooks.example.test/a', ['', '']))
        ->toThrow(InvalidArgumentException::class, 'event');

    $specific = $register->handle('team:1', 'https://hooks.example.test/specific', ['asset.created', 'asset.created'], 'initial-secret');
    $wildcard = $register->handle('team:1', 'https://hooks.example.test/all', ['*']);
    $inactive = $register->handle('team:1', 'https://hooks.example.test/off', ['asset.created']);
    $inactive->update(['active' => false]);

    expect($specific->events)->toBe(['asset.created'])
        ->and($vault->open($specific->signing_secret))->toBe('initial-secret');

    $rotate = new RotateEndpointSecret($vault);
    $newSecret = $rotate->handle($specific);
    $specific->refresh();
    expect($newSecret)->not->toBe('initial-secret')
        ->and($vault->open($specific->signing_secret))->toBe($newSecret)
        ->and($specific->rotated_at)->not->toBeNull();

    $queue = new QueueWebhook();
    $eventId = (string) Str::uuid();
    expect($queue->handle($eventId, 'asset.created', ['id' => 42]))->toBe(2)
        // Re-queuing the same event_id is idempotent.
        ->and($queue->handle($eventId, 'asset.created', ['id' => 42]))->toBe(0);

    $stubUrls = new class() extends WebhookUrlPolicy
    {
        public function options(string $url): array
        {
            return [];
        }
    };

    $deliver = new DeliverWebhook($vault, new WebhookSigner(), new RetrySchedule(), $stubUrls);
    $deliveries = WebhookDelivery::query()->orderBy('endpoint_id')->get();
    expect($deliveries)->toHaveCount(2);

    // 200 response marks delivered; subsequent 500 responses mark failed with retry scheduled.
    Http::fake([
        '*' => Http::sequence()
            ->push('{"received":true}', 200)
            ->push('server error', 500)
            ->push('server error', 500)
            ->push('server error', 500),
    ]);

    $delivered = $deliver->handle($deliveries[0]);
    expect($delivered->status)->toBe('delivered')
        ->and($delivered->attempts)->toBe(1)
        ->and($delivered->response_status)->toBe(200)
        ->and($delivered->next_attempt_at)->toBeNull();

    $failed = $deliver->handle($deliveries[1]);
    expect($failed->status)->toBe('failed')
        ->and($failed->attempts)->toBe(1)
        ->and($failed->response_status)->toBe(500)
        ->and($failed->next_attempt_at)->not->toBeNull();

    // Exception during delivery marks failed and records error excerpt.
    $throwingUrls = new class() extends WebhookUrlPolicy
    {
        public function options(string $url): array
        {
            throw new InvalidArgumentException('Blocked destination');
        }
    };
    $deliverBlocked = new DeliverWebhook($vault, new WebhookSigner(), new RetrySchedule(), $throwingUrls);
    $blocked = $deliverBlocked->handle($deliveries[1]);
    expect($blocked->status)->toBe('failed')
        ->and($blocked->attempts)->toBe(2)
        ->and($blocked->response_excerpt)->toContain('Blocked destination');
});

it('registers, updates, signs, dispatches, and auto-disables integration webhooks', function () {
    $service = new WebhookService();

    $webhook = $service->register([
        'name' => 'ERP Sync',
        'url' => 'https://erp.example.test/webhook',
        'events' => ['task.created'],
        'secret' => 'top-secret',
    ]);

    expect($webhook->name)->toBe('ERP Sync')
        ->and($webhook->is_active)->toBeTrue()
        ->and($webhook->failure_count)->toBe(0);

    $updated = $service->update($webhook, [
        'name' => 'ERP Sync v2',
        'events' => ['task.created', 'task.completed'],
    ]);
    expect($updated->name)->toBe('ERP Sync v2')
        ->and($updated->events)->toBe(['task.created', 'task.completed']);

    $rotated = $service->regenerateSecret($updated);
    expect($rotated)->toBeString()->not->toBe('top-secret');

    $body = '{"event":"task.created"}';
    $validSig = 'sha256='.hash_hmac('sha256', $body, $rotated);
    expect($service->verifySignature($body, $validSig, $rotated))->toBeTrue()
        ->and($service->verifySignature($body, 'sha256=wrong', $rotated))->toBeFalse()
        ->and($service->verifySignature($body, '', ''))->toBeTrue();

    // Sequence: 200 success, 502 failure, then thrown exception on 10th consecutive failure.
    Http::fake([
        'https://erp.example.test/webhook' => Http::sequence()
            ->push('ok', 200)
            ->push('bad gateway', 502)
            ->whenEmpty(fn () => throw new RuntimeException('connection refused')),
    ]);

    // Successful dispatch resets failure_count and logs delivery.
    $service->dispatch('task.created', ['task_id' => 1]);
    $updated->refresh();
    expect($updated->failure_count)->toBe(0)
        ->and($updated->last_triggered_at)->not->toBeNull()
        ->and($updated->deliveries()->count())->toBe(1)
        ->and($updated->deliveries()->first()?->success)->toBeTrue()
        ->and($updated->deliveries()->first()?->webhook->is($updated))->toBeTrue();

    // Failed HTTP response increments failure_count.
    expect($service->send($updated, 'task.created', ['task_id' => 2]))->toBeFalse();
    $updated->refresh();
    expect($updated->failure_count)->toBe(1)
        ->and($updated->is_active)->toBeTrue();

    // 10th consecutive failure auto-disables the webhook.
    $updated->update(['failure_count' => 9]);
    expect($service->send($updated, 'task.created', ['task_id' => 3]))->toBeFalse();
    $updated->refresh();
    expect($updated->failure_count)->toBe(10)
        ->and($updated->is_active)->toBeFalse()
        ->and(IntegrationWebhookDelivery::query()->where('webhook_id', $updated->id)->count())->toBe(3);

    expect(Webhook::EVENTS)->toContain('task.created');
});
