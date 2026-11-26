import { useHttp } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import type { FormEvent, ReactNode } from 'react';
import PayrollPinController from '@/actions/App/Http/Controllers/Avana/PayrollPinController';
import { PinInput } from '@/components/avana-ui/pin-input';
import PasswordInput from '@/components/password-input';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { Spinner } from '@/components/ui/spinner';
import { AIcon, C, hexA } from '@/lib/avana';

export type PayrollPinState = {
    enabled: boolean;
    locked: boolean;
    hasPin: boolean;
    lockedUntil: string | null;
    idleMinutes: number;
    length: number;
};

export type Mode = 'unlock' | 'setup' | 'forgot-password' | 'forgot-code';

interface PayrollPinDialogProps {
    open: boolean;
    state: PayrollPinState;
    /** Why the popup appeared when it is not a plain navigation, e.g. an expired sitting. */
    reason?: string | null;
    /** Start somewhere other than unlock/setup — "Lupa PIN" from settings. */
    initialMode?: Mode;
    onUnlocked: () => void;
    onCancel: () => void;
}

const PIN_LENGTH = 6;

/**
 * The Payroll PIN popup: unlock, first-time setup, and forgotten-PIN reset.
 *
 * Talks to its endpoints with `useHttp`, so a wrong PIN comes back as a field
 * error and nothing about the page underneath moves.
 */
export function PayrollPinDialog({
    open,
    state,
    reason,
    initialMode,
    onUnlocked,
    onCancel,
}: PayrollPinDialogProps) {
    return (
        <Dialog open={open} onOpenChange={(next) => !next && onCancel()}>
            <DialogContent
                className="gap-0 p-0 sm:max-w-[420px]"
                style={{
                    fontFamily: "'Poppins',system-ui,sans-serif",
                    borderRadius: 18,
                    overflow: 'hidden',
                }}
                onInteractOutside={(event) => event.preventDefault()}
            >
                {/* Mounted only while open, so every opening starts fresh on
                    the right step for this user. */}
                <PinDialogBody
                    startMode={
                        initialMode ?? (state.hasPin ? 'unlock' : 'setup')
                    }
                    state={state}
                    reason={reason}
                    onUnlocked={onUnlocked}
                    onCancel={onCancel}
                />
            </DialogContent>
        </Dialog>
    );
}

function PinDialogBody({
    startMode,
    state,
    reason,
    onUnlocked,
    onCancel,
}: {
    startMode: Mode;
    state: PayrollPinState;
    reason?: string | null;
    onUnlocked: () => void;
    onCancel: () => void;
}) {
    const [mode, setMode] = useState<Mode>(startMode);
    const [maskedEmail, setMaskedEmail] = useState<string | null>(null);

    const meta: Record<
        Mode,
        { icon: string; title: string; description: ReactNode }
    > = {
        unlock: {
            icon: 'lock-keyhole',
            title: 'Masukkan PIN Payroll',
            description:
                'Menu Payroll dilindungi PIN. Masukkan 6 angka PIN Anda untuk melanjutkan.',
        },
        setup: {
            icon: 'shield-check',
            title: 'Buat PIN Payroll',
            description:
                'Perusahaan Anda mengaktifkan PIN untuk menu Payroll. Buat PIN 6 angka milik Anda sendiri — jangan dibagikan.',
        },
        'forgot-password': {
            icon: 'key-round',
            title: 'Lupa PIN Payroll',
            description:
                'Masukkan kata sandi akun. Kami akan mengirim kode ke email Anda untuk membuat PIN baru.',
        },
        'forgot-code': {
            icon: 'mail-check',
            title: 'Buat PIN baru',
            description: (
                <>
                    Kode 6 angka sudah dikirim ke{' '}
                    <strong style={{ color: C.navy }}>
                        {maskedEmail ?? 'email Anda'}
                    </strong>
                    . Kode berlaku 10 menit.
                </>
            ),
        },
    };

    const current = meta[mode];

    return (
        <>
            <div
                style={{
                    padding: '28px 28px 0',
                    display: 'flex',
                    flexDirection: 'column',
                    alignItems: 'center',
                    textAlign: 'center',
                }}
            >
                <span
                    style={{
                        width: 56,
                        height: 56,
                        borderRadius: 16,
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        background: `linear-gradient(135deg, ${hexA(C.primary, 0.14)}, ${hexA(C.sky, 0.18)})`,
                        border: `1px solid ${hexA(C.primary, 0.16)}`,
                        marginBottom: 16,
                    }}
                >
                    <AIcon name={current.icon} size={24} color={C.primary} />
                </span>
                <DialogTitle
                    style={{
                        fontSize: 18,
                        fontWeight: 600,
                        color: C.navy,
                        letterSpacing: '-.01em',
                    }}
                >
                    {current.title}
                </DialogTitle>
                <DialogDescription
                    style={{
                        fontSize: 13.5,
                        color: C.muted,
                        marginTop: 6,
                        lineHeight: 1.55,
                        maxWidth: 330,
                    }}
                >
                    {current.description}
                </DialogDescription>

                {reason && mode === 'unlock' && (
                    <div
                        role="status"
                        style={{
                            marginTop: 14,
                            width: '100%',
                            display: 'flex',
                            gap: 8,
                            alignItems: 'flex-start',
                            textAlign: 'left',
                            fontSize: 12.5,
                            lineHeight: 1.5,
                            color: '#92400E',
                            background: hexA(C.amber, 0.09),
                            border: `1px solid ${hexA(C.amber, 0.25)}`,
                            borderRadius: 10,
                            padding: '9px 11px',
                        }}
                    >
                        <AIcon
                            name="clock"
                            size={14}
                            color={C.amber}
                            style={{ marginTop: 2, flex: 'none' }}
                        />
                        {reason}
                    </div>
                )}
            </div>

            {mode === 'unlock' && (
                <UnlockStep
                    lockedUntil={state.lockedUntil}
                    onUnlocked={onUnlocked}
                    onCancel={onCancel}
                    onForgot={() => setMode('forgot-password')}
                />
            )}
            {mode === 'setup' && (
                <SetupStep onUnlocked={onUnlocked} onCancel={onCancel} />
            )}
            {mode === 'forgot-password' && (
                <ForgotPasswordStep
                    onSent={(email) => {
                        setMaskedEmail(email);
                        setMode('forgot-code');
                    }}
                    onBack={() => setMode('unlock')}
                />
            )}
            {mode === 'forgot-code' && (
                <ForgotCodeStep
                    onUnlocked={onUnlocked}
                    onResend={() => setMode('forgot-password')}
                />
            )}
        </>
    );
}

/* ------------------------------------------------------------------ */

function UnlockStep({
    lockedUntil,
    onUnlocked,
    onCancel,
    onForgot,
}: {
    lockedUntil: string | null;
    onUnlocked: () => void;
    onCancel: () => void;
    onForgot: () => void;
}) {
    const http = useHttp({ pin: '' });
    const [shake, setShake] = useState(0);
    const submittedFor = useRef<string | null>(null);
    // Read once when the step opens; a freeze is minutes long, and the server
    // re-checks it on every attempt anyway.
    const [openedAt] = useState(() => Date.now());
    const frozenUntil = lockedUntil ? new Date(lockedUntil) : null;
    const frozen = frozenUntil !== null && frozenUntil.getTime() > openedAt;

    const submit = () => {
        if (http.data.pin.length !== PIN_LENGTH || http.processing) {
            return;
        }

        submittedFor.current = http.data.pin;
        http.post(PayrollPinController.unlock().url, {
            onSuccess: () => onUnlocked(),
            onError: () => {
                setShake((n) => n + 1);
                http.setData('pin', '');
            },
        });
    };

    // A full PIN submits itself — the button is there for those who look for it.
    useEffect(() => {
        if (
            http.data.pin.length === PIN_LENGTH &&
            submittedFor.current !== http.data.pin
        ) {
            submit();
        }

        if (http.data.pin.length < PIN_LENGTH) {
            submittedFor.current = null;
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [http.data.pin]);

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();
        submit();
    };

    return (
        <form onSubmit={onSubmit} style={{ padding: '22px 28px 24px' }}>
            <PinInput
                value={http.data.pin}
                onChange={(value) => {
                    http.clearErrors('pin');
                    http.setData('pin', value);
                }}
                masked
                autoFocus
                disabled={frozen || http.processing}
                invalid={Boolean(http.errors.pin)}
                shakeKey={shake}
                ariaLabel="PIN Payroll"
            />

            <FieldMessage
                error={
                    http.errors.pin ??
                    (frozen
                        ? `PIN dikunci sementara. Coba lagi pukul ${frozenUntil!.toLocaleTimeString('id-ID', { hour: '2-digit', minute: '2-digit' })}.`
                        : undefined)
                }
                center
            />

            <div
                style={{
                    display: 'grid',
                    gridTemplateColumns: '1fr 1.4fr',
                    gap: 10,
                    marginTop: 20,
                }}
            >
                <Button
                    type="button"
                    variant="outline"
                    onClick={onCancel}
                    disabled={http.processing}
                >
                    Batal
                </Button>
                <Button
                    type="submit"
                    disabled={
                        frozen ||
                        http.processing ||
                        http.data.pin.length !== PIN_LENGTH
                    }
                    style={{ background: C.primary }}
                >
                    {http.processing ? (
                        <Spinner className="size-4" />
                    ) : (
                        <AIcon name="lock-keyhole-open" size={15} />
                    )}
                    Buka Payroll
                </Button>
            </div>

            <div style={{ textAlign: 'center', marginTop: 16 }}>
                <LinkButton onClick={onForgot}>Lupa PIN?</LinkButton>
            </div>
        </form>
    );
}

function SetupStep({
    onUnlocked,
    onCancel,
}: {
    onUnlocked: () => void;
    onCancel: () => void;
}) {
    const http = useHttp({ pin: '', pin_confirmation: '', password: '' });

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();
        http.post(PayrollPinController.setup().url, {
            onSuccess: () => onUnlocked(),
            onError: (errors) => {
                if (errors.pin) {
                    http.setData((data) => ({
                        ...data,
                        pin: '',
                        pin_confirmation: '',
                    }));
                }
            },
        });
    };

    const ready =
        http.data.pin.length === PIN_LENGTH &&
        http.data.pin_confirmation.length === PIN_LENGTH &&
        http.data.password !== '';

    return (
        <form
            onSubmit={onSubmit}
            style={{ padding: '22px 28px 24px', display: 'grid', gap: 16 }}
        >
            <Field label="PIN baru" error={http.errors.pin}>
                <PinInput
                    value={http.data.pin}
                    onChange={(value) => {
                        http.clearErrors('pin');
                        http.setData('pin', value);
                    }}
                    masked
                    autoFocus
                    invalid={Boolean(http.errors.pin)}
                    ariaLabel="PIN baru"
                />
            </Field>
            <Field label="Ulangi PIN">
                <PinInput
                    value={http.data.pin_confirmation}
                    onChange={(value) => {
                        http.clearErrors('pin');
                        http.setData('pin_confirmation', value);
                    }}
                    masked
                    invalid={Boolean(http.errors.pin)}
                    ariaLabel="Ulangi PIN"
                />
            </Field>
            <Field
                label="Kata sandi akun"
                error={http.errors.password}
                hint="Untuk memastikan ini memang Anda."
            >
                <PasswordInput
                    value={http.data.password}
                    onChange={(event) => {
                        http.clearErrors('password');
                        http.setData('password', event.target.value);
                    }}
                    autoComplete="current-password"
                    aria-invalid={Boolean(http.errors.password)}
                />
            </Field>

            <Tip>
                Hindari angka berurutan atau berulang seperti 123456 atau
                111111.
            </Tip>

            <div
                style={{
                    display: 'grid',
                    gridTemplateColumns: '1fr 1.6fr',
                    gap: 10,
                    marginTop: 2,
                }}
            >
                <Button
                    type="button"
                    variant="outline"
                    onClick={onCancel}
                    disabled={http.processing}
                >
                    Batal
                </Button>
                <Button
                    type="submit"
                    disabled={!ready || http.processing}
                    style={{ background: C.primary }}
                >
                    {http.processing && <Spinner className="size-4" />}
                    Simpan & Buka Payroll
                </Button>
            </div>
        </form>
    );
}

function ForgotPasswordStep({
    onSent,
    onBack,
}: {
    onSent: (email: string | null) => void;
    onBack: () => void;
}) {
    const http = useHttp<{ password: string }, { ok: boolean; email?: string }>(
        { password: '' },
    );

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();
        http.post(PayrollPinController.forgot().url, {
            onSuccess: (response) => onSent(response?.email ?? null),
        });
    };

    return (
        <form
            onSubmit={onSubmit}
            style={{ padding: '22px 28px 24px', display: 'grid', gap: 16 }}
        >
            <Field label="Kata sandi akun" error={http.errors.password}>
                <PasswordInput
                    value={http.data.password}
                    onChange={(event) => {
                        http.clearErrors('password');
                        http.setData('password', event.target.value);
                    }}
                    autoFocus
                    autoComplete="current-password"
                    aria-invalid={Boolean(http.errors.password)}
                />
            </Field>

            <div
                style={{
                    display: 'grid',
                    gridTemplateColumns: '1fr 1.4fr',
                    gap: 10,
                }}
            >
                <Button
                    type="button"
                    variant="outline"
                    onClick={onBack}
                    disabled={http.processing}
                >
                    Kembali
                </Button>
                <Button
                    type="submit"
                    disabled={http.data.password === '' || http.processing}
                    style={{ background: C.primary }}
                >
                    {http.processing ? (
                        <Spinner className="size-4" />
                    ) : (
                        <AIcon name="send" size={14} />
                    )}
                    Kirim Kode
                </Button>
            </div>
        </form>
    );
}

function ForgotCodeStep({
    onUnlocked,
    onResend,
}: {
    onUnlocked: () => void;
    onResend: () => void;
}) {
    const http = useHttp({ code: '', pin: '', pin_confirmation: '' });

    const onSubmit = (event: FormEvent) => {
        event.preventDefault();
        http.post(PayrollPinController.reset().url, {
            onSuccess: () => onUnlocked(),
        });
    };

    const ready =
        http.data.code.length === 6 &&
        http.data.pin.length === PIN_LENGTH &&
        http.data.pin_confirmation.length === PIN_LENGTH;

    return (
        <form
            onSubmit={onSubmit}
            style={{ padding: '22px 28px 24px', display: 'grid', gap: 16 }}
        >
            <Field label="Kode dari email" error={http.errors.code}>
                <PinInput
                    value={http.data.code}
                    onChange={(value) => {
                        http.clearErrors('code');
                        http.setData('code', value);
                    }}
                    autoFocus
                    invalid={Boolean(http.errors.code)}
                    ariaLabel="Kode dari email"
                />
            </Field>
            <Field label="PIN baru" error={http.errors.pin}>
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
            </Field>
            <Field label="Ulangi PIN baru">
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
            </Field>

            <Button
                type="submit"
                disabled={!ready || http.processing}
                style={{ background: C.primary }}
            >
                {http.processing && <Spinner className="size-4" />}
                Simpan PIN Baru & Buka Payroll
            </Button>

            <div style={{ textAlign: 'center' }}>
                <LinkButton onClick={onResend}>
                    Tidak menerima kode? Kirim ulang
                </LinkButton>
            </div>
        </form>
    );
}

/* ------------------------------------------------------------------ */

function Field({
    label,
    error,
    hint,
    children,
}: {
    label: string;
    error?: string;
    hint?: string;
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
            <FieldMessage error={error} hint={hint} />
        </div>
    );
}

function FieldMessage({
    error,
    hint,
    center = false,
}: {
    error?: string;
    hint?: string;
    center?: boolean;
}) {
    if (!error && !hint) {
        return null;
    }

    return (
        <div
            role={error ? 'alert' : undefined}
            style={{
                marginTop: 8,
                fontSize: 12.5,
                lineHeight: 1.45,
                color: error ? C.red : C.muted,
                textAlign: center ? 'center' : 'left',
            }}
        >
            {error ?? hint}
        </div>
    );
}

function Tip({ children }: { children: ReactNode }) {
    return (
        <div
            style={{
                display: 'flex',
                gap: 8,
                fontSize: 12,
                lineHeight: 1.5,
                color: C.muted,
                background: C.surface,
                borderRadius: 10,
                padding: '9px 11px',
            }}
        >
            <AIcon
                name="info"
                size={14}
                color={C.faint}
                style={{ marginTop: 2, flex: 'none' }}
            />
            {children}
        </div>
    );
}

function LinkButton({
    onClick,
    children,
}: {
    onClick: () => void;
    children: ReactNode;
}) {
    return (
        <button
            type="button"
            onClick={onClick}
            style={{
                border: 'none',
                background: 'none',
                padding: 0,
                cursor: 'pointer',
                fontFamily: 'inherit',
                fontSize: 13,
                fontWeight: 500,
                color: C.primary,
            }}
        >
            {children}
        </button>
    );
}
