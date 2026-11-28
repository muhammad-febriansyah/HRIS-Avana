import { router } from '@inertiajs/react';
import * as DialogPrimitive from '@radix-ui/react-dialog';
import type { CSSProperties, KeyboardEvent } from 'react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { AIcon, C } from '@/lib/avana';
import {
    flattenFeatures,
    searchFeatures,
    sectionFeatures,
} from '@/lib/feature-search';
import type { FeatureNavGroup } from '@/lib/feature-search';

const kbdStyle: CSSProperties = {
    display: 'inline-flex',
    alignItems: 'center',
    justifyContent: 'center',
    minWidth: 20,
    height: 20,
    padding: '0 5px',
    borderRadius: 5,
    border: `1px solid ${C.border}`,
    background: '#fff',
    color: C.muted,
    fontSize: 11,
    fontWeight: 600,
    fontFamily: 'inherit',
    whiteSpace: 'nowrap',
    flex: 'none',
};

function isMac(): boolean {
    return (
        typeof navigator !== 'undefined' &&
        /mac|iphone|ipad/i.test(navigator.platform || navigator.userAgent)
    );
}

/**
 * Topbar feature finder: a search-styled button that opens a command palette
 * listing every feature in the user's sidebar (Ctrl/⌘ K anywhere). The list
 * is the server-filtered `nav`, so a tenant user only sees the modules their
 * company has and their role may open, and a super admin sees the platform.
 */
export function FeatureSearch({ nav }: { nav: FeatureNavGroup[] }) {
    const [open, setOpen] = useState(false);
    const [query, setQuery] = useState('');
    const [active, setActive] = useState(0);
    const [shortcut, setShortcut] = useState('Ctrl K');
    const listRef = useRef<HTMLDivElement>(null);

    const features = useMemo(() => flattenFeatures(nav), [nav]);
    const results = useMemo(
        () => searchFeatures(features, query),
        [features, query],
    );
    const sections = useMemo(
        () => sectionFeatures(results, query),
        [results, query],
    );
    // Display order, so arrow keys walk the list exactly as it is drawn.
    const ordered = useMemo(
        () => sections.flatMap((section) => section.features),
        [sections],
    );

    // Read after mount: the platform is unknown during server rendering.
    useEffect(() => {
        // eslint-disable-next-line react-hooks/set-state-in-effect
        setShortcut(isMac() ? '⌘ K' : 'Ctrl K');
    }, []);

    useEffect(() => {
        const onKey = (event: globalThis.KeyboardEvent) => {
            if (
                (event.metaKey || event.ctrlKey) &&
                event.key.toLowerCase() === 'k'
            ) {
                event.preventDefault();
                setOpen((current) => !current);
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, []);

    const changeOpen = (next: boolean) => {
        setOpen(next);

        if (!next) {
            setQuery('');
            setActive(0);
        }
    };

    const updateQuery = (next: string) => {
        setQuery(next);
        setActive(0);
    };

    // Keep the highlighted row in view while walking with the arrow keys.
    useEffect(() => {
        listRef.current
            ?.querySelector<HTMLElement>(`[data-index="${active}"]`)
            ?.scrollIntoView({ block: 'nearest' });
    }, [active]);

    const openFeature = (href: string) => {
        changeOpen(false);
        router.visit(href);
    };

    const onKeyDown = (event: KeyboardEvent<HTMLInputElement>) => {
        if (event.key === 'ArrowDown') {
            event.preventDefault();
            setActive((index) => Math.min(index + 1, ordered.length - 1));
        } else if (event.key === 'ArrowUp') {
            event.preventDefault();
            setActive((index) => Math.max(index - 1, 0));
        } else if (event.key === 'Enter' && ordered[active]) {
            event.preventDefault();
            openFeature(ordered[active].href);
        }
    };

    let rowIndex = -1;

    return (
        <DialogPrimitive.Root open={open} onOpenChange={changeOpen}>
            <DialogPrimitive.Trigger asChild>
                <button
                    type="button"
                    aria-label="Cari fitur"
                    style={{
                        flex: '1 1 420px',
                        maxWidth: 420,
                        minWidth: 150,
                        height: 40,
                        display: 'flex',
                        alignItems: 'center',
                        gap: 10,
                        padding: '0 8px 0 13px',
                        background: C.surface,
                        border: '1px solid transparent',
                        borderRadius: 8,
                        cursor: 'pointer',
                        color: C.faint,
                        fontSize: 13.5,
                        textAlign: 'left',
                    }}
                >
                    <AIcon name="search" size={17} />
                    <span
                        style={{
                            flex: 1,
                            minWidth: 0,
                            whiteSpace: 'nowrap',
                            overflow: 'hidden',
                            textOverflow: 'ellipsis',
                        }}
                    >
                        Cari fitur…
                    </span>
                    <kbd style={kbdStyle}>{shortcut}</kbd>
                </button>
            </DialogPrimitive.Trigger>

            <DialogPrimitive.Portal>
                <DialogPrimitive.Overlay
                    className="data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=open]:animate-in data-[state=open]:fade-in-0"
                    style={{
                        position: 'fixed',
                        inset: 0,
                        zIndex: 90,
                        background: 'rgba(15,23,42,.35)',
                    }}
                />
                <DialogPrimitive.Content
                    aria-describedby={undefined}
                    className="data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=closed]:zoom-out-95 data-[state=open]:animate-in data-[state=open]:fade-in-0 data-[state=open]:zoom-in-95"
                    onOpenAutoFocus={(event) => {
                        // Focus the search field, not the first row.
                        event.preventDefault();
                        document
                            .querySelector<HTMLInputElement>(
                                '[data-feature-search-input]',
                            )
                            ?.focus();
                    }}
                    style={{
                        position: 'fixed',
                        top: '14vh',
                        left: '50%',
                        transform: 'translateX(-50%)',
                        zIndex: 91,
                        width: 'min(640px, calc(100vw - 32px))',
                        background: '#fff',
                        border: `1px solid ${C.border}`,
                        borderRadius: 14,
                        boxShadow: '0 24px 60px rgba(15,23,42,.22)',
                        overflow: 'hidden',
                        display: 'flex',
                        flexDirection: 'column',
                        outline: 'none',
                    }}
                >
                    <DialogPrimitive.Title className="sr-only">
                        Cari fitur
                    </DialogPrimitive.Title>

                    <div style={{ padding: 12 }}>
                        <div
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 10,
                                height: 44,
                                padding: '0 14px',
                                background: C.surface,
                                border: `1px solid ${C.border}`,
                                borderRadius: 10,
                            }}
                        >
                            <AIcon name="search" size={17} color={C.faint} />
                            <input
                                data-feature-search-input
                                value={query}
                                onChange={(event) =>
                                    updateQuery(event.target.value)
                                }
                                onKeyDown={onKeyDown}
                                placeholder="Cari fitur…"
                                autoComplete="off"
                                spellCheck={false}
                                role="combobox"
                                aria-expanded
                                aria-controls="feature-search-list"
                                aria-activedescendant={
                                    ordered[active]
                                        ? `feature-${active}`
                                        : undefined
                                }
                                style={{
                                    flex: 1,
                                    minWidth: 0,
                                    height: '100%',
                                    border: 'none',
                                    outline: 'none',
                                    background: 'transparent',
                                    fontSize: 14.5,
                                    color: C.text,
                                }}
                            />
                        </div>
                    </div>

                    <div
                        id="feature-search-list"
                        ref={listRef}
                        role="listbox"
                        aria-label="Fitur"
                        style={{
                            maxHeight: 'min(420px, 55vh)',
                            overflowY: 'auto',
                            padding: '0 12px 10px',
                        }}
                    >
                        {sections.length === 0 ? (
                            <div
                                style={{
                                    padding: '28px 12px',
                                    textAlign: 'center',
                                    fontSize: 13.5,
                                    color: C.muted,
                                }}
                            >
                                {features.length === 0
                                    ? 'Belum ada fitur yang bisa dibuka.'
                                    : `Tidak ada fitur untuk “${query.trim()}”.`}
                            </div>
                        ) : (
                            sections.map((section) => (
                                <div
                                    key={section.group}
                                    role="group"
                                    aria-label={section.group}
                                >
                                    <div
                                        style={{
                                            padding: '12px 10px 6px',
                                            fontSize: 11,
                                            fontWeight: 600,
                                            letterSpacing: '.06em',
                                            textTransform: 'uppercase',
                                            color: C.faint,
                                        }}
                                    >
                                        {section.group}
                                    </div>
                                    {section.features.map((feature) => {
                                        rowIndex += 1;
                                        const index = rowIndex;
                                        const on = index === active;

                                        return (
                                            <button
                                                key={feature.key}
                                                id={`feature-${index}`}
                                                type="button"
                                                role="option"
                                                aria-selected={on}
                                                data-index={index}
                                                onMouseMove={() =>
                                                    setActive(index)
                                                }
                                                onClick={() =>
                                                    openFeature(feature.href)
                                                }
                                                style={{
                                                    display: 'flex',
                                                    alignItems: 'center',
                                                    gap: 12,
                                                    width: '100%',
                                                    height: 42,
                                                    padding: '0 10px',
                                                    border: 'none',
                                                    borderRadius: 8,
                                                    cursor: 'pointer',
                                                    textAlign: 'left',
                                                    background: on
                                                        ? C.surface
                                                        : 'transparent',
                                                }}
                                            >
                                                <AIcon
                                                    name={feature.icon}
                                                    size={16}
                                                    color={
                                                        on ? C.primary : C.muted
                                                    }
                                                />
                                                <span
                                                    style={{
                                                        flex: 1,
                                                        minWidth: 0,
                                                        fontSize: 14,
                                                        fontWeight: 500,
                                                        color: C.text,
                                                        whiteSpace: 'nowrap',
                                                        overflow: 'hidden',
                                                        textOverflow:
                                                            'ellipsis',
                                                    }}
                                                >
                                                    {feature.label}
                                                </span>
                                                {feature.parent && (
                                                    <span
                                                        style={{
                                                            flex: 'none',
                                                            maxWidth: '40%',
                                                            fontSize: 12,
                                                            color: C.faint,
                                                            whiteSpace:
                                                                'nowrap',
                                                            overflow: 'hidden',
                                                            textOverflow:
                                                                'ellipsis',
                                                        }}
                                                    >
                                                        {feature.parent}
                                                    </span>
                                                )}
                                            </button>
                                        );
                                    })}
                                </div>
                            ))
                        )}
                    </div>

                    <div
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: 16,
                            padding: '10px 16px',
                            borderTop: `1px solid ${C.line}`,
                            background: '#FAFBFC',
                            fontSize: 12,
                            color: C.muted,
                        }}
                    >
                        <span
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 6,
                            }}
                        >
                            <kbd style={kbdStyle}>↵</kbd>
                            Buka fitur
                        </span>
                        <span
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 6,
                            }}
                        >
                            <kbd style={kbdStyle}>↑</kbd>
                            <kbd style={kbdStyle}>↓</kbd>
                            Pilih
                        </span>
                        <span
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 6,
                                marginLeft: 'auto',
                            }}
                        >
                            <kbd style={kbdStyle}>Esc</kbd>
                            Tutup
                        </span>
                    </div>
                </DialogPrimitive.Content>
            </DialogPrimitive.Portal>
        </DialogPrimitive.Root>
    );
}

export default FeatureSearch;
