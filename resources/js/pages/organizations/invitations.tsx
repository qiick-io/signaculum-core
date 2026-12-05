import type { ColumnDef } from '@tanstack/react-table';
import { Form, Head, router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganizationInvitationController from '@/actions/App/Http/Controllers/OrganizationInvitationController';
import { DataTable, DataTableRowActions } from '@/components/admin/data-table';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import {
    OrganizationViewTabs,
    type OrganizationView,
} from '@/components/organizations/organization-view-tabs';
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
    index as organizationsIndex,
    show as organizationsShow,
} from '@/routes/organizations';
import type { BreadcrumbItem } from '@/types';

const ORGANIZATION_ROLES = ['owner', 'admin', 'member', 'billing'] as const;

type OrganizationRole = (typeof ORGANIZATION_ROLES)[number];

type OrganizationInvitationRow = {
    id: number;
    email: string;
    roles: OrganizationRole[];
    expires_at: string;
    is_expired: boolean;
};

type OrganizationInvitationsProps = {
    organization: {
        id: string;
        name: string;
        slug: string;
    };
    invitations: OrganizationInvitationRow[];
    can: {
        manageMembers: boolean;
    };
    view: OrganizationView;
};

/**
 * Organisation → Invitations view: pending invites, resend and revoke.
 */
export default function OrganizationInvitations({
    organization,
    invitations,
    can,
    view,
}: OrganizationInvitationsProps) {
    const { t } = useTranslation();
    const [inviteRoles, setInviteRoles] = useState<OrganizationRole[]>([
        'member',
    ]);

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t('organizations.breadcrumb'),
            href: organizationsIndex(),
        },
        {
            title: organization.name,
            href: organizationsShow(organization.slug),
        },
        {
            title: t('organizations.views.invitations'),
            href: organizationsShow(organization.slug),
        },
    ];

    const roleLabel = (role: OrganizationRole): string =>
        t(`organizations.members.roles.${role}`);

    const toggleRole = (
        current: OrganizationRole[],
        role: OrganizationRole,
        isChecked: boolean,
    ): OrganizationRole[] => {
        if (isChecked) {
            return current.includes(role) ? current : [...current, role];
        }

        return current.filter((entry) => entry !== role);
    };

    const columns: ColumnDef<OrganizationInvitationRow>[] = [
        {
            id: 'email',
            header: t('common.email'),
            cell: ({ row }) => row.original.email,
        },
        {
            id: 'roles',
            header: t('organizations.members.rolesLabel'),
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
            header: t('organizations.invitations.expires'),
            meta: { cellClassName: 'text-muted-foreground' },
            cell: ({ row: { original: invitation } }) =>
                invitation.is_expired
                    ? t('organizations.invitations.expired')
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
                          row: { original: OrganizationInvitationRow };
                      }) => (
                          <DataTableRowActions label={t('common.actions')}>
                              <Button
                                  type="button"
                                  size="sm"
                                  variant="outline"
                                  onClick={() => {
                                      router.put(
                                          OrganizationInvitationController.update.url(
                                              {
                                                  organization:
                                                      organization.slug,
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
                                  {t('organizations.invitations.resend')}
                              </Button>
                              <Button
                                  type="button"
                                  size="sm"
                                  variant="destructive"
                                  onClick={() => {
                                      router.delete(
                                          OrganizationInvitationController.destroy.url(
                                              {
                                                  organization:
                                                      organization.slug,
                                                  invitation: invitation.id,
                                              },
                                          ),
                                          {
                                              preserveScroll: true,
                                          },
                                      );
                                  }}
                              >
                                  {t('organizations.invitations.revoke')}
                              </Button>
                          </DataTableRowActions>
                      ),
                  } satisfies ColumnDef<OrganizationInvitationRow>,
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head
                title={t('organizations.invitations.head', {
                    name: organization.name,
                })}
            />

            <h1 className="sr-only">
                {t('organizations.invitations.head', {
                    name: organization.name,
                })}
            </h1>

            <OrganizationViewTabs slug={organization.slug} view={view} />

            <PageLayout scrollContent>
                <div className="space-y-6">
                    <Heading
                        title={t('organizations.invitations.title')}
                        description={t('organizations.invitations.description')}
                    />

                    <DataTable
                        data={invitations}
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
                                {t('organizations.invitations.empty')}
                            </span>
                        }
                    />

                    {can.manageMembers ? (
                        <Form
                            {...OrganizationInvitationController.store.form({
                                organization: organization.slug,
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
                                        {ORGANIZATION_ROLES.map((role) => (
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
                                            processing ||
                                            inviteRoles.length === 0
                                        }
                                        className="w-fit"
                                    >
                                        {t('organizations.invitations.send')}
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
