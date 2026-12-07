<?php

require_once __DIR__.'/AgentTestHelpers.php';
require_once __DIR__.'/LoopTestHelpers.php';

use App\Domains\Agent\Models\AgentExample;
use App\Domains\Agent\Models\AgentTestCase;
use App\Domains\Agent\Services\ExampleSearch;
use App\Domains\Commerce\Services\CommerceFacts;
use App\Domains\Commerce\Services\OrderLookupService;
use Illuminate\Support\Facades\Http;

function lookupBody(array $order = [], ?array $queue = ['stage' => 'queued', 'from' => '2026-12-11', 'to' => '2026-12-12', 'resumeDate' => '2026-12-09']): array
{
    return [
        'order' => array_merge([
            'name' => '#SD8421', 'state' => 'waiting', 'statusPageUrl' => 'https://shop.test/orders/abc',
            'items' => [['title' => 'Widget', 'variant' => 'Blue', 'quantity' => 2, 'shipped' => 1]], 'shipments' => [],
        ], $order),
        'queue' => $queue,
        'notice' => 'New stock arrives Wed 9 Dec.',
    ];
}

test('the order lookup is off without a url and sends the order, email and source when on', function () {
    Http::fake(['lookup.test/*' => Http::response(lookupBody())]);

    config(['services.order_lookup.url' => null]);
    expect(app(OrderLookupService::class)->lookup('SD8421', 'buyer@example.com'))->toBeNull();
    Http::assertNothingSent();

    config(['services.order_lookup.url' => 'https://lookup.test/order-status']);
    $body = app(OrderLookupService::class)->lookup('SD8421', 'buyer@example.com');

    expect($body['order']['state'])->toBe('waiting');
    Http::assertSent(fn ($request) => $request['order'] === 'SD8421' && $request['email'] === 'buyer@example.com' && $request['source'] === 'email_ai');
});

test('an order the lookup cannot find, or a failing lookup, gives nothing', function (int $status) {
    config(['services.order_lookup.url' => 'https://lookup.test/order-status']);
    Http::fake(['lookup.test/*' => Http::response(['error' => 'nope'], $status)]);

    expect(app(OrderLookupService::class)->lookup('SD8421', 'buyer@example.com'))->toBeNull();
})->with([404, 400, 500]);

test('a waiting order gives the stock date and dispatch estimate in plain dates', function () {
    $facts = collect((new CommerceFacts)->orderLookupFacts(lookupBody(), 'https://shop.test/pages/contact#track'))->pluck('value', 'key');

    expect($facts['lookup.state'])->toContain('waiting for new stock')
        ->and($facts['lookup.stock_arrives'])->toBe('Wed 9 Dec (Wednesday 9 December 2026)')
        ->and($facts['lookup.dispatch_estimate'])->toBe('Fri 11 Dec (Friday 11 December 2026) to Sat 12 Dec (Saturday 12 December 2026)')
        ->and($facts['lookup.notice'])->toBe('New stock arrives Wed 9 Dec.')
        ->and($facts['lookup.status_page_url'])->toBe('https://shop.test/orders/abc')
        ->and($facts['lookup.track_page_url'])->toBe('https://shop.test/pages/contact#track')
        ->and($facts->keys()->filter(fn ($k) => str_starts_with($k, 'lookup.item'))->all())->toBe([]);

    $guidance = implode("\n", (new CommerceFacts)->orderLookupGuidance(lookupBody()));
    expect($guidance)->toContain('reserved in the queue')->toContain('not when it arrives')->toContain('queue position');
});

test('a shipped order gives its tracking with marketing parameters removed', function () {
    $body = lookupBody(['state' => 'shipped', 'shipments' => [[
        'status' => 'In transit', 'shippedAt' => '2026-12-05T03:00:00Z', 'deliveredAt' => null,
        'tracking' => [['company' => '4PX', 'number' => '4PX123', 'url' => 'https://shop.test/t?nums=4PX123&utm_source=x']],
    ]]], null);
    $facts = collect((new CommerceFacts)->orderLookupFacts($body, 'https://shop.test/pages/contact#track'))->pluck('value', 'key');

    expect($facts['lookup.shipment.0.tracking.0.url'])->toBe('https://shop.test/t?nums=4PX123')
        ->and($facts['lookup.shipment.0.shipped_at'])->toBe('Sat 5 Dec (Saturday 5 December 2026)')
        ->and($facts->has('lookup.dispatch_estimate'))->toBeFalse();
});

test('a waiting order with estimates off, and a cancelled order, give no date', function () {
    $off = implode("\n", (new CommerceFacts)->orderLookupGuidance(lookupBody([], null)));
    $cancelled = implode("\n", (new CommerceFacts)->orderLookupGuidance(lookupBody(['state' => 'cancelled'], null)));

    expect($off)->toContain('Give no date')
        ->and($cancelled)->toContain('Do not guess why')->toContain('reply options')
        ->and(collect((new CommerceFacts)->orderLookupFacts(lookupBody(['state' => 'cancelled'], null), 'https://shop.test/track'))->pluck('key'))->not->toContain('lookup.track_page_url');
});

test('seeding examples copies each real reply once, with identifiers scrubbed', function () {
    $f = loopTWorkspace('Hi, where is my order SD8421? It has been a while.');
    $case = loopTFrozenCase($f, 'Hi Alex, your order SD8421 went out this morning, thanks for your patience :)');
    AgentTestCase::create([
        'workspace_id' => $f['workspace']->id, 'playbook_id' => $f['playbook']->id, 'frozen_case_id' => $case->id,
        'name' => 'Order status', 'expectation' => [], 'source' => 'mining', 'status' => AgentTestCase::STATUS_ACTIVE,
    ]);

    $this->artisan('agent:seed-examples', ['--dry-run' => true])->assertSuccessful();
    expect(AgentExample::count())->toBe(0);

    $this->artisan('agent:seed-examples')->assertSuccessful();
    $this->artisan('agent:seed-examples')->assertSuccessful();

    $example = AgentExample::sole();
    expect($example->playbook_slug)->toBe('order_status')
        ->and($example->source)->toBe('history')
        ->and($example->reply)->toContain('went out this morning')->not->toContain('SD8421')
        ->and($example->customer_message)->toContain('where is my order')->not->toContain('SD8421');
});

test('examples fall back to the playbook\'s recent replies when the wording matches none', function () {
    $f = loopTWorkspace();
    loopTExample($f['workspace']->id, 'Hi there, apologies for the delay, we ran out of stock.');
    loopTExample($f['workspace']->id, 'Hi there, it shipped today :)');
    loopTExample($f['workspace']->id, 'Refund done.', 'refund_request');

    $found = app(ExampleSearch::class)->search($f['workspace']->id, 'zzzz qqqq', 'order_status', 3);

    expect($found)->toHaveCount(2)
        ->and(collect($found)->pluck('reply')->implode(' '))->not->toContain('Refund done');
});
