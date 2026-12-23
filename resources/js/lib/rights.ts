import { usePage } from '@inertiajs/react';
import { useFresh } from '@/lib/use-fresh';
import type { Shared } from '@/types';

/** Rechte der Vorlage `access.*` aus dem Core, die Knöpfe steuern. Geprüft wird immer nochmals auf dem Server. */
export const RIGHTS = {
    people: 'access.assignments.read',
    mappings: 'access.mappings.read',
    rolesCreate: 'access.roles.create',
    rolesUpdate: 'access.roles.update',
    rolesArchive: 'access.roles.archive',
    assign: 'access.assignments.create',
    revoke: 'access.assignments.revoke',
    suspend: 'access.assignments.suspend',
    mappingsUpdate: 'access.mappings.update',
    approve: 'access.approvals.approve',
    reviews: 'access.reviews.manage',
} as const;

/** `may`: hat das Recht. `fresh`: hat eben mit Passkey bestätigt, ändernde Knöpfe sind frei. */
export function useRights(): { may: (right: string) => boolean; fresh: boolean } {
    const rights = usePage<Shared>().props.school?.rights ?? [];
    const fresh = useFresh() > 0;

    return { may: (right) => rights.includes(right), fresh };
}
