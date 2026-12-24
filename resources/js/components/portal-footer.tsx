import { usePage } from '@inertiajs/react';
import { AppFooter, useViewAlign, useViewWidth, viewAlignClass, viewWidthClass } from '@eduksx/ui';
import InertiaLinks from '@/components/inertia-links';
import type { Shared } from '@/types';

/** Fusszeile mit den Pflichtseiten; die Links kommen vom Server und stehen auch in der Übersicht aller Seiten. */
export default function PortalFooter({ sideNav = false }: { sideNav?: boolean }) {
    const { footer } = usePage<Shared>().props;
    const [view] = useViewWidth();
    const [align] = useViewAlign();
    const links = footer.groups.flatMap((group) => group.links);
    const href = (label: string): string | undefined => links.find((link) => link.label === label)?.href;
    const fixed = ['Hilfe', 'Das ist neu', 'Datenschutzhinweise', 'Rechtliches', 'Fehler melden'];

    return (
        <InertiaLinks>
            <AppFooter
                version={footer.version}
                versionHref={href('Das ist neu')}
                helpHref={href('Hilfe')}
                privacyHref={href('Datenschutzhinweise')}
                legalHref={href('Rechtliches')}
                sourceUrl={footer.source}
                issuesUrl={href('Fehler melden')}
                links={links.filter((link) => !fixed.includes(link.label)).map((link) => ({ label: link.label, href: link.href, external: link.href.startsWith('https://') }))}
                widthClassName={viewWidthClass(view)}
                alignClassName={viewAlignClass(align, sideNav)}
            />
        </InertiaLinks>
    );
}
