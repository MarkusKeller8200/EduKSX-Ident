import { Link } from '@inertiajs/react';
import Layout from '@/components/layout';
import NavIcon from '@/components/nav-icon';
import { PageBand } from '@/components/page-layout';
import { FOCUS_RING } from '@/lib/focus';
import type { NavArea } from '@/types';

export default function Sitemap({ groups }: { groups: NavArea[] }) {
    return (
        <Layout title="Alle Seiten">
            <PageBand title="Alle Seiten">Alle Seiten, die Sie öffnen können.</PageBand>
            {groups.map((group) => (
                <section key={group.area} aria-labelledby={`bereich-${group.area}`} className="flex flex-col gap-3">
                    <h2 id={`bereich-${group.area}`} className="text-lg font-semibold">
                        {group.title}
                    </h2>
                    <ul className="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        {group.pages.map((page) => (
                            <li key={page.href} className="flex">
                                <Link href={page.href} className={`flex w-full gap-3 rounded-lg border border-border bg-card p-4 hover:bg-muted ${FOCUS_RING}`}>
                                    <span className="mt-1 text-muted-foreground">
                                        <NavIcon name={page.icon} />
                                    </span>
                                    <span>
                                        <span className="block font-medium">{page.label}</span>
                                        <span className="block text-sm text-muted-foreground">{page.text}</span>
                                    </span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </section>
            ))}
        </Layout>
    );
}
