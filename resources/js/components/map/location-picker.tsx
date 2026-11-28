import { lazy, Suspense, useEffect, useState } from 'react';
import { mapProvider } from '@/lib/map-provider';

export interface LocationPickerProps {
    latitude: string;
    longitude: string;
    radiusMeter?: string;
    onChange: (coords: { latitude: string; longitude: string }) => void;
    height?: number;
}

// Both map engines touch browser globals, so the picker itself lives in a
// client-only chunk loaded after mount (keeps Inertia SSR safe). Which engine
// is used follows VITE_MAP_PROVIDER — see `lib/map-provider.ts`.
const LocationPickerClient = lazy(() =>
    mapProvider === 'google'
        ? import('./location-picker.google.client')
        : import('./location-picker.leaflet.client'),
);

/**
 * Interactive map for picking a work-location pin. Click the map or drag the
 * marker to set the coordinate; the radius circle previews the geofence.
 */
export function LocationPicker(props: LocationPickerProps) {
    const height = props.height ?? 280;
    const [mounted, setMounted] = useState(false);

    // eslint-disable-next-line react-hooks/set-state-in-effect
    useEffect(() => setMounted(true), []);

    const placeholder = (
        <div
            style={{
                height,
                borderRadius: 10,
                overflow: 'hidden',
                border: '1px solid #E2E8F0',
                display: 'flex',
                alignItems: 'center',
                justifyContent: 'center',
                background: '#F1F5F9',
                color: '#94A3B8',
                fontSize: 13,
            }}
        >
            Memuat peta…
        </div>
    );

    if (!mounted) {
        return placeholder;
    }

    return (
        <Suspense fallback={placeholder}>
            <LocationPickerClient {...props} />
        </Suspense>
    );
}

export default LocationPicker;
