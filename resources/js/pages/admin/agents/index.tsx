import { Form, Head, router } from '@inertiajs/react';
import { Ban, Bot, Plus } from 'lucide-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import Heading from '@/components/heading';
import { PageLayout } from '@/components/layout/page-layout';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    Field,
    FieldDescription,
    FieldError,
    FieldGroup,
    FieldLabel,
} from '@/components/ui/field';
import { Input } from '@/components/ui/input';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Combobox } from '@/components/admin/combobox';
import { useClipboard } from '@/hooks/use-clipboard';
import AppLayout from '@/layouts/app-layout';
import {
    destroy as destroyAgent,
    index as agentsIndex,
    store as storeAgent,
} from '@/routes/admin/agents';
import type { BreadcrumbItem } from '@/types';
import { useFocusFirstInvalid } from '@/hooks/use-focus-first-invalid';

type AgentRow = {
    id: string;
    name: string;
    type: string;
    organisation_name: string | null;
    owner_name: string | null;
    client_id: string | null;
    is_active: boolean;
    deactivated_at: string | null;
    created_at: string | null;
};

type Organisation = { id: string; name: string };

type IssuedCredentials = { client_id: string; client_secret: string };

type Props = {
    agents: AgentRow[];
    organisations: Organisation[];
    types: string[];
    issuedCredentials?: IssuedCredentials | null;
};

/**
 * Admin → Agents (#317): agent and service principals of an organisation, each with its own
 * client_credentials client. The secret is shown once after creation; suspension is final and
 * revokes the client and its tokens at once.
 */
export default function AdminAgentsIndex({
    agents,
    organisations,
    types,
    issuedCredentials = null,
}: Props) {
    const { t } = useTranslation();
    const defaultAgentType = types[0] ?? '';
    const [agentType, setAgentType] = useState(defaultAgentType);
    const [agentOrganisationId, setAgentOrganisationId] = useState('');
    const organisationOptions = useMemo(
        () =>
            organisations.map((organisation) => ({
                value: organisation.id,
                label: organisation.name,
            })),
        [organisations],
    );
    const [, copy] = useClipboard();
    const [isCreateOpen, setIsCreateOpen] = useState(false);
    const [createFormKey, setCreateFormKey] = useState(0);
    const [agentToSuspend, setAgentToSuspend] = useState<AgentRow | null>(null);
    const [isSuspending, setIsSuspending] = useState(false);

    function handleCreateOpenChange(isOpen: boolean) {
        setIsCreateOpen(isOpen);
        setAgentType(defaultAgentType);
        setAgentOrganisationId('');

        if (isOpen) {
            setCreateFormKey((key) => key + 1);
        }
    }

    const breadcrumbs: BreadcrumbItem[] = useMemo(
        () => [{ title: t('admin.agents.title'), href: agentsIndex.url() }],
        [t],
    );

    const suspend = (agent: AgentRow) => {
        router.delete(destroyAgent.url(agent.id), {
            preserveScroll: true,
            onStart: () => setIsSuspending(true),
            onFinish: () => {
                setIsSuspending(false);
                setAgentToSuspend(null);
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('admin.agents.head')} />
            <PageLayout>
                <div className="space-y-6">
                    <div className="flex items-start justify-between gap-4">
                        <Heading
                            title={t('admin.agents.title')}
                            description={t('admin.agents.description')}
                        />
                        <Button
                            type="button"
                            onClick={() => handleCreateOpenChange(true)}
                        >
                            <Plus />
                            {t('admin.agents.add')}
                        </Button>
                    </div>

                    {issuedCredentials ? (
                        <Alert>
                            <AlertTitle>
                                {t('admin.agents.secretTitle')}
                            </AlertTitle>
                            <AlertDescription className="space-y-2">
                                {(
                                    [
                                        [
                                            t('admin.agents.clientId'),
                                            issuedCredentials.client_id,
                                        ],
                                        [
                                            t('admin.agents.clientSecret'),
                                            issuedCredentials.client_secret,
                                        ],
                                    ] as const
                                ).map(([label, value]) => (
                                    <div
                                        key={label}
                                        className="flex flex-wrap items-center gap-2"
                                    >
                                        <span>{label}</span>
                                        <code className="text-sm break-all">
                                            {value}
                                        </code>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            size="sm"
                                            onClick={() => copy(value)}
                                        >
                                            {t('common.copy')}
                                        </Button>
                                    </div>
                                ))}
                            </AlertDescription>
                        </Alert>
                    ) : null}

                    {agents.length === 0 ? (
                        <p className="text-sm text-muted-foreground">
                            {t('admin.agents.empty')}
                        </p>
                    ) : (
                        <ul className="space-y-3">
                            {agents.map((agent) => (
                                <li
                                    key={agent.id}
                                    className="flex flex-wrap items-start justify-between gap-3 rounded-lg border border-border p-4"
                                >
                                    <div className="space-y-1">
                                        <p className="flex items-center gap-2 font-medium">
                                            <Bot className="size-4" />
                                            {agent.name}
                                            <Badge variant="secondary">
                                                {t(
                                                    `admin.agents.types.${agent.type}`,
                                                )}
                                            </Badge>
                                        </p>
                                        <p className="text-sm text-muted-foreground">
                                            {agent.organisation_name}
                                        </p>
                                        {agent.owner_name ? (
                                            <p className="text-sm text-muted-foreground">
                                                {t('admin.agents.owner', {
                                                    name: agent.owner_name,
                                                })}
                                            </p>
                                        ) : null}
                                        {agent.client_id ? (
                                            <p className="text-sm break-all text-muted-foreground">
                                                {agent.client_id}
                                            </p>
                                        ) : null}
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Badge
                                            variant={
                                                agent.is_active
                                                    ? 'default'
                                                    : 'outline'
                                            }
                                        >
                                            {agent.is_active
                                                ? t('admin.agents.active')
                                                : t('admin.agents.suspended')}
                                        </Badge>
                                        {agent.is_active ? (
                                            <Button
                                                type="button"
                                                variant="destructive"
                                                size="sm"
                                                onClick={() =>
                                                    setAgentToSuspend(agent)
                                                }
                                            >
                                                <Ban />
                                                <span className="sr-only">
                                                    {t('admin.agents.suspend')}
                                                </span>
                                            </Button>
                                        ) : null}
                                    </div>
                                </li>
                            ))}
                        </ul>
                    )}
                </div>

                <ConfirmDestructiveDialog
                    open={agentToSuspend !== null}
                    onOpenChange={(isOpen) => {
                        if (!isOpen) {
                            setAgentToSuspend(null);
                        }
                    }}
                    title={t('admin.agents.suspendTitle', {
                        name: agentToSuspend?.name ?? '',
                    })}
                    description={t('admin.agents.suspendDescription')}
                    confirmLabel={t('admin.agents.suspend')}
                    confirming={isSuspending}
                    onConfirm={() => {
                        if (agentToSuspend) {
                            suspend(agentToSuspend);
                        }
                    }}
                />

                <Dialog
                    open={isCreateOpen}
                    onOpenChange={handleCreateOpenChange}
                >
                    <DialogContent>
                        <DialogHeader>
                            <DialogTitle>
                                {t('admin.agents.createTitle')}
                            </DialogTitle>
                            <DialogDescription>
                                {t('admin.agents.formDescription')}
                            </DialogDescription>
                        </DialogHeader>
                        <Form
                            key={createFormKey}
                            action={storeAgent.url()}
                            method="post"
                            options={{ preserveScroll: true }}
                            onSuccess={() => handleCreateOpenChange(false)}
                            className="space-y-4"
                        >
                            {({ errors, processing }) => (                                <>
                                    <FocusValidationErrors errors={errors} isProcessing={processing} />
                                    <FieldGroup>
                                        <Field>
                                            <FieldLabel htmlFor="agent-name">
                                                {t('common.name')}
                                            </FieldLabel>
                                            <Input
                                                id="agent-name"
                                                name="name"
                                                required
                                            />
                                            <FieldError>
                                                {errors.name}
                                            </FieldError>
                                        </Field>
                                        <Field
                                            data-invalid={Boolean(errors.type)}
                                        >
                                            <FieldLabel htmlFor="agent-type">
                                                {t('admin.agents.type')}
                                            </FieldLabel>
                                            <Select
                                                name="type"
                                                required
                                                value={agentType}
                                                onValueChange={setAgentType}
                                            >
                                                <SelectTrigger
                                                    id="agent-type"
                                                    className="w-full"
                                                    aria-invalid={Boolean(
                                                        errors.type,
                                                    )}
                                                    aria-describedby={
                                                        errors.type
                                                            ? 'agent-type-error'
                                                            : undefined
                                                    }
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {types.map((type) => (
                                                        <SelectItem
                                                            key={type}
                                                            value={type}
                                                        >
                                                            {t(
                                                                `admin.agents.types.${type}`,
                                                            )}
                                                        </SelectItem>
                                                    ))}
                                                </SelectContent>
                                            </Select>
                                            <FieldError id="agent-type-error">
                                                {errors.type}
                                            </FieldError>
                                        </Field>
                                        <Field
                                            data-invalid={Boolean(
                                                errors.organisation_id,
                                            )}
                                        >
                                            <FieldLabel htmlFor="agent-organisation">
                                                {t('admin.agents.organisation')}
                                            </FieldLabel>
                                            <Combobox
                                                id="agent-organisation"
                                                name="organisation_id"
                                                required
                                                placeholder={t(
                                                    'admin.agents.organisationPlaceholder',
                                                )}
                                                options={organisationOptions}
                                                value={agentOrganisationId}
                                                onValueChange={
                                                    setAgentOrganisationId
                                                }
                                                aria-invalid={
                                                    errors.organisation_id
                                                        ? true
                                                        : undefined
                                                }
                                                aria-describedby={
                                                    errors.organisation_id
                                                        ? 'agent-organisation-error'
                                                        : undefined
                                                }
                                                className="w-full"
                                            />
                                            <FieldError id="agent-organisation-error">
                                                {errors.organisation_id}
                                            </FieldError>
                                        </Field>
                                        <Field>
                                            <FieldLabel htmlFor="agent-owner-email">
                                                {t('admin.agents.ownerEmail')}
                                            </FieldLabel>
                                            <Input
                                                id="agent-owner-email"
                                                name="owner_email"
                                                type="email"
                                            />
                                            <FieldDescription>
                                                {t(
                                                    'admin.agents.ownerEmailHint',
                                                )}
                                            </FieldDescription>
                                            <FieldError>
                                                {errors.owner_email}
                                            </FieldError>
                                        </Field>
                                    </FieldGroup>
                                    <DialogFooter>
                                        <Button
                                            type="button"
                                            variant="outline"
                                            onClick={() =>
                                                handleCreateOpenChange(false)
                                            }
                                        >
                                            {t('common.cancel')}
                                        </Button>
                                        <Button
                                            type="submit"
                                            disabled={processing}
                                        >
                                            {t('admin.agents.add')}
                                        </Button>
                                    </DialogFooter>
                                </>
                            )}
                        </Form>
                    </DialogContent>
                </Dialog>
            </PageLayout>
        </AppLayout>
    );
}

function FocusValidationErrors({
    errors,
    isProcessing = false,
}: {
    errors: Record<string, unknown>;
    isProcessing?: boolean;
}) {
    const { t } = useTranslation();
    useFocusFirstInvalid(errors, {
        summary: t('a11y.fixHighlightedFields'),
        isProcessing,
    });

    return null;
}

