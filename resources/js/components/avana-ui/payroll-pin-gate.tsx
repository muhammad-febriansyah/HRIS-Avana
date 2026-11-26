import { router, usePage } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import { PayrollPinDialog } from '@/components/avana-ui/payroll-pin-dialog';
import type { PayrollPinState } from '@/components/avana-ui/payroll-pin-dialog';

/** The screens behind the PIN — mirrors PayrollPin::GUARDED_PATHS on the server. */
const GUARDED = /^\/avana\/(payroll|struktur-upah)(\/|$)/;

type PendingVisit = {
    href: string;
    only: string[];
    preserveScroll: boolean;
    replace: boolean;
};

type Prompt = { visit: PendingVisit | null; reason: string | null };

export function isPayrollPinGuarded(pathname: string): boolean {
    return GUARDED.test(pathname);
}

/**
 * Asks for the Payroll PIN at the moment it is needed, as a popup over the
 * current page.
 *
 *  - Clicking into any Payroll screen while locked holds the navigation,
 *    asks, then carries on to where the person was going.
 *  - An action refused by the server because the sitting timed out (423)
 *    asks too; the page stays exactly as it was, so the person repeats it.
 *
 * The server enforces the lock regardless (EnsurePayrollUnlocked); this only
 * makes meeting it pleasant. Mounted once, in the Avana layout.
 */
export function PayrollPinGate() {
    const state =
        usePage<{ payrollPin?: PayrollPinState | null }>().props.payrollPin ??
        null;
    const stateRef = useRef(state);
    const unlockedRef = useRef(false);
    const [prompt, setPrompt] = useState<Prompt | null>(null);

    useEffect(() => {
        stateRef.current = state;

        // The server is the source of truth: once it says locked again (idle
        // timeout, company switch), stop trusting the last unlock.
        if (state?.locked) {
            unlockedRef.current = false;
        }
    }, [state]);

    useEffect(() => {
        const offBefore = router.on('before', (event) => {
            const visit = event.detail.visit;
            const current = stateRef.current;

            if (
                !current?.locked ||
                unlockedRef.current ||
                visit.prefetch ||
                visit.method !== 'get' ||
                !isPayrollPinGuarded(visit.url.pathname)
            ) {
                return;
            }

            event.preventDefault();
            setPrompt({
                visit: {
                    href: visit.url.href,
                    only: visit.only,
                    preserveScroll: visit.preserveScroll === true,
                    replace: visit.replace,
                },
                reason: null,
            });
        });

        const offHttpException = router.on('httpException', (event) => {
            const response = event.detail.response;

            if (response.status !== 423) {
                return;
            }

            const data =
                typeof response.data === 'string'
                    ? safeJson(response.data)
                    : response.data;

            if (!data || data.payroll_pin_required !== true) {
                return;
            }

            event.preventDefault();
            unlockedRef.current = false;
            setPrompt({
                visit: null,
                reason: 'Menu Payroll terkunci karena lama tidak dipakai. Masukkan PIN, lalu ulangi aksi Anda.',
            });
        });

        return () => {
            offBefore();
            offHttpException();
        };
    }, []);

    if (state === null) {
        return null;
    }

    const handleUnlocked = () => {
        const pending = prompt;

        unlockedRef.current = true;
        setPrompt(null);
        // Anything prefetched while locked is the PIN screen, not the page.
        router.flushAll();
        toast.success('Menu Payroll terbuka.');

        if (pending?.visit) {
            router.visit(pending.visit.href, {
                only: pending.visit.only,
                preserveScroll: pending.visit.preserveScroll,
                replace: pending.visit.replace,
            });

            return;
        }

        router.reload({ only: ['payrollPin'] });
    };

    return (
        <PayrollPinDialog
            open={prompt !== null}
            state={state}
            reason={prompt?.reason}
            onUnlocked={handleUnlocked}
            onCancel={() => setPrompt(null)}
        />
    );
}

function safeJson(value: string): Record<string, unknown> | null {
    try {
        const parsed: unknown = JSON.parse(value);

        return typeof parsed === 'object' && parsed !== null
            ? (parsed as Record<string, unknown>)
            : null;
    } catch {
        return null;
    }
}
