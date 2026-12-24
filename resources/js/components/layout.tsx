import { Head, router, usePage } from '@inertiajs/react';
import {
    AppHeader,
    BrandWordmark,
    Breadcrumbs,
    cn,
    EduksxIcon,
    SidebarLayout,
    SideNav,
    SideNavHeader,
    SideNavUser,
    SideNavVersion,
    useSidebar,
    useViewAlign,
    useViewWidth,
    viewAlignClass,
    viewWidthClass,
} from '@eduksx/ui';
import type { NavGroup } from '@eduksx/ui';
import type { ReactNode } from 'react';
import HeaderTools from '@/components/header-tools';
import InertiaLinks from '@/components/inertia-links';
import { Flash, FreshNotice } from '@/components/messages';
import NavIcon from '@/components/nav-icon';
import PortalFooter from '@/components/portal-footer';
import { FOCUS_RING } from '@/lib/focus';
import type { NavArea, NavPage, Shared } from '@/types';

const COLORS: Record<string, string> = { person: 'var(--chart-1)', school: 'var(--chart-2)', operator: 'var(--chart-4)' };

/** Aktuelle Seite: der längste Eintrag, unter dem die Adresse liegt (Personen › Anna Muster). */
function current(areas: NavArea[], path: string): { area: NavArea; page: NavPage } | null {
    const all = areas.flatMap((area) => area.pages.map((page) => ({ area, page })));
    const aliases: [string, string][] = [['/portal/schule/zuordnungen', '/portal/schule/module']];
    const target = aliases.find(([from]) => path.startsWith(from))?.[1] ?? path;

    return all.filter(({ page }) => target === page.href || (page.href !== '/portal' && target.startsWith(`${page.href}/`))).sort((a, b) => b.page.href.length - a.page.href.length)[0] ?? null;
}

/**
 * Rahmen aller Seiten: angemeldet mit Seitenleiste, sonst mit schlanker Kopfzeile. Das Menü kommt vom Server und zeigt
 * nur Seiten, die die Person öffnen darf.
 */
export default function Layout({ title, changes = false, children }: { title: string; /** Seite mit ändernden Schritten: Hinweis zur Bestätigung */ changes?: boolean; children: ReactNode }) {
    const page = usePage<Shared>();
    const { auth, school, nav, footer } = page.props;
    const [view, setView] = useViewWidth();
    const [align] = useViewAlign();
    const path = page.url.split(/[?#]/)[0];
    const signedIn = auth !== null;
    const active = current(nav, path);
    const content = (
        <main id="inhalt" tabIndex={-1} className={cn('flex w-full flex-1 flex-col gap-6 p-4 outline-none sm:p-6', viewAlignClass(align, signedIn), viewWidthClass(view))}>
            {/* Das Kopfband der Seite reicht bis an den Rand: Abstand hier wieder zugeben */}
            <div className="mb-4 flex flex-col gap-3 empty:hidden sm:mb-6">
                <Flash />
                {changes ? <FreshNotice /> : null}
            </div>
            {children}
        </main>
    );
    const skip = (
        <a href="#inhalt" className={cn('sr-only bg-background text-sm focus:not-sr-only focus:absolute focus:top-2 focus:left-2 focus:z-(--layer-dialog) focus:px-3 focus:py-2 focus:shadow-md', FOCUS_RING)}>
            Zum Inhalt springen
        </a>
    );
    if (!signedIn) {
        return (
            <div className="flex min-h-screen flex-col">
                <Head title={title} />
                {skip}
                <InertiaLinks>
                    <AppHeader product="Ident" homeUrl="/portal/anmelden">
                        <HeaderTools areas={nav} view={view} onViewChange={setView} />
                    </AppHeader>
                </InertiaLinks>
                {content}
                <PortalFooter />
            </div>
        );
    }
    const groups: NavGroup[] = nav.map((area) => ({
        id: area.area,
        label: area.title,
        icon: <NavIcon name={area.area === 'person' ? 'home' : area.area === 'school' ? 'schools' : 'operator'} />,
        color: COLORS[area.area],
        items: area.pages.map((entry) => ({ id: entry.href, label: entry.label, href: entry.href, icon: <NavIcon name={entry.icon} /> })),
    }));

    return (
        <>
            <Head title={title} />
            {skip}
            <SidebarLayout
                sheetTitle="Menü"
                header={
                    <InertiaLinks>
                        <SideNavHeader brand={<BrandWordmark suffix="Ident" />} mark={<EduksxIcon name="ident" size={28} />} organization={school?.name} homeHref="/portal" />
                    </InertiaLinks>
                }
                nav={
                    <InertiaLinks>
                        <SideNav groups={groups} current={active?.page.href} variant="flaeche" storageKey="ident" />
                    </InertiaLinks>
                }
                footer={
                    <>
                        <InertiaLinks>
                            <SideNavVersion version={footer.version} href="/portal/info/neu" />
                        </InertiaLinks>
                        <SideNavUser
                            name={auth.name}
                            detail={school?.name}
                            items={[
                                { id: 'hilfe', label: 'Hilfe', onSelect: () => router.visit('/portal/info/hilfe') },
                                { id: 'sitemap', label: 'Sitemap', onSelect: () => router.visit('/portal/sitemap') },
                                { id: 'abmelden', label: 'Abmelden', separatorBefore: true, onSelect: () => router.post('/portal/abmelden') },
                            ]}
                        />
                    </>
                }
                topbar={
                    <div className="flex min-h-9 flex-wrap items-center justify-between gap-2">
                        <InertiaLinks className="min-w-0">
                            <Trail active={active} path={path} title={title} />
                        </InertiaLinks>
                        <div className="ml-auto flex shrink-0 items-center gap-2">
                            <HeaderTools areas={nav} view={view} onViewChange={setView} sideNav />
                        </div>
                    </div>
                }
            >
                <div className="flex min-h-[calc(100dvh-3.25rem)] flex-col">
                    {content}
                    <PortalFooter sideNav />
                </div>
            </SidebarLayout>
        </>
    );
}

/** Pfad: Bereich › Seite › Einzelseite. Der erste Eintrag öffnet das Menü wieder. */
function Trail({ active, path, title }: { active: { area: NavArea; page: NavPage } | null; path: string; title: string }) {
    const sidebar = useSidebar();
    const items = active === null ? [{ label: title }] : [{ label: active.area.title }, { label: active.page.label, href: active.page.href === path ? undefined : active.page.href }, ...(active.page.href === path ? [] : [{ label: title }])];
    const open = (): void => {
        if (sidebar?.sheet) {
            sidebar.setOpenSheet(true);
        } else if (sidebar?.collapsed) {
            sidebar.setCollapsed(false);
        } else {
            document.querySelector<HTMLElement>('[data-slot="sidebar-nav"] [aria-current="page"], [data-slot="sidebar-nav"] a')?.focus();
        }
    };

    return <Breadcrumbs items={sidebar?.mobile && items.length > 2 ? [items[0], items[items.length - 1]] : items} onMenu={open} />;
}
