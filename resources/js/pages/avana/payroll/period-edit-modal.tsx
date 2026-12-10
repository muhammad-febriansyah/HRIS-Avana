import { useForm } from '@inertiajs/react';
import PayrollController from '@/actions/App/Http/Controllers/Avana/PayrollController';
import { DatePicker } from '@/components/avana/date-picker';
import { AIcon, btnOut, btnSave, C } from '@/lib/avana';
import type { Period } from './types';

const label: React.CSSProperties = {
    display: 'block',
    fontSize: 13,
    fontWeight: 600,
    color: C.navy,
    marginBottom: 6,
};

const input: React.CSSProperties = {
    width: '100%',
    padding: '10px 12px',
    borderRadius: 8,
    border: `1px solid ${C.line}`,
    fontSize: 13.5,
    color: C.text,
    outline: 'none',
    background: '#fff',
};

function FieldErr({ msg }: { msg?: string }) {
    if (!msg) {
        return null;
    }

    return (
        <div style={{ fontSize: 12, color: C.red, marginTop: 5 }}>{msg}</div>
    );
}

/**
 * Edit a payroll period in place, next to where its row actions live. Same
 * fields as the standalone create page. Changing the cycle or the start date
 * regenerates the period code (MN/WK/BW prefix + date) on the server.
 */
export function PeriodEditModal({
    period,
    onClose,
}: {
    period: Period;
    onClose: () => void;
}) {
    const form = useForm({
        name: period.periode,
        cycle: period.cycle,
        start_date: period.start_date ?? '',
        end_date: period.end_date ?? '',
        pay_date: period.pay_date ?? '',
    });
    const { data, setData, errors, processing } = form;
    // The server refuses some edits (approved/locked run, THR) under a
    // `payroll` key that is not one of the form fields.
    const serverError = (errors as Record<string, string | undefined>).payroll;

    /** Auto-fill the end date when the cycle implies a fixed window. */
    const applyCycleWindow = (cycle: string, start: string) => {
        if (!start) {
            return;
        }

        // Built and formatted in local time throughout. `toISOString()`
        // converts to UTC first, so east of Greenwich it moved the answer back
        // a day — same pitfall the create page documents.
        const [year, month, day] = start.split('-').map(Number);
        const format = (d: Date) =>
            `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;

        const addDays = (n: number) =>
            format(new Date(year, month - 1, day + n));

        if (cycle === 'weekly') {
            setData('end_date', addDays(6));
        } else if (cycle === 'biweekly') {
            setData('end_date', addDays(13));
        } else {
            // Day 0 of the next month is the last day of this one.
            setData('end_date', format(new Date(year, month, 0)));
        }
    };

    /** Inclusive day count of the chosen range, or null while incomplete. */
    const rangeDays =
        data.start_date && data.end_date
            ? Math.round(
                  (new Date(data.end_date).getTime() -
                      new Date(data.start_date).getTime()) /
                      86_400_000,
              ) + 1
            : null;

    // A "monthly" period far shorter than a month silently shrinks every
    // prorated salary with it — the 66-thousand-rupiah mystery from the
    // create page applies here verbatim.
    const shortMonthly =
        data.cycle === 'monthly' && rangeDays !== null && rangeDays < 21;

    const submit = () => {
        form.put(
            PayrollController.updatePeriod({ payrollPeriod: period.id }).url,
            {
                preserveScroll: true,
                onSuccess: onClose,
            },
        );
    };

    return (
        <div
            onClick={onClose}
            style={{
                position: 'fixed',
                inset: 0,
                background: 'rgba(15,23,42,.45)',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                zIndex: 80,
                padding: 20,
            }}
        >
            <div
                onClick={(e) => e.stopPropagation()}
                style={{
                    width: 480,
                    maxWidth: '100%',
                    maxHeight: 'calc(100vh - 40px)',
                    overflowY: 'auto',
                    background: '#fff',
                    borderRadius: 14,
                    boxShadow: '0 24px 60px rgba(15,23,42,.24)',
                }}
            >
                <div style={{ padding: '24px 24px 0' }}>
                    <div
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: 10,
                            marginBottom: 14,
                        }}
                    >
                        <div
                            style={{
                                width: 40,
                                height: 40,
                                borderRadius: 10,
                                background: '#EAF2FF',
                                display: 'flex',
                                alignItems: 'center',
                                justifyContent: 'center',
                            }}
                        >
                            <AIcon
                                name="calendar-clock"
                                size={20}
                                color={C.primary}
                            />
                        </div>
                        <div>
                            <div
                                style={{
                                    fontSize: 16,
                                    fontWeight: 700,
                                    color: C.navy,
                                }}
                            >
                                Edit Periode
                            </div>
                            <div style={{ fontSize: 12.5, color: C.muted }}>
                                Ubah nama atau rentang tanggal periode{' '}
                                <strong>{period.periode}</strong>.
                            </div>
                        </div>
                    </div>

                    <div>
                        <label style={label}>Nama Periode</label>
                        <input
                            value={data.name}
                            onChange={(e) => setData('name', e.target.value)}
                            style={input}
                            placeholder="Gaji Minggu 1 Juli 2026"
                        />
                        <FieldErr msg={errors.name} />
                    </div>

                    <div
                        style={{
                            display: 'grid',
                            gridTemplateColumns: '1fr 1fr',
                            gap: 12,
                            marginTop: 14,
                        }}
                    >
                        <div>
                            <label style={label}>Siklus</label>
                            <select
                                value={data.cycle}
                                onChange={(e) => {
                                    const nextCycle = e.target.value;
                                    setData('cycle', nextCycle);
                                    applyCycleWindow(nextCycle, data.start_date);
                                }}
                                style={{ ...input, cursor: 'pointer' }}
                            >
                                <option value="monthly">Bulanan</option>
                                <option value="weekly">Mingguan</option>
                                <option value="biweekly">Dwi-Mingguan</option>
                            </select>
                            <div
                                style={{
                                    fontSize: 11.5,
                                    color: C.faint,
                                    marginTop: 5,
                                }}
                            >
                                Mengganti siklus ikut mengganti kelompok
                                karyawan yang dibayar periode ini — kode
                                periode menyesuaikan otomatis.
                            </div>
                        </div>
                        <div>
                            <label style={label}>Tanggal Bayar</label>
                            <DatePicker
                                value={data.pay_date}
                                onChange={(nextValue) =>
                                    setData('pay_date', nextValue)
                                }
                                placeholder="Pilih tanggal"
                                width="100%"
                            />
                            <FieldErr msg={errors.pay_date} />
                        </div>
                        <div>
                            <label style={label}>Mulai</label>
                            <DatePicker
                                value={data.start_date}
                                onChange={(nextValue) => {
                                    setData('start_date', nextValue);
                                    applyCycleWindow(data.cycle, nextValue);
                                }}
                                placeholder="Pilih tanggal"
                                width="100%"
                            />
                            <FieldErr msg={errors.start_date} />
                        </div>
                        <div>
                            <label style={label}>Selesai</label>
                            <DatePicker
                                value={data.end_date}
                                onChange={(nextValue) =>
                                    setData('end_date', nextValue)
                                }
                                placeholder="Pilih tanggal"
                                width="100%"
                            />
                            <FieldErr msg={errors.end_date} />
                        </div>
                    </div>

                    {rangeDays !== null && (
                        <div
                            style={{
                                marginTop: 12,
                                fontSize: 12.5,
                                color: shortMonthly ? '#92400E' : C.muted,
                                background: shortMonthly
                                    ? '#FFFBEB'
                                    : 'transparent',
                                border: shortMonthly
                                    ? '1px solid #FDE68A'
                                    : 'none',
                                borderRadius: 8,
                                padding: shortMonthly ? '10px 12px' : 0,
                            }}
                        >
                            Rentang periode: <strong>{rangeDays} hari</strong>
                            {shortMonthly && (
                                <>
                                    {' '}
                                    — pendek untuk siklus bulanan. Komponen yang
                                    diprorata akan dihitung sebatas rentang ini,
                                    jadi gaji tampak jauh lebih kecil dari
                                    nominal bulanannya.
                                </>
                            )}
                        </div>
                    )}

                    {serverError && (
                        <div
                            role="alert"
                            style={{
                                display: 'flex',
                                alignItems: 'flex-start',
                                gap: 8,
                                padding: '10px 12px',
                                borderRadius: 8,
                                background: 'rgba(220,38,38,.07)',
                                border: `1px solid ${C.red}`,
                                color: C.red,
                                fontSize: 12.5,
                                lineHeight: 1.5,
                                marginTop: 12,
                            }}
                        >
                            <AIcon
                                name="circle-alert"
                                size={16}
                                color={C.red}
                            />
                            <span>{serverError}</span>
                        </div>
                    )}
                </div>

                <div
                    style={{
                        display: 'flex',
                        justifyContent: 'flex-end',
                        gap: 10,
                        padding: '18px 24px 20px',
                        marginTop: 6,
                    }}
                >
                    <button
                        onClick={onClose}
                        disabled={processing}
                        style={{ ...btnOut, textDecoration: 'none' }}
                    >
                        <AIcon name="x" size={15} color={C.text} />
                        Batal
                    </button>
                    <button
                        onClick={submit}
                        disabled={processing}
                        style={{
                            ...btnSave,
                            opacity: processing ? 0.6 : 1,
                        }}
                    >
                        <AIcon name="pencil" size={15} color="#fff" />
                        {processing ? 'Menyimpan…' : 'Simpan Perubahan'}
                    </button>
                </div>
            </div>
        </div>
    );
}
