<?php

require_once __DIR__.'/AgentTestHelpers.php';

use App\Domains\Agent\Agents\ComposeReplyAgent;
use App\Domains\Agent\Agents\ValidatorAgent;
use App\Domains\Agent\Models\AgentRun;
use App\Domains\Agent\Models\FeedbackEvent;
use App\Domains\Agent\Pipeline\AgentPipeline;
use App\Domains\Agent\Pipeline\DeterministicValidator;
use App\Domains\Agent\Pipeline\EvidenceLedger;
use App\Domains\Agent\Pipeline\InstructionSet;
use App\Domains\Agent\Pipeline\PipelineInput;
use App\Domains\Agent\Pipeline\PolicyGate;
use App\Domains\Agent\Pipeline\PromptBuilder;
use App\Domains\Agent\Pipeline\VoiceSpec;
use App\Domains\Agent\Services\AgentBootstrapper;
use App\Domains\Conversation\Models\AiSuggestion;
use App\Enums\ThreadType;
use App\Models\User;
use App\Services\ThreadService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Laravel\Ai\Prompts\AgentPrompt;

beforeEach(function () {
    Http::preventStrayRequests();
});

const OPT_REFUND = "Hi Alex,\n\nI've refunded the express shipping on your order. It can take a few days to show on your statement.\n\nCheers,";
const OPT_DECLINE = "Hi Alex,\n\nI can't refund the shipping on this order, because the parcel was sent with the service you chose at checkout.\n\nCheers,";
const OPT_REPLACE = "Hi Alex,\n\nI've sent a replacement, and you will get a tracking email once it leaves.\n\nCheers,";

/** @return array{label: string, reply: string, staff_action: string, when: string} */
function optT(string $label, string $reply, string $staffAction = '', string $when = 'When it fits.'): array
{
    return ['label' => $label, 'reply' => $reply, 'staff_action' => $staffAction, 'when' => $when];
}

function optTRefund(): array
{
    return optT('Refund the shipping', OPT_REFUND, 'Refund the express shipping fee on the order in Shopify', 'The parcel went by standard post.');
}

function optTDecline(): array
{
    return optT('Decline, explain why', OPT_DECLINE, '', 'Express was used as paid for.');
}

function optTRun(array $case, string $purpose = AgentRun::PURPOSE_LIVE): AgentRun
{
    $run = app(AgentPipeline::class)->run(PipelineInput::fromConversation($case['conversation']->fresh(), $purpose))->run;
    expect($run)->not->toBeNull();

    return $run;
}

/** @param  list<array{verdict: string, issues: list<array<string, mixed>>}>  $responses */
function optTFakeValidator(array ...$responses): void
{
    ValidatorAgent::fake(array_map(fn ($r) => agentTStructured($r, 0, 0, 'claude-sonnet-5-5'), $responses));
}

test('reply options are normalised and stored, and the draft is the first option whatever the model put in reply', function () {
    $case = agentTCase('I paid for express shipping but it came by normal post. Can I get the shipping back?');
    agentTFakeTriage('order_status');
    agentTFakeWriter([
        'reply' => 'Something the model wrote that is not the first option.',
        'needs_human' => false,
        'internal_note' => 'Decide whether to refund the express fee.',
        'options' => [
            ['label' => '  Refund the shipping ', 'reply' => OPT_REFUND."\n", 'staff_action' => ' Refund the express shipping fee on the order in Shopify ', 'when' => 'The parcel went by standard post.'],
            ['label' => 'Empty', 'reply' => '   ', 'staff_action' => '', 'when' => ''],
            'not an option',
            ['label' => '', 'reply' => OPT_DECLINE],
            optT('Same again', OPT_DECLINE),
            optT('Send a replacement', OPT_REPLACE, 'Send a replacement order in Shopify'),
            optT('Fourth', "Hi Alex,\n\nI can't help with this one.\n\nCheers,"),
            optT('Fifth is cut off', "Hi Alex,\n\nA fifth outcome.\n\nCheers,"),
        ],
    ]);
    agentTFakeValidator('pass');

    $run = optTRun($case);

    expect($run->decision)->toBe('draft')
        ->and($run->options)->toHaveCount(4)
        // jsonb does not keep key order, so compare by value.
        ->and($run->options[0])->toEqual([
            'label' => 'Refund the shipping',
            'reply' => OPT_REFUND,
            'staff_action' => 'Refund the express shipping fee on the order in Shopify',
            'when' => 'The parcel went by standard post.',
        ])
        ->and($run->options[1])->toEqual(['label' => 'Option 2', 'reply' => OPT_DECLINE, 'staff_action' => '', 'when' => ''])
        ->and(array_column($run->options, 'label'))->toBe(['Refund the shipping', 'Option 2', 'Send a replacement', 'Fourth'])
        ->and($run->draft)->toBe(OPT_REFUND)
        ->and($run->validator['passed'])->toBeTrue()
        ->and($run->validator['rewrites'])->toBe(0)
        ->and($run->internal_note)->toContain('Decide whether to refund')
        ->and(AiSuggestion::where('agent_run_id', $run->id)->sole()->content)->toBe(OPT_REFUND);

    // One validator call sees every option.
    ValidatorAgent::assertPrompted(fn (AgentPrompt $p) => str_contains($p->prompt, 'kind=draft_options')
        && str_contains($p->prompt, 'OPTION 1: Refund the shipping')
        && str_contains($p->prompt, 'Staff action before sending: Refund the express shipping fee')
        && str_contains($p->prompt, 'OPTION 4: Fourth')
        && ! str_contains($p->prompt, 'Fifth'));
    expect(collect($run->trace['usage'])->where('step', 'validator'))->toHaveCount(1);
});

test('options are never auto-sent: the run needs a choice', function () {
    $case = agentTCase('Can I get the shipping back?');
    agentTFakeTriage('order_status');
    agentTFakeWriter(['reply' => OPT_REFUND, 'options' => [optTRefund(), optTDecline()]]);
    agentTFakeValidator('pass');

    $run = optTRun($case);

    expect($run->decision)->toBe('draft')
        ->and($run->auto_send['blockers'])->toContain('choose_option', 'needs_human')
        ->and($run->auto_send['would_auto_send'])->toBeFalse();
});

test('the policy gate blocks auto-send on options with its own blocker, and a missing key blocks', function () {
    $in = [
        'agent_mode' => 'live', 'kill_switch' => false, 'triage_failed' => false,
        'playbook' => ['mode' => 'auto', 'rollout_percent' => 100, 'always_human' => false], 'rollout_bucket' => 10,
        'risk_flags' => [], 'writer_handover' => null, 'needs_human' => false, 'related_open_conversations' => false,
        'order_withheld' => false, 'missing_evidence' => [], 'validator_passed' => true, 'validator_error' => false,
        'has_draft' => true, 'proposed_actions' => [],
        'auto_send' => [
            'context_error' => false, 'purpose_live' => true, 'paused' => false, 'playbook_hold' => false, 'rewrites' => 0,
            'claims_grounded' => true, 'language' => 'en', 'allowed_languages' => ['en'], 'sentiment' => 'calm', 'channel' => 'email',
            'allowed_channels' => ['email'], 'human_replied' => false, 'customer_blocked' => false, 'inbound_automated' => false,
            'requested_by_human' => false, 'daily_remaining' => 5, 'customer_remaining' => 5, 'consecutive_remaining' => 2, 'hourly_breaker' => false,
        ],
    ];

    expect(PolicyGate::decide([...$in, 'has_options' => false])['decision'])->toBe('auto_send');

    $withOptions = PolicyGate::decide([...$in, 'has_options' => true]);
    expect($withOptions['decision'])->toBe('draft')
        ->and($withOptions['reason'])->toBeNull()
        ->and($withOptions['auto_send_blockers'])->toBe(['choose_option'])
        ->and(PolicyGate::decide($in)['auto_send_blockers'])->toBe(['choose_option']);
});

test('an option may state the outcome its staff action covers; a single reply may not', function () {
    $check = fn (string $draft, string $staffAction = '') => array_column(
        app(DeterministicValidator::class)->check($draft, [], new EvidenceLedger, [], new VoiceSpec(null, 'friendly'), [], $staffAction),
        'check',
    );

    expect($check(OPT_REFUND))->toContain('claimed_action')
        ->and($check(OPT_REFUND, 'Refund the express shipping fee in Shopify'))->not->toContain('claimed_action')
        // The staff action has to be about the thing the reply says was done.
        ->and($check(OPT_REFUND, 'Send a replacement order'))->toContain('claimed_action')
        ->and($check(OPT_REPLACE, 'Send a replacement order in Shopify'))->not->toContain('claimed_action')
        ->and($check('Your order has been cancelled.', 'Cancel the order in Shopify'))->not->toContain('claimed_action')
        ->and($check('I have updated your shipping address.', 'Change the address on the order'))->not->toContain('claimed_action')
        // Everything else still applies inside an option.
        ->and($check("I've refunded \$12.50 to your card.", 'Refund the shipping in Shopify'))->toBe(['money']);
});

test('an option that fails the code checks is dropped after the one rewrite and the rest are kept', function () {
    $case = agentTCase('Can I get the shipping back?');
    agentTFakeTriage('order_status');
    $invented = optT('Partial refund', "Hi Alex,\n\nI've refunded \$12.50 of the shipping.\n\nCheers,", 'Refund part of the shipping in Shopify');
    $submission = ['reply' => OPT_REFUND, 'options' => [optTRefund(), $invented, optTDecline()]];
    agentTFakeWriter($submission, $submission);
    optTFakeValidator(['verdict' => 'pass', 'issues' => []], ['verdict' => 'pass', 'issues' => []]);

    $run = optTRun($case);

    expect($run->decision)->toBe('draft')
        ->and(array_column($run->options, 'label'))->toBe(['Refund the shipping', 'Decline, explain why'])
        ->and($run->draft)->toBe(OPT_REFUND)
        ->and($run->validator['passed'])->toBeTrue()
        ->and($run->validator['rewrites'])->toBe(1)
        ->and($run->validator['deterministic'][0][0])->toMatchArray(['check' => 'money', 'option' => 2])
        ->and($run->validator['dropped_options'])->toHaveCount(1)
        ->and($run->validator['dropped_options'][0]['label'])->toBe('Partial refund')
        ->and($run->validator['dropped_options'][0]['problems'][0])->toContain('$12.50')
        ->and($run->auto_send['blockers'])->toContain('choose_option');

    // The rewrite was told which option failed, as data; the failing option never reached the model validator.
    ComposeReplyAgent::assertPrompted(fn (AgentPrompt $p) => str_contains($p->prompt, 'failed validation')
        && str_contains($p->prompt, 'Option 2 (Partial refund): '));
    ValidatorAgent::assertNotPrompted(fn (AgentPrompt $p) => str_contains($p->prompt, 'Partial refund'));
});

test('the model validator judges each option; a single survivor stays as a one-option list', function () {
    $case = agentTCase('Can I get the shipping back?');
    agentTFakeTriage('order_status');
    $submission = ['reply' => OPT_REFUND, 'options' => [optTRefund(), optTDecline()]];
    agentTFakeWriter($submission, $submission);
    $fail = ['verdict' => 'fail', 'issues' => [['option' => 1, 'quote' => 'a few days', 'problem' => 'The refund time is not in the evidence.']]];
    optTFakeValidator($fail, $fail);

    $run = optTRun($case);

    expect($run->decision)->toBe('draft')
        ->and($run->options)->toHaveCount(1)
        ->and($run->options[0]['label'])->toBe('Decline, explain why')
        ->and($run->draft)->toBe(OPT_DECLINE)
        ->and($run->validator['passed'])->toBeTrue()
        ->and($run->validator['llm']['issues'][0]['option'])->toBe(1)
        ->and($run->validator['dropped_options'][0]['label'])->toBe('Refund the shipping')
        // Still waits for a person, even with one option left.
        ->and($run->auto_send['blockers'])->toContain('choose_option', 'needs_human')
        ->and(AiSuggestion::where('agent_run_id', $run->id)->sole()->content)->toBe(OPT_DECLINE);
});

test('a validator issue that names no option counts against every option', function () {
    $case = agentTCase('Can I get the shipping back?');
    agentTFakeTriage('order_status');
    $submission = ['reply' => OPT_REFUND, 'options' => [optTRefund(), optTDecline()]];
    agentTFakeWriter($submission, $submission);
    $fail = ['verdict' => 'fail', 'issues' => [['quote' => 'Hi Alex', 'problem' => 'Wrong greeting.']]];
    optTFakeValidator($fail, $fail);

    $run = optTRun($case);

    expect($run->decision)->toBe('handover')
        ->and($run->handover_reason)->toBe('validation_failed')
        ->and($run->options)->toBeNull();
});

test('when every option fails the run hands over', function () {
    $case = agentTCase('Can I get the shipping back?');
    agentTFakeTriage('order_status');
    $submission = ['reply' => 'x', 'options' => [
        optT('Refund', "Hi Alex, I've refunded \$49.95.", 'Refund the order in Shopify'),
        // States an outcome that no staff action covers.
        optT('Replace', 'Hi Alex, we have sent a replacement.'),
    ]];
    agentTFakeWriter($submission, $submission);
    agentTFakeValidator('pass');

    $run = optTRun($case);

    expect($run->decision)->toBe('handover')
        ->and($run->handover_reason)->toBe('validation_failed')
        ->and($run->draft)->toBeNull()
        ->and($run->options)->toBeNull()
        ->and($run->validator['passed'])->toBeFalse()
        ->and($run->validator['rejected_draft'])->toContain('$49.95')
        ->and(collect($run->validator['deterministic'][1])->pluck('check', 'option')->all())->toBe([1 => 'money', 2 => 'claimed_action'])
        ->and(AiSuggestion::where('conversation_id', $case['conversation']->id)->exists())->toBeFalse();

    ValidatorAgent::assertNeverPrompted();
});

test('a single reply has no options, and holding wording in it still waits for a person', function () {
    $plain = agentTCase('Hi, has my order shipped yet?');
    agentTFakeTriage('order_status');
    agentTFakeWriter(['reply' => 'Hi Alex, could you send me your order number?', 'options' => []]);
    agentTFakeValidator('pass');
    $run = optTRun($plain);

    expect($run->options)->toBeNull()
        ->and($run->auto_send['blockers'])->not->toContain('choose_option')
        ->and($run->auto_send['blockers'])->not->toContain('needs_human');
    ValidatorAgent::assertPrompted(fn (AgentPrompt $p) => str_contains($p->prompt, 'kind=draft>>>') && ! str_contains($p->prompt, 'draft_options'));

    $holding = agentTCase('Can I get a discount?');
    agentTFakeTriage('order_status');
    agentTFakeWriter(['reply' => "Hi Alex, I'll check and be in touch.", 'needs_human' => false]);
    agentTFakeValidator('pass');

    expect(optTRun($holding)->auto_send['blockers'])->toContain('needs_human');
});

test('non-live runs record options too', function () {
    $case = agentTCase('Can I get the shipping back?', mode: 'shadow');
    agentTFakeTriage('order_status');
    agentTFakeWriter(['reply' => OPT_REFUND, 'options' => [optTRefund(), optTDecline()]]);
    agentTFakeValidator('pass');

    $run = optTRun($case, AgentRun::PURPOSE_SHADOW);

    expect($run->purpose)->toBe('shadow')
        ->and($run->options)->toHaveCount(2)
        ->and($run->draft)->toBe(OPT_REFUND)
        ->and(AiSuggestion::count())->toBe(0);
});

test('the run endpoint returns the options', function () {
    $case = agentTCase('Can I get the shipping back?');
    $agent = User::factory()->create(['workspace_id' => $case['workspace']->id, 'role' => 'agent']);
    $attributes = [
        'workspace_id' => $case['workspace']->id, 'purpose' => 'live', 'conversation_id' => $case['conversation']->id,
        'status' => 'completed', 'config' => [], 'config_hash' => 'abc', 'decision' => 'draft',
    ];
    AgentRun::create([...$attributes, 'idempotency_key' => 'live:plain', 'draft' => 'Hello']);

    $this->actingAs($agent)->getJson("/agent/conversations/{$case['conversation']->id}/run")
        ->assertOk()
        ->assertJsonPath('run.options', []);

    AgentRun::create([...$attributes, 'idempotency_key' => 'live:options', 'draft' => OPT_REFUND, 'options' => [optTRefund(), optTDecline()]]);

    $this->actingAs($agent)->getJson("/agent/conversations/{$case['conversation']->id}/run")
        ->assertOk()
        ->assertJsonPath('run.draft', OPT_REFUND)
        ->assertJsonCount(2, 'run.options')
        ->assertJsonPath('run.options.0.label', 'Refund the shipping')
        ->assertJsonPath('run.options.0.reply', OPT_REFUND)
        ->assertJsonPath('run.options.0.staff_action', 'Refund the express shipping fee on the order in Shopify')
        ->assertJsonPath('run.options.1.when', 'Express was used as paid for.');
});

test('the sent reply is matched to the option it came from', function () {
    Queue::fake();
    $case = agentTCase('Can I get the shipping back?');
    $user = User::factory()->create(['workspace_id' => $case['workspace']->id, 'role' => 'agent']);
    $refund = "Hi Alex, I've refunded the express shipping on your order.";
    $decline = "Hi Alex, I can't refund the shipping, because the parcel went with the service you chose.";
    $run = AgentRun::create([
        'workspace_id' => $case['workspace']->id, 'purpose' => 'live', 'conversation_id' => $case['conversation']->id,
        'customer_thread_id' => $case['thread']->id, 'idempotency_key' => 'live:options', 'status' => 'completed', 'config' => [], 'config_hash' => 'h',
        'decision' => 'draft', 'draft' => $refund, 'created_at' => now()->subMinute(),
        'options' => [optT('Refund the shipping', $refund, 'Refund the shipping in Shopify'), optT('Decline, explain why', $decline)],
    ]);

    app(ThreadService::class)->store($case['conversation'], $decline, ThreadType::Message, $user);

    $event = FeedbackEvent::where('run_id', $run->id)->sole();
    expect($event->kind)->toBe('sent_as_is')
        ->and($event->percent_changed)->toBe(0)
        ->and($event->draft_before)->toBe($decline)
        ->and($event->meta['option_index'])->toBe(1)
        ->and($event->meta['option_label'])->toBe('Decline, explain why');
});

test('the prompts ask for options instead of holding replies', function () {
    $case = agentTCase('Hi');
    app(AgentBootstrapper::class)->ensureForWorkspace($case['workspace']->id);
    $instructions = InstructionSet::live($case['workspace']->id);
    $playbook = $instructions->playbook('order_status');
    $prompts = app(PromptBuilder::class);

    foreach ([true, false] as $toolMode) {
        $writer = $prompts->writerSystem($instructions, $playbook, [], $toolMode);
        expect($writer)->toContain('Never write a holding reply')
            ->toContain('write options: 2 to 4 complete alternative replies')
            ->toContain('Set needs_human to true whenever you give options')
            ->toContain('Never mention a teammate')
            ->not->toContain('say you will look into it')
            ->not->toContain('say you will check');
    }

    expect($prompts->validatorSystem($instructions, $playbook))
        ->toContain('a holding phrase')
        ->toContain("as long as the option's staff action covers what the reply says was done")
        ->toContain('give the number of the option it is in')
        ->not->toContain('is allowed: it is not a factual claim');

    expect(config('agent.prompt_template_version'))->toBe('agent-v8');
});
