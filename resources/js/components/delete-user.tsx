import { router } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';

/** Starts account deletion so identity is collected in the shared dialog. */
export default function DeleteUser() {
    const { t } = useTranslation();
    const [error, setError] = useState('');

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.deleteAccount.title')}
                description={t('settings.deleteAccount.description')}
            />
            <div className="space-y-4 rounded-lg border border-destructive/20 bg-destructive/10 p-4">
                <div className="relative space-y-0.5 text-destructive">
                    <p className="font-medium">
                        {t('settings.deleteAccount.warningTitle')}
                    </p>
                    <p className="text-sm">
                        {t('settings.deleteAccount.warningDescription')}
                    </p>
                </div>
                <Button
                    variant="destructive"
                    data-test="delete-user-button"
                    onClick={() => {
                        setError('');
                        router.delete(ProfileController.destroy.url(), {
                            preserveScroll: true,
                            onError: (errors) =>
                                setError(
                                    errors.password ?? errors.account ?? '',
                                ),
                        });
                    }}
                >
                    {t('settings.deleteAccount.title')}
                </Button>
                <InputError message={error} />
            </div>
        </div>
    );
}
