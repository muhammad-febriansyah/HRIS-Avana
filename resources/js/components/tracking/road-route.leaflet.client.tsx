import L from 'leaflet';
import markerIcon2x from 'leaflet/dist/images/marker-icon-2x.png';
import markerIcon from 'leaflet/dist/images/marker-icon.png';
import markerShadow from 'leaflet/dist/images/marker-shadow.png';
import 'leaflet-routing-machine';
import { useEffect, useRef } from 'react';
import { useMap } from 'react-leaflet';

// Vite doesn't resolve Leaflet's default marker images relative to the page
// URL — leaflet-routing-machine's default waypoint pins rely on
// L.Icon.Default, so point it at the bundled assets once.
delete (L.Icon.Default.prototype as { _getIconUrl?: unknown })._getIconUrl;
L.Icon.Default.mergeOptions({
    iconRetinaUrl: markerIcon2x,
    iconUrl: markerIcon,
    shadowUrl: markerShadow,
});

export interface RoadRouteSummary {
    distanceMeters: number;
    durationSeconds: number;
}

interface RoadRouteProps {
    /** [latitude, longitude] pairs, already sampled down to a manageable waypoint count. */
    waypoints: [number, number][];
    color?: string;
    /** Label for the first waypoint's marker. */
    startLabel?: string;
    /** Label for the last waypoint's marker — the point this route is really about. */
    endLabel?: string;
    /** Set false when the caller already renders its own "current position"
     * marker on top of this route (e.g. the live map's employee dot) — avoids
     * stacking two markers on the same spot. */
    showEndpoints?: boolean;
    onSummary?: (summary: RoadRouteSummary) => void;
    onError?: () => void;
}

function endpointIcon(size: number, color: string): L.DivIcon {
    return L.divIcon({
        className: '',
        html: `<div style="width:${size}px;height:${size}px;border-radius:9999px;background:${color};border:3px solid #fff;box-shadow:0 1px 6px rgba(15,23,42,.45)"></div>`,
        iconSize: [size, size],
        iconAnchor: [size / 2, size / 2],
    });
}

/**
 * Draws a road-snapped route line through the given waypoints using a public
 * OSRM router via leaflet-routing-machine.
 *
 * Only the first and last waypoints get a marker — the first is a small,
 * muted dot ("Mulai"); the last is a bigger dot in the route's own colour
 * ("Terkini"/"Selesai"), so it reads as the point that actually matters at a
 * glance instead of blending into a row of identical pins. Points in between
 * still show up in the turn-by-turn panel, just without cluttering the map.
 *
 * NOTE: `routing.openstreetmap.de` is a community-run free OSRM demo (foot
 * profile — closer to how employees actually move than car routing, and it
 * avoids the one-way-street detour loops car routing forces on closely spaced
 * waypoints). Same caveat as OSRM's own demo server: no uptime/rate-limit
 * guarantees, not for production. Swap `serviceUrl` for a self-hosted OSRM
 * instance before relying on this in production.
 */
export function RoadRoute({
    waypoints,
    color = '#2563EB',
    startLabel = 'Mulai',
    endLabel = 'Terkini',
    showEndpoints = true,
    onSummary,
    onError,
}: RoadRouteProps) {
    const map = useMap();
    const onSummaryRef = useRef(onSummary);
    const onErrorRef = useRef(onError);

    useEffect(() => {
        onSummaryRef.current = onSummary;
        onErrorRef.current = onError;
    });

    const waypointsKey = JSON.stringify(waypoints);

    useEffect(() => {
        if (waypoints.length < 2) {
            return;
        }

        const latLngs = waypoints.map(([lat, lng]) => L.latLng(lat, lng));
        // Only the router's `language` is set to 'id' below — the per-step
        // turn-by-turn text comes from osrm-text-instructions, which does
        // ship an 'id' locale. leaflet-routing-machine's OWN localization
        // module (its few UI chrome strings) has no 'id' entry and throws
        // "No localization for language" if asked for one, so that one stays
        // unset/English — it's not user-facing here anyway (no plan/geocoder
        // UI is shown, just the route line + itinerary panel).
        const control = L.Routing.control({
            waypoints: latLngs,
            router: L.Routing.osrmv1({
                serviceUrl:
                    'https://routing.openstreetmap.de/routed-foot/route/v1',
                profile: 'foot',
                language: 'id',
            }),
            plan: L.Routing.plan(latLngs, {
                draggableWaypoints: false,
                addWaypoints: false,
                createMarker: (index, waypoint, total) => {
                    if (!showEndpoints) {
                        return false;
                    }

                    const isStart = index === 0;
                    const isEnd = index === total - 1;

                    if (!isStart && !isEnd) {
                        return false;
                    }

                    const marker = L.marker(waypoint.latLng, {
                        icon: endpointIcon(
                            isEnd ? 24 : 14,
                            isEnd ? color : '#94A3B8',
                        ),
                    });
                    marker.bindTooltip(isEnd ? endLabel : startLabel, {
                        direction: 'top',
                        offset: [0, isEnd ? -14 : -8],
                    });

                    return marker;
                },
            }),
            show: true,
            collapsible: false,
            addWaypoints: false,
            routeWhileDragging: false,
            fitSelectedRoutes: true,
            lineOptions: {
                styles: [{ color, weight: 5, opacity: 0.85 }],
                extendToWaypoints: true,
                missingRouteTolerance: 0,
            },
        }).addTo(map);

        control.on('routesfound', (event) => {
            const route = event.routes?.[0];

            if (route) {
                onSummaryRef.current?.({
                    distanceMeters: route.summary.totalDistance,
                    durationSeconds: route.summary.totalTime,
                });
            }
        });

        control.on('routingerror', () => {
            onErrorRef.current?.();
        });

        return () => {
            map.removeControl(control);
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [map, waypointsKey, color, startLabel, endLabel, showEndpoints]);

    return null;
}

/**
 * Belongs inside <MapContainer>. Leaflet caches its container size, so after a
 * fullscreen transition it must re-measure; resizing the container does not
 * fire a window `resize` event on its own.
 */
export function FullscreenSync({ isFullscreen }: { isFullscreen: boolean }) {
    const map = useMap();

    useEffect(() => {
        const id = window.setTimeout(() => map.invalidateSize(), 80);

        return () => window.clearTimeout(id);
    }, [map, isFullscreen]);

    return null;
}
