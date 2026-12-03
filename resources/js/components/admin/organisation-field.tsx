import { useId } from 'react';
import { useTranslation } from 'react-i18next';
import { Field, FieldError, FieldLabel } from '@/components/ui/field';
import {
    NativeSelect,
    NativeSelectOption,
} from '@/components/ui/native-select';

export type OrganisationOption = { id: string; name: string };

type OrganisationFieldProps = {
    organisations: OrganisationOption[];
    hasInstanceAccess: boolean;
    error?: string;
    onChange?: (organisationId: string) => void;
    value?: string;
};

/** Selects the organisation a new administrative record will belong to. */
export function OrganisationField({
    organisations,
    hasInstanceAccess,
    error,
    onChange,
    value,
}: OrganisationFieldProps) {
    const { t } = useTranslation();
    const fieldId = useId();
    const errorId = `${fieldId}-error`;
    const onlyOrganisation =
        organisations.length === 1 ? organisations[0]?.id : undefined;

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={fieldId}>
                {t('common.organisation')}
            </FieldLabel>
            <NativeSelect
                id={fieldId}
                name="organisation_id"
                value={value}
                defaultValue={
                    value === undefined
                        ? hasInstanceAccess
                            ? ''
                            : onlyOrganisation
                        : undefined
                }
                onChange={
                    onChange
                        ? (event) => onChange(event.target.value)
                        : undefined
                }
                required={!hasInstanceAccess}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? errorId : undefined}
            >
                <NativeSelectOption value="" disabled={!hasInstanceAccess}>
                    {t(
                        hasInstanceAccess
                            ? 'common.instanceWide'
                            : 'common.chooseOrganisation',
                    )}
                </NativeSelectOption>
                {organisations.map((organisation) => (
                    <NativeSelectOption
                        key={organisation.id}
                        value={organisation.id}
                    >
                        {organisation.name}
                    </NativeSelectOption>
                ))}
            </NativeSelect>
            <FieldError id={errorId}>{error}</FieldError>
        </Field>
    );
}
