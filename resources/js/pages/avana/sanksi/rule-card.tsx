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
    FieldError,
    fieldLabelStyle,
    inputStyle,
    LargeDialog,
    twoColumns,
    withError,
} from './components';
import type { PenaltyRule } from './types';

/**
 * The tenant's own late-penalty table — "terlambat 10–30 menit: Rp20.000".
 * Every company writes these bands differently, so they are edited here rather
 * than hard-coded, and "Buat dari Absensi" applies whatever is listed.
 */
export function RuleCard({
    rules,
    gaps,
}: {
    rules: PenaltyRule[];
    gaps: { from: number; to: number }[];
}) {
    const [editing, setEditing] = useState<PenaltyRule | null>(null);
    const [open, setOpen] = useState(false);

    const form = useForm({
        id: '' as string | number,
        min_minutes: '',
        max_minutes: '',
        penalty_type: 'deduction',
        amount: '',
        is_active: true,
    });

    const startNew = () => {
        setEditing(null);
        form.setData({
            id: '',
            min_minutes: '',
            max_minutes: '',
            penalty_type: 'deduction',
            amount: '',
            is_active: true,
        });
        form.clearErrors();
        setOpen(true);
    };

    const close = () => {
        setOpen(false);
        setEditing(null);
        form.clearErrors();
    };

    const startEdit = (rule: PenaltyRule) => {
        setEditing(rule);
        form.setData({
            id: rule.id,
            min_minutes: String(rule.min_minutes),
            max_minutes:
                rule.max_minutes === null ? '' : String(rule.max_minutes),
            penalty_type: rule.penalty_type,
            amount: String(rule.amount),
            is_active: rule.is_active,
        });
        form.clearErrors();
        setOpen(true);
    };

    const submit = () => {
        form.transform((data) => ({
            id: data.id === '' ? null : Number(data.id),
            min_minutes: Number(data.min_minutes || 0),
            // Blank = the open-ended last tier.
            max_minutes:
                data.max_minutes === '' ? null : Number(data.max_minutes),
            penalty_type: data.penalty_type,
            amount: Number(data.amount || 0),
            is_active: data.is_active,
        }));
        form.post(AttendancePenaltyController.storeRule().url, {
            preserveScroll: true,
            onSuccess: close,
            onError: () => toast.error('Periksa isian aturan denda'),
        });
    };

    const remove = (rule: PenaltyRule) =>
        router.delete(AttendancePenaltyController.destroyRule(rule.id).url, {
            preserveScroll: true,
        });

    const band = (rule: PenaltyRule) =>
        rule.max_minutes === null
            ? `${rule.min_minutes + 1} menit ke atas`
            : // Shown inclusive, as it is applied: "lebih dari 10 sampai 30" is 11–30.
              `${rule.min_minutes + 1}–${rule.max_minutes} menit`;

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
                        Aturan Denda Keterlambatan
                    </div>
                    <div
                        style={{
                            fontSize: 12.5,
                            color: C.muted,
                            marginTop: 3,
                            maxWidth: 640,
                        }}
                    >
                        Dipakai tombol “Buat dari Absensi”. Menit dihitung dari
                        jam masuk shift; toleransi diatur per shift di
                        Pengaturan Perusahaan. Rentang dibaca sebagai “lebih
                        dari menit awal sampai dengan menit akhir”.
                    </div>
                </div>
                <button type="button" style={btnP} onClick={startNew}>
                    <AIcon name="plus" size={15} color="#fff" />
                    Tambah Aturan
                </button>
            </div>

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
                    Ada menit yang tidak kena denda:{' '}
                    {gaps
                        .map((gap) =>
                            gap.from === gap.to
                                ? `telat ${gap.from} menit`
                                : `telat ${gap.from}–${gap.to} menit`,
                        )
                        .join(', ')}
                    . Isi “Terlambat lebih dari” pada aturan berikutnya sama
                    dengan menit akhir aturan sebelumnya.
                </div>
            )}

            <div style={{ overflowX: 'auto' }}>
                <table style={{ width: '100%', borderCollapse: 'collapse' }}>
                    <thead>
                        <tr>
                            <th style={thCell}>Rentang Terlambat</th>
                            <th style={thCell}>Jenis</th>
                            <th style={{ ...thCell, textAlign: 'right' }}>
                                Nominal
                            </th>
                            <th style={thCell}>Status</th>
                            <th style={thCell} />
                        </tr>
                    </thead>
                    <tbody>
                        {rules.length === 0 && (
                            <tr>
                                <td
                                    colSpan={5}
                                    style={{
                                        padding: '22px 12px',
                                        textAlign: 'center',
                                        color: C.faint,
                                        fontSize: 13,
                                    }}
                                >
                                    Belum ada aturan. Klik “Tambah Aturan”, mis.
                                    10–30 menit Rp20.000.
                                </td>
                            </tr>
                        )}
                        {rules.map((rule) => (
                            <tr key={rule.id}>
                                <td
                                    style={{
                                        padding: '10px 12px',
                                        fontSize: 13.5,
                                        color: C.navy,
                                        fontWeight: 600,
                                        borderTop: `1px solid ${C.line}`,
                                    }}
                                >
                                    {band(rule)}
                                </td>
                                <td
                                    style={{
                                        padding: '10px 12px',
                                        fontSize: 13,
                                        color: C.muted,
                                        borderTop: `1px solid ${C.line}`,
                                    }}
                                >
                                    {rule.penalty_type === 'deduction'
                                        ? 'Potong gaji'
                                        : 'Peringatan'}
                                </td>
                                <td
                                    style={{
                                        padding: '10px 12px',
                                        fontSize: 13.5,
                                        color: C.text,
                                        textAlign: 'right',
                                        borderTop: `1px solid ${C.line}`,
                                    }}
                                >
                                    {rule.penalty_type === 'deduction'
                                        ? rp(rule.amount)
                                        : '—'}
                                </td>
                                <td
                                    style={{
                                        padding: '10px 12px',
                                        fontSize: 13,
                                        color: rule.is_active
                                            ? C.green
                                            : C.faint,
                                        borderTop: `1px solid ${C.line}`,
                                    }}
                                >
                                    {rule.is_active ? 'Aktif' : 'Nonaktif'}
                                </td>
                                <td
                                    style={{
                                        padding: '10px 12px',
                                        borderTop: `1px solid ${C.line}`,
                                        whiteSpace: 'nowrap',
                                    }}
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
                Denda bertipe “potong gaji” otomatis masuk potongan payroll pada
                periode yang memuat tanggalnya.
            </div>

            {open && (
                <LargeDialog
                    title={
                        editing
                            ? `Ubah Aturan ${band(editing)}`
                            : 'Tambah Aturan Denda Keterlambatan'
                    }
                    description="Rentang dibaca “lebih dari menit awal sampai dengan menit akhir”: 10–30 berarti menit ke-11 sampai ke-30."
                    submitLabel={editing ? 'Simpan Perubahan' : 'Tambah Aturan'}
                    submitIcon={editing ? 'save' : 'plus'}
                    processing={form.processing}
                    onClose={close}
                    onSubmit={submit}
                >
                    <div style={twoColumns}>
                        <div>
                            <label style={fieldLabelStyle}>
                                Terlambat lebih dari (menit)
                            </label>
                            <input
                                style={withError(
                                    inputStyle,
                                    !!form.errors.min_minutes,
                                )}
                                type="number"
                                min="0"
                                value={form.data.min_minutes}
                                onChange={(event) =>
                                    form.setData(
                                        'min_minutes',
                                        event.target.value,
                                    )
                                }
                                placeholder="10"
                                autoFocus
                            />
                            <FieldError message={form.errors.min_minutes} />
                        </div>
                        <div>
                            <label style={fieldLabelStyle}>
                                Sampai (menit)
                            </label>
                            <input
                                style={withError(
                                    inputStyle,
                                    !!form.errors.max_minutes,
                                )}
                                type="number"
                                min="1"
                                value={form.data.max_minutes}
                                onChange={(event) =>
                                    form.setData(
                                        'max_minutes',
                                        event.target.value,
                                    )
                                }
                                placeholder="30 — kosongkan = seterusnya"
                            />
                            <FieldError message={form.errors.max_minutes} />
                        </div>
                        <div>
                            <label style={fieldLabelStyle}>Jenis</label>
                            <select
                                style={inputStyle}
                                value={form.data.penalty_type}
                                onChange={(event) =>
                                    form.setData(
                                        'penalty_type',
                                        event.target.value,
                                    )
                                }
                            >
                                <option value="deduction">Potong gaji</option>
                                <option value="warning">Peringatan saja</option>
                            </select>
                        </div>
                        <div>
                            <label style={fieldLabelStyle}>Nominal (Rp)</label>
                            <RupiahInput
                                disabled={
                                    form.data.penalty_type !== 'deduction'
                                }
                                value={form.data.amount}
                                onChange={(raw) => form.setData('amount', raw)}
                                placeholder="20.000"
                                invalid={!!form.errors.amount}
                            />
                            <FieldError message={form.errors.amount} />
                        </div>
                    </div>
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
