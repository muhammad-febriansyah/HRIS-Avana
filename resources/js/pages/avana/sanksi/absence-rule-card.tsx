import { router, useForm } from '@inertiajs/react';
import { useState } from 'react';
import { toast } from 'sonner';
import AttendancePenaltyController from '@/actions/App/Http/Controllers/Avana/AttendancePenaltyController';
import {
    ActionBtn,
    AIcon,
    btnP,
    C,
    rp,
    RupiahInput,
    thCell,
} from '@/lib/avana';
import {
    EmployeeChecklist,
    FieldError,
    fieldLabelStyle,
    inputStyle,
    LargeDialog,
    twoColumns,
    withError,
} from './components';
import { ABSENCE_MODE_LABELS } from './types';
import type { AbsenceFineMode, AbsenceRule, EmployeeOption } from './types';

interface AbsenceRuleFormData {
    id: string | number;
    min_days: string;
    max_days: string;
    mode: AbsenceFineMode;
    amount: string;
    replaces_proration: boolean;
    is_active: boolean;
    applies_to: 'all' | 'selected';
    employee_ids: number[];
}

const emptyForm: AbsenceRuleFormData = {
    id: '',
    min_days: '1',
    max_days: '',
    mode: 'per_day',
    amount: '',
    replaces_proration: true,
    is_active: true,
    applies_to: 'all',
    employee_ids: [],
};

/** "1 hari", "2–3 hari" or "4 hari ke atas", as the band is applied. */
function bandLabel(rule: Pick<AbsenceRule, 'min_days' | 'max_days'>): string {
    if (rule.max_days === null) {
        return `${rule.min_days} hari ke atas`;
    }

    return rule.min_days === rule.max_days
        ? `${rule.min_days} hari`
        : `${rule.min_days}–${rule.max_days} hari`;
}

/** "Semua karyawan", or the first names chosen and how many more. */
function audienceLabel(rule: AbsenceRule): string {
    if (rule.employees.length === 0) {
        return 'Semua karyawan';
    }

    const names = rule.employees.slice(0, 2).map((employee) => employee.name);
    const more = rule.employees.length - names.length;

    return more > 0 ? `${names.join(', ')} (+${more})` : names.join(', ');
}

const tdStyle = {
    padding: '10px 12px',
    fontSize: 13,
    color: C.muted,
    borderTop: `1px solid ${C.line}`,
};

/**
 * The tenant's Denda Alpa table: bands of Alpa days in a payroll period and
 * what each costs, per Alpa day or once for the period, for everyone or for
 * chosen employees. Payroll reads the Alpa days the roster-driven marker
 * wrote, so a day off or an approved leave is never fined.
 */
export function AbsenceRuleCard({
    rules,
    gaps,
    employees,
    autoAlpaEnabled,
}: {
    rules: AbsenceRule[];
    gaps: { from: number; to: number }[];
    employees: EmployeeOption[];
    autoAlpaEnabled: boolean;
}) {
    const [editing, setEditing] = useState<AbsenceRule | null>(null);
    const [open, setOpen] = useState(false);

    const form = useForm<AbsenceRuleFormData>({ ...emptyForm });

    const startNew = () => {
        setEditing(null);
        form.setData({ ...emptyForm });
        form.clearErrors();
        setOpen(true);
    };

    const startEdit = (rule: AbsenceRule) => {
        setEditing(rule);
        form.setData({
            id: rule.id,
            min_days: String(rule.min_days),
            max_days: rule.max_days === null ? '' : String(rule.max_days),
            mode: rule.mode,
            amount: String(rule.amount),
            replaces_proration: rule.replaces_proration,
            is_active: rule.is_active,
            applies_to: rule.employees.length > 0 ? 'selected' : 'all',
            employee_ids: rule.employees.map((employee) => employee.id),
        });
        form.clearErrors();
        setOpen(true);
    };

    const close = () => {
        setOpen(false);
        setEditing(null);
        form.clearErrors();
    };

    const submit = () => {
        if (
            form.data.applies_to === 'selected' &&
            form.data.employee_ids.length === 0
        ) {
            form.setError('employee_ids', 'Pilih minimal satu karyawan.');

            return;
        }

        form.transform((data) => ({
            id: data.id === '' ? null : Number(data.id),
            min_days: Number(data.min_days || 0),
            // Blank = the open-ended last band.
            max_days: data.max_days === '' ? null : Number(data.max_days),
            mode: data.mode,
            amount: Number(data.amount || 0),
            replaces_proration: data.replaces_proration,
            is_active: data.is_active,
            employee_ids:
                data.applies_to === 'selected' ? data.employee_ids : [],
        }));
        form.post(AttendancePenaltyController.storeAbsenceRule().url, {
            preserveScroll: true,
            onSuccess: close,
            onError: () => toast.error('Periksa isian aturan denda Alpa'),
        });
    };

    const remove = (rule: AbsenceRule) =>
        router.delete(
            AttendancePenaltyController.destroyAbsenceRule(rule.id).url,
            { preserveScroll: true },
        );

    const isProportional = form.data.mode === 'proportional';

    const amountHint =
        form.data.mode === 'per_day'
            ? 'Dikalikan jumlah hari Alpa di periode, mis. Rp50.000 × 3 hari = Rp150.000.'
            : 'Dikenakan sekali bila jumlah hari Alpa di periode masuk rentang ini.';

    const hasActiveRule = rules.some((rule) => rule.is_active);

    return (
        <div
            style={{
                background: '#fff',
                border: `1px solid ${C.line}`,
                borderRadius: 12,
                padding: 20,
                marginBottom: 18,
            }}
        >
            <div
                style={{
                    display: 'flex',
                    alignItems: 'flex-start',
                    justifyContent: 'space-between',
                    gap: 12,
                    flexWrap: 'wrap',
                    marginBottom: 14,
                }}
            >
                <div>
                    <div
                        style={{
                            fontSize: 15,
                            fontWeight: 600,
                            color: C.navy,
                        }}
                    >
                        Aturan Denda Alpa
                    </div>
                    <div
                        style={{
                            fontSize: 12.5,
                            color: C.muted,
                            marginTop: 3,
                            maxWidth: 640,
                        }}
                    >
                        Dihitung saat payroll dari jumlah hari Alpa karyawan di
                        periodenya — hari yang terjadwal masuk di Jadwal Absensi
                        tapi tidak ada absen. Libur dan cuti tidak dihitung.
                        Karyawan yang punya aturan khusus hanya memakai aturan
                        khususnya.
                    </div>
                </div>
                <button type="button" style={btnP} onClick={startNew}>
                    <AIcon name="plus" size={15} color="#fff" />
                    Tambah Aturan
                </button>
            </div>

            {!autoAlpaEnabled && (
                <div
                    role="alert"
                    style={{
                        background: '#FFF7E6',
                        border: '1px solid #F5C26B',
                        color: '#8A5A00',
                        borderRadius: 8,
                        padding: '10px 12px',
                        fontSize: 13,
                        marginBottom: 12,
                    }}
                >
                    Alpa Otomatis belum aktif untuk perusahaan ini, jadi hari
                    Alpa hanya tercatat lewat Koreksi di Absensi. Minta Super
                    Admin mengaktifkannya agar denda ini berjalan.
                </div>
            )}

            {!hasActiveRule && (
                <div
                    role="alert"
                    style={{
                        background: '#FFF7E6',
                        border: '1px solid #F5C26B',
                        color: '#8A5A00',
                        borderRadius: 8,
                        padding: '10px 12px',
                        fontSize: 13,
                        marginBottom: 12,
                    }}
                >
                    <strong>Aturan Denda Alpa belum diatur.</strong> Karyawan
                    yang Alpa tidak akan dikenakan potongan di payroll sampai
                    Anda menambahkan aturan (proporsional gaji pokok atau denda
                    nominal).
                </div>
            )}

            {gaps.length > 0 && (
                <div
                    role="alert"
                    style={{
                        background: '#FFF7E6',
                        border: '1px solid #F5C26B',
                        color: '#8A5A00',
                        borderRadius: 8,
                        padding: '10px 12px',
                        fontSize: 13,
                        marginBottom: 12,
                    }}
                >
                    Jumlah Alpa yang tidak kena denda (aturan semua karyawan):{' '}
                    {gaps
                        .map((gap) =>
                            gap.from === gap.to
                                ? `${gap.from} hari`
                                : `${gap.from}–${gap.to} hari`,
                        )
                        .join(', ')}
                    . Karyawan dengan jumlah Alpa itu tidak akan dikenakan
                    potongan Alpa di payroll.
                </div>
            )}

            <div style={{ overflowX: 'auto' }}>
                <table
                    style={{
                        width: '100%',
                        borderCollapse: 'collapse',
                        minWidth: 720,
                    }}
                >
                    <thead>
                        <tr>
                            <th style={thCell}>Rentang Alpa</th>
                            <th style={thCell}>Cara Hitung</th>
                            <th style={{ ...thCell, textAlign: 'right' }}>
                                Nominal
                            </th>
                            <th style={thCell}>Berlaku Untuk</th>
                            <th style={thCell}>Potongan Proporsional</th>
                            <th style={thCell}>Status</th>
                            <th style={thCell} />
                        </tr>
                    </thead>
                    <tbody>
                        {rules.length === 0 && (
                            <tr>
                                <td
                                    colSpan={7}
                                    style={{
                                        padding: '22px 12px',
                                        textAlign: 'center',
                                        color: C.faint,
                                        fontSize: 13,
                                    }}
                                >
                                    Belum ada aturan. Klik “Tambah Aturan”, mis.
                                    Alpa 1 hari ke atas Rp50.000 per hari.
                                </td>
                            </tr>
                        )}
                        {rules.map((rule) => (
                            <tr key={rule.id}>
                                <td
                                    style={{
                                        ...tdStyle,
                                        fontSize: 13.5,
                                        color: C.navy,
                                        fontWeight: 600,
                                    }}
                                >
                                    {bandLabel(rule)}
                                </td>
                                <td style={tdStyle}>
                                    {ABSENCE_MODE_LABELS[rule.mode]}
                                </td>
                                <td
                                    style={{
                                        ...tdStyle,
                                        fontSize: 13.5,
                                        color: C.text,
                                        textAlign: 'right',
                                        whiteSpace: 'nowrap',
                                    }}
                                >
                                    {rule.mode === 'proportional' ? (
                                        <span style={{ color: C.muted }}>
                                            Gaji Pokok ÷ Hari Kerja
                                        </span>
                                    ) : (
                                        <>
                                            {rp(rule.amount)}
                                            {rule.mode === 'per_day' && (
                                                <span
                                                    style={{ color: C.faint }}
                                                >
                                                    {' '}
                                                    /hari
                                                </span>
                                            )}
                                        </>
                                    )}
                                </td>
                                <td
                                    style={tdStyle}
                                    title={rule.employees
                                        .map((employee) => employee.name)
                                        .join(', ')}
                                >
                                    {audienceLabel(rule)}
                                </td>
                                <td style={tdStyle}>
                                    {rule.mode === 'proportional'
                                        ? 'Potongan proporsional'
                                        : rule.replaces_proration
                                          ? 'Hanya denda nominal'
                                          : 'Denda + proporsional'}
                                </td>
                                <td
                                    style={{
                                        ...tdStyle,
                                        color: rule.is_active
                                            ? C.green
                                            : C.faint,
                                    }}
                                >
                                    {rule.is_active ? 'Aktif' : 'Nonaktif'}
                                </td>
                                <td
                                    style={{ ...tdStyle, whiteSpace: 'nowrap' }}
                                >
                                    <span
                                        style={{
                                            display: 'inline-flex',
                                            gap: 8,
                                        }}
                                    >
                                        <ActionBtn
                                            icon="pencil"
                                            label="Ubah"
                                            variant="primary"
                                            onClick={() => startEdit(rule)}
                                        />
                                        <ActionBtn
                                            icon="trash-2"
                                            label="Hapus"
                                            variant="danger"
                                            onClick={() => remove(rule)}
                                        />
                                    </span>
                                </td>
                            </tr>
                        ))}
                    </tbody>
                </table>
            </div>

            <div style={{ fontSize: 12.5, color: C.faint, marginTop: 12 }}>
                Aturan proporsional muncul sebagai “Potongan Alpa (N hari)”
                (mengurangi dasar PPh 21), sedangkan denda nominal muncul
                sebagai “Denda Alpa (N hari)” (tidak mengurangi dasar PPh 21).
            </div>

            {open && (
                <LargeDialog
                    title={
                        editing
                            ? `Ubah Aturan Alpa ${bandLabel(editing)}`
                            : 'Tambah Aturan Denda Alpa'
                    }
                    description="Jumlah hari Alpa dihitung per periode payroll dari Absensi, mengikuti Jadwal Absensi karyawan."
                    submitLabel={editing ? 'Simpan Perubahan' : 'Tambah Aturan'}
                    submitIcon={editing ? 'save' : 'plus'}
                    processing={form.processing}
                    onClose={close}
                    onSubmit={submit}
                >
                    <div style={twoColumns}>
                        <div>
                            <label style={fieldLabelStyle}>
                                Alpa dari (hari)
                            </label>
                            <input
                                style={withError(
                                    inputStyle,
                                    !!form.errors.min_days,
                                )}
                                type="number"
                                min="1"
                                value={form.data.min_days}
                                onChange={(event) =>
                                    form.setData('min_days', event.target.value)
                                }
                                placeholder="1"
                                autoFocus
                            />
                            <FieldError message={form.errors.min_days} />
                        </div>
                        <div>
                            <label style={fieldLabelStyle}>Sampai (hari)</label>
                            <input
                                style={withError(
                                    inputStyle,
                                    !!form.errors.max_days,
                                )}
                                type="number"
                                min="1"
                                value={form.data.max_days}
                                onChange={(event) =>
                                    form.setData('max_days', event.target.value)
                                }
                                placeholder="Kosongkan = seterusnya"
                            />
                            <FieldError message={form.errors.max_days} />
                        </div>
                        <div>
                            <label style={fieldLabelStyle}>Cara hitung</label>
                            <select
                                style={inputStyle}
                                value={form.data.mode}
                                onChange={(event) =>
                                    form.setData(
                                        'mode',
                                        event.target.value as AbsenceFineMode,
                                    )
                                }
                            >
                                <option value="per_day">
                                    {ABSENCE_MODE_LABELS.per_day}
                                </option>
                                <option value="per_period">
                                    {ABSENCE_MODE_LABELS.per_period}
                                </option>
                                <option value="proportional">
                                    {ABSENCE_MODE_LABELS.proportional}
                                </option>
                            </select>
                        </div>
                        {isProportional ? (
                            <div>
                                <label style={fieldLabelStyle}>
                                    Rumus potongan
                                </label>
                                <div
                                    style={{
                                        ...inputStyle,
                                        background: '#F8FAFC',
                                        color: C.muted,
                                        display: 'flex',
                                        alignItems: 'center',
                                    }}
                                >
                                    Gaji Pokok ÷ Pembagi Hari × Hari Alpa
                                </div>
                                <div
                                    style={{
                                        fontSize: 12,
                                        color: C.faint,
                                        marginTop: 6,
                                    }}
                                >
                                    Pembagi hari mengikuti Jumlah Hari di Master
                                    Gaji, atau jumlah hari kerja (Senin–Jumat)
                                    di periode cut-off.
                                </div>
                            </div>
                        ) : (
                            <div>
                                <label style={fieldLabelStyle}>
                                    Nominal denda{' '}
                                    <span style={{ color: C.red }}>*</span>
                                </label>
                                <RupiahInput
                                    value={form.data.amount}
                                    onChange={(raw) =>
                                        form.setData('amount', raw)
                                    }
                                    placeholder="50.000"
                                    invalid={!!form.errors.amount}
                                />
                                <FieldError message={form.errors.amount} />
                                <div
                                    style={{
                                        fontSize: 12,
                                        color: C.faint,
                                        marginTop: 6,
                                    }}
                                >
                                    {amountHint}
                                </div>
                            </div>
                        )}
                    </div>

                    <div>
                        <label style={fieldLabelStyle}>Berlaku untuk</label>
                        <div
                            style={{
                                display: 'flex',
                                gap: 18,
                                marginBottom: 10,
                                fontSize: 13,
                                color: C.text,
                            }}
                        >
                            {(
                                [
                                    ['all', 'Semua karyawan'],
                                    ['selected', 'Karyawan tertentu'],
                                ] as const
                            ).map(([value, label]) => (
                                <label
                                    key={value}
                                    style={{
                                        display: 'flex',
                                        alignItems: 'center',
                                        gap: 7,
                                        cursor: 'pointer',
                                    }}
                                >
                                    <input
                                        type="radio"
                                        name="applies_to"
                                        checked={form.data.applies_to === value}
                                        onChange={() =>
                                            form.setData('applies_to', value)
                                        }
                                    />
                                    {label}
                                </label>
                            ))}
                        </div>
                        {form.data.applies_to === 'selected' && (
                            <>
                                <EmployeeChecklist
                                    employees={employees}
                                    selected={form.data.employee_ids}
                                    onChange={(ids) =>
                                        form.setData('employee_ids', ids)
                                    }
                                    invalid={!!form.errors.employee_ids}
                                />
                                <FieldError
                                    message={form.errors.employee_ids}
                                />
                            </>
                        )}
                    </div>

                    {!isProportional && (
                        <label
                            style={{
                                display: 'flex',
                                alignItems: 'flex-start',
                                gap: 8,
                                fontSize: 13,
                                color: C.text,
                                cursor: 'pointer',
                            }}
                        >
                            <input
                                type="checkbox"
                                style={{ marginTop: 3 }}
                                checked={form.data.replaces_proration}
                                onChange={(event) =>
                                    form.setData(
                                        'replaces_proration',
                                        event.target.checked,
                                    )
                                }
                            />
                            <span>
                                Hanya kenakan denda nominal (tanpa potongan
                                proporsional)
                                <span
                                    style={{
                                        display: 'block',
                                        fontSize: 12,
                                        color: C.muted,
                                    }}
                                >
                                    Bila tidak dicentang, selain denda nominal
                                    gaji pokok juga ikut dipotong proporsional
                                    per hari Alpa (Gaji Pokok ÷ Jumlah Hari).
                                </span>
                            </span>
                        </label>
                    )}

                    <label
                        style={{
                            display: 'flex',
                            alignItems: 'center',
                            gap: 8,
                            fontSize: 13,
                            color: C.text,
                            cursor: 'pointer',
                        }}
                    >
                        <input
                            type="checkbox"
                            checked={form.data.is_active}
                            onChange={(event) =>
                                form.setData('is_active', event.target.checked)
                            }
                        />
                        Aturan aktif
                    </label>
                </LargeDialog>
            )}
        </div>
    );
}
