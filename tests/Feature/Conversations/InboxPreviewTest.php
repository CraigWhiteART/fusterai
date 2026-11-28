<?php

use App\Domains\Conversation\Models\Conversation;
use App\Domains\Conversation\Models\Thread;
use App\Domains\Conversation\Support\InboxPreviews;
use App\Domains\Customer\Models\Customer;
use App\Domains\Mailbox\Models\Mailbox;
use App\Models\Workspace;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Inertia\Testing\AssertableInertia as Assert;

/*
 * Each inbox row shows a grey snippet of the latest message under the
 * subject, as Gmail does.
 */

beforeEach(function () {
    Queue::fake();
    Event::fake();

    $this->workspace = Workspace::factory()->create();
    $this->user = agentUser($this->workspace);
    $this->mailbox = Mailbox::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->customer = Customer::factory()->create(['workspace_id' => $this->workspace->id]);
    $this->conversation = Conversation::factory()->create([
        'workspace_id' => $this->workspace->id,
        'mailbox_id' => $this->mailbox->id,
        'customer_id' => $this->customer->id,
        'status' => 'open',
        'last_reply_at' => now(),
    ]);
});

function previewThread(Conversation $conversation, array $attributes): Thread
{
    return Thread::factory()->create(array_merge([
        'conversation_id' => $conversation->id,
        'customer_id' => $conversation->customer_id,
        'user_id' => null,
        'type' => 'message',
        'body_plain' => null,
    ], $attributes));
}

it('shows the start of the latest message, skipping notes and unsent replies', function () {
    previewThread($this->conversation, ['body' => '<p>First question</p>']);
    previewThread($this->conversation, ['body' => "<style>p{color:red}</style><p>Where is my&nbsp;order?</p>\n<p>Thanks</p>"]);
    previewThread($this->conversation, ['type' => 'note', 'customer_id' => null, 'body' => 'Internal note']);
    previewThread($this->conversation, ['customer_id' => null, 'body' => 'Scheduled reply', 'send_at' => now()->addHour()]);

    expect(InboxPreviews::for([$this->conversation]))
        ->toBe([$this->conversation->id => 'Where is my order? Thanks']);
});

it('sends the preview with each inbox row', function () {
    previewThread($this->conversation, ['body' => '<p>Hello there</p>', 'body_plain' => 'Hello there']);

    $this->actingAs($this->user)
        ->get('/conversations')
        ->assertInertia(fn (Assert $page) => $page->where('conversations.data.0.preview', 'Hello there'));
});

it('cuts long messages short', function () {
    expect(mb_strlen(InboxPreviews::snippet(str_repeat('word ', 100))))->toBeLessThanOrEqual(161);
});
