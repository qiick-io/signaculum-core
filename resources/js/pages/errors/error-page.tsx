import { Head, usePage } from "@inertiajs/react";
import { useTranslation } from "react-i18next";
import { ErrorPage as RegistryErrorPage } from "@/components/error-page";
import { PageLayout } from "@/components/layout/page-layout";
import AppLayout from "@/layouts/app-layout";
import AuthLayout from "@/layouts/auth-layout";
import type { BreadcrumbItem } from "@/types";

type ErrorPageProps = {
    status: 403 | 404 | 500 | 503;
    homeUrl: string;
    /** A known 403 cause the user may know about (`RenderHttpErrorResponse`). */
    reason?: "secondFactorUnavailable" | null;
    requestId?: string;
};

/**
 * Shared 403 / 404 / 500 / 503 page (app-ui `error-pages.md`): registry
 * `ErrorPage` body inside the app shell when signed in, auth layout when not.
 * Signaculum's `reason` copy for unavailable 2FA is an IdP-only (b) extension.
 */
export default function ErrorPage({ status, homeUrl, reason, requestId }: ErrorPageProps) {
    const { t } = useTranslation();
    const page = usePage();
    const isSignedIn = Boolean((page.props.auth as { user?: unknown } | undefined)?.user);

    const translationRoot = reason ? `errors.${reason}` : `errors.${status}`;

    const breadcrumbs: BreadcrumbItem[] = [
        {
            title: t(`${translationRoot}.title`),
            href: homeUrl,
        },
    ];

    const body = (
        <>
            <Head title={t(`${translationRoot}.head`)} />
            <PageLayout>
                <div data-test={`error-${status}`}>
                    <RegistryErrorPage
                        status={status}
                        recoveryHref={homeUrl}
                        isSignedIn={isSignedIn}
                        requestId={requestId}
                        titleOverride={reason ? t(`${translationRoot}.title`) : undefined}
                        descriptionOverride={
                            reason ? t(`${translationRoot}.description`) : undefined
                        }
                    />
                </div>
            </PageLayout>
        </>
    );

    if (isSignedIn) {
        return <AppLayout breadcrumbs={breadcrumbs}>{body}</AppLayout>;
    }

    return (
        <AuthLayout
            title={t(`${translationRoot}.title`)}
            description={t(`${translationRoot}.description`)}
        >
            {body}
        </AuthLayout>
    );
}
