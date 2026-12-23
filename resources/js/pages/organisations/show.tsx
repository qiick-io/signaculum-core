import type { ColumnDef } from '@tanstack/react-table';
import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganisationMemberController from '@/actions/App/Http/Controllers/OrganisationMemberController';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { TruncatedText } from '@/components/admin/truncated-text';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import {
    OrganisationViewTabs,
    type OrganisationView,
} from '@/components/organisations/organisation-view-tabs';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Field,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import AppLayout from '@/layouts/app-layout';
import {
    index as organisationsIndex,
    show as organisationsShow,
} from '@/routes/organisations';
import type { BreadcrumbItem } from '@/types';
import type { Paginated } from '@/types/admin';

const ORGANISATION_ROLES = ['owner', 'admin', 'member', 'billing'] as const;

type OrganisationRole = (typeof ORGANISATION_ROLES)[number];

type OrganisationMember = {
    user_id: number;
    name: string;
    email: string | null;
    roles: OrganisationRole[];
};

type OrganisationShowProps = {
    organisation: {
        id: string;
        name: string;
        slug: string;
    };
    members: Paginated<OrganisationMember>;
    can: {
        manageMembers: boolean;
    };
    view: OrganisationView;
};

/**
 * Organisation → Members view: member list with multi-role edits.
 * View tabs per app-ui `page.md`.
 */
export default function OrganisationShow({
    organisation,
    members,
    can,
    view,
}: OrganisationShowProps) {
    const { t } = useTranslation();
    const [memberRoles, setMemberRoles] = useState<
        Record<number, OrganisationRole[]>
    >({});
    const [addRoles, setAddRoles] = useState<OrganisationRole[]>(['member']);

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('organisations.breadcrumb'),
            href: organisationsIndex(),
        },
        {
            title: organisation.name,
            href: organisationsShow(organisation.id),
        },
    ];

    const roleLabel = (role: OrganisationRole): string =>
        t(`organisations.members.roles.${role}`);

    const toggleRole = (
        current: OrganisationRole[],
        role: OrganisationRole,
        isChecked: boolean,
    ): OrganisationRole[] => {
        if (isChecked) {
            return current.includes(role) ? current : [...current, role];
        }

        return current.filter((entry) => entry !== role);
    };

    const columns: ColumnDef<OrganisationMember>[] = [
        {
            id: 'name',
            header: t('common.name'),
            cell: ({ row }) => <TruncatedText text={row.original.name} />,
        },
        {
            id: 'email',
            header: t('common.email'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row }) => row.original.email,
        },
        {
            id: 'roles',
            header: t('organisations.members.rolesLabel'),
            meta: { isRowClickIgnored: true },
            cell: ({ row: { original: member } }) =>
                can.manageMembers ? (
                    <div className="flex flex-wrap gap-3">
                        {ORGANISATION_ROLES.map((role) => {
                            const isChecked = (
                                memberRoles[member.user_id] ?? member.roles
                            ).includes(role);

                            return (
                                <label
                                    key={role}
                                    className="flex items-center gap-2 text-sm"
                                >
                                    <Checkbox
                                        checked={isChecked}
                                        onCheckedChange={(checked) => {
                                            setMemberRoles((previous) => ({
                                                ...previous,
                                                [member.user_id]: toggleRole(
                                                    previous[member.user_id] ??
                                                        member.roles,
                                                    role,
                                                    checked === true,
                                                ),
                                            }));
                                        }}
                                    />
                                    {roleLabel(role)}
                                </label>
                            );
                        })}
                    </div>
                ) : (
                    <div className="flex flex-wrap gap-1">
                        {member.roles.map((role) => (
                            <Badge key={role} variant="secondary">
                                {roleLabel(role)}
                            </Badge>
                        ))}
                    </div>
                ),
        },
        ...(can.manageMembers
            ? [
                  {
                      id: 'actions',
                      header: t('common.actions'),
                      size: 40,
                      meta: {
                          headerClassName: 'w-[1%] text-right',
                          cellClassName: 'text-right',
                          isRowClickIgnored: true,
                      },
                      cell: ({
                          row: { original: member },
                      }: {
                          row: { original: OrganisationMember };
                      }) => (
                          <DataTableRowActions label={t('common.actions')}>
                              <Button
                                  type="button"
                                  size="sm"
                                  variant="outline"
                                  onClick={() => {
                                      router.put(
                                          OrganisationMemberController.update.url(
                                              {
                                                  organisation: organisation.id,
                                                  user: member.user_id,
                                              },
                                          ),
                                          {
                                              roles:
                                                  memberRoles[member.user_id] ??
                                                  member.roles,
                                          },
                                          {
                                              preserveScroll: true,
                                          },
                                      );
                                  }}
                              >
                                  {t('common.save')}
                              </Button>
                              <Button
                                  type="button"
                                  size="sm"
                                  variant="destructive"
                                  onClick={() => {
                                      router.delete(
                                          OrganisationMemberController.destroy.url(
                                              {
                                                  organisation: organisation.id,
                                                  user: member.user_id,
                                              },
                                          ),
                                          {
                                              preserveScroll: true,
                                          },
                                      );
                                  }}
                              >
                                  {t('organisations.members.remove')}
                              </Button>
                          </DataTableRowActions>
                      ),
                  } satisfies ColumnDef<OrganisationMember>,
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={organisation.name} />

            <h1 className="sr-only">{organisation.name}</h1>

            <OrganisationViewTabs
                organisationId={organisation.id}
                view={view}
            />

            <PageLayout scrollContent>
                <div className="space-y-6">
                    <Heading
                        title={t('organisations.members.title')}
                        description={t('organisations.members.description')}
                    />

                    <DataTable
                        data={members.data}
                        pagination={members}
                        columns={columns}
                        getRowId={(member) => String(member.user_id)}
                        columnPinning={
                            can.manageMembers
                                ? {
                                      left: ['name'],
                                      right: ['actions'],
                                  }
                                : undefined
                        }
                    />

                    {can.manageMembers ? (
                        <Form
                            {...OrganisationMemberController.store.form({
                                organisation: organisation.id,
                            })}
                            options={{ preserveScroll: true }}
                            className="max-w-xl space-y-4"
                            noValidate
                        >
                            {({ processing, errors }) => (
                                <FieldGroup className="gap-4">
                                    <Field
                                        data-invalid={
                                            errors.user_id ? true : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="user_id">
                                            {t('organisations.members.userId')}
                                        </FieldLabel>
                                        <Input
                                            id="user_id"
                                            name="user_id"
                                            type="number"
                                            required
                                        />
                                        <FieldError>
                                            {errors.user_id}
                                        </FieldError>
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
                                                    checked={addRoles.includes(
                                                        role,
                                                    )}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) => {
                                                        setAddRoles(
                                                            (previous) =>
                                                                toggleRole(
                                                                    previous,
                                                                    role,
                                                                    checked ===
                                                                        true,
                                                                ),
                                                        );
                                                    }}
                                                />
                                                {roleLabel(role)}
                                            </label>
                                        ))}
                                    </div>
                                    <FieldError>{errors.roles}</FieldError>

                                    <Button
                                        type="submit"
                                        disabled={
                                            processing || addRoles.length === 0
                                        }
                                        className="w-fit"
                                    >
                                        {t('organisations.members.add')}
                                    </Button>
                                </FieldGroup>
                            )}
                        </Form>
                    ) : null}
                </div>
            </PageLayout>
        </AppLayout>
    );
}
