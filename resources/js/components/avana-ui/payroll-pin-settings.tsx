import { router, useHttp } from '@inertiajs/react';
import { useState } from 'react';
import type { ReactNode } from 'react';
import { toast } from 'sonner';
import PayrollPinController from '@/actions/App/Http/Controllers/Avana/PayrollPinController';
import PayrollPinSettingsController from '@/actions/App/Http/Controllers/Settings/PayrollPinSettingsController';
import { ConfirmDialog } from '@/components/avana-ui/confirm-dialog';
import { FormDialog } from '@/components/avana-ui/form-dialog';
import { PayrollPinDialog } from '@/components/avana-ui/payroll-pin-dialog';
import { PinInput } from '@/components/avana-ui/pin-input';
import { AIcon, btnOut, C, hexA } from '@/lib/avana';
import { Panel } from '@/pages/avana/saya/components';

export type PayrollPinPanels = {
    own: {
        hasPin: boolean;
        setAt: string | null;
        lockedUntil: string | null;
        locked: boolean;
    } | null;
    company: {
        enabled: boolean;
        idleMinutes: number;
        maxAttempts: number;
        lockoutMinutes: number;
        users: {
            id: number;
            name: string;
            email: string;
            hasPin: boolean;
            setAt: string | null;
            locked: boolean;
            isSelf: boolean;
        }[];
    } | null;
};

type PinUser = NonNullable<PayrollPinPanels['company']>['users'][number];

function Tag({ text, tone }: { text: string; tone: string }) {
    return (
        <span
            style={{
                fontSize: 11,
                fontWeight: 600,
                color: tone,
                background: hexA(tone, 0.12),
                borderRadius: 999,
                padding: '3px 9px',
                whiteSpace: 'nowrap',
            }}
        >
            {text}
        </span>
    );
}

function IconTile({ icon, tone }: { icon: string; tone: string }) {
    return (
        <span
            style={{
                width: 40,
                height: 40,
                flex: 'none',
                borderRadius: 11,
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                background: hexA(tone, 0.1),
            }}
        >
            <AIcon name={icon} size={19} color={tone} />
        </span>
    );
}

/** The user's own PIN: status, change, and forgotten-PIN reset. */
export function OwnPayrollPinPanel({
    own,
}: {
    own: NonNullable<PayrollPinPanels['own']>;
}) {
    const [changing, setChanging] = useState(false);
    const [forgot, setForgot] = useState(false);

    return (
        <Panel
            title="PIN Payroll"
            subtitle="PIN pribadi Anda untuk membuka menu Payroll"
        >
            <div
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: 14,
                    flexWrap: 'wrap',
                }}
            >
                <IconTile
                    icon={own.hasPin ? 'shield-check' : 'shield-alert'}
                    tone={own.hasPin ? C.green : C.amber}
                />
                <div style={{ flex: 1, minWidth: 220 }}>
                    <div
                        style={{
                            fontSize: 13.5,
                            fontWeight: 600,
                            color: C.navy,
                            display: 'flex',
                            gap: 8,
                            alignItems: 'center',
                            flexWrap: 'wrap',
                        }}
                    >
                        {own.hasPin ? 'PIN sudah dibuat' : 'PIN belum dibuat'}
                        {own.lockedUntil && (
                            <Tag
                                text={`Dikunci sampai ${own.lockedUntil}`}
                                tone={C.red}
                            />
                        )}
                    </div>
                    <div
                        style={{ fontSize: 12.5, color: C.muted, marginTop: 3 }}
                    >
                        {own.hasPin
                            ? `Dibuat ${own.setAt ?? '-'}`
                            : 'Anda akan diminta membuatnya saat pertama kali membuka menu Payroll.'}
                    </div>
                </div>
                {own.hasPin && (
                    <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                        <button
                            type="button"
                            style={btnOut}
                            onClick={() => setChanging(true)}
                        >
                            <AIcon name="key-round" size={14} />
                            Ganti PIN
                        </button>
                        <button
                            type="button"
                            style={btnOut}
                            onClick={() => setForgot(true)}
                        >
                            Lupa PIN
                        </button>
                    </div>
                )}
            </div>

            <ChangePinDialog
                open={changing}
                onClose={() => setChanging(false)}
            />

            <PayrollPinDialog
                open={forgot}
                state={{
                    enabled: true,
                    locked: true,
                    hasPin: true,
                    lockedUntil: null,
                    idleMinutes: 0,
                    length: 6,
                }}
                initialMode="forgot-password"
                onUnlocked={() => {
                    setForgot(false);
                    toast.success('PIN Payroll baru disimpan.');
                    router.reload();
                }}
                onCancel={() => setForgot(false)}
            />
        </Panel>
    );
}

function ChangePinDialog({
    open,
    onClose,
}: {
    open: boolean;
    onClose: () => void;
}) {
    const http = useHttp({ current_pin: '', pin: '', pin_confirmation: '' });

    const close = () => {
        http.reset();
        http.clearErrors();
        onClose();
    };

    const submit = () => {
        http.put(PayrollPinController.update().url, {
            onSuccess: () => {
                toast.success('PIN Payroll diganti.');
                close();
                router.reload();
            },
        });
    };

    return (
        <FormDialog
            open={open}
            onOpenChange={(next) => !next && close()}
            title="Ganti PIN Payroll"
            description="Masukkan PIN lama, lalu PIN baru 6 angka."
            submitLabel="Simpan PIN Baru"
            onSubmit={submit}
            processing={http.processing}
        >
            <PinField label="PIN lama" error={http.errors.current_pin}>
                <PinInput
                    value={http.data.current_pin}
                    onChange={(value) => {
                        http.clearErrors('current_pin');
                        http.setData('current_pin', value);
                    }}
                    masked
                    autoFocus
                    invalid={Boolean(http.errors.current_pin)}
                    ariaLabel="PIN lama"
                />
            </PinField>
            <PinField label="PIN baru" error={http.errors.pin}>
                <PinInput
                    value={http.data.pin}
                    onChange={(value) => {
                        http.clearErrors('pin');
                        http.setData('pin', value);
                    }}
                    masked
                    invalid={Boolean(http.errors.pin)}
                    ariaLabel="PIN baru"
                />
            </PinField>
            <PinField label="Ulangi PIN baru">
                <PinInput
                    value={http.data.pin_confirmation}
                    onChange={(value) => {
                        http.clearErrors('pin');
                        http.setData('pin_confirmation', value);
                    }}
                    masked
                    invalid={Boolean(http.errors.pin)}
                    ariaLabel="Ulangi PIN baru"
                />
            </PinField>
        </FormDialog>
    );
}

/** The company switch and the list of who holds a PIN — tenant admins only. */
export function CompanyPayrollPinPanel({
    company,
}: {
    company: NonNullable<PayrollPinPanels['company']>;
}) {
    const [confirmOff, setConfirmOff] = useState(false);
    const [resetting, setResetting] = useState<PinUser | null>(null);
    const [busy, setBusy] = useState(false);

    const setEnabled = (enabled: boolean) => {
        setBusy(true);
        router.put(
            PayrollPinSettingsController.update().url,
            { enabled },
            {
                preserveScroll: true,
                onFinish: () => {
                    setBusy(false);
                    setConfirmOff(false);
                },
            },
        );
    };

    const resetPin = () => {
        if (!resetting) {
            return;
        }

        setBusy(true);
        router.delete(PayrollPinSettingsController.reset(resetting.id).url, {
            preserveScroll: true,
            onFinish: () => {
                setBusy(false);
                setResetting(null);
            },
        });
    };

    const withPin = company.users.filter((user) => user.hasPin).length;

    return (
        <Panel
            title="PIN Payroll Perusahaan"
            subtitle="Kunci menu Payroll dengan PIN untuk semua pengguna perusahaan ini"
        >
            <div
                style={{
                    display: 'flex',
                    alignItems: 'center',
                    gap: 14,
                    padding: '14px 16px',
                    borderRadius: 12,
                    border: `1px solid ${company.enabled ? hexA(C.green, 0.3) : C.border}`,
                    background: company.enabled
                        ? hexA(C.green, 0.05)
                        : C.surface,
                    flexWrap: 'wrap',
                }}
            >
                <IconTile
                    icon={
                        company.enabled ? 'lock-keyhole' : 'lock-keyhole-open'
                    }
                    tone={company.enabled ? C.green : C.muted}
                />
                <div style={{ flex: 1, minWidth: 220 }}>
                    <div
                        style={{ fontSize: 14, fontWeight: 600, color: C.navy }}
                    >
                        {company.enabled
                            ? 'PIN Payroll aktif'
                            : 'PIN Payroll nonaktif'}
                    </div>
                    <div
                        style={{
                            fontSize: 12.5,
                            color: C.muted,
                            marginTop: 3,
                            lineHeight: 1.5,
                        }}
                    >
                        {company.enabled
                            ? 'Setiap pengguna memasukkan PIN sekali saat membuka menu Payroll.'
                            : 'Menu Payroll terbuka tanpa PIN. Data gaji tetap tersimpan terenkripsi.'}
                    </div>
                </div>
                <Switch
                    checked={company.enabled}
                    disabled={busy}
                    label="PIN Payroll"
                    onChange={(next) =>
                        next ? setEnabled(true) : setConfirmOff(true)
                    }
                />
            </div>

            <div
                style={{
                    display: 'grid',
                    gridTemplateColumns: 'repeat(auto-fit, minmax(170px, 1fr))',
                    gap: 10,
                    marginTop: 14,
                }}
            >
                <Fact
                    icon="timer"
                    label="Terkunci otomatis"
                    value={`${company.idleMinutes} menit tidak aktif`}
                />
                <Fact
                    icon="shield-x"
                    label="Salah PIN"
                    value={`${company.maxAttempts}× → kunci ${company.lockoutMinutes} menit`}
                />
                <Fact
                    icon="users"
                    label="Sudah membuat PIN"
                    value={`${withPin} dari ${company.users.length} pengguna`}
                />
            </div>

            {company.users.length > 0 && (
                <div style={{ marginTop: 16 }}>
                    <div
                        style={{
                            fontSize: 12,
                            fontWeight: 600,
                            color: C.muted,
                            letterSpacing: '.04em',
                            textTransform: 'uppercase',
                            marginBottom: 4,
                        }}
                    >
                        Pengguna dengan akses Payroll
                    </div>
                    {company.users.map((user, index) => (
                        <div
                            key={user.id}
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'space-between',
                                gap: 12,
                                padding: '11px 0',
                                borderBottom:
                                    index === company.users.length - 1
                                        ? 'none'
                                        : `1px solid ${C.border}`,
                            }}
                        >
                            <div style={{ minWidth: 0 }}>
                                <div
                                    style={{
                                        fontSize: 13.5,
                                        fontWeight: 600,
                                        color: C.navy,
                                        display: 'flex',
                                        gap: 8,
                                        alignItems: 'center',
                                        flexWrap: 'wrap',
                                    }}
                                >
                                    {user.name}
                                    {user.isSelf && (
                                        <Tag text="Anda" tone={C.primary} />
                                    )}
                                    {user.locked ? (
                                        <Tag text="Terkunci" tone={C.red} />
                                    ) : user.hasPin ? (
                                        <Tag text="PIN dibuat" tone={C.green} />
                                    ) : (
                                        <Tag
                                            text="Belum ada PIN"
                                            tone={C.amber}
                                        />
                                    )}
                                </div>
                                <div
                                    style={{
                                        fontSize: 12.5,
                                        color: C.muted,
                                        marginTop: 3,
                                        overflowWrap: 'anywhere',
                                    }}
                                >
                                    {user.email}
                                    {user.setAt ? ` · sejak ${user.setAt}` : ''}
                                </div>
                            </div>
                            {user.hasPin && !user.isSelf && (
                                <button
                                    type="button"
                                    style={{
                                        ...btnOut,
                                        color: C.red,
                                        borderColor: hexA(C.red, 0.35),
                                    }}
                                    onClick={() => setResetting(user)}
                                >
                                    Reset PIN
                                </button>
                            )}
                        </div>
                    ))}
                </div>
            )}

            <ConfirmDialog
                open={confirmOff}
                onOpenChange={setConfirmOff}
                title="Nonaktifkan PIN Payroll?"
                description="Menu Payroll akan terbuka tanpa PIN untuk semua pengguna. PIN yang sudah dibuat tetap tersimpan dan dipakai lagi bila PIN diaktifkan kembali."
                confirmLabel="Nonaktifkan"
                onConfirm={() => setEnabled(false)}
                loading={busy}
            />

            <ConfirmDialog
                open={resetting !== null}
                onOpenChange={(open) => !open && setResetting(null)}
                title={`Reset PIN ${resetting?.name ?? ''}?`}
                description="PIN lama dihapus. Saat membuka Payroll berikutnya, pengguna ini membuat PIN baru dengan kata sandi akunnya."
                confirmLabel="Reset PIN"
                onConfirm={resetPin}
                loading={busy}
            />
        </Panel>
    );
}

function Fact({
    icon,
    label,
    value,
}: {
    icon: string;
    label: string;
    value: ReactNode;
}) {
    return (
        <div
            style={{
                display: 'flex',
                gap: 10,
                alignItems: 'center',
                padding: '10px 12px',
                border: `1px solid ${C.border}`,
                borderRadius: 10,
            }}
        >
            <AIcon name={icon} size={16} color={C.primary} />
            <div style={{ minWidth: 0 }}>
                <div style={{ fontSize: 11.5, color: C.muted }}>{label}</div>
                <div style={{ fontSize: 13, fontWeight: 600, color: C.navy }}>
                    {value}
                </div>
            </div>
        </div>
    );
}

function Switch({
    checked,
    disabled,
    label,
    onChange,
}: {
    checked: boolean;
    disabled?: boolean;
    label: string;
    onChange: (next: boolean) => void;
}) {
    return (
        <button
            type="button"
            role="switch"
            aria-checked={checked}
            aria-label={label}
            disabled={disabled}
            onClick={() => onChange(!checked)}
            style={{
                width: 46,
                height: 26,
                flex: 'none',
                borderRadius: 999,
                border: 'none',
                padding: 3,
                cursor: disabled ? 'not-allowed' : 'pointer',
                background: checked ? C.green : '#CBD2DE',
                opacity: disabled ? 0.6 : 1,
                transition: 'background .2s',
                display: 'flex',
                justifyContent: checked ? 'flex-end' : 'flex-start',
            }}
        >
            <span
                style={{
                    width: 20,
                    height: 20,
                    borderRadius: 999,
                    background: '#fff',
                    boxShadow: '0 1px 3px rgba(14,26,58,.25)',
                }}
            />
        </button>
    );
}

function PinField({
    label,
    error,
    children,
}: {
    label: string;
    error?: string;
    children: ReactNode;
}) {
    return (
        <div>
            <div
                style={{
                    fontSize: 12.5,
                    fontWeight: 600,
                    color: C.navy,
                    marginBottom: 8,
                }}
            >
                {label}
            </div>
            {children}
            {error && (
                <div
                    role="alert"
                    style={{ marginTop: 8, fontSize: 12.5, color: C.red }}
                >
                    {error}
                </div>
            )}
        </div>
    );
}
