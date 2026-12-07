<?php

namespace App\Domains\Commerce\Services;

use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The store's own order lookup (the same one customers use on the storefront):
 * order state, estimated dispatch and tracking for one order, keyed by order
 * number + the email on the order. Off until services.order_lookup.url is set.
 */
class OrderLookupService
{
    public function enabled(): bool
    {
        return filled(config('services.order_lookup.url'));
    }

    /**
     * @return array<string, mixed>|null The lookup's 200 body, or null when it is off, the order is not found or the lookup failed.
     */
    public function lookup(string $orderNumber, string $email): ?array
    {
        if (! $this->enabled() || trim($orderNumber) === '' || trim($email) === '') {
            return null;
        }

        try {
            $response = $this->post($orderNumber, $email);
            if ($response->status() === 503) {
                usleep(2_000_000);
                $response = $this->post($orderNumber, $email);
            }

            $body = $response->json();
            if ($response->status() !== 200 || ! is_array($body) || ! is_array($body['order'] ?? null)) {
                return null;
            }

            return $body;
        } catch (Throwable $e) {
            Log::warning('Order lookup failed', ['error' => $e->getMessage()]);

            return null;
        }
    }

    private function post(string $orderNumber, string $email): Response
    {
        return Http::timeout(15)->acceptJson()->asJson()->post((string) config('services.order_lookup.url'), [
            'order' => trim($orderNumber),
            'email' => trim($email),
            'source' => 'email_ai',
        ]);
    }
}
