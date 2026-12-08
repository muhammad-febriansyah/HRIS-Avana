/**
 * Shared types and entity configuration for the AvanaHR company setup
 * (perusahaan) module. These mirror the `CompanySetupController@index`
 * payload — a tabbed, multi-entity master CRUD (branches, departments,
 * positions, job levels, work locations, shifts).
 */

import type { NamedOption } from '../employees/types';

export type { FlashProps, PaginationMeta } from '../employees/types';

export type Cell = string | number | boolean | null;

/** A loosely-typed master row; columns/fields index by key. */
export interface EntityRecord {
    id: number;
    [key: string]: Cell | number[] | OfficeWifi[] | undefined;
}

/** An office WiFi network registered on a work location. */
export interface OfficeWifi {
    id: number;
    ssid: string;
    bssid: string | null;
    public_ip: string | null;
    status: string;
}

/** A public IP employees often clocked in from at a work location. */
export interface IpSuggestion {
    ip: string;
    punches: number;
    employees: number;
}

/** A WiFi network (SSID and/or router BSSID) employees' phones reported at a work location. */
export interface BssidSuggestion {
    bssid: string | null;
    ssid: string | null;
    employees: number;
    seen: number;
}

/** The admin's own network plus office IP/BSSID suggestions, per work location. */
export interface NetworkInfo {
    current_ip: string | null;
    ip_suggestions: Record<number, IpSuggestion[]>;
    bssid_suggestions: Record<number, BssidSuggestion[]>;
}

/** Relation option lists shared by the entity modals. */
export interface SetupOptions {
    departments: NamedOption[];
    branches: NamedOption[];
}

/** The tenant's editable company profile (identity + contact). */
export interface CompanyProfile {
    name: string;
    legal_name: string | null;
    npwp: string | null;
    email: string | null;
    phone: string | null;
    address: string | null;
    /** The wall clock the whole tenant reads times on (WIB / WITA / WIT). */
    timezone: string;
}

/** A selectable time zone for the tenant. */
export interface TimezoneOption {
    value: string;
    label: string;
}

/** Props for the company setup page (`index.tsx`). */
export interface PerusahaanProps {
    company: CompanyProfile;
    timezones: TimezoneOption[];
    branches: EntityRecord[];
    departments: EntityRecord[];
    positions: EntityRecord[];
    jobLevels: EntityRecord[];
    workLocations: EntityRecord[];
    shifts: EntityRecord[];
    options: SetupOptions;
    network: NetworkInfo;
}

/** A table column descriptor for an entity tab. */
export interface ColumnDef {
    header: string;
    key: string;
    kind?: 'status' | 'time';
    align?: 'left' | 'right';
}

/** A modal form field descriptor for an entity tab. */
export interface FieldDef {
    name: string;
    label: string;
    type: 'text' | 'number' | 'time' | 'textarea' | 'select' | 'map' | 'days';
    required?: boolean;
    span?: 'half' | 'full';
    default?: string;
    placeholder?: string;
    hint?: string;
    /** Static `{ value, label }` options for a plain select. */
    options?: { value: string; label: string }[];
    /** Pull `{ id, name }` options from `props.options` for a FK select. */
    optionsKey?: keyof SetupOptions;
}

/** Full configuration for one tab/entity. */
export interface TabDef {
    key: string;
    label: string;
    icon: string;
    emptyText: string;
    columns: ColumnDef[];
    fields: FieldDef[];
}

/** The three Indonesian wall clocks, mirroring App\Support\TenantTime. */
export const TIMEZONE_OPTIONS = [
    { value: 'Asia/Jakarta', label: 'WIB — Waktu Indonesia Barat (UTC+7)' },
    { value: 'Asia/Makassar', label: 'WITA — Waktu Indonesia Tengah (UTC+8)' },
    { value: 'Asia/Jayapura', label: 'WIT — Waktu Indonesia Timur (UTC+9)' },
];

export const STATUS_OPTIONS = [
    { value: 'active', label: 'Aktif' },
    { value: 'inactive', label: 'Nonaktif' },
];

export const TABS: TabDef[] = [
    {
        key: 'branches',
        label: 'Cabang',
        icon: 'building-2',
        emptyText: 'Belum ada cabang.',
        columns: [
            { header: 'Kode', key: 'code' },
            { header: 'Nama', key: 'name' },
            { header: 'Telepon', key: 'phone' },
            { header: 'Status', key: 'status', kind: 'status' },
        ],
        fields: [
            {
                name: 'code',
                label: 'Kode',
                type: 'text',
                required: true,
                span: 'half',
            },
            {
                name: 'name',
                label: 'Nama Cabang',
                type: 'text',
                required: true,
                span: 'half',
            },
            { name: 'phone', label: 'Telepon', type: 'text', span: 'half' },
            {
                name: 'timezone',
                label: 'Zona Waktu',
                type: 'select',
                default: '',
                options: [
                    { value: '', label: 'Ikut zona perusahaan' },
                    ...TIMEZONE_OPTIONS,
                ],
                span: 'half',
                hint: 'Isi hanya bila cabang ini berada di zona berbeda.',
            },
            {
                name: 'address',
                label: 'Alamat',
                type: 'textarea',
                span: 'full',
            },
            {
                name: 'status',
                label: 'Status',
                type: 'select',
                default: 'active',
                options: STATUS_OPTIONS,
                span: 'full',
            },
        ],
    },
    {
        key: 'departments',
        label: 'Departemen',
        icon: 'network',
        emptyText: 'Belum ada departemen.',
        columns: [
            { header: 'Kode', key: 'code' },
            { header: 'Nama', key: 'name' },
            { header: 'Status', key: 'status', kind: 'status' },
        ],
        fields: [
            {
                name: 'code',
                label: 'Kode',
                type: 'text',
                required: true,
                span: 'half',
            },
            {
                name: 'name',
                label: 'Nama Departemen',
                type: 'text',
                required: true,
                span: 'half',
            },
            {
                name: 'parent_id',
                label: 'Departemen Induk',
                type: 'select',
                optionsKey: 'departments',
                span: 'full',
            },
            {
                name: 'status',
                label: 'Status',
                type: 'select',
                default: 'active',
                options: STATUS_OPTIONS,
                span: 'full',
            },
        ],
    },
    {
        key: 'positions',
        label: 'Jabatan',
        icon: 'briefcase',
        emptyText: 'Belum ada jabatan.',
        columns: [
            { header: 'Kode', key: 'code' },
            { header: 'Nama', key: 'name' },
            { header: 'Departemen', key: 'department_name' },
            { header: 'Status', key: 'status', kind: 'status' },
        ],
        fields: [
            {
                name: 'code',
                label: 'Kode',
                type: 'text',
                required: true,
                span: 'half',
            },
            {
                name: 'name',
                label: 'Nama Jabatan',
                type: 'text',
                required: true,
                span: 'half',
            },
            {
                name: 'department_id',
                label: 'Departemen',
                type: 'select',
                optionsKey: 'departments',
                span: 'full',
            },
            {
                name: 'status',
                label: 'Status',
                type: 'select',
                default: 'active',
                options: STATUS_OPTIONS,
                span: 'full',
            },
        ],
    },
    {
        key: 'job-levels',
        label: 'Jenjang Jabatan',
        icon: 'layers',
        emptyText: 'Belum ada jenjang jabatan.',
        columns: [
            { header: 'Kode', key: 'code' },
            { header: 'Nama', key: 'name' },
            { header: 'Urutan', key: 'level_order' },
            { header: 'Status', key: 'status', kind: 'status' },
        ],
        fields: [
            {
                name: 'code',
                label: 'Kode',
                type: 'text',
                required: true,
                span: 'half',
            },
            {
                name: 'name',
                label: 'Nama Jenjang',
                type: 'text',
                required: true,
                span: 'half',
            },
            {
                name: 'level_order',
                label: 'Urutan',
                type: 'number',
                default: '0',
                span: 'half',
            },
            {
                name: 'status',
                label: 'Status',
                type: 'select',
                default: 'active',
                options: STATUS_OPTIONS,
                span: 'half',
            },
        ],
    },
    {
        key: 'work-locations',
        label: 'Lokasi Kerja',
        icon: 'map-pin',
        emptyText: 'Belum ada lokasi kerja.',
        columns: [
            { header: 'Kode', key: 'code' },
            { header: 'Nama', key: 'name' },
            { header: 'Cabang', key: 'branch_name' },
            { header: 'Radius (m)', key: 'radius_meter' },
            { header: 'Status', key: 'status', kind: 'status' },
        ],
        fields: [
            {
                name: 'name',
                label: 'Nama Lokasi',
                type: 'text',
                required: true,
                span: 'half',
            },
            { name: 'code', label: 'Kode', type: 'text', span: 'half' },
            {
                name: 'branch_id',
                label: 'Cabang',
                type: 'select',
                optionsKey: 'branches',
                span: 'full',
            },
            {
                name: 'map',
                label: 'Titik Lokasi (klik peta / seret pin)',
                type: 'map',
                span: 'full',
            },
            {
                name: 'latitude',
                label: 'Latitude',
                type: 'text',
                placeholder: '-6.2146',
                span: 'half',
            },
            {
                name: 'longitude',
                label: 'Longitude',
                type: 'text',
                placeholder: '106.8451',
                span: 'half',
            },
            {
                name: 'radius_meter',
                label: 'Radius (meter)',
                type: 'number',
                default: '100',
                span: 'half',
            },
            {
                name: 'status',
                label: 'Status',
                type: 'select',
                default: 'active',
                options: STATUS_OPTIONS,
                span: 'half',
            },
            {
                name: 'address',
                label: 'Alamat',
                type: 'textarea',
                span: 'full',
            },
        ],
    },
    {
        key: 'shifts',
        label: 'Shift',
        icon: 'clock',
        emptyText: 'Belum ada shift.',
        columns: [
            { header: 'Nama', key: 'name' },
            { header: 'Jam Masuk', key: 'start_time', kind: 'time' },
            { header: 'Jam Keluar', key: 'end_time', kind: 'time' },
            { header: 'Toleransi', key: 'late_tolerance_minutes' },
            { header: 'Status', key: 'status', kind: 'status' },
        ],
        fields: [
            {
                name: 'name',
                label: 'Nama Shift',
                type: 'text',
                required: true,
                span: 'half',
            },
            { name: 'code', label: 'Kode', type: 'text', span: 'half' },
            {
                name: 'start_time',
                label: 'Jam Masuk',
                type: 'time',
                span: 'half',
            },
            {
                name: 'end_time',
                label: 'Jam Keluar',
                type: 'time',
                span: 'half',
            },
            {
                name: 'late_tolerance_minutes',
                label: 'Toleransi (menit)',
                type: 'number',
                default: '0',
                span: 'half',
            },
            {
                name: 'status',
                label: 'Status',
                type: 'select',
                default: 'active',
                options: STATUS_OPTIONS,
                span: 'half',
            },
            {
                name: 'work_days',
                label: 'Hari Kerja',
                type: 'days',
                span: 'full',
                hint: 'Kosongkan bila shift ini berlaku setiap hari.',
            },
        ],
    },
];

/** Build the initial flat form payload for a tab, optionally from a record. */
export function buildInitialForm(
    tab: TabDef,
    record: EntityRecord | null,
): Record<string, string> {
    const data: Record<string, string> = {};

    for (const field of tab.fields) {
        // The map picker is a visual control over latitude/longitude, not its
        // own persisted field.
        if (field.type === 'map') {
            continue;
        }

        if (record) {
            const raw = record[field.name];
            let value = raw === null || raw === undefined ? '' : String(raw);

            if (field.type === 'time') {
                value = value.slice(0, 5);
            }

            // The day picker rides in the same flat string payload as every
            // other field, so an array of day numbers travels as "1,2,3".
            if (field.type === 'days') {
                value = Array.isArray(raw) ? raw.join(',') : '';
            }

            data[field.name] = value;
        } else {
            data[field.name] = field.default ?? '';
        }
    }

    return data;
}
