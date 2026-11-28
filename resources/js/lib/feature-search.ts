/** A sidebar menu node, as shared by the server in the `nav` prop. */
export interface FeatureNavItem {
    id: string;
    label: string;
    href?: string;
    icon?: string;
    children?: FeatureNavItem[];
}

export interface FeatureNavGroup {
    title?: string | null;
    items: FeatureNavItem[];
}

/** One openable feature in the palette. */
export interface Feature {
    key: string;
    label: string;
    href: string;
    icon: string;
    /** The parent menu, e.g. "Kehadiran" for "Absensi". */
    parent: string | null;
    group: string;
}

export interface FeatureSection {
    group: string;
    features: Feature[];
}

const DEFAULT_GROUP = 'Menu';

/**
 * Flatten the user's sidebar into openable features. The server already
 * filters `nav` to the features and permissions this user has (and to the
 * platform menu for a super admin), so the palette offers exactly what the
 * sidebar does — nothing the user cannot open.
 */
export function flattenFeatures(nav: FeatureNavGroup[]): Feature[] {
    const features: Feature[] = [];
    const seen = new Set<string>();

    const add = (
        item: FeatureNavItem,
        group: string,
        parent: string | null,
    ) => {
        if (!item.href || seen.has(item.href)) {
            return;
        }

        seen.add(item.href);
        features.push({
            key: `${group}:${item.id}:${item.href}`,
            label: item.label,
            href: item.href,
            icon: item.icon ?? 'square',
            parent,
            group,
        });
    };

    for (const navGroup of nav) {
        const group = navGroup.title?.trim() || DEFAULT_GROUP;

        for (const item of navGroup.items) {
            add(item, group, null);

            for (const child of item.children ?? []) {
                add(
                    { ...child, icon: child.icon ?? item.icon },
                    group,
                    item.label,
                );
            }
        }
    }

    return features;
}

/** Lowercase and strip accents so "pengumuman" finds "Pengumuman". */
function normalise(text: string): string {
    return text.normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
}

/**
 * Features matching every word of the query, in label, parent menu or group.
 * Label matches rank first, then those whose label starts with the query, so
 * typing "cuti" puts "Cuti" above "Saldo Cuti" above "Kebijakan" under Cuti.
 */
export function searchFeatures(features: Feature[], query: string): Feature[] {
    const words = normalise(query).split(/\s+/).filter(Boolean);

    if (words.length === 0) {
        return features;
    }

    const phrase = words.join(' ');

    return features
        .map((feature, index) => {
            const label = normalise(feature.label);
            const haystack = `${label} ${normalise(feature.parent ?? '')} ${normalise(feature.group)}`;

            if (!words.every((word) => haystack.includes(word))) {
                return null;
            }

            const score =
                (label === phrase
                    ? 0
                    : label.startsWith(phrase)
                      ? 1
                      : label.includes(phrase)
                        ? 2
                        : 3) *
                    1000 +
                index;

            return { feature, score };
        })
        .filter(
            (hit): hit is { feature: Feature; score: number } => hit !== null,
        )
        .sort((a, b) => a.score - b.score)
        .map((hit) => hit.feature);
}

/**
 * Group features for display, keeping first-seen group order. While a query
 * is typed the ranking matters more than the menu layout, so results are one
 * flat "Hasil" section instead.
 */
export function sectionFeatures(
    features: Feature[],
    query: string,
): FeatureSection[] {
    if (query.trim() !== '') {
        return features.length > 0 ? [{ group: 'Hasil', features }] : [];
    }

    const sections = new Map<string, Feature[]>();

    for (const feature of features) {
        const list = sections.get(feature.group) ?? [];
        list.push(feature);
        sections.set(feature.group, list);
    }

    return [...sections].map(([group, list]) => ({ group, features: list }));
}
