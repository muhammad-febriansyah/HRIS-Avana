import type { CSSProperties, FormEvent, ReactNode } from 'react';
import { useEffect, useMemo, useState } from 'react';
import { AIcon, btnOut, btnP, C } from '@/lib/avana';
import { VIOLATION_LABELS } from './types';

/* ---------- shared field styles (mirror benefit-form) ---------- */

export const fieldLabelStyle: CSSProperties = {
    display: 'block',
    fontSize: 13,
    fontWeight: 500,
    marginBottom: 7,
    color: C.text,
};

export const inputStyle: CSSProperties = {
    width: '100%',
    height: 42,
    padding: '0 13px',
    border: `1px solid ${C.border}`,
    borderRadius: 8,
    fontSize: 13.5,
    color: C.text,
    background: '#fff',
    outline: 'none',
};

export const selectStyle: CSSProperties = {
    ...inputStyle,
    color: C.muted,
    cursor: 'pointer',
};

export const textareaStyle: CSSProperties = {
    width: '100%',
    padding: '11px 13px',
    border: `1px solid ${C.border}`,
    borderRadius: 8,
    fontSize: 13.5,
    color: C.text,
    outline: 'none',
    resize: 'vertical',
    minHeight: 72,
};

export const filterSelectStyle: CSSProperties = {
    height: 38,
    padding: '0 12px',
    border: `1px solid ${C.border}`,
    borderRadius: 8,
    fontSize: 13,
    color: C.muted,
    background: '#fff',
    cursor: 'pointer',
    outline: 'none',
};

const errorTextStyle: CSSProperties = {
    fontSize: 12,
    color: C.red,
    marginTop: 6,
    display: 'flex',
    alignItems: 'center',
    gap: 5,
};

export const iconBtn: CSSProperties = {
    width: 32,
    height: 32,
    border: `1px solid ${C.border}`,
    background: '#fff',
    borderRadius: 8,
    cursor: 'pointer',
    display: 'inline-flex',
    alignItems: 'center',
    justifyContent: 'center',
    transition: '.15s',
    textDecoration: 'none',
};

/** Apply the red error border to a base style when invalid. */
export function withError(
    base: CSSProperties,
    hasError: boolean,
): CSSProperties {
    return hasError
        ? {
              ...base,
              border: `1px solid ${C.red}`,
              boxShadow: '0 0 0 3px rgba(220,38,38,.08)',
          }
        : base;
}

/** Inline error message rendered under a field. */
export function FieldError({ message }: { message?: string }) {
    if (!message) {
        return null;
    }

    return (
        <div style={errorTextStyle}>
            <AIcon name="circle-alert" size={13} color={C.red} />
            {message}
        </div>
    );
}

/** Colored pill describing a violation type. */
export function ViolationBadge({ type }: { type: string }) {
    const map: Record<string, [string, string]> = {
        late: ['#D97706', 'rgba(217,119,6,.1)'],
        absent: ['#DC2626', 'rgba(220,38,38,.1)'],
        incomplete: ['#D97706', 'rgba(217,119,6,.1)'],
        early_leave: ['#2F54C9', 'rgba(47,84,201,.1)'],
    };
    const [color, bg] = map[type] ?? ['#6B7280', 'rgba(107,114,128,.12)'];

    return (
        <span
            style={{
                display: 'inline-block',
                padding: '3px 10px',
                borderRadius: 100,
                fontSize: 11.5,
                fontWeight: 600,
                color,
                background: bg,
            }}
        >
            {VIOLATION_LABELS[type] ?? type}
        </span>
    );
}

/** Colored pill describing the penalty type (warning vs deduction). */
export function PenaltyBadge({ type }: { type: string }) {
    const deduction = type === 'deduction';
    const color = deduction ? C.red : C.amber;
    const bg = deduction ? 'rgba(220,38,38,.1)' : 'rgba(217,119,6,.1)';

    return (
        <span
            style={{
                display: 'inline-block',
                padding: '3px 10px',
                borderRadius: 100,
                fontSize: 11.5,
                fontWeight: 600,
                color,
                background: bg,
            }}
        >
            {deduction ? 'Potongan' : 'Peringatan'}
        </span>
    );
}

/** Build a windowed list of page numbers with ellipsis markers. */
export function pageItems(current: number, last: number): (number | 'gap')[] {
    if (last <= 7) {
        return Array.from({ length: last }, (_, index) => index + 1);
    }

    const items: (number | 'gap')[] = [1];
    const start = Math.max(2, current - 1);
    const end = Math.min(last - 1, current + 1);

    if (start > 2) {
        items.push('gap');
    }

    for (let page = start; page <= end; page++) {
        items.push(page);
    }

    if (end < last - 1) {
        items.push('gap');
    }

    items.push(last);

    return items;
}

interface ConfirmModalProps {
    title: string;
    body: ReactNode;
    onCancel: () => void;
    onConfirm: () => void;
}

/** Centered destructive-action confirmation modal. */
export function ConfirmModal({
    title,
    body,
    onCancel,
    onConfirm,
}: ConfirmModalProps) {
    return (
        <div
            style={{
                position: 'fixed',
                inset: 0,
                zIndex: 80,
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                padding: 20,
            }}
        >
            <div
                onClick={onCancel}
                style={{
                    position: 'absolute',
                    inset: 0,
                    background: 'rgba(14,26,58,.45)',
                }}
            />
            <div
                style={{
                    position: 'relative',
                    width: '100%',
                    maxWidth: 400,
                    background: '#fff',
                    borderRadius: 14,
                    boxShadow: '0 20px 50px rgba(15,23,42,.25)',
                    padding: 26,
                    animation: 'toastIn .2s ease',
                }}
            >
                <div
                    style={{
                        width: 48,
                        height: 48,
                        borderRadius: 12,
                        background: 'rgba(220,38,38,.1)',
                        color: C.red,
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        marginBottom: 16,
                    }}
                >
                    <AIcon name="trash-2" size={22} color={C.red} />
                </div>
                <div style={{ fontSize: 18, fontWeight: 600, color: C.navy }}>
                    {title}
                </div>
                <div
                    style={{
                        fontSize: 13.5,
                        color: C.muted,
                        marginTop: 8,
                        lineHeight: 1.55,
                    }}
                >
                    {body}
                </div>
                <div style={{ display: 'flex', gap: 10, marginTop: 22 }}>
                    <button
                        onClick={onCancel}
                        style={{
                            ...btnOut,
                            flex: 1,
                            height: 44,
                            justifyContent: 'center',
                        }}
                    >
                        <AIcon name="x" size={16} color={C.text} />
                        Batal
                    </button>
                    <button
                        onClick={onConfirm}
                        style={{
                            flex: 1,
                            height: 44,
                            background: C.red,
                            color: '#fff',
                            border: 'none',
                            borderRadius: 9,
                            fontSize: 14,
                            fontWeight: 600,
                            cursor: 'pointer',
                            display: 'flex',
                            alignItems: 'center',
                            justifyContent: 'center',
                            gap: 8,
                            transition: '.15s',
                        }}
                    >
                        <AIcon name="trash-2" size={16} />
                        Hapus
                    </button>
                </div>
            </div>
        </div>
    );
}

interface LargeDialogProps {
    title: string;
    description?: ReactNode;
    submitLabel: string;
    submitIcon?: string;
    processing?: boolean;
    onClose: () => void;
    onSubmit: () => void;
    /**
     * Scroll a long body inside the dialog. Off for a short form whose
     * dropdowns (employee picker, date picker) must spill past the body.
     */
    scrollBody?: boolean;
    children: ReactNode;
}

/**
 * The wide form dialog every Sanksi Absensi action opens in — a header, a
 * scrolling body and a sticky footer, so a long form (an employee checklist)
 * never pushes its own buttons off screen. Esc and the backdrop close it.
 */
export function LargeDialog({
    title,
    description,
    submitLabel,
    submitIcon = 'save',
    processing = false,
    onClose,
    onSubmit,
    scrollBody = true,
    children,
}: LargeDialogProps) {
    useEffect(() => {
        const onKey = (event: KeyboardEvent) => {
            if (event.key === 'Escape') {
                onClose();
            }
        };

        window.addEventListener('keydown', onKey);

        return () => window.removeEventListener('keydown', onKey);
    }, [onClose]);

    const handleSubmit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        onSubmit();
    };

    return (
        <div
            style={{
                position: 'fixed',
                inset: 0,
                zIndex: 80,
                display: 'flex',
                padding: 20,
                // A tall dialog scrolls the overlay instead of losing its top.
                overflowY: 'auto',
            }}
        >
            <div
                onClick={onClose}
                style={{
                    position: 'fixed',
                    inset: 0,
                    background: 'rgba(14,26,58,.45)',
                }}
            />
            <form
                role="dialog"
                aria-modal="true"
                aria-label={title}
                onSubmit={handleSubmit}
                style={{
                    position: 'relative',
                    // Auto margins centre it and still let a tall one scroll.
                    margin: 'auto',
                    width: '100%',
                    maxWidth: 760,
                    maxHeight: scrollBody ? 'calc(100vh - 40px)' : undefined,
                    display: 'flex',
                    flexDirection: 'column',
                    background: '#fff',
                    borderRadius: 14,
                    boxShadow: '0 20px 50px rgba(15,23,42,.25)',
                    animation: 'toastIn .2s ease',
                }}
            >
                <div
                    style={{
                        padding: '22px 26px 16px',
                        borderBottom: `1px solid ${C.line}`,
                        display: 'flex',
                        alignItems: 'flex-start',
                        justifyContent: 'space-between',
                        gap: 16,
                    }}
                >
                    <div>
                        <div
                            style={{
                                fontSize: 18,
                                fontWeight: 600,
                                color: C.navy,
                            }}
                        >
                            {title}
                        </div>
                        {description && (
                            <div
                                style={{
                                    fontSize: 13,
                                    color: C.muted,
                                    marginTop: 4,
                                    lineHeight: 1.5,
                                }}
                            >
                                {description}
                            </div>
                        )}
                    </div>
                    <button
                        type="button"
                        aria-label="Tutup"
                        onClick={onClose}
                        style={{ ...iconBtn, flex: 'none' }}
                    >
                        <AIcon name="x" size={16} color={C.muted} />
                    </button>
                </div>

                <div
                    style={{
                        padding: '20px 26px',
                        overflowY: scrollBody ? 'auto' : 'visible',
                        display: 'flex',
                        flexDirection: 'column',
                        gap: 16,
                    }}
                >
                    {children}
                </div>

                <div
                    style={{
                        display: 'flex',
                        gap: 10,
                        justifyContent: 'flex-end',
                        padding: '14px 26px',
                        borderTop: `1px solid ${C.line}`,
                    }}
                >
                    <button
                        type="button"
                        onClick={onClose}
                        style={{
                            ...btnOut,
                            height: 42,
                            justifyContent: 'center',
                        }}
                    >
                        <AIcon name="x" size={16} color={C.text} />
                        Batal
                    </button>
                    <button
                        type="submit"
                        disabled={processing}
                        style={{
                            ...btnP,
                            height: 42,
                            justifyContent: 'center',
                            opacity: processing ? 0.7 : 1,
                            cursor: processing ? 'not-allowed' : 'pointer',
                        }}
                    >
                        <AIcon name={submitIcon} size={16} color="#fff" />
                        {submitLabel}
                    </button>
                </div>
            </form>
        </div>
    );
}

/** Two equal columns that fold to one on a narrow screen. */
export const twoColumns: CSSProperties = {
    display: 'grid',
    gridTemplateColumns: 'repeat(auto-fit, minmax(240px, 1fr))',
    gap: 16,
};

interface EmployeeChecklistProps {
    employees: { id: number; name: string; employee_number: string }[];
    selected: number[];
    onChange: (ids: number[]) => void;
    invalid?: boolean;
}

/**
 * Pick one or many employees: a search box over a scrolling list of
 * checkboxes. A list rather than a dropdown, so it is not clipped by the
 * dialog's scrolling body and every pick stays visible at once.
 */
export function EmployeeChecklist({
    employees,
    selected,
    onChange,
    invalid = false,
}: EmployeeChecklistProps) {
    const [query, setQuery] = useState('');

    const visible = useMemo(() => {
        const needle = query.trim().toLowerCase();

        return needle === ''
            ? employees
            : employees.filter((employee) =>
                  `${employee.name} ${employee.employee_number}`
                      .toLowerCase()
                      .includes(needle),
              );
    }, [employees, query]);

    const toggle = (id: number, checked: boolean) =>
        onChange(
            checked
                ? [...selected, id]
                : selected.filter((current) => current !== id),
        );

    const allVisibleChecked =
        visible.length > 0 &&
        visible.every((employee) => selected.includes(employee.id));

    const toggleVisible = () =>
        onChange(
            allVisibleChecked
                ? selected.filter(
                      (id) => !visible.some((employee) => employee.id === id),
                  )
                : Array.from(
                      new Set([
                          ...selected,
                          ...visible.map((employee) => employee.id),
                      ]),
                  ),
        );

    return (
        <div
            style={{
                border: `1px solid ${invalid ? C.red : C.border}`,
                borderRadius: 10,
                overflow: 'hidden',
            }}
        >
            <div
                style={{
                    display: 'flex',
                    gap: 10,
                    alignItems: 'center',
                    padding: 10,
                    borderBottom: `1px solid ${C.line}`,
                    background: '#FAFBFD',
                }}
            >
                <input
                    value={query}
                    onChange={(event) => setQuery(event.target.value)}
                    placeholder="Cari nama atau NIK karyawan…"
                    aria-label="Cari karyawan"
                    style={{ ...inputStyle, height: 36, flex: 1 }}
                />
                <button
                    type="button"
                    onClick={toggleVisible}
                    disabled={visible.length === 0}
                    style={{
                        ...btnOut,
                        height: 36,
                        whiteSpace: 'nowrap',
                    }}
                >
                    {allVisibleChecked ? 'Batalkan semua' : 'Pilih semua'}
                </button>
            </div>
            <div style={{ maxHeight: 220, overflowY: 'auto' }}>
                {visible.length === 0 && (
                    <div
                        style={{
                            padding: '18px 12px',
                            textAlign: 'center',
                            fontSize: 13,
                            color: C.faint,
                        }}
                    >
                        Tidak ada karyawan yang cocok.
                    </div>
                )}
                {visible.map((employee) => (
                    <label
                        key={employee.id}
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: 10,
                            padding: '8px 12px',
                            fontSize: 13,
                            color: C.text,
                            cursor: 'pointer',
                            borderTop: `1px solid ${C.line}`,
                        }}
                    >
                        <input
                            type="checkbox"
                            checked={selected.includes(employee.id)}
                            onChange={(event) =>
                                toggle(employee.id, event.target.checked)
                            }
                        />
                        <span style={{ fontWeight: 500 }}>{employee.name}</span>
                        <span style={{ color: C.faint }}>
                            {employee.employee_number}
                        </span>
                    </label>
                ))}
            </div>
            <div
                style={{
                    padding: '8px 12px',
                    fontSize: 12.5,
                    color: C.muted,
                    borderTop: `1px solid ${C.line}`,
                    background: '#FAFBFD',
                }}
            >
                {selected.length} karyawan dipilih
            </div>
        </div>
    );
}
