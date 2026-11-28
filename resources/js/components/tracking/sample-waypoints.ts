/** Great-circle distance between two [lat, lng] pairs, in meters. */
function haversineMeters(
    [lat1, lng1]: [number, number],
    [lat2, lng2]: [number, number],
): number {
    const R = 6371000;
    const dLat = ((lat2 - lat1) * Math.PI) / 180;
    const dLng = ((lng2 - lng1) * Math.PI) / 180;
    const a =
        Math.sin(dLat / 2) ** 2 +
        Math.cos((lat1 * Math.PI) / 180) *
            Math.cos((lat2 * Math.PI) / 180) *
            Math.sin(dLng / 2) ** 2;

    return 2 * R * Math.asin(Math.sqrt(a));
}

/**
 * Thins a raw GPS trail down to at most `maxWaypoints` routing waypoints:
 * drops points closer than `minSpacingMeters` to the last kept one (GPS noise
 * makes routers draw backtrack loops), then thins evenly, always keeping the
 * first and last point. Shared by the Google Maps and Leaflet route maps.
 */
export function sampleWaypoints(
    points: { latitude: number; longitude: number }[],
    maxWaypoints = 8,
    minSpacingMeters = 120,
): [number, number][] {
    const coords = points.map(
        (point) => [point.latitude, point.longitude] as [number, number],
    );

    if (coords.length <= 2) {
        return coords;
    }

    const spaced: [number, number][] = [coords[0]];

    for (let i = 1; i < coords.length - 1; i++) {
        if (
            haversineMeters(spaced[spaced.length - 1], coords[i]) >=
            minSpacingMeters
        ) {
            spaced.push(coords[i]);
        }
    }

    spaced.push(coords[coords.length - 1]);

    if (spaced.length <= maxWaypoints) {
        return spaced;
    }

    const step = (spaced.length - 1) / (maxWaypoints - 1);

    return Array.from(
        { length: maxWaypoints },
        (_, index) => spaced[Math.round(index * step)],
    );
}
