import { router, useForm } from '@inertiajs/react';
import type { CSSProperties, KeyboardEvent } from 'react';
import { useState } from 'react';
import WorkLocationWifiController from '@/actions/App/Http/Controllers/Avana/WorkLocationWifiController';
import { AIcon, C } from '@/lib/avana';
import {
    FieldError,
    fieldLabelStyle,
    inputStyle,
    selectStyle,
    StatusPill,
    withError,
} from './components';
import type { NetworkInfo, OfficeWifi } from './types';

interface WifiSectionProps {
    /** Null while the location is being created: WiFi needs a saved row. */
    workLocationId: number | null;
    wifis: OfficeWifi[];
    network: NetworkInfo;
}

interface WifiForm {
    ssid: string;
    bssid: string;
    public_ip: string;
    status: string;
}

const EMPTY_FORM: WifiForm = {
    ssid: '',
    bssid: '',
    public_ip: '',
    status: 'active',
};

const boxStyle: CSSProperties = {
    border: `1px solid ${C.border}`,
    borderRadius: 10,
    padding: '12px 14px',
};

const smallButton: CSSProperties = {
    height: 32,
    padding: '0 12px',
    borderRadius: 8,
    border: `1px solid ${C.border}`,
    background: '#fff',
    color: C.text,
    fontSize: 12.5,
    fontWeight: 600,
    cursor: 'pointer',
    display: 'inline-flex',
    alignItems: 'center',
    gap: 6,
    whiteSpace: 'nowrap',
};

const primaryButton: CSSProperties = {
    ...smallButton,
    border: `1px solid ${C.primary}`,
    background: C.primary,
    color: '#fff',
};

/**
 * Office WiFi networks for a work location, edited inside the location's
 * modal. The modal is itself a <form>, so nothing here is a form element:
 * buttons are type="button" and Enter is kept from submitting the location.
 */
export function WifiSection({
    workLocationId,
    wifis,
    network,
}: WifiSectionProps) {
    const [editingId, setEditingId] = useState<number | 'new' | null>(null);
    const [confirmDeleteId, setConfirmDeleteId] = useState<number | null>(null);
    const [addingKey, setAddingKey] = useState<string | null>(null);
    const form = useForm<WifiForm>(EMPTY_FORM);

    if (workLocationId === null) {
        return (
            <div style={{ ...boxStyle, fontSize: 12.5, color: C.muted }}>
                Simpan lokasi ini dulu, lalu buka <b>Ubah</b> untuk menambahkan
                WiFi kantor.
            </div>
        );
    }

    const registeredIps = wifis
        .map((wifi) => wifi.public_ip)
        .filter((ip): ip is string => !!ip);
    const currentIpRegistered =
        network.current_ip !== null &&
        registeredIps.includes(network.current_ip);
    const suggestions = (network.ip_suggestions[workLocationId] ?? []).filter(
        (suggestion) => suggestion.ip !== network.current_ip,
    );

    const bssidSuggestions = network.bssid_suggestions?.[workLocationId] ?? [];

    const openNew = (prefill: Partial<WifiForm> = {}) => {
        form.clearErrors();
        form.setData({ ...EMPTY_FORM, ...prefill });
        setEditingId('new');
    };

    const openEdit = (wifi: OfficeWifi) => {
        form.clearErrors();
        form.setData({
            ssid: wifi.ssid,
            bssid: wifi.bssid ?? '',
            public_ip: wifi.public_ip ?? '',
            status: wifi.status,
        });
        setEditingId(wifi.id);
    };

    const close = () => {
        setEditingId(null);
        form.reset();
        form.clearErrors();
    };

    const save = () => {
        const options = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: close,
        };

        if (editingId === 'new') {
            form.post(
                WorkLocationWifiController.store.url(workLocationId),
                options,
            );
        } else if (editingId !== null) {
            form.put(
                WorkLocationWifiController.update.url({
                    workLocation: workLocationId,
                    wifi: editingId,
                }),
                options,
            );
        }
    };

    const remove = (wifiId: number) => {
        router.delete(
            WorkLocationWifiController.destroy.url({
                workLocation: workLocationId,
                wifi: wifiId,
            }),
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setConfirmDeleteId(null),
            },
        );
    };

    const quickAddSuggestion = (
        key: string,
        ssid: string | null,
        bssid: string | null,
    ) => {
        if (!ssid) {
            openNew({ bssid: bssid ?? '' });
            return;
        }

        setAddingKey(key);
        router.post(
            WorkLocationWifiController.store.url(workLocationId),
            {
                ssid,
                bssid: bssid ?? '',
                public_ip: '',
                status: 'active',
            },
            {
                preserveScroll: true,
                preserveState: true,
                onFinish: () => setAddingKey(null),
            },
        );
    };

    // The surrounding modal is a <form>: Enter here must save the WiFi row,
    // not submit the whole work location.
    const onKeyDown = (event: KeyboardEvent<HTMLDivElement>) => {
        if (event.key === 'Enter') {
            event.preventDefault();
            save();
        }
    };

    return (
        <div style={{ display: 'flex', flexDirection: 'column', gap: 10 }}>
            <div style={{ fontSize: 12, color: C.faint, lineHeight: 1.5 }}>
                Dipakai bila Kebijakan Absensi memakai verifikasi WiFi. Absen
                cocok bila nama WiFi (SSID), BSSID router, atau IP publik kantor
                sesuai. IP publik dan BSSID bersifat opsional.
            </div>

            {bssidSuggestions.length > 0 && (
                <div
                    style={{
                        ...boxStyle,
                        background: 'rgba(37,71,249,.04)',
                        borderColor: 'rgba(37,71,249,.25)',
                    }}
                >
                    <div
                        style={{
                            fontSize: 12.5,
                            fontWeight: 600,
                            color: C.text,
                            marginBottom: 8,
                        }}
                    >
                        WiFi yang terbaca di HP karyawan di lokasi ini (30 hari)
                    </div>
                    <div
                        style={{
                            display: 'flex',
                            flexDirection: 'column',
                            gap: 6,
                        }}
                    >
                        {bssidSuggestions.map((suggestion) => {
                            const key =
                                suggestion.bssid ??
                                `ssid:${suggestion.ssid ?? ''}`;
                            const busy = addingKey === key;

                            return (
                                <div
                                    key={key}
                                    style={{
                                        display: 'flex',
                                        alignItems: 'center',
                                        justifyContent: 'space-between',
                                        gap: 10,
                                        fontSize: 12.5,
                                    }}
                                >
                                    <span>
                                        <b>{suggestion.ssid ?? 'Tanpa nama'}</b>
                                        {suggestion.bssid && (
                                            <>
                                                {' '}
                                                <span
                                                    style={{
                                                        fontFamily: 'monospace',
                                                        color: C.muted,
                                                    }}
                                                >
                                                    {suggestion.bssid}
                                                </span>
                                            </>
                                        )}
                                        <span style={{ color: C.muted }}>
                                            {' '}
                                            · {suggestion.employees} karyawan
                                        </span>
                                    </span>
                                    <button
                                        type="button"
                                        disabled={busy}
                                        style={{
                                            ...primaryButton,
                                            opacity: busy ? 0.7 : 1,
                                        }}
                                        onClick={() =>
                                            quickAddSuggestion(
                                                key,
                                                suggestion.ssid,
                                                suggestion.bssid,
                                            )
                                        }
                                    >
                                        <AIcon
                                            name="plus"
                                            size={14}
                                            color="#fff"
                                        />
                                        {busy ? 'Menyimpan…' : 'Tambahkan'}
                                    </button>
                                </div>
                            );
                        })}
                    </div>
                    <div
                        style={{ fontSize: 11.5, color: C.faint, marginTop: 8 }}
                    >
                        Dari absen di titik lokasi ini, termasuk yang ditolak
                        karena WiFi belum terdaftar. Pastikan namanya memang
                        WiFi kantor sebelum ditambahkan.
                    </div>
                </div>
            )}

            {network.current_ip && !currentIpRegistered && (
                <div
                    style={{
                        ...boxStyle,
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        gap: 12,
                        flexWrap: 'wrap',
                        background: 'rgba(37,71,249,.04)',
                        borderColor: 'rgba(37,71,249,.25)',
                    }}
                >
                    <div style={{ fontSize: 12.5, color: C.text }}>
                        <div
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: 6,
                            }}
                        >
                            <AIcon name="wifi" size={14} color={C.primary} />
                            Jaringan Anda saat ini:
                            <b style={{ fontFamily: 'monospace' }}>
                                {network.current_ip}
                            </b>
                        </div>
                        <div style={{ color: C.muted, marginTop: 3 }}>
                            Pastikan Anda sedang tersambung WiFi kantor ini,
                            bukan data seluler atau WiFi rumah.
                        </div>
                    </div>
                    <button
                        type="button"
                        style={primaryButton}
                        onClick={() =>
                            openNew({ public_ip: network.current_ip ?? '' })
                        }
                    >
                        <AIcon name="plus" size={14} color="#fff" />
                        Tambahkan sebagai IP kantor
                    </button>
                </div>
            )}

            {suggestions.length > 0 && (
                <div style={boxStyle}>
                    <div
                        style={{
                            fontSize: 12.5,
                            fontWeight: 600,
                            color: C.text,
                            marginBottom: 8,
                        }}
                    >
                        IP yang sering dipakai karyawan di lokasi ini (30 hari)
                    </div>
                    <div
                        style={{
                            display: 'flex',
                            flexDirection: 'column',
                            gap: 6,
                        }}
                    >
                        {suggestions.map((suggestion, index) => (
                            <div
                                key={suggestion.ip}
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    justifyContent: 'space-between',
                                    gap: 10,
                                    fontSize: 12.5,
                                }}
                            >
                                <span>
                                    <b style={{ fontFamily: 'monospace' }}>
                                        {suggestion.ip}
                                    </b>{' '}
                                    <span style={{ color: C.muted }}>
                                        · {suggestion.punches} absen ·{' '}
                                        {suggestion.employees} karyawan
                                        {index === 0 && ' · paling sering'}
                                    </span>
                                </span>
                                <button
                                    type="button"
                                    style={smallButton}
                                    onClick={() =>
                                        openNew({ public_ip: suggestion.ip })
                                    }
                                >
                                    Tambahkan
                                </button>
                            </div>
                        ))}
                    </div>
                    <div
                        style={{ fontSize: 11.5, color: C.faint, marginTop: 8 }}
                    >
                        Diambil dari absen yang lolos cek radius. IP yang
                        dipakai sedikit orang biasanya data seluler — jangan
                        ditambahkan.
                    </div>
                </div>
            )}

            {wifis.length === 0 && editingId === null && (
                <div style={{ fontSize: 12.5, color: C.muted }}>
                    Belum ada WiFi kantor untuk lokasi ini.
                </div>
            )}

            {wifis.map((wifi) =>
                editingId === wifi.id ? null : (
                    <div
                        key={wifi.id}
                        style={{
                            ...boxStyle,
                            display: 'flex',
                            alignItems: 'center',
                            justifyContent: 'space-between',
                            gap: 10,
                            flexWrap: 'wrap',
                        }}
                    >
                        <div style={{ fontSize: 12.5 }}>
                            <div
                                style={{
                                    display: 'flex',
                                    alignItems: 'center',
                                    gap: 8,
                                    fontWeight: 600,
                                    color: C.text,
                                }}
                            >
                                <AIcon name="wifi" size={14} color={C.muted} />
                                {wifi.ssid}
                                <StatusPill status={wifi.status} />
                            </div>
                            <div
                                style={{
                                    color: C.muted,
                                    marginTop: 3,
                                    fontFamily:
                                        wifi.public_ip || wifi.bssid
                                            ? 'monospace'
                                            : undefined,
                                }}
                            >
                                {[
                                    wifi.public_ip && `IP ${wifi.public_ip}`,
                                    wifi.bssid && `BSSID ${wifi.bssid}`,
                                ]
                                    .filter(Boolean)
                                    .join(' · ') ||
                                    'Cocok berdasarkan nama WiFi (SSID)'}
                            </div>
                        </div>
                        {confirmDeleteId === wifi.id ? (
                            <div style={{ display: 'flex', gap: 6 }}>
                                <button
                                    type="button"
                                    style={{
                                        ...smallButton,
                                        borderColor: C.red,
                                        background: C.red,
                                        color: '#fff',
                                    }}
                                    onClick={() => remove(wifi.id)}
                                >
                                    Ya, hapus
                                </button>
                                <button
                                    type="button"
                                    style={smallButton}
                                    onClick={() => setConfirmDeleteId(null)}
                                >
                                    Batal
                                </button>
                            </div>
                        ) : (
                            <div style={{ display: 'flex', gap: 6 }}>
                                <button
                                    type="button"
                                    style={smallButton}
                                    onClick={() => openEdit(wifi)}
                                >
                                    <AIcon name="pencil" size={13} />
                                    Ubah
                                </button>
                                <button
                                    type="button"
                                    style={{ ...smallButton, color: C.red }}
                                    onClick={() => setConfirmDeleteId(wifi.id)}
                                >
                                    <AIcon name="trash-2" size={13} />
                                    Hapus
                                </button>
                            </div>
                        )}
                    </div>
                ),
            )}

            {editingId !== null && (
                <div
                    onKeyDown={onKeyDown}
                    style={{
                        ...boxStyle,
                        display: 'grid',
                        gridTemplateColumns: '1fr 1fr',
                        gap: 12,
                        borderColor: C.primary,
                    }}
                >
                    <div style={{ gridColumn: 'span 2' }}>
                        <label style={fieldLabelStyle}>
                            Nama WiFi (SSID)
                            <span style={{ color: C.red }}> *</span>
                        </label>
                        <input
                            autoFocus
                            value={form.data.ssid}
                            placeholder="Contoh: Labedo-Office"
                            onChange={(event) =>
                                form.setData('ssid', event.target.value)
                            }
                            style={withError(inputStyle, !!form.errors.ssid)}
                        />
                        <FieldError message={form.errors.ssid} />
                    </div>
                    <div>
                        <label style={fieldLabelStyle}>
                            IP publik kantor (opsional)
                        </label>
                        <input
                            value={form.data.public_ip}
                            placeholder="Contoh: 103.47.10.20"
                            onChange={(event) =>
                                form.setData('public_ip', event.target.value)
                            }
                            style={withError(
                                inputStyle,
                                !!form.errors.public_ip,
                            )}
                        />
                        <FieldError message={form.errors.public_ip} />
                    </div>
                    <div>
                        <label style={fieldLabelStyle}>
                            BSSID router (opsional)
                        </label>
                        <input
                            value={form.data.bssid}
                            placeholder="Contoh: a4:2b:b0:12:34:56"
                            onChange={(event) =>
                                form.setData('bssid', event.target.value)
                            }
                            style={withError(inputStyle, !!form.errors.bssid)}
                        />
                        <FieldError message={form.errors.bssid} />
                    </div>
                    <div>
                        <label style={fieldLabelStyle}>Status</label>
                        <select
                            value={form.data.status}
                            onChange={(event) =>
                                form.setData('status', event.target.value)
                            }
                            style={selectStyle}
                        >
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                        </select>
                    </div>
                    <div
                        style={{
                            display: 'flex',
                            alignItems: 'flex-end',
                            justifyContent: 'flex-end',
                            gap: 8,
                        }}
                    >
                        <button
                            type="button"
                            style={smallButton}
                            onClick={close}
                        >
                            Batal
                        </button>
                        <button
                            type="button"
                            style={{
                                ...primaryButton,
                                opacity: form.processing ? 0.7 : 1,
                            }}
                            disabled={form.processing}
                            onClick={save}
                        >
                            <AIcon name="check" size={14} color="#fff" />
                            Simpan WiFi
                        </button>
                    </div>
                </div>
            )}

            {editingId === null && (
                <div>
                    <button
                        type="button"
                        style={smallButton}
                        onClick={() => openNew()}
                    >
                        <AIcon name="plus" size={14} />
                        Tambah WiFi manual
                    </button>
                </div>
            )}
        </div>
    );
}
