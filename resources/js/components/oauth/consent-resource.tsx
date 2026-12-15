import { useTranslation } from 'react-i18next';

/** Identify the resource that will receive the approved access token. */
export function ConsentResource({ resource }: { resource?: string | null }) {
    const { t } = useTranslation();

    if (!resource) {
        return null;
    }

    return (
        <p className="text-sm text-muted-foreground">
            {t('oauth.authorize.resourceAccess')}{' '}
            <bdi dir="ltr" className="font-medium break-all text-foreground">
                {resource}
            </bdi>
        </p>
    );
}
