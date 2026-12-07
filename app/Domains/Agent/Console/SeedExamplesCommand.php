<?php

namespace App\Domains\Agent\Console;

use App\Domains\Agent\Mining\Pii\PiiScrubber;
use App\Domains\Agent\Models\AgentExample;
use App\Domains\Agent\Models\AgentTestCase;
use Illuminate\Console\Command;

/**
 * Turns the real replies behind the mined test cases into writer examples, so
 * drafts sound like the people who run the store. Each example is the
 * customer's message and what a human actually replied, with names, emails,
 * order and tracking numbers scrubbed. Idempotent.
 */
class SeedExamplesCommand extends Command
{
    private const SOURCE = 'history';

    private const MAX_CHARS = 1500;

    protected $signature = 'agent:seed-examples {--workspace= : Only this workspace id} {--dry-run : Show what would be added without writing}';

    protected $description = 'Create writer examples from the real human replies behind the test cases';

    public function handle(PiiScrubber $scrubber): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $counts = ['added' => 0, 'existing' => 0, 'skipped' => 0];

        $cases = AgentTestCase::query()
            ->with(['frozenCase', 'playbook'])
            ->where('status', AgentTestCase::STATUS_ACTIVE)
            ->when($this->option('workspace') !== null, fn ($q) => $q->where('workspace_id', (int) $this->option('workspace')))
            ->orderBy('id')
            ->get();

        foreach ($cases as $case) {
            $frozen = $case->frozenCase;
            $slug = (string) ($case->playbook->slug ?? '');
            $reply = $this->tidy((string) $frozen->human_reply);
            $message = $this->tidy($this->lastCustomerText($frozen->transcript));

            if ($slug === '' || $message === '' || mb_strlen($reply) < 30 || mb_strlen($reply) > self::MAX_CHARS) {
                $counts['skipped']++;

                continue;
            }

            $exists = AgentExample::where('workspace_id', $case->workspace_id)->where('source', self::SOURCE)
                ->when(
                    $frozen->human_thread_id !== null,
                    fn ($q) => $q->where('thread_id', $frozen->human_thread_id),
                    fn ($q) => $q->where('conversation_id', $frozen->conversation_id)->where('playbook_slug', $slug),
                )->exists();
            if ($exists) {
                $counts['existing']++;

                continue;
            }

            $names = PiiScrubber::namesFrom($frozen->customer_name, $frozen->customer_email);
            $counts['added']++;
            if ($dryRun) {
                continue;
            }

            AgentExample::create([
                'workspace_id' => $case->workspace_id,
                'conversation_id' => $frozen->conversation_id,
                'thread_id' => $frozen->human_thread_id,
                'customer_message' => mb_substr($scrubber->scrub($message, $names), 0, self::MAX_CHARS),
                'reply' => $scrubber->scrub($reply, $names),
                'playbook_slug' => $slug,
                'source' => self::SOURCE,
                'status' => 'active',
            ]);
        }

        foreach ($counts as $key => $value) {
            $this->line(str_pad($key, 10).$value.($dryRun && $key === 'added' ? ' (dry run, nothing written)' : ''));
        }

        return self::SUCCESS;
    }

    /** @param  array<int, mixed>  $transcript */
    private function lastCustomerText(array $transcript): string
    {
        foreach (array_reverse($transcript) as $turn) {
            if (is_array($turn) && ($turn['role'] ?? null) === 'customer' && filled($turn['text'] ?? null)) {
                return (string) $turn['text'];
            }
        }

        return '';
    }

    private function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);

        return trim(preg_replace("/\n{3,}/", "\n\n", $text) ?? $text);
    }
}
