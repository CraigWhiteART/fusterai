<?php

namespace App\Domains\Commerce\Services;

use App\Domains\Commerce\Services\Tracking\TrackingStatus;
use Carbon\CarbonImmutable;

/**
 * Turns stored Shopify / carrier payloads into label-value facts and the
 * shipment guidance rules (stale scan, last-mile handoff, proof of delivery).
 * Same fields and rules as the legacy ContextBuilder::formatShopify,
 * formatTracking and formatRules, but as data so the agent pipeline can give
 * every fact an id and validate drafts against it. Pure: no I/O.
 */
class CommerceFacts
{
    /**
     * @param  array<string, mixed>  $payload  ShopifySnapshot payload with found=true
     * @return list<array{key: string, label: string, value: string}>
     */
    public function shopifyFacts(array $payload): array
    {
        $fields = [
            'customer_name' => 'Customer name (Shopify)',
            'order_number' => 'Order number',
            'order_date' => 'Order date',
            'order_age_days' => 'Order age in days',
            'payment_status' => 'Payment status',
            'fulfilment_status' => 'Fulfilment status',
            'tracking_number' => 'Tracking number',
            'tracking_url' => 'Tracking URL',
            'tracking_company' => 'Tracking company',
            'tracking_age_days' => 'Days since fulfilment',
            'shipping_country' => 'Shipping country',
            'shipping_country_code' => 'Shipping country code',
        ];

        $facts = [];
        foreach ($fields as $key => $label) {
            $value = $this->scalar($payload[$key] ?? null);
            if ($value !== null) {
                $value = str_ends_with($key, '_url') ? self::cleanUrl($value) : $value;
                $facts[] = ['key' => 'shopify.'.$key, 'label' => $label, 'value' => $value];
            }
        }

        foreach (['cancelled' => 'Order cancelled', 'refunded' => 'Order refunded'] as $key => $label) {
            if (array_key_exists($key, $payload) && $payload[$key] !== null) {
                $facts[] = ['key' => 'shopify.'.$key, 'label' => $label, 'value' => $payload[$key] ? 'yes' : 'no'];
            }
        }

        if (($payload['preorder_determined'] ?? false) === true) {
            $facts[] = ['key' => 'shopify.has_preorder_items', 'label' => 'Order has preorder items', 'value' => ($payload['has_preorder_items'] ?? false) ? 'yes' : 'no'];
        }

        foreach (array_values($payload['products'] ?? []) as $i => $product) {
            $stock = ($product['preorder'] ?? null) === true ? 'preorder' : (($product['preorder'] ?? null) === false ? 'current stock' : 'stock type unknown');
            $facts[] = [
                'key' => 'shopify.product.'.$i,
                'label' => 'Ordered product',
                'value' => sprintf(
                    '%s / %s x%s (%s)',
                    $product['title'] ?? 'unknown',
                    $product['variant'] ?? 'default',
                    $product['quantity'] ?? '?',
                    $stock,
                ),
            ];
        }

        $tags = array_values(array_filter((array) ($payload['order_tags'] ?? [])));
        if ($tags !== []) {
            $facts[] = ['key' => 'shopify.order_tags', 'label' => 'Order tags', 'value' => implode(', ', $tags)];
        }

        return $facts;
    }

    /**
     * Order notes are written by staff or apps and can carry anything, so they
     * are kept apart from facts and only ever shown as untrusted data.
     *
     * @param  array<string, mixed>  $payload
     */
    public function shopifyNotes(array $payload): ?string
    {
        $notes = trim((string) ($payload['notes'] ?? ''));

        return $notes === '' ? null : $notes;
    }

    /**
     * @param  array<string, mixed>  $payload  TrackingSnapshot payload with found=true
     * @return list<array{key: string, label: string, value: string}>
     */
    public function trackingFacts(array $payload): array
    {
        $fields = [
            'carrier_name' => 'Carrier',
            'tracking_number' => 'Carrier tracking number',
            'status_label' => 'Carrier status',
            'sub_status' => 'Carrier sub-status',
            'last_event' => 'Last carrier scan',
            'last_event_at' => 'Last carrier scan at',
            'days_since_last_scan' => 'Days since last scan',
            'estimated_delivery_at' => 'Estimated delivery (carrier estimate)',
            'delivered_at' => 'Delivered at',
            'last_mile_carrier' => 'Last-mile carrier',
            'last_mile_tracking_number' => 'Last-mile tracking number',
            'last_mile_tracking_url' => 'Last-mile tracking URL',
            'tracking_url' => 'Carrier tracking URL',
        ];

        $facts = [];
        foreach ($fields as $key => $label) {
            $value = $this->scalar($payload[$key] ?? null);
            if ($value !== null) {
                $value = str_ends_with($key, '_url') ? self::cleanUrl($value) : $value;
                $facts[] = ['key' => 'tracking.'.$key, 'label' => $label, 'value' => $value];
            }
        }

        $proof = is_array($payload['proof_of_delivery'] ?? null) ? $payload['proof_of_delivery'] : null;
        if ($proof !== null) {
            foreach (['label' => 'Proof of delivery', 'detail' => 'Proof detail', 'location' => 'Proof location'] as $key => $label) {
                $value = $this->scalar($proof[$key] ?? null);
                if ($value !== null) {
                    $facts[] = ['key' => 'tracking.proof.'.$key, 'label' => $label, 'value' => $value];
                }
            }
        }

        foreach (array_slice(array_values($payload['events'] ?? []), 0, 8) as $i => $event) {
            $facts[] = [
                'key' => 'tracking.event.'.$i,
                'label' => 'Carrier scan',
                'value' => sprintf(
                    '%s: %s%s%s',
                    $event['occurred_at'] ?? 'unknown time',
                    $event['description'] ?? 'no description',
                    filled($event['location'] ?? null) ? ' ('.$event['location'].')' : '',
                    ($event['last_mile'] ?? false) ? ' [last mile]' : '',
                ),
            ];
        }

        return $facts;
    }

    /**
     * The shipment rules ContextBuilder::formatRules applies, as plain guidance.
     *
     * @param  array<string, mixed>|null  $shopify
     * @param  array<string, mixed>|null  $tracking
     * @return list<string>
     */
    public function shipmentGuidance(?array $shopify, ?array $tracking, int $staleDays): array
    {
        $guidance = [];
        $trackingFound = (bool) ($tracking['found'] ?? false);
        $status = TrackingStatus::tryFrom((string) ($tracking['status'] ?? '')) ?? TrackingStatus::Unknown;

        if ($tracking !== null && ! $trackingFound) {
            $guidance[] = 'The carrier has no record for this shipment yet. Say tracking has no updates yet; do not infer that the parcel is lost, stuck or delayed.';
        }

        $scanAge = $trackingFound ? ($tracking['days_since_last_scan'] ?? null) : null;
        $age = $scanAge ?? ($shopify['tracking_age_days'] ?? null);
        if ($staleDays > 0 && is_numeric($age) && (int) $age >= $staleDays && ! $status->isDelivered()) {
            $what = $scanAge !== null ? 'The carrier last scanned this parcel' : 'The fulfilment was created';
            $guidance[] = "{$what} {$age} days ago, past the {$staleDays}-day threshold. Escalate to a human rather than claiming the parcel is lost; do not invent a carrier investigation.";
        }

        if ($trackingFound) {
            if ($status->needsAttention()) {
                $guidance[] = 'The carrier has flagged this shipment ('.$status->label().'). State the carrier status plainly and do not speculate about the cause. Do not say you are looking into it: if what happens next is a decision for the person sending (reship, refund, wait), give reply options.';
            }

            if (filled($tracking['last_mile_carrier'] ?? null) || filled($tracking['last_mile_tracking_number'] ?? null)) {
                $guidance[] = 'The parcel was handed to a domestic carrier ('.($tracking['last_mile_carrier'] ?? 'unknown').'). You may give the last-mile tracking number exactly as written in the evidence.';
            }

            $proof = is_array($tracking['proof_of_delivery'] ?? null) ? $tracking['proof_of_delivery'] : null;
            if ($proof !== null) {
                $guidance[] = ($proof['attributable'] ?? false)
                    ? 'The carrier recorded how the parcel was accepted ('.($proof['label'] ?? 'unknown').'). You may state this. Do not claim a signature image or photo is available.'
                    : 'The carrier marked this delivered but did not record who accepted it ('.($proof['label'] ?? 'unknown').'). Do not assert the customer received it and do not claim a signature exists.';
            }
        }

        return $guidance;
    }

    /**
     * Facts from the store's order lookup (OrderLookupService): where the
     * order is in dispatch, the estimated dispatch date and any tracking.
     *
     * @param  array<string, mixed>  $body  The lookup's 200 body
     * @return list<array{key: string, label: string, value: string}>
     */
    public function orderLookupFacts(array $body, ?string $customerUrl = null): array
    {
        $order = is_array($body['order'] ?? null) ? $body['order'] : [];
        $queue = is_array($body['queue'] ?? null) ? $body['queue'] : null;
        $state = (string) ($order['state'] ?? '');
        $facts = [];
        $add = function (string $key, string $label, ?string $value) use (&$facts): void {
            if ($value !== null && trim($value) !== '') {
                $facts[] = ['key' => 'lookup.'.$key, 'label' => $label, 'value' => trim($value)];
            }
        };

        $resume = $this->day($queue['resumeDate'] ?? null);
        $add('state', 'Where the order is now', match ($state) {
            'waiting' => $resume !== null ? 'reserved in the dispatch queue, waiting for new stock to arrive' : 'in the packing queue, waiting to be dispatched',
            'processing' => 'received and being processed; it joins the packing queue shortly',
            'partial' => 'partly shipped; the rest is waiting to be dispatched',
            'shipped' => 'shipped, on its way',
            'delivered' => 'delivered',
            'cancelled' => 'cancelled or refunded',
            default => null,
        });
        $add('stock_arrives', 'New stock arrives', $resume);

        $from = $this->day($queue['from'] ?? null);
        $to = $this->day($queue['to'] ?? null);
        if ($from !== null) {
            $add('dispatch_estimate', 'Estimated dispatch (an estimate of when it ships, not when it arrives)', $to !== null && $to !== $from ? "{$from} to {$to}" : $from);
        }
        $add('notice', 'Current dispatch notice from the store', $this->scalar($body['notice'] ?? null));

        if ($state === 'partial') {
            foreach (array_values((array) ($order['items'] ?? [])) as $i => $item) {
                $name = trim(($item['title'] ?? 'item').(filled($item['variant'] ?? null) ? ' / '.$item['variant'] : ''));
                $add('item.'.$i, 'Item shipped so far', sprintf('%s: %d of %d shipped', $name, (int) ($item['shipped'] ?? 0), (int) ($item['quantity'] ?? 0)));
            }
        }

        foreach (array_values((array) ($order['shipments'] ?? [])) as $i => $shipment) {
            $add("shipment.{$i}.status", 'Shipment status', $this->scalar($shipment['status'] ?? null));
            $add("shipment.{$i}.shipped_at", 'Shipped on', $this->day($shipment['shippedAt'] ?? null));
            $add("shipment.{$i}.delivered_at", 'Delivered on', $this->day($shipment['deliveredAt'] ?? null));
            foreach (array_values((array) ($shipment['tracking'] ?? [])) as $j => $tracking) {
                $add("shipment.{$i}.tracking.{$j}.company", 'Shipment carrier', $this->scalar($tracking['company'] ?? null));
                $add("shipment.{$i}.tracking.{$j}.number", 'Shipment tracking number', $this->scalar($tracking['number'] ?? null));
                $url = $this->scalar($tracking['url'] ?? null);
                $add("shipment.{$i}.tracking.{$j}.url", 'Shipment tracking link', $url !== null ? self::cleanUrl($url) : null);
            }
        }

        $add('status_page_url', 'The customer\'s own order page (offer it as "View your order")', $this->scalar($order['statusPageUrl'] ?? null));
        if (! in_array($state, ['delivered', 'cancelled'], true)) {
            $add('track_page_url', 'Page where the customer can check their order any time', $customerUrl);
        }

        return $facts;
    }

    /**
     * How to use the order lookup facts in a reply.
     *
     * @param  array<string, mixed>  $body
     * @return list<string>
     */
    public function orderLookupGuidance(array $body): array
    {
        $state = (string) (($body['order'] ?? [])['state'] ?? '');
        $queue = is_array($body['queue'] ?? null) ? $body['queue'] : null;
        $guidance = [];

        $guidance[] = match ($state) {
            'waiting' => match (true) {
                $queue === null => 'The order is waiting to be dispatched and no estimate is available. Say orders ship in the order they were placed and that a tracking email follows as soon as it ships. Give no date.',
                filled($queue['resumeDate'] ?? null) => 'The order is waiting for a stock delivery. Say when the new stock arrives, that their order is reserved in the queue, and give the estimated dispatch.',
                default => 'The order is in the packing queue with stock on hand. Give the estimated dispatch and say orders ship oldest first.',
            },
            'processing' => 'The order is not in the packing queue yet. Say it joins the queue shortly and that we will email if we need anything. Give no date.',
            'partial' => 'Part of the order has shipped. Give the tracking link for what shipped, and the estimated dispatch for the rest when there is one.',
            'shipped' => 'The order has shipped. Give the tracking link and the date it shipped.',
            'delivered' => 'The lookup shows the order as delivered. Give the delivery date. If the customer says it has not arrived, do not argue: that is a decision for the person sending, so give reply options.',
            'cancelled' => 'The lookup shows the order as cancelled or refunded. Do not guess why. What to tell the customer is a decision for the person sending, so give reply options.',
            default => 'Use the order lookup facts for where the order is.',
        };

        if (in_array($state, ['waiting', 'partial'], true) && $queue !== null) {
            $guidance[] = 'The estimated dispatch from the order lookup may be stated in a single reply, as an estimate ("estimated to ship", "should go out"). It is when the order ships, not when it arrives: delivery takes extra days depending on the country. Never promise an arrival date, and never promise arrival before Christmas.';
        }
        $guidance[] = 'Never mention a queue position, how many orders are ahead, or how many orders the store has. The current dispatch notice may be used as written.';
        if (in_array($state, ['waiting', 'processing', 'partial'], true)) {
            $guidance[] = 'Before the sign-off, tell the customer they can check their order any time at the check-your-order page (copy that link exactly from the evidence) and that their tracking number is emailed the moment it ships.';
        }

        return $guidance;
    }

    /** "Wed 9 Dec (Wednesday 9 December 2026)" from an ISO date or timestamp; null when unparseable. */
    private function day(mixed $value): ?string
    {
        $value = $this->scalar($value);
        if ($value === null) {
            return null;
        }

        try {
            $date = CarbonImmutable::parse($value);
        } catch (\Throwable) {
            return null;
        }

        return $date->format('D j M').' ('.$date->format('l j F Y').')';
    }

    /** Drops marketing parameters (utm_*) from a link before a customer sees it. */
    public static function cleanUrl(string $url): string
    {
        $clean = preg_replace('/(?<=[?&])utm_[^=&#]*=[^&#]*&?/i', '', $url) ?? $url;

        return preg_replace('/[?&](?=#|$)/', '', $clean) ?? $clean;
    }

    private function scalar(mixed $value): ?string
    {
        if ($value === null || is_array($value) || is_object($value)) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'yes' : 'no';
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
