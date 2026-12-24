import type { ModuleLink } from '@eduksx/ui';

/** Angaben, die der Server jeder Seite mitgibt (HandlePortalRequests). */
export type Auth = { name: string; passkey: boolean; freshUntil: number | null; /** Uhr des Servers, damit eine falsch gehende Uhr des Geräts nicht stört */ now: number; operator: boolean };
export type School = { name: string; rights: string[] };
export type NavPage = { href: string; label: string; text: string; icon: string };
export type NavArea = { area: string; title: string; pages: NavPage[] };
export type FooterGroup = { title: string; links: { label: string; href: string; text: string }[] };

export type Shared = {
    auth: Auth | null;
    school: School | null;
    flash: { success: string | null; error: string | null };
    nav: NavArea[];
    /** Module der Person an der gewählten Schule, für den Modulwechsel */
    modules: ModuleLink[];
    footer: { version: string; source: string; groups: FooterGroup[] };
    errors: Record<string, string>;
    [key: string]: unknown;
};

export type Effect = { module: string; roles: string[]; rights: string[] };
export type Assignment = {
    id: string;
    role: string;
    label: string;
    state: string;
    scope: string;
    from: string | null;
    until: string | null;
    requested_by: string;
    approved_by: string | null;
    own_request: boolean;
    future: boolean;
    expired: boolean;
    reviewed: string | null;
    by_operator: boolean;
    basis: string | null;
};
export type Option = { value: string; label: string };
