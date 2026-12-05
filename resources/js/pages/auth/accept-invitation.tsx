import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import AcceptInvitationController from '@/actions/App/Http/Controllers/AcceptInvitationController';
import { InvitationFlow } from '@/components/auth/invitation-flow';
import { login } from '@/routes';

type AcceptInvitationProps = {
    status: 'guest' | 'ready' | 'expired';
    organizationName: string | null;
    email: string;
    token: string;
};

/**
 * Auth layout page to accept (or see why not) an organisation invitation, using
 * the shared `@qiick/invitation-flow` states.
 */
export default function AcceptInvitation({
    status,
    organizationName,
    email,
    token,
}: AcceptInvitationProps) {
    const { t } = useTranslation();
    const name = organizationName ?? t('organizations.title');

    const invitation =
        status === 'expired'
            ? ({ state: 'unavailable' } as const)
            : status === 'guest'
              ? ({
                    state: 'sign-in',
                    signInHref: login.url(),
                    email,
                } as const)
              : ({
                    state: 'accept',
                    acceptHref: AcceptInvitationController.store.url({
                        token,
                    }),
                    organisationName: name,
                } as const);

    return (
        <>
            <Head title={t('invitationFlow.title')} />
            <InvitationFlow {...invitation} />
        </>
    );
}

AcceptInvitation.layout = {
    title: 'Organisation invitation',
    description: 'Accept an invitation to join an organisation on Signaculum',
};
