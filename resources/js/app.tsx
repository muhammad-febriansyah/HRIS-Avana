import { createInertiaApp, router } from '@inertiajs/react';
import { useEffect, useRef } from 'react';
import { NavigationLoader } from '@/components/navigation-loader';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { initializeTheme } from '@/hooks/use-appearance';
import AuthLayout from '@/layouts/auth-layout';
import AvanaLayout from '@/layouts/avana-layout';
import MitraLayout from '@/layouts/mitra-layout';

const platformName = import.meta.env.VITE_APP_NAME || 'AvanaHR';

/**
 * What the browser tab is suffixed with.
 *
 * A tenant's staff see their own company, not ours — the product is
 * white-labelled everywhere else (logo, colours), and the tab should follow.
 * Only the platform side, which belongs to no tenant, keeps "AvanaHR".
 */
interface TenantAuth {
    tenant?: { name?: string; company_name?: string | null } | null;
}

const META_PIXEL_ID = '1141111195442941';

type MetaPixel = (command: string, ...args: unknown[]) => void;

/** SHA-256 hashes prepared by the server; plain values never reach the page. */
interface MetaPixelMatch {
    em: string;
    ph: string;
}

function metaPixel(): MetaPixel | undefined {
    return (window as Window & { fbq?: MetaPixel }).fbq;
}

function PublicPageViewTracker({
    initialComponent,
}: {
    initialComponent: string;
}) {
    const lastTrackedPath = useRef<string | null>(null);

    useEffect(() => {
        // Inertia also fires `navigate` for the page it boots with, and may
        // fire it more than once per visit, so a path that is still on screen
        // is never reported again.
        const trackPublicPageView = (component: string): void => {
            const path = window.location.pathname;

            if (path === lastTrackedPath.current) {
                return;
            }

            lastTrackedPath.current = path;

            if (component !== 'welcome' && !component.startsWith('public/')) {
                return;
            }

            metaPixel()?.('track', 'ViewContent');
        };

        trackPublicPageView(initialComponent);

        const stopTrackingViews = router.on('navigate', (event) => {
            trackPublicPageView(event.detail.page.component);
        });

        const stopTrackingRegistrations = router.on('success', (event) => {
            const flash = event.detail.page.props.flash as
                | {
                      metaPixelMatch?: MetaPixelMatch | null;
                      metaPixelEventId?: string | null;
                  }
                | undefined;

            if (!flash?.metaPixelMatch && !flash?.metaPixelEventId) {
                return;
            }

            if (flash.metaPixelMatch) {
                metaPixel()?.('init', META_PIXEL_ID, flash.metaPixelMatch);
            }

            // The server sent the same event ID through the Conversions API;
            // Meta needs it on both sides to count the registration once.
            metaPixel()?.(
                'track',
                'CompleteRegistration',
                {},
                flash.metaPixelEventId
                    ? { eventID: flash.metaPixelEventId }
                    : undefined,
            );
        });

        return () => {
            stopTrackingViews();
            stopTrackingRegistrations();
        };
    }, [initialComponent]);

    return null;
}

createInertiaApp({
    // Inertia hands the current page to the title callback, so the suffix is
    // derived per render — correct during SSR and after every visit alike,
    // including a super admin stepping into or out of a tenant.
    title: (title, page) => {
        const tenant = (page.props.auth as TenantAuth | undefined)?.tenant;
        const suffix = tenant?.company_name || tenant?.name || platformName;

        return title ? `${title} - ${suffix}` : suffix;
    },
    layout: (name) => {
        switch (true) {
            case name === 'welcome':
            // Public marketing pages render without app chrome, same as the
            // landing page they link back to.
            case name.startsWith('public/'):
            // The error page stands alone: a 404 can land on a visitor with no
            // session, and the app chrome would render with nothing behind it.
            case name === 'error':
                return null;
            case name.startsWith('auth/'):
                return AuthLayout;
            case name.startsWith('mitra/'):
                return MitraLayout;
            default:
                return AvanaLayout;
        }
    },
    strictMode: true,
    withApp(app, { page }) {
        return (
            <TooltipProvider delayDuration={0}>
                <PublicPageViewTracker initialComponent={page.component} />
                {app}
                <NavigationLoader />
                <Toaster />
            </TooltipProvider>
        );
    },
    // Replaced by <NavigationLoader />.
    progress: false,
});

// AvanaHR is light-only; ensure the document is never left in dark mode.
initializeTheme();
