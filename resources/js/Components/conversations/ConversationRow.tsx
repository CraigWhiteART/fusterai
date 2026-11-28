import React from 'react';
import { ClockIcon, HandIcon, SparklesIcon, StarIcon } from 'lucide-react';
import { capitalise } from '@/Components/conversation/agentLabels';
import { relativeTime } from '@/Components/conversation/format';
import { Avatar, AvatarFallback, AvatarImage } from '@/Components/ui/avatar';
import { Checkbox } from '@/Components/ui/checkbox';
import { cn, getInitials } from '@/lib/utils';
import type { Conversation } from '@/types';

const priorityBar: Record<string, string> = {
    urgent: 'bg-destructive',
    high: 'bg-warning',
};

const chip = 'inline-flex items-center gap-0.5 min-w-0 text-[11px] leading-4 font-medium px-1.5 rounded-[4px] whitespace-nowrap';

/**
 * One inbox row, laid out like Gmail's list: checkbox, then sender / subject /
 * grey snippet on three lines, with the date top right and the star bottom
 * right. Unread rows are bold; read rows are plain.
 */
export default function ConversationRow({
    conversation,
    isSelected,
    isChecked,
    onCheck,
    onClick,
    onStar,
    categoryLabel,
}: {
    conversation: Conversation;
    /** The agent's category for this conversation, when it has one. */
    categoryLabel?: string;
    isSelected: boolean;
    isChecked: boolean;
    onCheck: (e: React.MouseEvent) => void;
    onClick: () => void;
    onStar: (e: React.MouseEvent) => void;
}) {
    const isSnoozed = conversation.snoozed_until && new Date(conversation.snoozed_until) > new Date();
    const marker = conversation.agent_marker ?? null;
    const unread = !!conversation.is_unread && !isSelected;
    // Tags the old auto-tagger added are recorded in ai_tags: the category replaces
    // them here. Tags a person or an automation rule added are still shown.
    const machineTags = new Set((conversation.ai_tags ?? []).map((name) => name.trim().toLowerCase()));
    const tags = (conversation.tags ?? []).filter((tag) => !machineTags.has(tag.name.toLowerCase()));
    const bar = priorityBar[conversation.priority];

    return (
        <div
            role="button"
            tabIndex={-1}
            onClick={onClick}
            className={cn(
                'group relative flex items-start gap-3 pl-3 pr-3 py-2.5 cursor-pointer transition-[background-color,box-shadow]',
                isSelected
                    ? 'bg-primary/[0.12] dark:bg-primary/[0.18]'
                    : isChecked
                      ? 'bg-primary/[0.06]'
                      : 'hover:z-10 hover:shadow-[0_1px_3px_rgba(0,0,0,0.25),0_1px_2px_rgba(0,0,0,0.15)] dark:hover:bg-muted/30',
            )}
        >
            {/* Priority marker (urgent / high) */}
            {bar && <span className={cn('absolute left-0 top-0 bottom-0 w-[3px]', bar)} aria-hidden />}

            <div className="pt-px" onClick={onCheck}>
                <Checkbox
                    checked={isChecked}
                    className={cn('h-3.5 w-3.5 transition-opacity', isChecked ? 'opacity-100' : 'opacity-40 group-hover:opacity-100')}
                    aria-label="Select conversation"
                />
            </div>

            <div className="flex-1 min-w-0">
                {/* Sender + date */}
                <div className="flex items-baseline gap-2">
                    <span
                        className={cn(
                            'flex-1 min-w-0 truncate text-[13.5px] leading-5',
                            unread ? 'font-bold text-foreground' : 'text-foreground/85',
                        )}
                    >
                        {conversation.customer?.name ?? 'Unknown'}
                    </span>
                    {conversation.assigned_user && (
                        <Avatar className="size-4 self-center shrink-0" title={`Assigned to ${conversation.assigned_user.name}`}>
                            <AvatarImage src={conversation.assigned_user.avatar ?? undefined} alt={conversation.assigned_user.name} />
                            <AvatarFallback className="bg-muted text-muted-foreground text-[8px] font-semibold">
                                {getInitials(conversation.assigned_user.name)}
                            </AvatarFallback>
                        </Avatar>
                    )}
                    <span
                        className={cn(
                            'shrink-0 text-[11.5px] tabular-nums',
                            unread ? 'font-bold text-foreground' : 'text-muted-foreground',
                        )}
                    >
                        {relativeTime(conversation.last_reply_at ?? conversation.created_at)}
                    </span>
                </div>

                {/* Subject */}
                <p className={cn('truncate text-[13px] leading-5', unread ? 'font-bold text-foreground' : 'text-foreground/85')}>
                    {conversation.subject || '(no subject)'}
                </p>

                {/* Snippet + labels + star */}
                <div className="flex items-center gap-1.5 min-w-0">
                    <span className="flex-1 min-w-[45%] truncate text-[12.5px] leading-5 text-muted-foreground">
                        {conversation.preview ?? ''}
                    </span>

                    {/* Labels give way to the snippet: they shrink and clip, as in Gmail. */}
                    <span className="flex items-center gap-1 min-w-0 shrink overflow-hidden">
                        {isSnoozed && (
                            <span className={cn(chip, 'shrink-0 text-warning bg-warning/12')}>
                                <ClockIcon className="h-2.5 w-2.5" />
                                Snoozed
                            </span>
                        )}
                        {marker?.state === 'needs_you' && (
                            <span
                                className={cn(chip, 'shrink-0 text-warning bg-warning/12')}
                                title={marker.label ? capitalise(marker.label) : 'The AI agent handed this to a person'}
                            >
                                <HandIcon className="h-2.5 w-2.5" />
                                Needs you
                            </span>
                        )}
                        {marker?.state === 'draft_ready' && (
                            <span
                                className={cn(chip, 'shrink-0 text-info bg-info/12')}
                                title="The AI agent has written a reply for you to check and send"
                            >
                                <SparklesIcon className="h-2.5 w-2.5" />
                                Draft ready
                            </span>
                        )}
                        {(conversation.related_open_count ?? 0) > 0 && (
                            <span
                                className={cn(chip, 'shrink-0 text-muted-foreground bg-muted')}
                                title={`This customer has ${conversation.related_open_count} other open conversation${
                                    conversation.related_open_count === 1 ? '' : 's'
                                }`}
                            >
                                +{conversation.related_open_count}
                            </span>
                        )}
                        {categoryLabel && (
                            <span
                                className={cn(chip, 'max-w-[7.5rem] truncate block text-muted-foreground bg-muted')}
                                title={`${categoryLabel} (category chosen by the AI agent)`}
                            >
                                {categoryLabel}
                            </span>
                        )}
                        {tags.slice(0, 1).map((tag) => (
                            <span
                                key={tag.id}
                                className={cn(chip, 'max-w-[6rem] truncate block')}
                                style={{ backgroundColor: tag.color + '26', color: tag.color }}
                                title={tag.name}
                            >
                                {tag.name}
                            </span>
                        ))}
                    </span>

                    <button
                        type="button"
                        onClick={onStar}
                        className="shrink-0 -mr-0.5 p-0.5 rounded-full hover:bg-muted transition-colors"
                        aria-label={conversation.starred ? 'Unstar' : 'Star'}
                    >
                        <StarIcon
                            className={cn(
                                'h-4 w-4 transition-colors',
                                conversation.starred
                                    ? 'fill-amber-400 text-amber-400'
                                    : 'text-muted-foreground/40 group-hover:text-muted-foreground hover:!text-foreground',
                            )}
                        />
                    </button>
                </div>
            </div>
        </div>
    );
}
