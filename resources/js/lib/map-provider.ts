export type MapProvider = 'leaflet' | 'google';

/**
 * Decide which map engine renders every map screen.
 *
 * Leaflet (OpenStreetMap tiles) is the default because it needs no API key or
 * billing. Google Maps is used only when explicitly requested with
 * `VITE_MAP_PROVIDER=google` and a Maps API key is configured, so a missing
 * key never leaves users staring at a broken map.
 */
export function resolveMapProvider(
    requested: string | undefined,
    googleMapsApiKey: string | undefined,
): MapProvider {
    const wantsGoogle = requested?.trim().toLowerCase() === 'google';

    return wantsGoogle && googleMapsApiKey?.trim() ? 'google' : 'leaflet';
}

export const mapProvider: MapProvider = resolveMapProvider(
    import.meta.env.VITE_MAP_PROVIDER,
    import.meta.env.VITE_GOOGLE_MAPS_API_KEY,
);
