<?php

use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Liberu\Foundation\ApiAccess\Http\Middleware\ApiContract;
use Liberu\Foundation\ApiAccess\Http\Middleware\Idempotency;
use Liberu\Foundation\ApiAccess\Http\Middleware\ReplayIdempotentRequest;
use Liberu\Foundation\ApiAccess\Support\IdempotencyStore;
use Symfony\Component\HttpKernel\Exception\HttpException;

it('reserves, completes, replays, expires, and forgets keys in IdempotencyStore', function () {
    $store = new IdempotencyStore();

    expect($store->begin('actor:1', 'key-1', '{"a":1}'))->toBeNull();

    // Re-entering while in progress returns the reserved row.
    $inProgress = $store->begin('actor:1', 'key-1', '{"a":1}');
    expect($inProgress)->not->toBeNull()
        ->and($inProgress->response_body)->toBeNull();

    // Different payload with the same key throws a conflict.
    expect(fn () => $store->begin('actor:1', 'key-1', '{"a":2}'))
        ->toThrow(RuntimeException::class, 'different request');

    $store->complete('actor:1', 'key-1', 201, '{"ok":true}');

    $completed = $store->begin('actor:1', 'key-1', '{"a":1}');
    expect($completed)->not->toBeNull()
        ->and((int) $completed->response_status)->toBe(201)
        ->and($completed->response_body)->toBe('{"ok":true}');

    // Expired rows can be re-reserved with a fresh request body.
    DB::table('api_idempotency_keys')
        ->where('identity_ref', 'actor:1')
        ->where('key', 'key-1')
        ->update(['expires_at' => now()->subMinute()]);

    expect($store->begin('actor:1', 'key-1', '{"a":3}'))->toBeNull();

    $store->forget('actor:1', 'key-1');
    expect(DB::table('api_idempotency_keys')->where('key', 'key-1')->exists())->toBeFalse();
});

it('handles pass-through, replay, in-progress, server error, and exceptions in Idempotency middleware', function () {
    $store = new IdempotencyStore();
    $middleware = new Idempotency($store);

    // GET and missing key pass through directly.
    $getRequest = Request::create('/items', 'GET', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'get-key']);
    $getResponse = $middleware->handle($getRequest, static fn (): Response => new Response('ok', 200));
    expect($getResponse->getStatusCode())->toBe(200)
        ->and($getResponse->headers->has('Idempotency-Key'))->toBeFalse();

    $noKeyRequest = Request::create('/items', 'POST', [], [], [], [], '{"x":1}');
    $noKeyResponse = $middleware->handle($noKeyRequest, static fn (): Response => new Response('ok', 201));
    expect($noKeyResponse->getStatusCode())->toBe(201);

    // First POST stores response; second replays it.
    $calls = 0;
    $postRequest = Request::create('/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'idem-1'], '{"x":1}');
    $first = $middleware->handle($postRequest, function () use (&$calls): Response {
        $calls++;

        return new Response('{"created":true}', 201, ['Content-Type' => 'application/json']);
    });
    expect($first->getStatusCode())->toBe(201)
        ->and($first->headers->get('Idempotency-Key'))->toBe('idem-1')
        ->and($calls)->toBe(1);

    $replayed = $middleware->handle($postRequest, function () use (&$calls): Response {
        $calls++;

        return new Response('{"created":false}', 201);
    });
    expect($replayed->getStatusCode())->toBe(201)
        ->and($replayed->getContent())->toBe('{"created":true}')
        ->and($replayed->headers->get('Idempotency-Replayed'))->toBe('true')
        ->and($calls)->toBe(1);

    // In-progress reservation returns 409.
    $store->begin(':', 'in-flight', '{"x":2}');
    $inFlightRequest = Request::create('/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'in-flight'], '{"x":2}');
    $conflict = $middleware->handle($inFlightRequest, static fn (): Response => new Response('ok', 200));
    expect($conflict->getStatusCode())->toBe(409);

    // 500 response forgets the key.
    $errRequest = Request::create('/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'err-500'], '{"x":3}');
    $errResponse = $middleware->handle($errRequest, static fn (): Response => new Response('fail', 500));
    expect($errResponse->getStatusCode())->toBe(500)
        ->and(DB::table('api_idempotency_keys')->where('key', 'err-500')->exists())->toBeFalse();

    // Exception forgets the key and rethrows.
    $boomRequest = Request::create('/items', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'err-boom'], '{"x":4}');
    expect(fn () => $middleware->handle($boomRequest, static function (): never {
        throw new RuntimeException('handler failed');
    }))->toThrow(RuntimeException::class, 'handler failed');
    expect(DB::table('api_idempotency_keys')->where('key', 'err-boom')->exists())->toBeFalse();
});

it('handles pass-through, replay, in-progress, non-2xx, and exceptions in ReplayIdempotentRequest middleware', function () {
    $store = new IdempotencyStore();
    $middleware = new ReplayIdempotentRequest($store);

    $noKey = Request::create('/orders', 'POST', [], [], [], [], '{}');
    expect($middleware->handle($noKey, static fn (): Response => new Response('ok', 200))->getStatusCode())->toBe(200);

    $req = Request::create('/orders', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'rep-1'], '{"order":1}');
    $first = $middleware->handle($req, static fn (): Response => new Response('{"id":10}', 201));
    expect($first->getStatusCode())->toBe(201);

    $second = $middleware->handle($req, static fn (): Response => new Response('{"id":11}', 201));
    expect($second->getStatusCode())->toBe(201)
        ->and($second->getContent())->toBe('{"id":10}')
        ->and($second->headers->get('Idempotent-Replayed'))->toBe('true');

    $store->begin('guest:none', 'rep-flight', '{"order":2}');
    $flight = Request::create('/orders', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'rep-flight'], '{"order":2}');
    $flightResponse = $middleware->handle($flight, static fn (): Response => new Response('ok', 200));
    expect($flightResponse->getStatusCode())->toBe(409)
        ->and($flightResponse->headers->get('Retry-After'))->toBe('1');

    // Non-2xx forgets the key.
    $bad = Request::create('/orders', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'rep-422'], '{"order":3}');
    expect($middleware->handle($bad, static fn (): Response => new Response('invalid', 422))->getStatusCode())->toBe(422)
        ->and(DB::table('api_idempotency_keys')->where('key', 'rep-422')->exists())->toBeFalse();

    // Exception forgets the key and rethrows.
    $boom = Request::create('/orders', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'rep-boom'], '{"order":4}');
    expect(fn () => $middleware->handle($boom, static function (): never {
        throw new RuntimeException('replay boom');
    }))->toThrow(RuntimeException::class, 'replay boom');
    expect(DB::table('api_idempotency_keys')->where('key', 'rep-boom')->exists())->toBeFalse();
});

it('enforces ETag, If-None-Match, If-Match, and idempotency in ApiContract middleware', function () {
    $store = new IdempotencyStore();
    $middleware = new ApiContract($store);

    // GET sets ETag and honours If-None-Match.
    $get = Request::create('/api/v1/assets', 'GET');
    $getResponse = $middleware->handle($get, static fn (): Response => new Response('{"data":[]}', 200));
    $etag = $getResponse->headers->get('ETag');
    expect($getResponse->getStatusCode())->toBe(200)
        ->and($etag)->toBeString()->not->toBeEmpty();

    $conditionalGet = Request::create('/api/v1/assets', 'GET', [], [], [], ['HTTP_IF_NONE_MATCH' => $etag]);
    $notModified = $middleware->handle($conditionalGet, static fn (): Response => new Response('{"data":[]}', 200));
    expect($notModified->getStatusCode())->toBe(304)
        ->and($notModified->headers->get('ETag'))->toBe($etag);

    // 204 omits ETag.
    $noContent = $middleware->handle(Request::create('/api/v1/assets', 'DELETE'), static fn (): Response => new Response('', 204));
    expect($noContent->getStatusCode())->toBe(204)
        ->and($noContent->headers->has('ETag'))->toBeFalse();

    // Invalid Idempotency-Key aborts 422.
    $invalidKey = Request::create('/api/v1/assets', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'bad key with spaces!'], '{}');
    expect(fn () => $middleware->handle($invalidKey, static fn (): Response => new Response('ok', 200)))
        ->toThrow(HttpException::class);

    // Valid Idempotency-Key caches and replays; payload mismatch returns 409 problem+json.
    $post = Request::create('/api/v1/assets', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'contract-1'], '{"name":"Pump"}');
    $created = $middleware->handle($post, static fn (): Response => new Response('{"id":1}', 201));
    expect($created->getStatusCode())->toBe(201);

    $replayed = $middleware->handle($post, static fn (): Response => new Response('{"id":2}', 201));
    expect($replayed->getStatusCode())->toBe(201)
        ->and($replayed->getContent())->toBe('{"id":1}')
        ->and($replayed->headers->get('Idempotency-Replayed'))->toBe('true');

    $conflictReq = Request::create('/api/v1/assets', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'contract-1'], '{"name":"Different"}');
    $conflict = $middleware->handle($conflictReq, static fn (): Response => new Response('{"id":3}', 201));
    expect($conflict->getStatusCode())->toBe(409)
        ->and($conflict->headers->get('Content-Type'))->toBe('application/problem+json');

    // If-Match without a route model fails with 412 and forgets the idempotency key.
    $preconditionReq = Request::create('/api/v1/assets/1', 'PUT', [], [], [], [
        'HTTP_IF_MATCH' => '"stale"',
        'HTTP_IDEMPOTENCY_KEY' => 'contract-precond',
    ], '{"name":"Pump"}');
    $precondition = $middleware->handle($preconditionReq, static fn (): Response => new Response('ok', 200));
    expect($precondition->getStatusCode())->toBe(412)
        ->and($precondition->headers->get('Content-Type'))->toBe('application/problem+json')
        ->and(DB::table('api_idempotency_keys')->where('key', 'contract-precond')->exists())->toBeFalse();

    // 500 response and thrown exception forget the idempotency key.
    $errReq = Request::create('/api/v1/assets', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'contract-500'], '{}');
    expect($middleware->handle($errReq, static fn (): Response => new Response('err', 500))->getStatusCode())->toBe(500)
        ->and(DB::table('api_idempotency_keys')->where('key', 'contract-500')->exists())->toBeFalse();

    $throwReq = Request::create('/api/v1/assets', 'POST', [], [], [], ['HTTP_IDEMPOTENCY_KEY' => 'contract-throw'], '{}');
    expect(fn () => $middleware->handle($throwReq, static function (): never {
        throw new RuntimeException('contract boom');
    }))->toThrow(RuntimeException::class, 'contract boom');
    expect(DB::table('api_idempotency_keys')->where('key', 'contract-throw')->exists())->toBeFalse();
});
