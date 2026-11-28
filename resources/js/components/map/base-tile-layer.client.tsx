import { TileLayer } from 'react-leaflet';

/**
 * Map tiles for every Leaflet map: Google's road map, as the client asked.
 *
 * Served by Google's tile server, which needs no API key or billing but is
 * not an official Google API (its terms do not allow direct tile access), so
 * it can be throttled or blocked. To go back to OpenStreetMap, set the URL to
 * `https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png`, subdomains to
 * `['a', 'b', 'c']`, and allow that host in config/security.php.
 */
export const MAP_TILES = {
    url: 'https://{s}.google.com/vt?lyrs=m&x={x}&y={y}&z={z}',
    subdomains: ['mt0', 'mt1', 'mt2', 'mt3'],
    maxZoom: 20,
    attribution: '&copy; Google',
} as const;

/** The base layer every map draws its markers on. Belongs in <MapContainer>. */
export function BaseTileLayer() {
    return (
        <TileLayer
            url={MAP_TILES.url}
            subdomains={[...MAP_TILES.subdomains]}
            maxZoom={MAP_TILES.maxZoom}
            attribution={MAP_TILES.attribution}
        />
    );
}
