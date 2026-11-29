import { useForm } from '@inertiajs/react';
import { useState } from 'react';
import type { CSSProperties } from 'react';
import RosterController from '@/actions/App/Http/Controllers/Avana/RosterController';
import { DatePicker } from '@/components/avana/date-picker';
import { FileDropzone } from '@/components/avana/file-dropzone';
import { AIcon, C } from '@/lib/avana';
import { ModalShell } from '../sop/components';
import { toIso } from './types';

/** Mirrors RosterImport::MAX_DAYS. */
const MAX_DAYS = 62;

const DEFAULT_DAYS = 28;

const stepTitleStyle: CSSProperties = {
    fontSize: 13,
    fontWeight: 600,
    color: C.navy,
    marginBottom: 8,
};

function addDays(iso: string, days: number): string {
    const date = new Date(`${iso}T00:00:00`);
    date.setDate(date.getDate() + days);

    return toIso(date);
}

/** Inclusive day count, rounded so a clock change never loses a day. */
function daysBetween(start: string, end: string): number {
    const from = new Date(`${start}T00:00:00`).getTime();
    const until = new Date(`${end}T00:00:00`).getTime();

    return Math.round((until - from) / 86_400_000) + 1;
}

/** Fill the roster from a spreadsheet: take the template, then send it back. */
export function RosterImportModal({
    weekStart,
    onClose,
}: {
    weekStart: string;
    onClose: () => void;
}) {
    const form = useForm<{ file: File | null }>({ file: null });
    const [startDate, setStartDate] = useState(weekStart);
    const [endDate, setEndDate] = useState(
        addDays(weekStart, DEFAULT_DAYS - 1),
    );

    const days = daysBetween(startDate, endDate);
    const rangeError =
        days < 1
            ? 'Tanggal selesai tidak boleh sebelum tanggal mulai.'
            : days > MAX_DAYS
              ? `Rentang maksimal ${MAX_DAYS} hari.`
              : null;

    const submit = () => {
        if (form.data.file === null) {
            form.setError('file', 'Pilih berkas jadwal dulu.');

            return;
        }

        form.post(RosterController.import().url, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: onClose,
        });
    };

    return (
        <ModalShell
            title="Upload Jadwal Absensi"
            subtitle="Isi jadwal banyak karyawan sekaligus lewat Excel."
            width={660}
            onClose={onClose}
            onSubmit={submit}
            processing={form.processing}
            submitLabel="Upload"
        >
            <div>
                <div style={stepTitleStyle}>1. Unduh template</div>
                <div
                    style={{
                        display: 'flex',
                        flexWrap: 'wrap',
                        alignItems: 'center',
                        gap: 8,
                    }}
                >
                    <DatePicker value={startDate} onChange={setStartDate} />
                    <span style={{ fontSize: 12.5, color: C.muted }}>
                        sampai
                    </span>
                    <DatePicker value={endDate} onChange={setEndDate} />
                    {rangeError === null && (
                        <a
                            href={
                                RosterController.template({
                                    query: {
                                        start_date: startDate,
                                        end_date: endDate,
                                    },
                                }).url
                            }
                            style={{
                                display: 'inline-flex',
                                alignItems: 'center',
                                gap: 6,
                                padding: '8px 14px',
                                borderRadius: 9,
                                border: `1px solid ${C.border}`,
                                background: '#fff',
                                color: C.navy,
                                fontSize: 12.5,
                                fontWeight: 600,
                                textDecoration: 'none',
                            }}
                        >
                            <AIcon
                                name="download"
                                size={14}
                                color={C.primary}
                            />
                            Unduh Template
                        </a>
                    )}
                </div>
                {rangeError !== null && (
                    <div
                        role="alert"
                        style={{ marginTop: 8, fontSize: 12.5, color: C.red }}
                    >
                        {rangeError}
                    </div>
                )}
                <div
                    style={{
                        marginTop: 8,
                        fontSize: 12.5,
                        lineHeight: 1.6,
                        color: C.muted,
                    }}
                >
                    Template sudah berisi jadwal saat ini. Isi tiap tanggal
                    dengan kode shift, atau <b>OFF</b> untuk libur. Sel kosong
                    tidak mengubah jadwal.
                </div>
            </div>

            <div>
                <div style={stepTitleStyle}>2. Upload berkas yang diisi</div>
                <FileDropzone
                    value={form.data.file}
                    onChange={(file) => {
                        form.clearErrors();
                        form.setData('file', file);
                    }}
                    accept=".xlsx,.xls,.csv"
                    hint="Excel atau CSV, maksimal 4 MB"
                    name="file"
                    hasError={form.errors.file !== undefined}
                    disabled={form.processing}
                />
                {form.errors.file !== undefined && (
                    <div
                        role="alert"
                        style={{
                            marginTop: 8,
                            fontSize: 12.5,
                            lineHeight: 1.6,
                            color: C.red,
                            whiteSpace: 'pre-line',
                        }}
                    >
                        {form.errors.file}
                        {'\n'}Belum ada jadwal yang disimpan.
                    </div>
                )}
            </div>
        </ModalShell>
    );
}
