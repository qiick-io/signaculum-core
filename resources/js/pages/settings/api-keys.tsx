import { FormValidationFocus } from '@/hooks/use-focus-first-invalid';
import type { InertiaFormProps } from '@inertiajs/react';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { KeyRound } from 'lucide-react';
import { useCallback, useRef, useState } from 'react';
import type { MouseEvent } from 'react';
import { useTranslation } from 'react-i18next';
import { DataTable } from '@/components/admin/data-table';
import { FilterBar, FilterBarNoResults } from '@/components/admin/filter-bar';
import type { FilterBarView } from '@/components/admin/filter-bar';
import { OrganisationField } from '@/components/admin/organisation-field';
import type { OrganisationOption } from '@/components/admin/organisation-field';
import { PageEmptyState } from '@/components/admin/page-empty-state';
import { ApiKeyEffectiveAccessPreview } from '@/components/api-keys/api-key-effective-access';
import {
    ApiKeyForm,
    apiKeyExpiryBounds,
} from '@/components/api-keys/api-key-form';
import type { ApiKeyFormValues } from '@/components/api-keys/api-key-form';
import {
    ApiKeyRevokeDialog,
    useApiKeyColumns,
} from '@/components/api-keys/api-key-list-row';
import type { ApiKeyListRow } from '@/components/api-keys/api-key-list-row';
import { ApiKeyDetailDrawer } from '@/components/api-keys/api-key-detail-drawer';
import { ApiKeySecretDialog } from '@/components/api-keys/api-key-secret-dialog';
import { PageLayout } from '@/components/layout/page-layout';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import { FormFooterActions } from '@/components/form-footer-actions';
import { UnsavedChangesGuard } from '@/components/unsaved-changes-guard';
import {
    Drawer,
    DrawerBody,
    DrawerContent,
    DrawerDescription,
    DrawerFooter,
    DrawerHeader,
    DrawerTitle,
} from '@/components/ui/drawer';
import { PermissionEnum } from '@/enums/permission-enum';
import { useCan } from '@/hooks/use-can';
import { useDebouncedServerSearch } from '@/hooks/use-debounced-server-search';
import { useReturnFocus } from '@/hooks/use-return-focus';
import AppLayout from '@/layouts/app-layout';
import { settingsBreadcrumbs } from '@/lib/settings-breadcrumbs';
import { edit as editProfile } from '@/routes/profile';
import SettingsLayout from '@/layouts/settings/layout';
import { isDatePickerTimeZone } from '@/lib/date-picker';
import { listPerPageQuery } from '@/lib/list-per-page';
import { destroy, effectiveAccess, store } from '@/routes/admin/api-keys';
import { update as rotate } from '@/routes/admin/api-keys/secret';
import { index as settingsApiKeys } from '@/routes/settings/api-keys';
import type { Paginated } from '@/types';

type ApiKeyPerimeter = 'all' | 'installation' | 'organisation';

type ApiKeyRow = ApiKeyListRow & {
    uuid: string;
    expires_at: string;
    organisation_id: string | null;
};

type Props = {
    apiKeys: Paginated<Omit<ApiKeyRow, 'id'>>;
    search: string;
    perimeter: ApiKeyPerimeter;
    hasInstanceAccess: boolean;
    hasApiKeys: boolean;
    availableScopes: string[];
    organisations: OrganisationOption[];
    expiryDays: { default: number; maximum: number };
};

const CREATE_FORM_ID = 'api-key-create-form';
const API_KEY_RESOURCES = {
    users: 'admin.apiKeys.resources.users',
    // Wire id matches ApiKeyScopeEnum (`organizations:*`); label keeps British spelling.
    organizations: 'admin.apiKeys.resources.organisations',
    applications: 'admin.apiKeys.resources.applications',
} as const;
const ACCESS_LEVELS = ['read', 'write'] as const;

/** Account → API keys: installation and organisation credentials in one fleet console. */
export default function ApiKeysIndex({
    apiKeys,
    search: serverSearch,
    perimeter,
    hasInstanceAccess,
    hasApiKeys,
    availableScopes,
    organisations,
    expiryDays,
}: Props) {
    const { t, i18n } = useTranslation();
    const { flash, props } = usePage();
    const { can } = useCan();
    const profileTimeZone = props.auth.user?.timezone ?? 'UTC';
    const timeZone = isDatePickerTimeZone(profileTimeZone)
        ? profileTimeZone
        : 'UTC';
    const title = t('settingsNavigation.items.api-keys');
    const canManageKeys = can(PermissionEnum.CanManageApiKeys);
    const canCreateOrganisationKey = organisations.length > 0;
    const canCreateKey =
        canManageKeys &&
        availableScopes.length > 0 &&
        (hasInstanceAccess || canCreateOrganisationKey);
    const [selectedKey, setSelectedKey] = useState<ApiKeyRow | null>(null);
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [keyToRevoke, setKeyToRevoke] = useState<ApiKeyRow | null>(null);
    const [isRevoking, setIsRevoking] = useState(false);
    const [isRotating, setIsRotating] = useState(false);
    const [rotationError, setRotationError] = useState<string>();
    const [search, setSearch] = useState(serverSearch);

    const form = useForm<CreateApiKeyValues>({
        name: '',
        scopes: [],
        organisation_id:
            !hasInstanceAccess && organisations.length === 1
                ? organisations[0].id
                : '',
        expires_at: '',
        ip_allowlist: '',
        rate_limit_per_minute: '',
    });

    const visitList = useCallback(
        (next: { search?: string; perimeter?: ApiKeyPerimeter }) => {
            const nextSearch = next.search ?? serverSearch;
            const nextPerimeter = next.perimeter ?? perimeter;

            router.get(
                settingsApiKeys.url({
                    query: {
                        search: nextSearch.trim() || undefined,
                        perimeter:
                            hasInstanceAccess && nextPerimeter !== 'all'
                                ? nextPerimeter
                                : undefined,
                        per_page: listPerPageQuery(apiKeys.per_page),
                    },
                }),
                {},
                {
                    only: [
                        'apiKeys',
                        'search',
                        'hasApiKeys',
                        'perimeter',
                        'hasInstanceAccess',
                    ],
                    preserveState: true,
                    preserveScroll: true,
                    replace: true,
                },
            );
        },
        [apiKeys.per_page, hasInstanceAccess, perimeter, serverSearch],
    );

    const visitSearch = useCallback(
        (value: string) => {
            if (value.trim() === serverSearch) {
                return;
            }

            visitList({ search: value });
        },
        [serverSearch, visitList],
    );
    useDebouncedServerSearch(search, serverSearch, visitSearch);

    const perimeterViews: FilterBarView[] | undefined = hasInstanceAccess
        ? (
              [
                  ['all', t('admin.apiKeys.perimeterAll')],
                  ['installation', t('admin.apiKeys.perimeterInstallation')],
                  ['organisation', t('admin.apiKeys.perimeterOrganisation')],
              ] as const
          ).map(([id, label]) => ({
              id,
              label,
              href: settingsApiKeys.url({
                  query: {
                      search: serverSearch.trim() || undefined,
                      perimeter: id === 'all' ? undefined : id,
                      per_page: listPerPageQuery(apiKeys.per_page),
                  },
              }),
          }))
        : undefined;

    const returnFocusRef = useRef<HTMLElement | null>(null);
    const secretReturnFocusRef = useRef<HTMLElement | null>(null);
    const headerCreateRef = useRef<HTMLButtonElement>(null);

    const seedCreateForm = (): void => {
        const { initialValue } = apiKeyExpiryBounds(new Date(), {
            timeZone,
            defaultDays: expiryDays.default,
            maximumDays: expiryDays.maximum,
        });
        const seeded = {
            name: '',
            scopes: [] as string[],
            organisation_id:
                !hasInstanceAccess && organisations.length === 1
                    ? organisations[0].id
                    : '',
            expires_at: initialValue,
            ip_allowlist: '',
            rate_limit_per_minute: '',
        };
        form.setDefaults(seeded);
        form.setData(seeded);
        form.clearErrors();
    };

    const openCreate = (event: MouseEvent<HTMLButtonElement>): void => {
        if (form.processing || !canCreateKey) {
            return;
        }

        returnFocusRef.current = event.currentTarget;
        seedCreateForm();
        setIsCreateOpen(true);
    };

    const closeCreate = (): void => {
        setIsCreateOpen(false);
    };

    const handleCreate = (expiryInstant: Date) => {
        form.transform((values) => ({
            ...values,
            expires_at: expiryInstant.toISOString(),
            organisation_id: values.organisation_id || null,
            ip_allowlist: values.ip_allowlist.trim() || null,
            rate_limit_per_minute:
                values.rate_limit_per_minute === ''
                    ? null
                    : Number(values.rate_limit_per_minute),
        }));

        form.post(store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                secretReturnFocusRef.current = returnFocusRef.current;
                returnFocusRef.current = null;
                setIsCreateOpen(false);
            },
        });
    };

    const handleRotate = (key: ApiKeyRow) => {
        if (isRotating) {
            return;
        }

        setIsRotating(true);
        setRotationError(undefined);
        // Rotating the secret alone retains the exact expiry of the current credential.
        router.put(
            rotate.url(key.uuid),
            { expires_at: key.expires_at },
            {
                preserveScroll: true,
                onError: (errors) => setRotationError(errors.expires_at),
                onFinish: () => setIsRotating(false),
            },
        );
    };

    const handleRevoke = () => {
        if (!keyToRevoke || isRevoking) {
            return;
        }

        setIsRevoking(true);
        router.delete(destroy.url(keyToRevoke.uuid), {
            preserveScroll: true,
            onSuccess: () => setKeyToRevoke(null),
            onFinish: () => setIsRevoking(false),
        });
    };

    const clearListFilters = () => {
        setSearch('');
        visitList({ search: '', perimeter: 'all' });
    };

    const sharedColumns = useApiKeyColumns<ApiKeyRow>({
        onRotate: canManageKeys ? handleRotate : undefined,
        onRevoke: setKeyToRevoke,
        timeZone,
    });
    const columns = sharedColumns.filter(
        (column) => canManageKeys || column.id !== 'actions',
    );
    const createAction = canManageKeys && (
        <Button
            ref={headerCreateRef}
            disabled={!canCreateKey}
            data-test="api-key-create-open"
            onClick={openCreate}
        >
            <KeyRound />
            {t('apiKeys.form.create')}
        </Button>
    );
    const issuedKey = flash?.issued_api_key;
    const graceExpiry = issuedKey?.previous_secret_valid_until;

    const keyList = (
        <PageLayout
            filters={
                <FilterBar
                    search={search}
                    onSearchChange={setSearch}
                    searchPlaceholder={t('admin.apiKeys.search')}
                    isDisabled={!hasApiKeys && perimeter === 'all'}
                    views={perimeterViews}
                    activeViewId={hasInstanceAccess ? perimeter : undefined}
                    onClearAll={clearListFilters}
                />
            }
        >
            {canManageKeys && !canCreateKey && (
                <p className="mb-4 text-sm text-muted-foreground">
                    {t('admin.apiKeys.noGrantableAccess')}
                </p>
            )}
            {rotationError && (
                <Alert variant="destructive" className="mb-4">
                    <AlertDescription>{rotationError}</AlertDescription>
                </Alert>
            )}
            {!hasApiKeys ? (
                <PageEmptyState
                    icon={KeyRound}
                    title={t('admin.apiKeys.empty')}
                    description={t('admin.apiKeys.emptyDescription')}
                />
            ) : apiKeys.total === 0 ? (
                <FilterBarNoResults onClearAll={clearListFilters} />
            ) : (
                <DataTable
                    data={apiKeys.data.map((key) => ({
                        ...key,
                        id: key.uuid,
                    }))}
                    columns={columns}
                    getRowId={(key) => key.uuid}
                    onRowClick={setSelectedKey}
                    pagination={apiKeys}
                    columnPinning={{
                        left: ['name'],
                        right: canManageKeys ? ['actions'] : [],
                    }}
                />
            )}
        </PageLayout>
    );

    return (
        <>
            <AppLayout
                breadcrumbs={settingsBreadcrumbs(
                    title,
                    settingsApiKeys.url(),
                    t('settings.layout.title'),
                    editProfile(),
                )}
                headerActions={createAction}
            >
                <Head title={title} />
                <h1 className="sr-only">{title}</h1>
                <SettingsLayout wide>{keyList}</SettingsLayout>

                <ApiKeyDetailDrawer
                    key={selectedKey?.id}
                    apiKey={selectedKey}
                    timeZone={timeZone}
                    onClose={() => setSelectedKey(null)}
                />

                <ApiKeySecretDialog
                    secret={
                        isCreateOpen
                            ? null
                            : (flash?.plain_text_api_key ?? null)
                    }
                    keyName={issuedKey?.name ?? ''}
                    reason={issuedKey?.reason}
                    previousSecretValidUntil={
                        graceExpiry
                            ? new Intl.DateTimeFormat(i18n.language, {
                                  dateStyle: 'medium',
                                  timeStyle: 'short',
                                  timeZone,
                              }).format(new Date(graceExpiry))
                            : undefined
                    }
                    onAcknowledge={() => {
                        router.flash({
                            plain_text_api_key: null,
                            issued_api_key: null,
                        });

                        const opener = secretReturnFocusRef.current;
                        secretReturnFocusRef.current = null;
                        window.setTimeout(() =>
                            (opener?.isConnected
                                ? opener
                                : headerCreateRef.current
                            )?.focus(),
                        );
                    }}
                />
                <ApiKeyRevokeDialog
                    keyName={keyToRevoke?.name ?? null}
                    onOpenChange={(isOpen) => {
                        if (!isOpen && !isRevoking) {
                            setKeyToRevoke(null);
                        }
                    }}
                    isRevoking={isRevoking}
                    onConfirm={handleRevoke}
                />
            </AppLayout>

            <UnsavedChangesGuard
                isDirty={form.isDirty}
                onDiscard={() => form.reset()}
            >
                {(confirmLeave) => (
                    <Drawer
                        direction="right"
                        open={isCreateOpen}
                        onOpenChange={(isOpen) => {
                            if (isOpen) {
                                seedCreateForm();
                                setIsCreateOpen(true);

                                return;
                            }

                            if (form.processing) {
                                return;
                            }

                            confirmLeave(closeCreate);
                        }}
                    >
                        <CreateApiKeyDialogContent
                            form={form}
                            organisations={organisations}
                            hasInstanceAccess={hasInstanceAccess}
                            timeZone={timeZone}
                            expiryDays={expiryDays}
                            availableScopes={availableScopes}
                            hasIssuedSecret={Boolean(flash?.plain_text_api_key)}
                            onCancel={() => confirmLeave(closeCreate)}
                            onSubmit={handleCreate}
                        />
                    </Drawer>
                )}
            </UnsavedChangesGuard>
        </>
    );
}

type CreateApiKeyValues = ApiKeyFormValues & { organisation_id: string };
type CreateApiKeyDialogContentProps = {
    form: InertiaFormProps<CreateApiKeyValues>;
    organisations: OrganisationOption[];
    hasInstanceAccess: boolean;
    timeZone: string;
    expiryDays: { default: number; maximum: number };
    availableScopes: string[];
    hasIssuedSecret: boolean;
    onCancel: () => void;
    onSubmit: (expiryInstant: Date) => void;
};

/** Organisation perimeter slot and required expiry on the shared issue form. */
function CreateApiKeyDialogContent({
    form,
    organisations,
    hasInstanceAccess,
    timeZone,
    expiryDays,
    availableScopes,
    hasIssuedSecret,
    onCancel,
    onSubmit,
}: CreateApiKeyDialogContentProps) {
    const { t } = useTranslation();
    const createFocus = useReturnFocus();
    const query = new URLSearchParams();

    if (form.data.organisation_id) {
        query.set('organisation_id', form.data.organisation_id);
    }

    for (const scope of form.data.scopes) {
        query.append('scopes[]', scope);
    }

    return (
        <DrawerContent
            className="sm:max-w-lg"
            data-test="api-key-create-dialog"
            onOpenAutoFocus={createFocus.onOpenAutoFocus}
            onCloseAutoFocus={(event) => {
                if (hasIssuedSecret) {
                    event.preventDefault();
                } else {
                    createFocus.onCloseAutoFocus(event);
                }
            }}
        >
            <DrawerHeader>
                <DrawerTitle>{t('apiKeys.form.create')}</DrawerTitle>
                <DrawerDescription>
                    {t('apiKeys.form.createDescription', {
                        maximum: expiryDays.maximum,
                    })}
                </DrawerDescription>
            </DrawerHeader>
            <DrawerBody>
                <ApiKeyForm
                    id={CREATE_FORM_ID}
                    values={form.data}
                    errors={form.errors}
                    resources={Object.entries(API_KEY_RESOURCES).map(
                        ([resource, label]) => ({
                            resource,
                            label: t(label),
                            description: t(
                                `admin.apiKeys.resourceDescriptions.${resource}`,
                            ),
                            availableActions: ACCESS_LEVELS.filter((level) =>
                                availableScopes.includes(
                                    `${resource}:${level}`,
                                ),
                            ),
                        }),
                    )}
                    expiry={{
                        timeZone,
                        defaultDays: expiryDays.default,
                        maximumDays: expiryDays.maximum,
                    }}
                    isProcessing={form.processing}
                    onFieldChange={form.setData}
                    onSubmit={onSubmit}
                    afterPermissions={
                        <ApiKeyEffectiveAccessPreview
                            url={`${effectiveAccess.url()}?${query}`}
                        />
                    }
                >
                    <FormValidationFocus
                        errors={form.errors}
                        isProcessing={form.processing}
                        summary={t('a11y.fixHighlightedFields')}
                    />
                    <OrganisationField
                        organisations={organisations}
                        hasInstanceAccess={hasInstanceAccess}
                        value={form.data.organisation_id}
                        onChange={(organisationId) =>
                            form.setData('organisation_id', organisationId)
                        }
                        error={form.errors.organisation_id}
                    />
                </ApiKeyForm>
            </DrawerBody>
            <DrawerFooter>
                <FormFooterActions
                    primaryLabel={t('apiKeys.form.create')}
                    primaryIcon={<KeyRound />}
                    primaryType="submit"
                    primaryForm={CREATE_FORM_ID}
                    isProcessing={form.processing}
                    onCancel={onCancel}
                    data-test="api-key-create"
                    primaryDataTest="api-key-create-submit"
                />
            </DrawerFooter>
        </DrawerContent>
    );
}
