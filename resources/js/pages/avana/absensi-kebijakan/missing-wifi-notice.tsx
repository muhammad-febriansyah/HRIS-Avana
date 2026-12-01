import { Link } from '@inertiajs/react';
import CompanySetupController from '@/actions/App/Http/Controllers/Avana/CompanySetupController';
import { AIcon, C, hexA } from '@/lib/avana';

/** Names spelled out before the rest is only counted. */
const MAX_NAMES = 5;

/**
 * Work locations that ask for office WiFi but have none registered. The
 * employee is only told they are not on the office WiFi, so HR reads it here.
 */
export function MissingWifiNotice({
    locations,
    radiusCounts,
}: {
    locations: string[];
    /** The chosen mode also accepts the GPS radius on its own. */
    radiusCounts: boolean;
}) {
    const color = radiusCounts ? C.amber : C.red;
    const hidden = locations.length - MAX_NAMES;

    return (
        <div
            role="alert"
            style={{
                display: 'flex',
                gap: 10,
                marginTop: 10,
                padding: '11px 14px',
                borderRadius: 10,
                border: `1px solid ${hexA(color, 0.3)}`,
                background: hexA(color, 0.07),
                fontSize: 12.5,
                lineHeight: 1.6,
                color: C.text,
            }}
        >
            <AIcon name="circle-alert" size={16} color={color} />
            <div>
                <b>WiFi kantor belum terdaftar:</b>{' '}
                {locations.slice(0, MAX_NAMES).join(', ')}
                {hidden > 0 && ` dan ${hidden} lokasi lain`}.{' '}
                {radiusCounts
                    ? 'Di lokasi ini karyawan hanya bisa absen lewat radius GPS.'
                    : 'Karyawan tidak bisa absen di lokasi ini sampai WiFi-nya didaftarkan.'}{' '}
                <Link
                    href={CompanySetupController.index().url}
                    style={{ color: C.primary, fontWeight: 600 }}
                >
                    Daftarkan WiFi
                </Link>
            </div>
        </div>
    );
}
