import { Head } from '@inertiajs/react';
import { useTranslation } from 'react-i18next';
import { SetupClosed } from '@/components/auth/setup-closed';
import AuthLayout from '@/layouts/auth-layout';
import { login } from '@/routes';

/** Directs visitors to sign-in once the first-owner wizard has closed. */
export default function SetupClosedPage() {
    const { t } = useTranslation();
    const title = t('setupClosed.title');

    return (
        <AuthLayout title={title}>
            <Head title={title} />
            <SetupClosed signInHref={login.url()} />
        </AuthLayout>
    );
}
