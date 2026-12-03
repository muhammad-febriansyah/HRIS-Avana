import { icons } from 'lucide-react';
import type { CSSProperties } from 'react';

/* ============================================================
 * AvanaHR design system: tokens, the AIcon helper, rupiah/status
 * helpers, shared button/card styles, and the sidebar nav fallback.
 * ============================================================ */

export const C = {
    primary: '#2F54C9',
    primaryHover: '#2546ad',
    navy: '#0E1A3A',
    text: '#1A2333',
    muted: '#6B7280',
    faint: '#9CA3AF',
    border: '#E5E9F2',
    line: '#F1F3F9',
    surface: '#F4F6FB',
    green: '#16A34A',
    amber: '#D97706',
    red: '#DC2626',
    violet: '#7C3AED',
    sky: '#6E9BE6',
} as const;

function pascal(name: string): string {
    return name
        .split('-')
        .map((w) => w.charAt(0).toUpperCase() + w.slice(1))
        .join('');
}

/** Aliases for icon names that were renamed/removed in lucide-react. */
const ICON_ALIASES: Record<string, string> = {
    palmtree: 'TreePalm',
    'upload-cloud': 'CloudUpload',
    // Lucide renamed these; the old names render nothing at all, which reads as
    // a broken icon rather than a missing one.
    'alert-triangle': 'TriangleAlert',
    'alert-circle': 'CircleAlert',
    'alert-octagon': 'OctagonAlert',
    'shield-alert': 'ShieldAlert',
    'check-circle-2': 'CircleCheckBig',
    'check-circle': 'CircleCheck',
    'x-circle': 'CircleX',
    'loader-2': 'LoaderCircle',
};

interface AIconProps {
    name: string;
    size?: number;
    color?: string;
    style?: CSSProperties;
    strokeWidth?: number;
}

/** Renders a Lucide icon by its kebab-case template name. */
export function AIcon({
    name,
    size = 18,
    color,
    style,
    strokeWidth = 2,
}: AIconProps) {
    const key = ICON_ALIASES[name] ?? pascal(name);
    const Cmp = (
        icons as Record<
            string,
            React.ComponentType<{
                size?: number;
                color?: string;
                style?: CSSProperties;
                strokeWidth?: number;
            }>
        >
    )[key];

    if (!Cmp) {
        return (
            <span
                style={{
                    display: 'inline-block',
                    width: size,
                    height: size,
                    ...style,
                }}
            />
        );
    }

    return (
        <Cmp
            size={size}
            color={color}
            strokeWidth={strokeWidth}
            style={{ flex: 'none', ...style }}
        />
    );
}

/** Format a number as Indonesian Rupiah. */
export function rp(n: number): string {
    return 'Rp ' + Number(n).toLocaleString('id-ID');
}

/** Translucent tint of a #RGB or #RRGGBB colour (alpha 0..1). */
export function hexA(hex: string, a: number): string {
    let h = hex.replace('#', '');

    if (h.length === 3) {
        h = h
            .split('')
            .map((c) => c + c)
            .join('');
    }

    const r = parseInt(h.slice(0, 2), 16) || 0;
    const g = parseInt(h.slice(2, 4), 16) || 0;
    const b = parseInt(h.slice(4, 6), 16) || 0;

    return `rgba(${r}, ${g}, ${b}, ${a})`;
}

export interface Badge {
    label: string;
    color: string;
    bg: string;
}

export function statusBadge(st: string): Badge {
    const m: Record<string, [string, string]> = {
        Tetap: ['#16A34A', 'rgba(22,163,74,.1)'],
        Kontrak: ['#2F54C9', 'rgba(47,84,201,.1)'],
        Probation: ['#D97706', 'rgba(217,119,6,.1)'],
        Resign: ['#6B7280', 'rgba(107,114,128,.12)'],
        Draft: ['#6B7280', 'rgba(107,114,128,.12)'],
        Diproses: ['#2F54C9', 'rgba(47,84,201,.1)'],
        Menunggu: ['#D97706', 'rgba(217,119,6,.1)'],
        Disetujui: ['#16A34A', 'rgba(22,163,74,.1)'],
        Ditolak: ['#DC2626', 'rgba(220,38,38,.1)'],
        Final: ['#16A34A', 'rgba(22,163,74,.1)'],
        Terkunci: ['#0E1A3A', 'rgba(14,26,58,.08)'],
        Dibayar: ['#16A34A', 'rgba(22,163,74,.1)'],
        Dicairkan: ['#2F54C9', 'rgba(47,84,201,.1)'],
        Selesai: ['#16A34A', 'rgba(22,163,74,.1)'],
        'Menunggu Verifikasi': ['#D97706', 'rgba(217,119,6,.1)'],
        Terbit: ['#16A34A', 'rgba(22,163,74,.1)'],
        Dihitung: ['#2F54C9', 'rgba(47,84,201,.1)'],
        Hadir: ['#16A34A', 'rgba(22,163,74,.1)'],
        Terlambat: ['#D97706', 'rgba(217,119,6,.1)'],
        Alpa: ['#DC2626', 'rgba(220,38,38,.1)'],
        'Belum Absen': ['#7C3AED', 'rgba(124,58,237,.1)'],
        'Belum Tercatat': ['#7C3AED', 'rgba(124,58,237,.1)'],
        Cuti: ['#2F54C9', 'rgba(47,84,201,.1)'],
        'Belum Lengkap': ['#D97706', 'rgba(217,119,6,.1)'],
        'Perlu Koreksi': ['#D97706', 'rgba(217,119,6,.1)'],
        'Menunggu Rekan': ['#7C3AED', 'rgba(124,58,237,.1)'],
        'Menunggu Persetujuan': ['#D97706', 'rgba(217,119,6,.1)'],
        'Ditolak Rekan': ['#DC2626', 'rgba(220,38,38,.1)'],
        Dibatalkan: ['#6B7280', 'rgba(107,114,128,.12)'],
    };
    const c = m[st] ?? m.Draft;

    return { label: st, color: c[0], bg: c[1] };
}

/* ---------- Rupiah-formatted currency input ---------- */

/** Strip everything but digits from a money string. */
export function digitsOnly(value: string | number | null | undefined): string {
    return value === null || value === undefined
        ? ''
        : String(value).replace(/[^\d]/g, '');
}

/**
 * Drops the fractional part of a raw amount coming from the server. Decimal
 * columns arrive as "150000.00" (or a float), and stripping only the dot would
 * read that as 15.000.000. A thousand-formatted string such as "1.500" has
 * three digits after its dot, so it is left alone.
 */
export function wholeRupiah(
    value: string | number | null | undefined,
): string | number | null | undefined {
    if (typeof value === 'number') {
        return Number.isFinite(value) ? Math.trunc(value) : '';
    }

    if (typeof value === 'string' && /^\d+\.\d{1,2}$/.test(value.trim())) {
        return value.trim().split('.')[0];
    }

    return value;
}

interface RupiahInputProps {
    value: string | number;
    onChange: (rawDigits: string) => void;
    /** Fired on blur, for rows that save the amount as soon as focus leaves. */
    onBlur?: () => void;
    style?: CSSProperties;
    placeholder?: string;
    disabled?: boolean;
    invalid?: boolean;
    /** Left prefix label. Defaults to "Rp"; pass "" for a plain thousand-separated number (e.g. token counts). */
    prefix?: string;
    id?: string;
    ariaLabel?: string;
}

/**
 * Text input that shows a thousand-separated Rupiah value (e.g. "1.500.000")
 * with an "Rp" prefix while reporting the raw digit string back to the form.
 */
export function RupiahInput({
    value,
    onChange,
    onBlur,
    style,
    placeholder,
    disabled,
    invalid,
    prefix = 'Rp',
    id,
    ariaLabel,
}: RupiahInputProps) {
    const raw = digitsOnly(wholeRupiah(value));
    const display = raw === '' ? '' : Number(raw).toLocaleString('id-ID');
    const hasPrefix = prefix !== '';

    return (
        <div style={{ position: 'relative' }}>
            {hasPrefix && (
                <span
                    style={{
                        position: 'absolute',
                        left: 13,
                        top: '50%',
                        transform: 'translateY(-50%)',
                        fontSize: 13.5,
                        color: C.faint,
                        pointerEvents: 'none',
                    }}
                >
                    {prefix}
                </span>
            )}
            <input
                id={id}
                aria-label={ariaLabel}
                type="text"
                inputMode="numeric"
                value={display}
                placeholder={placeholder ?? '0'}
                disabled={disabled}
                onChange={(event) => onChange(digitsOnly(event.target.value))}
                onBlur={onBlur}
                style={{
                    width: '100%',
                    height: 42,
                    padding: hasPrefix ? '0 13px 0 36px' : '0 13px',
                    border: `1px solid ${invalid ? C.red : C.border}`,
                    borderRadius: 8,
                    fontSize: 13.5,
                    color: C.text,
                    background: disabled ? C.surface : '#fff',
                    outline: 'none',
                    ...style,
                    // Callers pass their page's shared input style, whose own
                    // padding would slide the text under the "Rp" prefix. Their
                    // vertical padding still wins; only the gutter is reclaimed.
                    ...(hasPrefix ? { paddingLeft: 36 } : null),
                }}
            />
        </div>
    );
}

/* ---------- color-coded action button (icon + label) ---------- */

export type ActionVariant =
    'neutral' | 'primary' | 'success' | 'warning' | 'danger';

const ACTION_VARIANTS: Record<
    ActionVariant,
    { color: string; border: string; bg: string }
> = {
    neutral: {
        color: C.text,
        border: 'color-mix(in srgb, var(--avn-page-accent, #2F54C9) 20%, white)',
        bg: 'color-mix(in srgb, var(--avn-page-accent, #2F54C9) 7%, white)',
    },
    primary: {
        color: C.primary,
        border: 'rgba(47,84,201,.35)',
        bg: 'rgba(47,84,201,.07)',
    },
    success: {
        color: C.green,
        border: 'rgba(22,163,74,.35)',
        bg: 'rgba(22,163,74,.07)',
    },
    warning: {
        color: C.amber,
        border: 'rgba(217,119,6,.35)',
        bg: 'rgba(217,119,6,.07)',
    },
    danger: {
        color: C.red,
        border: 'rgba(220,38,38,.35)',
        bg: 'rgba(220,38,38,.07)',
    },
};

interface ActionBtnProps {
    icon: string;
    label: string;
    variant?: ActionVariant;
    onClick?: () => void;
    type?: 'button' | 'submit';
    disabled?: boolean;
    title?: string;
    href?: string;
    download?: boolean;
    /**
     * Drop the label and render a square. For an action repeated once per row,
     * where spelling it out would widen the column past the table — the label
     * still reaches screen readers and the tooltip.
     */
    iconOnly?: boolean;
}

/** Compact table/row action that always pairs an icon with a label and is
 * color-coded by intent (neutral/primary/success/warning/danger). Renders an
 * anchor when `href` is given (for downloads/links), otherwise a button. */
export function ActionBtn({
    icon,
    label,
    variant = 'neutral',
    onClick,
    type = 'button',
    disabled,
    title,
    href,
    download,
    iconOnly = false,
}: ActionBtnProps) {
    const v = ACTION_VARIANTS[variant];

    const style: CSSProperties = {
        display: 'inline-flex',
        alignItems: 'center',
        justifyContent: 'center',
        gap: 6,
        height: 32,
        width: iconOnly ? 32 : undefined,
        padding: iconOnly ? 0 : '0 11px',
        border: `1px solid ${v.border}`,
        background: v.bg,
        color: v.color,
        borderRadius: 7,
        fontSize: 12.5,
        fontWeight: 600,
        cursor: disabled ? 'not-allowed' : 'pointer',
        opacity: disabled ? 0.5 : 1,
        transition: '.15s',
        whiteSpace: 'nowrap',
        textDecoration: 'none',
    };

    if (href !== undefined) {
        return (
            <a
                href={href}
                title={title ?? label}
                download={download}
                target={download ? undefined : '_blank'}
                rel="noreferrer"
                style={style}
            >
                <AIcon name={icon} size={14} color={v.color} />
                {iconOnly ? null : label}
            </a>
        );
    }

    return (
        <button
            type={type}
            onClick={onClick}
            disabled={disabled}
            title={title ?? label}
            aria-label={iconOnly ? (title ?? label) : undefined}
            style={style}
        >
            <AIcon name={icon} size={14} color={v.color} />
            {iconOnly ? null : label}
        </button>
    );
}

/* ---------- shared button / card styles ---------- */

export const btnP: CSSProperties = {
    display: 'inline-flex',
    alignItems: 'center',
    gap: 8,
    height: 40,
    padding: '0 16px',
    background: 'var(--avn-page-accent, #2F54C9)',
    color: '#fff',
    border: 'none',
    borderRadius: 8,
    fontSize: 13.5,
    fontWeight: 600,
    cursor: 'pointer',
    transition: 'background .15s,box-shadow .15s',
};

export const btnOut: CSSProperties = {
    display: 'inline-flex',
    alignItems: 'center',
    gap: 8,
    height: 40,
    padding: '0 15px',
    background: 'color-mix(in srgb, var(--avn-page-accent, #2F54C9) 7%, white)',
    color: C.text,
    border: '1px solid color-mix(in srgb, var(--avn-page-accent, #2F54C9) 20%, white)',
    borderRadius: 8,
    fontSize: 13.5,
    fontWeight: 500,
    cursor: 'pointer',
    transition: '.15s',
};

/* ---------- semantic action-button palette ----------
 * One colour per action *meaning*, so two buttons sitting in the same toolbar
 * or modal footer never share a colour unless they do the same thing.
 *
 * Spread `btnP` and override `background` with the colour for the intent:
 *
 * create   C.primary  Tambah / Buat / Baru / Ajukan / Lanjut
 * nested   C.sky      a second "Tambah …" sharing the screen with a create
 * save     C.green    Simpan / Terapkan / Setujui / Verifikasi / Selesai
 * danger   C.red      Hapus / Tolak / Kembalikan / Batalkan
 * export   C.amber    Export / Unduh / Cetak
 * process  C.violet   Generate / Hitung / Proses / Pindai / Publish / Kirim
 * cancel   white      Batal / Tutup / Kembali / Reset — use `btnOut` instead
 *
 * The ready-made styles below are that table, so a screen never has to
 * hand-roll one and drift out of step with the rest of the app.
 */

/** Tambah / Buat / Baru — the one action a screen exists to perform. */
export const btnCreate: CSSProperties = { ...btnP };

/** A second "Tambah …" sharing a screen with the main create. */
export const btnNested: CSSProperties = { ...btnP, background: C.sky };

/** Simpan / Terapkan / Setujui / Verifikasi. */
export const btnSave: CSSProperties = { ...btnP, background: C.green };

/** Hapus / Tolak / Batalkan — solid, for a destructive primary action. */
export const btnDanger: CSSProperties = { ...btnP, background: C.red };

/** Export / Unduh / Cetak. */
export const btnExport: CSSProperties = { ...btnP, background: C.amber };

/** Generate / Hitung / Proses / Publish / Kirim. */
export const btnProcess: CSSProperties = { ...btnP, background: C.violet };

/**
 * A borderless text action — "+3 lainnya", "Pilih semua". Carries no background
 * on purpose: it is a link in button clothing, and giving it a chip would make
 * it compete with the real buttons around it.
 */
export function btnLink(tone: string = C.primary): CSSProperties {
    return {
        display: 'inline-flex',
        alignItems: 'center',
        gap: 4,
        padding: 0,
        border: 'none',
        background: 'none',
        color: tone,
        fontSize: 12.5,
        fontWeight: 600,
        cursor: 'pointer',
    };
}

export const card: CSSProperties = {
    background: '#fff',
    border: `1px solid ${C.border}`,
    borderRadius: 12,
    boxShadow: '0 1px 2px rgba(15,23,42,.04)',
};

export const thCell: CSSProperties = {
    padding: '12px 16px',
    textAlign: 'left',
    fontSize: 11.5,
    fontWeight: 600,
    color: C.faint,
    letterSpacing: '.04em',
    textTransform: 'uppercase',
};

/* ---------- navigation ---------- */

export interface NavItem {
    id: string;
    label: string;
    icon: string;
    href?: string;
    children?: NavItem[];
}
export interface NavGroup {
    title: string | null;
    items: NavItem[];
}

export const NAV: NavGroup[] = [
    {
        title: null,
        items: [
            {
                id: 'dashboard',
                label: 'Dashboard',
                icon: 'layout-dashboard',
                href: '/dashboard',
            },
        ],
    },
    {
        title: 'MANAJEMEN',
        items: [
            {
                id: 'karyawan',
                label: 'Karyawan',
                icon: 'users',
                href: '/avana/employees',
            },
            {
                id: 'organisasi',
                label: 'Struktur Organisasi',
                icon: 'network',
                href: '/avana/organisasi',
            },
            {
                id: 'absensi',
                label: 'Absensi',
                icon: 'fingerprint',
                href: '/avana/absensi',
            },
            {
                id: 'cuti',
                label: 'Cuti & Lembur',
                icon: 'palmtree',
                href: '/avana/cuti',
            },
            {
                id: 'payroll',
                label: 'Payroll',
                icon: 'wallet',
                href: '/avana/payroll',
            },
        ],
    },
    {
        title: 'SISTEM',
        items: [
            {
                id: 'perusahaan',
                label: 'Perusahaan',
                icon: 'building-2',
                href: '/avana/perusahaan',
            },
            {
                id: 'custom-fields',
                label: 'Field Kustom',
                icon: 'list-plus',
                href: '/avana/custom-fields',
            },
            {
                id: 'faqs',
                label: 'FAQ',
                icon: 'circle-help',
                href: '/avana/faqs',
            },
            {
                id: 'laporan',
                label: 'Laporan',
                icon: 'chart-column',
                href: '/avana/laporan',
            },
            {
                id: 'hak-akses',
                label: 'Hak Akses',
                icon: 'shield-check',
                href: '/avana/hak-akses',
            },
            {
                id: 'fitur',
                label: 'Menu & Fitur',
                icon: 'toggle-right',
                href: '/avana/fitur',
            },
        ],
    },
];
