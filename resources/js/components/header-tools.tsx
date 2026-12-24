import { router, usePage } from '@inertiajs/react';
import { APPEARANCE_COMMAND, AppearanceButton, ColorSchemeToggle, CommandPaletteButton, ContrastToggle, FullscreenButton, ModuleSwitcher, useColorScheme, useContrast, ViewAlignToggle, ViewWidthToggle } from '@eduksx/ui';
import type { CommandItem, ViewWidth } from '@eduksx/ui';
import { useMemo } from 'react';
import type { NavArea, Shared } from '@/types';

/**
 * Werkzeuge der Kopfzeile wie in jedem Modul: Suche nach Seiten (nie nach Personen), Ansicht, Farbschema, Kontrast und
 * Erscheinungsbild. Alle Wahlen liegen nur im Browser.
 */
export default function HeaderTools({ areas, view, onViewChange, sideNav = false }: { areas: NavArea[]; view: ViewWidth; onViewChange: (view: ViewWidth) => void; sideNav?: boolean }) {
    const { modules } = usePage<Shared>().props;
    const [scheme, setScheme] = useColorScheme();
    const [contrast, setContrast] = useContrast();
    const items = useMemo<CommandItem[]>(
        () => [
            ...areas.flatMap((area) => area.pages.map((page) => ({ id: `seite:${page.href}`, group: area.title, label: page.label, keywords: page.text, onSelect: () => router.visit(page.href) }))),
            { id: 'hilfe', group: 'Hilfe', label: 'Hilfe', suggested: true, onSelect: () => router.visit('/portal/info/hilfe') },
            APPEARANCE_COMMAND,
        ],
        [areas],
    );

    return (
        <>
            <CommandPaletteButton items={items} />
            <div className="hidden items-center gap-2 sm:inline-flex">
                <ViewWidthToggle value={view} onChange={onViewChange} />
                <FullscreenButton />
                <ViewAlignToggle sideNav={sideNav} />
            </div>
            <ColorSchemeToggle value={scheme} onChange={setScheme} />
            <ContrastToggle value={contrast} onChange={setContrast} />
            <AppearanceButton />
            <ModuleSwitcher modules={modules} current="ident" />
        </>
    );
}
