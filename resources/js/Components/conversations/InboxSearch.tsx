import { useEffect, useRef, useState } from 'react';
import { SearchIcon, XIcon } from 'lucide-react';

interface Props {
    /** The search the list is filtered by now (the `q` filter). */
    value: string;
    /** Called, debounced, as the person types; an empty string clears the search. */
    onSearch: (q: string) => void;
}

/**
 * The inbox search box in the top bar: subject, customer name or email, and
 * message text. "/" focuses it; Escape clears it.
 */
export default function InboxSearch({ value, onSearch }: Props) {
    const [text, setText] = useState(value);
    const inputRef = useRef<HTMLInputElement>(null);
    const onSearchRef = useRef(onSearch);
    onSearchRef.current = onSearch;
    // The last value searched for, so the debounce does not resend what the list already shows.
    const sentRef = useRef(value);

    // Follow the filter when it changes from elsewhere (a saved view, back/forward).
    useEffect(() => {
        sentRef.current = value;
        setText(value);
    }, [value]);

    useEffect(() => {
        const q = text.trim();
        if (q === sentRef.current) return;
        const timer = setTimeout(() => {
            sentRef.current = q;
            onSearchRef.current(q);
        }, 300);
        return () => clearTimeout(timer);
    }, [text]);

    useEffect(() => {
        function handler(e: KeyboardEvent) {
            if (e.key !== '/' || e.ctrlKey || e.metaKey || e.altKey) return;
            const target = e.target as HTMLElement;
            if (['INPUT', 'TEXTAREA', 'SELECT'].includes(target.tagName) || target.isContentEditable) return;
            e.preventDefault();
            inputRef.current?.focus();
        }
        document.addEventListener('keydown', handler);
        return () => document.removeEventListener('keydown', handler);
    }, []);

    return (
        <div className="relative w-full max-w-md">
            <SearchIcon className="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-muted-foreground" />
            <input
                ref={inputRef}
                type="search"
                value={text}
                onChange={(e) => setText(e.target.value)}
                onKeyDown={(e) => {
                    if (e.key === 'Escape') {
                        setText('');
                        inputRef.current?.blur();
                    }
                }}
                placeholder="Search conversations"
                aria-label="Search conversations"
                maxLength={200}
                className="h-9 w-full rounded-lg border border-input bg-muted/40 pl-9 pr-14 text-sm placeholder:text-muted-foreground focus:bg-background focus:outline-none focus:ring-1 focus:ring-ring [&::-webkit-search-cancel-button]:hidden"
            />
            {text ? (
                <button
                    type="button"
                    onClick={() => {
                        setText('');
                        inputRef.current?.focus();
                    }}
                    aria-label="Clear search"
                    className="absolute right-2 top-1/2 flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
                >
                    <XIcon className="h-3.5 w-3.5" />
                </button>
            ) : (
                <kbd className="pointer-events-none absolute right-2.5 top-1/2 -translate-y-1/2 rounded border border-border px-1.5 text-[10px] font-medium text-muted-foreground">
                    /
                </kbd>
            )}
        </div>
    );
}
