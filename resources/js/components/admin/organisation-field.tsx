import { useId, useMemo, useState } from "react";
import { useTranslation } from "react-i18next";
import { Combobox } from "@/components/admin/combobox";
import { Field, FieldError, FieldLabel } from "@/components/ui/field";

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
    const emptyValue = "";
    const [internalValue, setInternalValue] = useState(
        value ??
            (hasInstanceAccess ? emptyValue : (onlyOrganisation ?? emptyValue)),
    );
    const selectedValue = value ?? internalValue;
    const isOrganisationRequired = !hasInstanceAccess;
    const options = useMemo(() => {
        const emptyLabel = t(
            hasInstanceAccess
                ? "common.instanceWide"
                : "common.chooseOrganisation",
        );

        return [
            { value: emptyValue, label: emptyLabel },
            ...organisations.map((organisation) => ({
                value: organisation.id,
                label: organisation.name,
            })),
        ];
    }, [organisations, hasInstanceAccess, t]);

    return (
        <Field data-invalid={error ? true : undefined}>
            <FieldLabel htmlFor={fieldId}>
                {t("common.organisation")}
            </FieldLabel>
            <Combobox
                id={fieldId}
                name="organisation_id"
                required={isOrganisationRequired}
                options={options}
                value={selectedValue}
                onValueChange={(nextValue) => {
                    setInternalValue(nextValue);
                    onChange?.(nextValue);
                }}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? errorId : undefined}
                className="w-full"
            />
            <FieldError id={errorId}>{error}</FieldError>
        </Field>
    );
}
