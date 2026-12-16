<?php

namespace Liberu\Foundation\Integrations\Services;

use Liberu\Foundation\Integrations\Models\AccountingIntegration;
use RuntimeException;
use Throwable;

class AccountingService
{
    public function __construct(protected object $quickbooksService, protected object $xeroService) {}

    public function syncInvoice(AccountingIntegration $integration, $invoice)
    {
        return match ($integration->platform) {
            'quickbooks' => $this->quickbooksService->syncInvoice($integration, $invoice),
            'xero' => $this->xeroService->syncInvoice($integration, $invoice),
            default => throw $this->unsupportedPlatform(),
        };
    }

    public function syncPayment(AccountingIntegration $integration, $payment)
    {
        return match ($integration->platform) {
            'quickbooks' => $this->quickbooksService->syncPayment($integration, $payment),
            'xero' => $this->xeroService->syncPayment($integration, $payment),
            default => throw $this->unsupportedPlatform(),
        };
    }

    public function connectPlatform(string $platform, array $credentials)
    {
        return match ($platform) {
            'quickbooks' => $this->quickbooksService->connect($credentials),
            'xero' => $this->xeroService->connect($credentials),
            default => throw $this->unsupportedPlatform(),
        };
    }

    private function unsupportedPlatform(): Throwable
    {
        $exceptionClass = 'App\\Exceptions\\AccountingIntegrationException';

        if (class_exists($exceptionClass) && is_subclass_of($exceptionClass, Throwable::class)) {
            return new $exceptionClass('Unsupported accounting platform');
        }

        return new RuntimeException('Unsupported accounting platform');
    }
}
