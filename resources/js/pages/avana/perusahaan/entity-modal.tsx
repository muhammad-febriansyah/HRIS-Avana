import { useForm } from '@inertiajs/react';
import type { FormEvent } from 'react';
import { LocationPicker } from '@/components/map/location-picker';
import { AIcon, btnOut, btnSave, C } from '@/lib/avana';
import {
    FieldError,
    fieldLabelStyle,
    inputStyle,
    selectStyle,
    textareaStyle,
    withError,
} from './components';
import { buildInitialForm } from './types';
import type {
    EntityRecord,
    NetworkInfo,
    OfficeWifi,
    SetupOptions,
    TabDef,
} from './types';
import { WifiSection } from './wifi-section';

interface EntityModalProps {
    tab: TabDef;
    options: SetupOptions;
    record: EntityRecord | null;
    onClose: () => void;
    /** Live WiFi list of the work location being edited (from page props). */
    wifis?: OfficeWifi[];
    network?: NetworkInfo;
}

/** Carbon day numbers, Sunday first, as the roster reads them. */
const DAYS = [
    { value: 0, label: 'Minggu' },
    { value: 1, label: 'Senin' },
    { value: 2, label: 'Selasa' },
    { value: 3, label: 'Rabu' },
    { value: 4, label: 'Kamis' },
    { value: 5, label: 'Jumat' },
    { value: 6, label: 'Sabtu' },
];

/**
 * Which days of the week a shift runs on. Nothing selected means every day,
 * which is what the roster does with a shift that names no days.
 */
function DayPicker({
    value,
    onChange,
}: {
    value: string;
    onChange: (next: string) => void;
}) {
    const selected = value
        .split(',')
        .filter(Boolean)
        .map((day) => Number(day));

    const toggle = (day: number) => {
        const next = selected.includes(day)
            ? selected.filter((d) => d !== day)
            : [...selected, day].sort((a, b) => a - b);

        onChange(next.join(','));
    };

    return (
        <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap' }}>
            {DAYS.map((day) => {
                const on = selected.includes(day.value);

                return (
                    <button
                        key={day.value}
                        type="button"
                        onClick={() => toggle(day.value)}
                        style={{
                            height: 36,
                            // Wide enough for the day's real name — "Sen" reads
                            // as a guess, and this is set once per shift, not
                            // often enough to be worth abbreviating.
                            minWidth: 74,
                            padding: '0 12px',
                            borderRadius: 8,
                            cursor: 'pointer',
                            fontSize: 12.5,
                            fontWeight: 600,
                            color: on ? '#fff' : C.muted,
                            background: on ? C.primary : '#fff',
                            border: `1px solid ${on ? C.primary : C.border}`,
                        }}
                    >
                        {day.label}
                    </button>
                );
            })}
        </div>
    );
}

/** Inline create/edit form for the active tab. */
export function EntityModal({
    tab,
    options,
    record,
    onClose,
    wifis = [],
    network,
}: EntityModalProps) {
    const form = useForm<Record<string, string>>(buildInitialForm(tab, record));

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();

        const callbacks = { preserveScroll: true, onSuccess: () => onClose() };

        if (record) {
            form.put(`/avana/perusahaan/${tab.key}/${record.id}`, callbacks);
        } else {
            form.post(`/avana/perusahaan/${tab.key}`, callbacks);
        }
    };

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
                onClick={onClose}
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
                    maxWidth: 680,
                    maxHeight: '90vh',
                    overflowY: 'auto',
                    background: '#fff',
                    borderRadius: 14,
                    boxShadow: '0 20px 50px rgba(15,23,42,.25)',
                    animation: 'toastIn .2s ease',
                }}
            >
                <div
                    style={{
                        padding: '18px 22px',
                        borderBottom: `1px solid ${C.line}`,
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                    }}
                >
                    <div
                        style={{ fontSize: 16, fontWeight: 600, color: C.navy }}
                    >
                        {record ? `Ubah ${tab.label}` : `Tambah ${tab.label}`}
                    </div>
                    <button
                        onClick={onClose}
                        aria-label="Tutup"
                        style={{
                            width: 32,
                            height: 32,
                            border: `1px solid ${C.border}`,
                            background: C.surface,
                            borderRadius: 8,
                            cursor: 'pointer',
                            color: C.muted,
                            display: 'inline-flex',
                            alignItems: 'center',
                            justifyContent: 'center',
                        }}
                    >
                        <AIcon name="x" size={18} />
                    </button>
                </div>

                <form onSubmit={submit} style={{ padding: '20px 22px' }}>
                    <div
                        style={{
                            display: 'grid',
                            gridTemplateColumns: '1fr 1fr',
                            gap: 16,
                        }}
                    >
                        {tab.fields.map((field) => {
                            const hasError = !!form.errors[field.name];
                            const value = form.data[field.name] ?? '';
                            const onChange = (v: string) =>
                                form.setData(field.name, v);

                            return (
                                <div
                                    key={field.name}
                                    style={{
                                        gridColumn:
                                            field.span === 'half'
                                                ? 'span 1'
                                                : 'span 2',
                                    }}
                                >
                                    <label style={fieldLabelStyle}>
                                        {field.label}
                                        {field.required && (
                                            <span style={{ color: C.red }}>
                                                {' '}
                                                *
                                            </span>
                                        )}
                                    </label>

                                    {field.type === 'map' ? (
                                        <LocationPicker
                                            latitude={form.data.latitude ?? ''}
                                            longitude={
                                                form.data.longitude ?? ''
                                            }
                                            radiusMeter={
                                                form.data.radius_meter ?? ''
                                            }
                                            onChange={(coords) => {
                                                form.setData(
                                                    'latitude',
                                                    coords.latitude,
                                                );
                                                form.setData(
                                                    'longitude',
                                                    coords.longitude,
                                                );
                                            }}
                                        />
                                    ) : field.type === 'select' ? (
                                        <select
                                            value={value}
                                            onChange={(event) =>
                                                onChange(event.target.value)
                                            }
                                            style={withError(
                                                selectStyle,
                                                hasError,
                                            )}
                                        >
                                            {!field.options && (
                                                <option value="">
                                                    Pilih{' '}
                                                    {field.label.toLowerCase()}
                                                </option>
                                            )}
                                            {field.optionsKey &&
                                                options[field.optionsKey].map(
                                                    (option) => (
                                                        <option
                                                            key={option.id}
                                                            value={String(
                                                                option.id,
                                                            )}
                                                        >
                                                            {option.name}
                                                        </option>
                                                    ),
                                                )}
                                            {field.options?.map((option) => (
                                                <option
                                                    key={option.value}
                                                    value={option.value}
                                                >
                                                    {option.label}
                                                </option>
                                            ))}
                                        </select>
                                    ) : field.type === 'days' ? (
                                        <DayPicker
                                            value={value}
                                            onChange={onChange}
                                        />
                                    ) : field.type === 'textarea' ? (
                                        <textarea
                                            value={value}
                                            placeholder={
                                                field.placeholder ??
                                                `Masukkan ${field.label.toLowerCase()}`
                                            }
                                            onChange={(event) =>
                                                onChange(event.target.value)
                                            }
                                            style={withError(
                                                textareaStyle,
                                                hasError,
                                            )}
                                        />
                                    ) : (
                                        <input
                                            type={
                                                field.type === 'number'
                                                    ? 'number'
                                                    : field.type === 'time'
                                                      ? 'time'
                                                      : 'text'
                                            }
                                            value={value}
                                            placeholder={
                                                field.placeholder ??
                                                (field.type === 'time'
                                                    ? undefined
                                                    : `Masukkan ${field.label.toLowerCase()}`)
                                            }
                                            onChange={(event) =>
                                                onChange(event.target.value)
                                            }
                                            style={withError(
                                                inputStyle,
                                                hasError,
                                            )}
                                        />
                                    )}

                                    {field.hint && (
                                        <div
                                            style={{
                                                fontSize: 11.5,
                                                color: C.faint,
                                                marginTop: 5,
                                            }}
                                        >
                                            {field.hint}
                                        </div>
                                    )}

                                    <FieldError
                                        message={form.errors[field.name]}
                                    />
                                </div>
                            );
                        })}
                    </div>

                    {tab.key === 'work-locations' && network && (
                        <div style={{ marginTop: 20 }}>
                            <label style={fieldLabelStyle}>WiFi Kantor</label>
                            <WifiSection
                                workLocationId={record?.id ?? null}
                                wifis={wifis}
                                network={network}
                            />
                        </div>
                    )}

                    <div style={{ display: 'flex', gap: 10, marginTop: 22 }}>
                        <button
                            type="button"
                            onClick={onClose}
                            style={{
                                ...btnOut,
                                flex: 1,
                                justifyContent: 'center',
                            }}
                        >
                            <AIcon name="x" size={16} />
                            Batal
                        </button>
                        <button
                            type="submit"
                            disabled={form.processing}
                            style={{
                                ...btnSave,
                                flex: 1,
                                justifyContent: 'center',
                                opacity: form.processing ? 0.7 : 1,
                                cursor: form.processing
                                    ? 'not-allowed'
                                    : 'pointer',
                            }}
                        >
                            <AIcon name="check" size={16} color="#fff" />
                            Simpan
                        </button>
                    </div>
                </form>
            </div>
        </div>
    );
}
