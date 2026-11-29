<?php

use App\Domains\Conversation\Models\Conversation;
use App\Domains\Conversation\Models\Thread;
use App\Domains\Customer\Models\Customer;
use App\Domains\Mailbox\Models\Mailbox;
use App\Models\Workspace;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/*
 * The search box above the inbox: `q` narrows the list by subject, customer
 * name or email, and message text, alongside the other filters.
 */

beforeEach(function () {
    Queue::fake();
    Event::fake();

    $this->workspace = Workspace::factory()->create();
    $this->user = agentUser($this->workspace);
    $this->mailbox = Mailbox::factory()->create(['workspace_id' => $this->workspace->id]);
});

function searchTConversation(array $attributes = [], array $customer = []): Conversation
{
    $t = test();

    return Conversation::factory()->create(array_merge([
        'workspace_id' => $t->workspace->id,
        'mailbox_id' => $t->mailbox->id,
        'customer_id' => Customer::factory()->create(array_merge(['workspace_id' => $t->workspace->id], $customer))->id,
        'status' => 'open',
        'subject' => 'Hello there',
        'last_reply_at' => now()->subMinutes(10),
    ], $attributes));
}

/** @return list<int> */
function searchTIds(string $query): array
{
    $t = test();
    $props = $t->actingAs($t->user)->get('/conversations?'.$query)->assertOk()->viewData('page')['props'];

    return array_column($props['conversations']['data'], 'id');
}

test('search matches the subject, the customer and message text, case-insensitively', function () {
    $bySubject = searchTConversation(['subject' => 'Cancel order #SD13383']);
    $byName = searchTConversation([], ['name' => 'Elise Alley', 'email' => 'elise@example.com']);
    $byEmail = searchTConversation([], ['name' => 'Someone', 'email' => 'mike.lehner@example.com']);
    $byBody = searchTConversation();
    Thread::factory()->create([
        'conversation_id' => $byBody->id,
        'type' => 'message',
        'body' => '<p>Tracking number ZX998877</p>',
        'body_plain' => 'Tracking number ZX998877',
    ]);
    searchTConversation(['subject' => 'Unrelated']);

    expect(searchTIds('q=sd13383'))->toBe([$bySubject->id])
        ->and(searchTIds('q=elise'))->toBe([$byName->id])
        ->and(searchTIds('q=LEHNER'))->toBe([$byEmail->id])
        ->and(searchTIds('q=zx998877'))->toBe([$byBody->id]);
});

test('every word must match, and other filters still apply', function () {
    $match = searchTConversation(['subject' => 'Refund for broken dial']);
    searchTConversation(['subject' => 'Refund for late parcel']);
    $closed = searchTConversation(['subject' => 'Refund for broken dial', 'status' => 'closed']);

    expect(searchTIds('q=refund+broken'))->toBe([$match->id])
        ->and(searchTIds('q=refund+broken&status=closed'))->toBe([$closed->id]);
});

test('search wildcards are taken literally and other workspaces stay hidden', function () {
    searchTConversation(['subject' => 'Anything at all']);
    Conversation::factory()->create(['status' => 'open', 'subject' => 'Anything at all']);
    $percent = searchTConversation(['subject' => '50% off']);

    expect(searchTIds('q=%25'))->toBe([$percent->id])
        ->and(searchTIds('q=anything'))->toHaveCount(1);
});

test('the search is echoed back in the filters', function () {
    $props = $this->actingAs($this->user)->get('/conversations?q=order')->assertOk()->viewData('page')['props'];

    expect($props['filters']['q'])->toBe('order');
});
