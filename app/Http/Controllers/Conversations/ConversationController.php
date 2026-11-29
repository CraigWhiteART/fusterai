<?php

namespace App\Http\Controllers\Conversations;

use App\Domains\Agent\Support\Categories;
use App\Domains\Agent\Support\InboxMarkers;
use App\Domains\Conversation\Models\Conversation;
use App\Domains\Conversation\Models\CustomView;
use App\Domains\Conversation\Models\Folder;
use App\Domains\Conversation\Models\Tag;
use App\Domains\Conversation\Support\ConversationDetailPresenter;
use App\Domains\Conversation\Support\InboxPreviews;
use App\Domains\Conversation\Support\RelatedConversations;
use App\Domains\Mailbox\Models\Mailbox;
use App\Enums\ConversationPriority;
use App\Enums\ConversationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conversations\AssignConversationRequest;
use App\Http\Requests\Conversations\BulkConversationRequest;
use App\Http\Requests\Conversations\ChangeMailboxRequest;
use App\Http\Requests\Conversations\ConversationIndexRequest;
use App\Http\Requests\Conversations\MergeConversationRequest;
use App\Http\Requests\Conversations\SnoozeConversationRequest;
use App\Http\Requests\Conversations\StoreConversationRequest;
use App\Http\Requests\Conversations\SyncFoldersRequest;
use App\Http\Requests\Conversations\SyncTagsRequest;
use App\Http\Requests\Conversations\UpdatePriorityRequest;
use App\Http\Requests\Conversations\UpdateStatusRequest;
use App\Models\ConversationRead;
use App\Models\User;
use App\Services\ConversationService;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class ConversationController extends Controller
{
    public function __construct(
        private ConversationService $service,
        private ConversationDetailPresenter $detail,
        private RelatedConversations $related,
    ) {}

    public function index(ConversationIndexRequest $request): Response
    {
        $user = $request->user();

        $query = Conversation::query()
            ->where('workspace_id', $user->workspace_id)
            ->with(['customer', 'mailbox', 'assignedUser', 'tags'])
            ->orderByDesc('last_reply_at');

        // Non-admin agents with explicit mailbox assignments can only see those mailboxes.
        // Agents with no assignments see everything (backward-compatible default).
        if (! $user->isAdmin()) {
            $allowedMailboxIds = $user->mailboxes()->pluck('mailboxes.id');
            if ($allowedMailboxIds->isNotEmpty()) {
                $query->whereIn('mailbox_id', $allowedMailboxIds);
            }
        }

        // Resolve custom view and merge its filters (URL params take precedence)
        $activeView = null;
        if ($viewId = $request->get('view')) {
            $activeView = CustomView::where('workspace_id', $user->workspace_id)
                ->where(function ($q) use ($user) {
                    $q->where('user_id', $user->id)->orWhere('is_shared', true);
                })
                ->find($viewId);

            if ($activeView) {
                $vf = $activeView->filters ?? [];
                $request->mergeIfMissing(array_filter([
                    'status' => $vf['status'] ?? null,
                    'assigned' => $vf['assigned'] ?? null,
                    'mailbox' => isset($vf['mailbox_id']) ? (string) $vf['mailbox_id'] : null,
                    'tag' => isset($vf['tag_id']) ? (string) $vf['tag_id'] : null,
                    'priority' => $vf['priority'] ?? null,
                ], fn ($v) => $v !== null));

                if (! empty($vf['channel_type']) && ! $request->has('channel_type')) {
                    $query->where('channel_type', $vf['channel_type']);
                }
            }
        }

        $status = $request->get('status', 'open');
        if ($status === 'snoozed') {
            $query->snoozed();
        } else {
            // Include conversations whose snooze has already expired (not yet cleared by the scheduler)
            $query->where('status', $status)
                ->where(fn ($q) => $q->whereNull('snoozed_until')->orWhere('snoozed_until', '<=', now()));
        }

        if ($mailboxId = $request->get('mailbox')) {
            $query->where('mailbox_id', $mailboxId);
        }

        $assigned = $request->get('assigned');
        if ($assigned === 'me') {
            $query->where('assigned_user_id', $user->id);
        } elseif ($assigned === 'none') {
            $query->whereNull('assigned_user_id');
        } elseif (is_numeric($assigned)) {
            $query->where('assigned_user_id', (int) $assigned);
        }

        if ($tagId = $request->get('tag')) {
            $query->whereHas('tags', fn ($q) => $q->where('tags.id', $tagId));
        }

        if ($priority = $request->get('priority')) {
            $query->where('priority', $priority);
        }

        if ($request->boolean('starred')) {
            $query->where('starred', true);
        }

        if ($folderId = $request->get('folder')) {
            $query->whereHas('folders', fn ($q) => $q->where('folders.id', $folderId));
        }

        if ($dateFrom = $request->get('date_from')) {
            $query->whereDate('created_at', '>=', $dateFrom);
        }

        if ($dateTo = $request->get('date_to')) {
            $query->whereDate('created_at', '<=', $dateTo);
        }

        // The search box: subject, customer name or email, or the text of a message or note.
        if (($search = trim((string) $request->get('q'))) !== '') {
            $this->applySearch($query, $search);
        }

        // "Draft ready": the same rule as the row badge (InboxMarkers).
        if ($request->boolean('draft_ready')) {
            InboxMarkers::whereDraftReady($query);
        }

        // Category chips: a count per category for everything the other
        // filters leave, in one grouped query, before the category filter.
        $categories = $this->categoryCounts($query);

        $category = $request->get('category');
        if ($category === Categories::OTHER) {
            // Conversations the agent has not looked at count as "Other".
            $named = array_values(array_diff(Categories::keys(), [Categories::OTHER]));
            $query->where(fn ($q) => $q->whereNull('agent_category')->orWhereNotIn('agent_category', $named));
        } elseif (Categories::isValid($category)) {
            $query->where('agent_category', $category);
        }

        // The conversation open in the split pane. Opening it marks it read, as the
        // deep-link page does, so do that before the list computes is_unread.
        $selected = null;
        if ($convId = $request->get('conversation')) {
            $open = Conversation::where('workspace_id', $user->workspace_id)->find($convId);

            if ($open && $user->can('view', $open)) {
                ConversationRead::markRead($user->id, $open->id);
                $selected = $this->detail->present($open, $user);
            }
        }

        $conversations = $query->paginate(30)->withQueryString();

        // Attach is_unread flag — a conversation is unread if the user has never
        // opened it, or if last_reply_at is newer than their last read timestamp.
        $convIds = $conversations->pluck('id')->all();
        $readMap = ConversationRead::where('user_id', $user->id)
            ->whereIn('conversation_id', $convIds)
            ->pluck('last_read_at', 'conversation_id');

        // Where the AI agent got to on each row: a draft waiting, or handed to a person.
        $agentMarkers = InboxMarkers::for($conversations->getCollection());
        // "+2 open": the customer's other open conversations, one query for the page.
        $relatedOpen = $this->related->openCounts($conversations->getCollection(), RelatedConversations::visibleMailboxIds($user));
        // The grey snippet line under the subject, as in Gmail.
        $previews = InboxPreviews::for($conversations->getCollection());

        $conversations->getCollection()->transform(function (Conversation $conv) use ($readMap, $agentMarkers, $relatedOpen, $previews) {
            $lastRead = $readMap->get($conv->id);
            // Imported history is never "new" mail, even though nobody opened it here.
            $conv->is_unread = ! $conv->imported && ($lastRead === null
                ? $conv->last_reply_at !== null
                : ($conv->last_reply_at !== null && $conv->last_reply_at->gt($lastRead)));
            $conv->setAttribute('agent_marker', $agentMarkers[$conv->id] ?? null);
            $conv->setAttribute('related_open_count', $relatedOpen[$conv->id] ?? 0);
            $conv->setAttribute('preview', $previews[$conv->id] ?? null);

            return $conv;
        });

        $mailboxes = Mailbox::where('workspace_id', $user->workspace_id)->get(['id', 'name', 'email']);
        $tags = Tag::where('workspace_id', $user->workspace_id)->get(['id', 'name', 'color']);
        $folders = Folder::where('workspace_id', $user->workspace_id)->orderBy('order')->get(['id', 'name', 'color', 'icon']);
        $counts = $this->service->folderCounts($user);
        $agents = User::where('workspace_id', $user->workspace_id)->get(['id', 'name', 'avatar', 'status']);

        return Inertia::render('Conversations/Index', [
            'conversations' => $conversations,
            'mailboxes' => $mailboxes,
            'tags' => $tags,
            'folders' => $folders,
            'counts' => $counts,
            'categories' => $categories,
            'agents' => $agents,
            'selected' => $selected,
            'filters' => $request->only(['status', 'mailbox', 'assigned', 'tag', 'priority', 'conversation', 'date_from', 'date_to', 'view', 'starred', 'category', 'draft_ready', 'q']),
            'activeView' => $activeView ? [
                'id' => $activeView->id,
                'name' => $activeView->name,
                'color' => $activeView->color,
                'filters' => $activeView->filters,
            ] : null,
            ...($selected['extra'] ?? []),
        ]);
    }

    /**
     * Narrow the list to conversations matching every word of the search:
     * each word may be in the subject, the customer's name or email, or the
     * text of a message or note.
     *
     * @param  Builder<Conversation>  $query
     */
    private function applySearch(Builder $query, string $search): void
    {
        $op = DB::connection()->getDriverName() === 'pgsql' ? 'ilike' : 'like';
        $words = array_slice(preg_split('/\s+/', $search, -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 8);

        foreach ($words as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $q) => $q
                ->where('subject', $op, $like)
                ->orWhereHas('customer', fn ($cq) => $cq->where('name', $op, $like)->orWhere('email', $op, $like))
                ->orWhereHas('threads', fn ($tq) => $tq
                    ->whereIn('type', ['message', 'note'])
                    ->where(fn ($bq) => $bq->where('body_plain', $op, $like)->orWhere(fn ($hq) => $hq->whereNull('body_plain')->where('body', $op, $like)))
                )
            );
        }
    }

    /**
     * How many conversations of the filtered list fall in each category.
     *
     * @param  Builder<Conversation>  $query
     * @return list<array{key: string, label: string, count: int}>
     */
    private function categoryCounts(Builder $query): array
    {
        $labels = Categories::labels();
        $counts = array_fill_keys(array_keys($labels), 0);

        $rows = (clone $query)->reorder()->toBase()
            ->selectRaw('agent_category as category, count(*) as total')
            ->groupBy('agent_category')
            ->get();
        foreach ($rows as $row) {
            $key = Categories::isValid($row->category) ? $row->category : Categories::OTHER;
            $counts[$key] += (int) $row->total;
        }

        $categories = [];
        foreach ($labels as $key => $label) {
            $categories[] = ['key' => $key, 'label' => $label, 'count' => $counts[$key]];
        }

        return $categories;
    }

    public function show(Request $request, Conversation $conversation): Response
    {
        $this->authorize('view', $conversation);

        // Auto-mark as read when the conversation is opened
        ConversationRead::markRead($request->user()->id, $conversation->id);

        $detail = $this->detail->present($conversation, $request->user());

        $agents = User::where('workspace_id', $request->user()->workspace_id)
            ->get(['id', 'name', 'avatar', 'status']);

        $tags = Tag::where('workspace_id', $request->user()->workspace_id)->get();

        $folders = Folder::where('workspace_id', $request->user()->workspace_id)
            ->orderBy('order')->get(['id', 'name', 'color', 'icon']);

        $mailboxes = Mailbox::where('workspace_id', $request->user()->workspace_id)
            ->where('active', true)->get(['id', 'name']);

        return Inertia::render('Conversations/Show', [
            'detail' => $detail,
            'agents' => $agents,
            'tags' => $tags,
            'folders' => $folders,
            'mailboxes' => $mailboxes,
            ...$detail['extra'],
        ]);
    }

    public function store(StoreConversationRequest $request): RedirectResponse
    {
        ['conversation' => $conversation] = $this->service->create($request->validated(), $request->user()->workspace_id, $request->user());

        return redirect()->route('conversations.show', $conversation);
    }

    public function updateStatus(UpdateStatusRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $this->service->changeStatus(
            $conversation,
            $request->enum('status', ConversationStatus::class),
            $request->user(),
        );

        return back();
    }

    public function assign(AssignConversationRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $this->service->assign($conversation, $request->user_id, $request->user());

        return back();
    }

    public function snooze(SnoozeConversationRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $this->service->snooze($conversation, Carbon::parse($request->until), $request->user());

        return back();
    }

    public function updatePriority(UpdatePriorityRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $this->service->changePriority(
            $conversation,
            $request->enum('priority', ConversationPriority::class),
            $request->user(),
        );

        return back();
    }

    public function merge(MergeConversationRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        if ((int) $request->into_id === $conversation->id) {
            return back()->with('error', 'A conversation cannot be merged into itself.');
        }

        $target = Conversation::where('workspace_id', $request->user()->workspace_id)->findOrFail($request->into_id);
        $this->authorize('update', $target);

        $this->service->merge($conversation, $target, $request->user());

        return redirect()->route('conversations.show', $target);
    }

    public function syncTags(SyncTagsRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $conversation->tags()->sync($request->tag_ids ?? []);

        return back();
    }

    public function syncFolders(SyncFoldersRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $conversation->folders()->sync($request->folder_ids ?? []);

        return back();
    }

    public function changeMailbox(ChangeMailboxRequest $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('update', $conversation);

        $this->service->changeMailbox($conversation, $request->mailbox_id, $request->user());

        return back();
    }

    // ── Read / Unread ─────────────────────────────────────────────────────────

    public function toggleStar(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        $conversation->update(['starred' => ! $conversation->starred]);

        return response()->json(['starred' => $conversation->starred]);
    }

    public function markRead(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        ConversationRead::markRead($request->user()->id, $conversation->id);

        return response()->json(['ok' => true]);
    }

    public function markUnread(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        ConversationRead::where('user_id', $request->user()->id)
            ->where('conversation_id', $conversation->id)
            ->delete();

        return response()->json(['ok' => true]);
    }

    // ── Bulk actions ──────────────────────────────────────────────────────────

    public function bulk(BulkConversationRequest $request): JsonResponse
    {
        $workspaceId = $request->user()->workspace_id;
        $actor = $request->user();
        $validated = $request->validated();

        // Scope all IDs to the workspace — prevents cross-workspace access
        $conversations = Conversation::where('workspace_id', $workspaceId)
            ->whereIn('id', $validated['ids'])
            ->get();

        foreach ($conversations as $conversation) {
            match ($validated['action']) {
                'close' => $this->service->changeStatus($conversation, ConversationStatus::Closed, $actor),
                'reopen' => $this->service->changeStatus($conversation, ConversationStatus::Open, $actor),
                'spam' => $this->service->changeStatus($conversation, ConversationStatus::Spam, $actor),
                'assign' => $this->service->assign($conversation, $validated['assigned_to'] ?: null, $actor),
                'snooze' => $this->service->snooze($conversation, Carbon::parse($validated['snooze_until']), $actor, silent: true),
                'priority' => $this->service->changePriority($conversation, ConversationPriority::from($validated['priority']), $actor, silent: true),
                'mark_read' => ConversationRead::markRead($actor->id, $conversation->id),
                'mark_unread' => ConversationRead::where('user_id', $actor->id)->where('conversation_id', $conversation->id)->delete(),
                default => null,
            };
        }

        return response()->json(['updated' => $conversations->count()]);
    }
}
