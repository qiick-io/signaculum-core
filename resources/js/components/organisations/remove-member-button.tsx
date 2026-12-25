import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import OrganisationMemberController from '@/actions/App/Http/Controllers/OrganisationMemberController';
import { ConfirmDestructiveDialog } from '@/components/confirm-destructive-dialog';
import { Button } from '@/components/ui/button';
import { firstInertiaError } from '@/lib/first-inertia-error';

/**
 * Removes a member after a confirmation: the member loses access at once and there is no undo.
 * A refusal, such as removing the last owner, stays in the dialog.
 */
export function RemoveMemberButton({
    organisation,
    member,
}: {
    organisation: { id: string; name: string };
    member: { user_id: number; name: string };
}) {
    const { t } = useTranslation();
    const [isOpen, setIsOpen] = useState(false);
    const [isRemoving, setIsRemoving] = useState(false);
    const [error, setError] = useState<string | null>(null);

    const removeMember = () => {
        router.delete(
            OrganisationMemberController.destroy.url({
                organisation: organisation.id,
                user: member.user_id,
            }),
            {
                preserveScroll: true,
                onStart: () => setIsRemoving(true),
                onFinish: () => setIsRemoving(false),
                onSuccess: () => setIsOpen(false),
                onError: (errors) =>
                    setError(
                        firstInertiaError(
                            errors,
                            t('errors.serverError.description'),
                        ),
                    ),
            },
        );
    };

    return (
        <>
            <Button
                type="button"
                size="sm"
                variant="destructive"
                aria-label={`${t('organisations.members.remove')}: ${member.name}`}
                onClick={() => {
                    setError(null);
                    setIsOpen(true);
                }}
            >
                {t('organisations.members.remove')}
            </Button>
            <ConfirmDestructiveDialog
                open={isOpen}
                onOpenChange={setIsOpen}
                title={t('organisations.members.removeTitle', {
                    name: member.name,
                })}
                description={t('organisations.members.removeDescription', {
                    organisation: organisation.name,
                })}
                confirmLabel={t('organisations.members.remove')}
                confirming={isRemoving}
                error={error}
                onConfirm={removeMember}
            />
        </>
    );
}
