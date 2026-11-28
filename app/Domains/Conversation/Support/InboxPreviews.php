<?php

namespace App\Domains\Conversation\Support;

use App\Domains\Conversation\Models\Conversation;
use App\Domains\Conversation\Models\Thread;
use Illuminate\Support\Str;

/**
 * The grey one-line snippet under each inbox row's subject, as Gmail shows:
 * the start of the conversation's latest message (from either side; notes,
 * activity and replies still waiting to send are skipped). One query per page.
 */
final class InboxPreviews
{
    private const LENGTH = 160;

    /**
     * @param  iterable<int, Conversation>  $conversations
     * @return array<int, string> keyed by conversation id
     */
    public static function for(iterable $conversations): array
    {
        $ids = collect($conversations)->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $latest = Thread::query()
            ->selectRaw('max(id)')
            ->whereIn('conversation_id', $ids)
            ->where('type', 'message')
            ->where(fn ($q) => $q->whereNull('send_at')->orWhere('send_at', '<=', now()))
            ->groupBy('conversation_id');

        return Thread::query()
            ->whereIn('id', $latest)
            ->get(['id', 'conversation_id', 'body', 'body_plain'])
            ->mapWithKeys(fn (Thread $t) => [$t->conversation_id => self::snippet($t->body_plain ?: $t->body)])
            ->filter()
            ->all();
    }

    public static function snippet(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        // Style/script/head contents are not text a reader sees.
        $text = preg_replace('#<(style|script|head|title)\b[^>]*>.*?</\1>#is', ' ', $text) ?? $text;
        $text = html_entity_decode(strip_tags(str_replace(['<br', '</p>', '</div>'], [' <br', ' </p>', ' </div>'], $text)), ENT_QUOTES | ENT_HTML5);
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return Str::limit($text, self::LENGTH, '…');
    }
}
