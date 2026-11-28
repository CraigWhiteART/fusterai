import { useMemo, useRef, useState, type ReactNode } from 'react';
import { ClockIcon, MoreHorizontalIcon } from 'lucide-react';
import SlotRenderer from '@/Components/SlotRenderer';
import { Avatar, AvatarFallback, AvatarImage } from '@/Components/ui/avatar';
import { cn, getInitials, sanitizeHtml } from '@/lib/utils';
import { relativeTime } from './format';
import { splitQuotedHtml } from './html';
import { AiSentBadge, AutoSendPending, AutoSendWrong, isPendingAutoSend } from './AutoSendThread';
import type { DetailConversation, DetailThread } from './types';
import { useImageFallback } from './useImageFallback';

function authorOf(thread: DetailThread) {
    const isFromCustomer = !!thread.customer_id;
    const author = isFromCustomer ? thread.customer : thread.user;
    // Replies written in Gmail by an address that is not a user have no user: show the sender name.
    const name = author?.name ?? (typeof thread.meta?.from_name === 'string' ? thread.meta.from_name : null) ?? 'Unknown';
    return { isFromCustomer, author, name };
}

function Attachments({ thread, compact }: { thread: DetailThread; compact?: boolean }) {
    const downloads = (thread.attachments ?? []).filter((a) => !a.inline);
    if (downloads.length === 0) return null;
    return (
        <div className={cn('flex flex-wrap gap-1.5', compact ? 'mt-1.5' : 'pl-[52px] pb-2 pt-1')}>
            {downloads.map((a) => (
                <a
                    key={a.id}
                    href={a.url}
                    target="_blank"
                    rel="noreferrer"
                    className="text-[11px] text-primary hover:text-primary/80 flex items-center gap-1 bg-primary/6 hover:bg-primary/10 px-2 py-1 rounded-md border border-primary/10 transition-colors"
                >
                    📎 {a.filename}
                </a>
            ))}
        </div>
    );
}

function ActivityItem({ thread }: { thread: DetailThread }) {
    return (
        <div className="flex items-center gap-3 py-1.5">
            <div className="flex-1 h-px bg-border/50" />
            <span
                className="text-[11px] text-muted-foreground/60 shrink-0 px-1"
                dangerouslySetInnerHTML={{ __html: sanitizeHtml(thread.body) }}
            />
            <div className="flex-1 h-px bg-border/50" />
        </div>
    );
}

/** Email body with quoted earlier messages collapsed behind a toggle. */
function EmailBody({ html }: { html: string }) {
    const [showQuoted, setShowQuoted] = useState(false);
    const { visible, quoted } = useMemo(() => {
        const split = splitQuotedHtml(html);
        return { visible: sanitizeHtml(split.visible), quoted: split.quoted === null ? null : sanitizeHtml(split.quoted) };
    }, [html]);

    return (
        <div className="pl-[52px] pr-1 pb-2">
            <div className="prose prose-sm max-w-none leading-relaxed text-foreground/90" dangerouslySetInnerHTML={{ __html: visible }} />
            {quoted !== null && (
                <>
                    <button
                        type="button"
                        onClick={() => setShowQuoted((v) => !v)}
                        title={showQuoted ? 'Hide quoted text' : 'Show quoted text'}
                        aria-expanded={showQuoted}
                        className="mt-2 inline-flex items-center rounded-full bg-muted px-1.5 h-3.5 text-muted-foreground hover:bg-muted-foreground/20 hover:text-foreground transition-colors"
                    >
                        <MoreHorizontalIcon className="h-3.5 w-3.5" />
                    </button>
                    {showQuoted && (
                        <div
                            className="prose prose-sm max-w-none mt-2 border-l-2 border-border pl-3 leading-relaxed text-muted-foreground"
                            dangerouslySetInnerHTML={{ __html: quoted }}
                        />
                    )}
                </>
            )}
        </div>
    );
}

interface ThreadItemProps {
    thread: DetailThread;
    conversation: DetailConversation;
    commerceAssist?: unknown;
    onCancelSchedule?: (threadId: number) => void;
    /** Extra header badge (e.g. the QA badge on a reviewed reply, admins only). */
    badge?: ReactNode;
    /** Email only: show just the sender, date and a one-line snippet, as Gmail does for older messages. */
    collapsed?: boolean;
    /** Email only: expand or collapse the message (clicking its header). */
    onToggle?: () => void;
}

/** The start of a message as one line of plain text, for a collapsed message. */
function snippetOf(html: string): string {
    if (typeof DOMParser === 'undefined') return '';
    const doc = new DOMParser().parseFromString(splitQuotedHtml(html).visible, 'text/html');
    doc.querySelectorAll('style, script, head').forEach((el) => el.remove());
    return (doc.body.textContent ?? '').replace(/\s+/g, ' ').trim().slice(0, 240);
}

/** "Fri 27 Nov, 2:18 pm (2d ago)", or just the time and age for today. */
function formatDate(iso: string): string {
    const date = new Date(iso);
    const time = date.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' });
    const age = `(${relativeTime(iso)} ago)`;
    if (date.toDateString() === new Date().toDateString()) return `${time} ${age}`;
    return `${date.toLocaleDateString([], { weekday: 'short', day: 'numeric', month: 'short' })}, ${time} ${age}`;
}

/** One email-style thread: header, scheduled banner, body, attachments, module actions. */
export function EmailThreadItem({ thread, conversation, commerceAssist, onCancelSchedule, badge, collapsed, onToggle }: ThreadItemProps) {
    const isNote = thread.type === 'note';
    // AI auto-replies have their own pending banner (countdown, Cancel, Edit instead).
    const isAutoPending = isPendingAutoSend(thread);
    const isScheduled = !isAutoPending && !!thread.send_at && new Date(thread.send_at) > new Date();
    const { isFromCustomer, author, name } = authorOf(thread);
    const rootRef = useRef<HTMLDivElement>(null);
    useImageFallback(rootRef);

    const snippet = useMemo(() => (collapsed ? snippetOf(thread.body) : ''), [collapsed, thread.body]);

    if (thread.type === 'activity') return <ActivityItem thread={thread} />;

    const avatar = (
        <Avatar className="size-10 shrink-0">
            <AvatarImage src={author?.avatar ?? undefined} alt={name} />
            <AvatarFallback
                className={cn('text-sm font-semibold', isFromCustomer ? 'bg-muted text-foreground/70' : 'bg-primary/15 text-primary')}
            >
                {getInitials(name)}
            </AvatarFallback>
        </Avatar>
    );

    const date = (
        <span
            className="text-xs text-muted-foreground tabular-nums whitespace-nowrap"
            title={new Date(thread.created_at).toLocaleString(undefined, { dateStyle: 'full', timeStyle: 'short' })}
        >
            {formatDate(thread.created_at)}
        </span>
    );

    if (collapsed) {
        return (
            <button
                type="button"
                onClick={onToggle}
                className={cn(
                    'w-full flex items-center gap-3 py-3 text-left transition-colors',
                    isNote ? 'my-1 px-3 rounded-lg bg-amber-50/70 hover:bg-amber-50' : 'hover:bg-muted/40',
                )}
            >
                {avatar}
                <div className="flex-1 min-w-0">
                    <div className="flex items-baseline gap-2">
                        <span className="flex-1 min-w-0 truncate text-sm font-semibold text-foreground">
                            {name}
                            {isNote && <span className="ml-2 text-[10px] font-semibold uppercase tracking-wide text-amber-700">Note</span>}
                        </span>
                        {date}
                    </div>
                    <p className="truncate text-[13px] text-muted-foreground">{snippet}</p>
                </div>
            </button>
        );
    }

    return (
        <div ref={rootRef} className={cn('text-sm py-3', isNote && 'my-2 px-3 rounded-lg border border-amber-200/70 bg-amber-50/70')}>
            <div className={cn('flex items-start gap-3 pb-2', onToggle && 'cursor-pointer')} onClick={onToggle}>
                {avatar}
                <div className="flex-1 min-w-0 pt-0.5">
                    <div className="flex items-start justify-between gap-2">
                        <div className="min-w-0 truncate">
                            <span className="font-semibold text-sm text-foreground">{name}</span>
                            {/* A real space, not just margin: otherwise the text reads "Huberckhuber..." as one word. */}
                            {isFromCustomer && thread.customer?.email && (
                                <>
                                    {' '}
                                    <span className="text-xs text-muted-foreground">&lt;{thread.customer.email}&gt;</span>
                                </>
                            )}
                        </div>
                        <div className="flex items-center gap-1.5 shrink-0">
                            {isNote && (
                                <span className="text-[10px] bg-amber-100 text-amber-700 px-1.5 py-0.5 rounded-full font-semibold tracking-wide uppercase">
                                    Note
                                </span>
                            )}
                            {badge}
                            {thread.origin === 'ai' && <AiSentBadge thread={thread} />}
                            {!isFromCustomer && !isNote && thread.origin !== 'ai' && (
                                <span className="text-[10px] bg-primary/8 text-primary px-1.5 py-0.5 rounded-full font-semibold tracking-wide uppercase">
                                    {thread.origin === 'gmail' ? 'Reply via Gmail' : 'Reply'}
                                </span>
                            )}
                            {!isFromCustomer && !isNote && thread.opened_at && (
                                <span className="text-[10px] bg-emerald-100 text-emerald-700 px-1.5 py-0.5 rounded-full font-semibold tracking-wide uppercase">
                                    Opened
                                </span>
                            )}
                            {date}
                        </div>
                    </div>
                    <p className="text-xs text-muted-foreground">
                        {isNote
                            ? 'internal note'
                            : isFromCustomer
                              ? 'to us'
                              : `to ${conversation.customer?.name ?? 'customer'}`}
                    </p>
                </div>
            </div>

            {isAutoPending && <AutoSendPending thread={thread} conversationId={conversation.id} />}

            {isScheduled && (
                <div className="ml-[52px] mb-3 px-3 py-2 rounded-lg bg-amber-50 border border-amber-200/60 dark:bg-amber-950/30 dark:border-amber-800/40 flex items-center justify-between gap-2">
                    <div className="flex items-center gap-1.5 text-amber-700 dark:text-amber-400 text-xs font-medium">
                        <ClockIcon className="h-3.5 w-3.5 shrink-0" />
                        Scheduled for {new Date(thread.send_at!).toLocaleString([], { dateStyle: 'medium', timeStyle: 'short' })}
                    </div>
                    {onCancelSchedule && (
                        <button
                            type="button"
                            onClick={() => onCancelSchedule(thread.id)}
                            className="text-xs text-amber-600 hover:text-amber-800 dark:text-amber-500 dark:hover:text-amber-300 underline shrink-0 transition-colors"
                        >
                            Cancel
                        </button>
                    )}
                </div>
            )}

            {isNote ? (
                <div
                    className="pl-[52px] pb-1 prose prose-sm max-w-none leading-relaxed text-foreground/90"
                    dangerouslySetInnerHTML={{ __html: sanitizeHtml(thread.body) }}
                />
            ) : (
                <EmailBody html={thread.body} />
            )}

            <Attachments thread={thread} />

            {thread.origin === 'ai' && <AutoSendWrong thread={thread} />}

            <div className="pl-[52px] pb-1 empty:hidden">
                <SlotRenderer name="conversation.thread.actions" props={{ thread, conversation, commerceAssist }} />
            </div>
        </div>
    );
}

/** Chat-channel message bubble. */
export function ChatThreadItem({ thread, conversation, commerceAssist }: ThreadItemProps) {
    const isNote = thread.type === 'note';
    const { isFromCustomer, name } = authorOf(thread);
    const rootRef = useRef<HTMLDivElement>(null);
    useImageFallback(rootRef);

    return (
        <div ref={rootRef} className={cn('flex flex-col', isFromCustomer ? 'items-start' : 'items-end')}>
            <span className="text-xs text-muted-foreground mb-1 px-1">
                {name} · {relativeTime(thread.created_at)}
                {isNote && ' · Note'}
            </span>
            <div
                className={cn(
                    'max-w-[70%] px-4 py-2 text-sm leading-relaxed prose prose-sm',
                    isNote
                        ? 'bg-warning/10 border border-warning/30 rounded-2xl text-foreground'
                        : isFromCustomer
                          ? 'bg-muted rounded-2xl rounded-tl-sm text-foreground'
                          : 'bg-primary text-primary-foreground rounded-2xl rounded-tr-sm prose-invert',
                )}
                dangerouslySetInnerHTML={{ __html: sanitizeHtml(thread.body) }}
            />
            <Attachments thread={thread} compact />
            <SlotRenderer name="conversation.thread.actions" props={{ thread, conversation, commerceAssist }} />
        </div>
    );
}
