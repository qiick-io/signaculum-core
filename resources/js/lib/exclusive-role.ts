import type { AdminRoleOption } from '@/types/admin';

const SUPER_ADMIN_ROLE = 'super-admin';

/**
 * Role ids after a checkbox change. Super-admin stands alone, so selecting it
 * clears the other roles.
 */
export function toggleRoleId(
    roleIds: number[],
    role: AdminRoleOption,
    isChecked: boolean,
): number[] {
    if (!isChecked) {
        return roleIds.filter((id) => id !== role.id);
    }

    return role.name === SUPER_ADMIN_ROLE ? [role.id] : [...roleIds, role.id];
}

/**
 * Whether super-admin is selected and rules this role out. A role already
 * selected next to it stays enabled, so an old mixed group can be corrected.
 */
export function isRoleExcluded(
    roleIds: number[],
    role: AdminRoleOption,
    roles: AdminRoleOption[],
): boolean {
    return (
        role.name !== SUPER_ADMIN_ROLE &&
        !roleIds.includes(role.id) &&
        roles.some(
            ({ id, name }) => name === SUPER_ADMIN_ROLE && roleIds.includes(id),
        )
    );
}
