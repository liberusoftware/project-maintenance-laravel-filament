<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Liberu\Foundation\Currency\Contracts\ExchangeRateProvider;
use Liberu\Foundation\Currency\Exceptions\CurrencyMismatch;
use Liberu\Foundation\Currency\Services\CurrencyConverter;
use Liberu\Foundation\Currency\Services\CurrencyRegistry;
use Liberu\Foundation\Currency\Services\OpenExchangeRateApiProvider;
use Liberu\Foundation\Currency\ValueObjects\Currency;
use Liberu\Foundation\Currency\ValueObjects\ExchangeRate;

it('converts amounts using direct, inverted, and fallback currency paths', function () {
    $registry = new CurrencyRegistry([
        'GBP' => ['minor_units' => 2, 'symbol' => '£'],
        'USD' => ['minor_units' => 2, 'symbol' => '$'],
        'EUR' => ['minor_units' => 2, 'symbol' => '€'],
    ]);

    $directProvider = new class() implements ExchangeRateProvider
    {
        public function rate(Currency $base, Currency $quote, DateTimeImmutable $effectiveAt): ?ExchangeRate
        {
            return match ($quote->code) {
                'USD' => new ExchangeRate($base, $quote, '1.25', 'test', 'market', $effectiveAt, 4, false),
                'EUR' => new ExchangeRate($base, $quote, '0.80', 'test', 'market', $effectiveAt, 4, true),
                default => null,
            };
        }
    };

    $converter = new CurrencyConverter($registry, $directProvider);

    expect($converter->convertAmount(100.0, 'gbp', 'GBP'))->toBe(100.0)
        ->and($converter->convertAmount(100.0, 'GBP', 'USD'))->toBe(125.0)
        ->and($converter->convertAmount(100.0, 'GBP', 'EUR'))->toBe(125.0)
        ->and($converter->convertAmount(100.0, 'GBP', 'UNKNOWN'))->toBeNull()
        ->and($converter->convertAmount(100.0, 'UNKNOWN', 'GBP'))->toBeNull();

    $invalidRateProvider = new class() implements ExchangeRateProvider
    {
        public function rate(Currency $base, Currency $quote, DateTimeImmutable $effectiveAt): ?ExchangeRate
        {
            return new ExchangeRate($base, $quote, '0', 'test', 'market', $effectiveAt, 4);
        }
    };

    $zeroConverter = new CurrencyConverter($registry, $invalidRateProvider);
    expect($zeroConverter->convertAmount(50.0, 'GBP', 'USD'))->toBeNull();

    $nullRateProvider = new class() implements ExchangeRateProvider
    {
        public function rate(Currency $base, Currency $quote, DateTimeImmutable $effectiveAt): ?ExchangeRate
        {
            return null;
        }
    };

    expect((new CurrencyConverter($registry, $nullRateProvider))->convertAmount(50.0, 'GBP', 'USD'))->toBeNull();
});

it('fetches, caches, and falls back in OpenExchangeRateApiProvider', function () {
    Cache::flush();

    $gbp = new Currency('GBP', 2, '£');
    $usd = new Currency('USD', 2, '$');
    $jpy = new Currency('JPY', 0, '¥');
    $now = new DateTimeImmutable('2026-08-01T00:00:00Z');
    $provider = new OpenExchangeRateApiProvider();

    config()->set('currency.exchange_rates_enabled', false);
    expect($provider->rate($gbp, $usd, $now))->toBeNull();

    config()->set('currency.exchange_rates_enabled', true);
    config()->set('currency.stale_after_seconds', 3600);
    config()->set('currency.exchange_rate_api_url', 'https://primary.er.test/v6/latest/{base}');
    config()->set('currency.exchange_rate_api_fallback_url', '');

    Http::fake([
        'https://primary.er.test/v6/latest/GBP' => Http::response([
            'result' => 'success',
            'time_last_update_unix' => 1700000000,
            'rates' => ['USD' => 1.28, 'EUR' => 0],
        ], 200),
    ]);

    $rate = $provider->rate($gbp, $usd, $now);
    expect($rate)->toBeInstanceOf(ExchangeRate::class)
        ->and($rate->rate)->toBe('1.28')
        ->and($rate->source)->toBe('primary.er.test')
        ->and($rate->effectiveAt->getTimestamp())->toBe(1700000000)
        ->and($provider->rate($gbp, $jpy, $now))->toBeNull();

    // Second call hits cache without extra HTTP requests.
    $cached = $provider->rate($gbp, $usd, $now);
    expect($cached?->rate)->toBe('1.28');
    Http::assertSentCount(1);

    // Fallback endpoint used when primary fails.
    Cache::flush();
    config()->set('currency.exchange_rate_api_url', 'https://broken.er.test/v6/latest/{base}');
    config()->set('currency.exchange_rate_api_fallback_url', 'https://backup.er.test/v6/latest/{base}');

    Http::fake([
        'https://broken.er.test/v6/latest/GBP' => Http::response([], 500),
        'https://backup.er.test/v6/latest/GBP' => Http::response([
            'result' => 'success',
            'rates' => ['USD' => 1.31],
        ], 200),
    ]);

    $fallbackRate = $provider->rate($gbp, $usd, $now);
    expect($fallbackRate)->toBeInstanceOf(ExchangeRate::class)
        ->and($fallbackRate->rate)->toBe('1.31')
        ->and($fallbackRate->source)->toBe('backup.er.test')
        ->and($fallbackRate->effectiveAt)->toBe($now);

    // Exception thrown by HTTP client returns null cleanly.
    Cache::flush();
    config()->set('currency.exchange_rate_api_url', 'https://throws.er.test/v6/latest/{base}');
    config()->set('currency.exchange_rate_api_fallback_url', '');

    Http::fake(fn () => throw new RuntimeException('network error'));
    expect($provider->rate($gbp, $usd, $now))->toBeNull();
});

it('constructs CurrencyMismatch exceptions', function () {
    $exception = new CurrencyMismatch('Currencies do not match.');
    expect($exception)->toBeInstanceOf(InvalidArgumentException::class)
        ->and($exception->getMessage())->toBe('Currencies do not match.');
});
