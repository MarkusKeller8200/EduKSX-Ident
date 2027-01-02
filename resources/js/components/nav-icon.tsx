import { ArrowRightLeft, Blocks, ClipboardCheck, FileUp, History, House, Inbox, Info, KeyRound, LayoutDashboard, LogIn, Map, Send, Settings, ShieldCheck, School, UserCog, Users, Wrench } from '@eduksx/ui/lucide';

const ICONS = {
    home: House,
    overview: LayoutDashboard,
    people: Users,
    invitations: Send,
    requests: Inbox,
    reviews: ClipboardCheck,
    roles: ShieldCheck,
    'module-roles': UserCog,
    proposals: ArrowRightLeft,
    modules: Blocks,
    passkeys: KeyRound,
    import: FileUp,
    audit: History,
    operator: Wrench,
    schools: School,
    settings: Settings,
    login: LogIn,
    sitemap: Map,
    info: Info,
};

/** Symbol einer Seite; die Namen stehen in App\Portal\PortalSitemap. */
export default function NavIcon({ name }: { name: string }) {
    const Icon = ICONS[name as keyof typeof ICONS] ?? Info;

    return <Icon className="size-4" aria-hidden />;
}
