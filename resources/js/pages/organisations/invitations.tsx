import type { ColumnDef } from '@tanstack/react-table';
import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganisationInvitationController from '@/actions/App/Http/Controllers/OrganisationInvitationController';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import { TruncatedText } from '@/components/admin/truncated-text';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { OrganisationListSearch } from '@/components/organisations/organisation-list-search';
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
    ORGANISATION_ROLES,
    toggleOrganisationRole,
} from '@/lib/organisation-roles';
import type { OrganisationRole } from '@/lib/organisation-roles';
import {
    index as organisationsIndex,
    show as organisationsShow,
} from '@/routes/organisations';
import type { BreadcrumbItem, Paginated } from '@/types';

type OrganisationInvitationRow = {
    id: number;
    email: string;
    roles: OrganisationRole[];
    expires_at: string;
    is_expired: boolean;
};

type OrganisationInvitationsProps = {
    organisation: {
        id: string;
        name: string;
        slug: string;
    };
    invitations: Paginated<OrganisationInvitationRow>;
    can: {
        manageMembers: boolean;
    };
    search: string;
    view: OrganisationView;
};

/**
 * Organisation → Invitations view: pending invites, resend and revoke.
 */
export default function OrganisationInvitations({
    organisation,
    invitations,
    can,
    search,
    view,
}: OrganisationInvitationsProps) {
    const { t } = useTranslation();
    const [inviteRoles, setInviteRoles] = useState<OrganisationRole[]>([
        'member',
    ]);

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('organisations.breadcrumb'),
            href: organisationsIndex(),
        },
        {
            title: organisation.name,
            href: organisationsShow(organisation.id),
        },
        {
            title: t('organisations.views.invitations'),
            href: organisationsShow(organisation.id),
        },
    ];

    const roleLabel = (role: OrganisationRole): string =>
        t(`organisations.members.roles.${role}`);

    const columns: ColumnDef<OrganisationInvitationRow>[] = [
        {
            id: 'email',
            header: t('common.email'),
            cell: ({ row }) => <TruncatedText text={row.original.email} />,
        },
        {
            id: 'roles',
            header: t('organisations.members.rolesLabel'),
            cell: ({ row: { original: invitation } }) => (
                <div className="flex flex-wrap gap-1">
                    {invitation.roles.map((role) => (
                        <Badge key={role} variant="secondary">
                            {roleLabel(role)}
                        </Badge>
                    ))}
                </div>
            ),
        },
        {
            id: 'expires',
            header: t('organisations.invitations.expires'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row: { original: invitation } }) =>
                invitation.is_expired
                    ? t('organisations.invitations.expired')
                    : invitation.expires_at,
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
                          row: { original: invitation },
                      }: {
                          row: { original: OrganisationInvitationRow };
                      }) => (
                          <DataTableRowActions label={t('common.actions')}>
                              <Button
                                  type="button"
                                  size="sm"
                                  variant="outline"
                                  onClick={() => {
                                      router.put(
                                          OrganisationInvitationController.update.url(
                                              {
                                                  organisation: organisation.id,
                                                  invitation: invitation.id,
                                              },
                                          ),
                                          {},
                                          {
                                              preserveScroll: true,
                                          },
                                      );
                                  }}
                              >
                                  {t('organisations.invitations.resend')}
                              </Button>
                              <Button
                                  type="button"
                                  size="sm"
                                  variant="destructive"
                                  onClick={() => {
                                      router.delete(
                                          OrganisationInvitationController.destroy.url(
                                              {
                                                  organisation: organisation.id,
                                                  invitation: invitation.id,
                                              },
                                          ),
                                          {
                                              preserveScroll: true,
                                          },
                                      );
                                  }}
                              >
                                  {t('organisations.invitations.revoke')}
                              </Button>
                          </DataTableRowActions>
                      ),
                  } satisfies ColumnDef<OrganisationInvitationRow>,
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head
                title={t('organisations.invitations.head', {
                    name: organisation.name,
                })}
            />

            <h1 className="sr-only">
                {t('organisations.invitations.head', {
                    name: organisation.name,
                })}
            </h1>

            <OrganisationViewTabs
                organisationId={organisation.id}
                view={view}
            />

            <PageLayout scrollContent>
                <div className="space-y-6">
                    <Heading
                        title={t('organisations.invitations.title')}
                        description={t('organisations.invitations.description')}
                    />

                    <OrganisationListSearch
                        search={search}
                        placeholder={t('organisations.invitations.search')}
                        only={['invitations', 'search']}
                    />

                    <DataTable
                        data={invitations.data}
                        pagination={invitations}
                        columns={columns}
                        getRowId={(invitation) => String(invitation.id)}
                        columnPinning={
                            can.manageMembers
                                ? {
                                      left: ['email'],
                                      right: ['actions'],
                                  }
                                : undefined
                        }
                        emptyState={
                            <span className="text-muted-foreground">
                                {search
                                    ? t('filterBar.noResultsTitle')
                                    : t('organisations.invitations.empty')}
                            </span>
                        }
                    />

                    {can.manageMembers ? (
                        <Form
                            {...OrganisationInvitationController.store.form({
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
                                            errors.email ? true : undefined
                                        }
                                    >
                                        <FieldLabel htmlFor="email">
                                            {t('common.email')}
                                        </FieldLabel>
                                        <Input
                                            id="email"
                                            name="email"
                                            type="email"
                                            required
                                        />
                                        <FieldError>{errors.email}</FieldError>
                                    </Field>

                                    {inviteRoles.map((role) => (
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
                                                    checked={inviteRoles.includes(
                                                        role,
                                                    )}
                                                    onCheckedChange={(
                                                        checked,
                                                    ) => {
                                                        setInviteRoles(
                                                            (previous) =>
                                                                toggleOrganisationRole(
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
                                            processing ||
                                            inviteRoles.length === 0
                                        }
                                        className="w-fit"
                                    >
                                        {t('organisations.invitations.send')}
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
