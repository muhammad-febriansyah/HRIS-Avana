import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { PayrollPinDialog } from '@/components/avana-ui/payroll-pin-dialog';
import type { PayrollPinState } from '@/components/avana-ui/payroll-pin-dialog';
import { Button } from '@/components/ui/button';
import { AIcon, btnOut, C, hexA } from '@/lib/avana';

/**
 * Shown in place of a Payroll screen reached while locked — a typed URL, a
 * bookmark, a refresh after the sitting timed out. The URL is still the one
 * asked for, so unlocking simply loads it again.
 */
export default function PayrollPinLocked() {
    const state =
        usePage<{ payrollPin?: PayrollPinState | null }>().props.payrollPin ??
        null;
    const [open, setOpen] = useState(true);
    const [unlocked, setUnlocked] = useState(false);

    const handleUnlocked = () => {
        setOpen(false);
        setUnlocked(true);
        // A full reload rather than an Inertia visit: the URL may be a file
        // export, which only a real navigation downloads.
        window.location.reload();
    };

    return (
        <div
            style={{
                minHeight: 'calc(100vh - 64px)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                padding: '40px 20px',
            }}
        >
            <Head title="Payroll Terkunci" />

            <div style={{ maxWidth: 420, textAlign: 'center' }}>
                <div
                    style={{
                        width: 76,
                        height: 76,
                        margin: '0 auto 22px',
                        borderRadius: 22,
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'center',
                        background: `linear-gradient(135deg, ${hexA(C.primary, 0.12)}, ${hexA(C.sky, 0.2)})`,
                        border: `1px solid ${hexA(C.primary, 0.14)}`,
                    }}
                >
                    <AIcon
                        name={unlocked ? 'lock-keyhole-open' : 'lock-keyhole'}
                        size={32}
                        color={C.primary}
                    />
                </div>

                <h1
                    style={{
                        fontSize: 22,
                        fontWeight: 600,
                        color: C.navy,
                        margin: 0,
                        letterSpacing: '-.01em',
                    }}
                >
                    {unlocked ? 'Membuka Payroll…' : 'Menu Payroll terkunci'}
                </h1>
                <p
                    style={{
                        fontSize: 14,
                        color: C.muted,
                        lineHeight: 1.6,
                        margin: '8px 0 24px',
                    }}
                >
                    {unlocked
                        ? 'PIN benar. Jika halaman tidak berpindah, berkas yang diminta sedang diunduh.'
                        : 'Data gaji di menu ini dilindungi PIN Payroll. Masukkan PIN Anda untuk melanjutkan.'}
                </p>

                {unlocked ? (
                    <Link href="/avana/payroll" style={btnOut}>
                        <AIcon name="wallet" size={14} />
                        Ke halaman Payroll
                    </Link>
                ) : (
                    <div
                        style={{
                            display: 'flex',
                            gap: 10,
                            justifyContent: 'center',
                            flexWrap: 'wrap',
                        }}
                    >
                        <Button
                            variant="outline"
                            onClick={() => router.visit('/dashboard')}
                        >
                            Kembali ke Dashboard
                        </Button>
                        {state && (
                            <Button
                                onClick={() => setOpen(true)}
                                style={{ background: C.primary }}
                            >
                                <AIcon name="lock-keyhole" size={15} />
                                Masukkan PIN
                            </Button>
                        )}
                    </div>
                )}
            </div>

            {state && (
                <PayrollPinDialog
                    open={open && !unlocked}
                    state={state}
                    onUnlocked={handleUnlocked}
                    onCancel={() => setOpen(false)}
                />
            )}
        </div>
    );
}
