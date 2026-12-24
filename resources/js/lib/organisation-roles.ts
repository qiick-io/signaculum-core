/** The roles a member may hold in an organisation, in the order the forms show them. */
export const ORGANISATION_ROLES = [
    'owner',
    'admin',
    'member',
    'billing',
] as const;

export type OrganisationRole = (typeof ORGANISATION_ROLES)[number];

/** The roles after one checkbox changed. */
export function toggleOrganisationRole(
    current: OrganisationRole[],
    role: OrganisationRole,
    isChecked: boolean,
): OrganisationRole[] {
    if (isChecked) {
        return current.includes(role) ? current : [...current, role];
    }

    return current.filter((entry) => entry !== role);
}
