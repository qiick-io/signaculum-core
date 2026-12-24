import { Form } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganisationMemberController from '@/actions/App/Http/Controllers/OrganisationMemberController';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldTitle,
} from '@/components/ui/field';
import { PaginatedMultiSelect } from '@/components/ui/paginated-multi-select';
import {
    ORGANISATION_ROLES,
    toggleOrganisationRole,
} from '@/lib/organisation-roles';
import type { OrganisationRole } from '@/lib/organisation-roles';
import type { RecordId } from '@/lib/record-id';
import { memberOptions } from '@/routes/organisations';

/** Adds an existing account to the organisation, found by name or email among those the actor manages. */
export function AddMemberForm({ organisationId }: { organisationId: string }) {
    const { t } = useTranslation();
    const [userIds, setUserIds] = useState<RecordId[]>([]);
    const [addRoles, setAddRoles] = useState<OrganisationRole[]>(['member']);

    return (
        <Form
            {...OrganisationMemberController.store.form({
                organisation: organisationId,
            })}
            options={{ preserveScroll: true }}
            onSuccess={() => {
                setUserIds([]);
                setAddRoles(['member']);
            }}
            className="max-w-xl space-y-4"
            noValidate
        >
            {({ processing, errors }) => (
                <FieldGroup className="gap-4">
                    <Field data-invalid={errors.user_id ? true : undefined}>
                        <FieldTitle>
                            {t('organisations.members.person')}
                        </FieldTitle>
                        <PaginatedMultiSelect
                            multiple={false}
                            showUserDetails
                            aria-label={t('organisations.members.person')}
                            fetchUrl={memberOptions.url(organisationId)}
                            value={userIds}
                            onChange={setUserIds}
                        />
                        {userIds.map((userId) => (
                            <input
                                key={userId}
                                type="hidden"
                                name="user_id"
                                value={userId}
                            />
                        ))}
                        <FieldDescription>
                            {t('organisations.members.personHint')}
                        </FieldDescription>
                        <FieldError>{errors.user_id}</FieldError>
                    </Field>

                    {addRoles.map((role) => (
                        <input
                            key={role}
                            type="hidden"
                            name="roles[]"
                            value={role}
                        />
                    ))}

                    <div className="flex flex-wrap gap-3">
                        {ORGANISATION_ROLES.map((role) => (
                            <label
                                key={role}
                                className="flex items-center gap-2 text-sm"
                            >
                                <Checkbox
                                    checked={addRoles.includes(role)}
                                    onCheckedChange={(checked) => {
                                        setAddRoles((previous) =>
                                            toggleOrganisationRole(
                                                previous,
                                                role,
                                                checked === true,
                                            ),
                                        );
                                    }}
                                />
                                {t(`organisations.members.roles.${role}`)}
                            </label>
                        ))}
                    </div>
                    <FieldError>{errors.roles}</FieldError>

                    <Button
                        type="submit"
                        disabled={
                            processing ||
                            userIds.length === 0 ||
                            addRoles.length === 0
                        }
                        className="w-fit"
                    >
                        {t('organisations.members.add')}
                    </Button>
                </FieldGroup>
            )}
        </Form>
    );
}
