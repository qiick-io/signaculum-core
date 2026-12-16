<?php

declare(strict_types=1);

namespace App\Data;

use App\Data\Concerns\GuardsCarriedPropertiesTrait;
use Illuminate\Support\Str;

/**
 * Validated payload for creating or updating an organisation.
 */
final readonly class OrganisationData
{
    use GuardsCarriedPropertiesTrait;

    /**
     * The promoted properties {@see self::fromValidated()} reads out of a validated payload.
     *
     * It checks this against the constructor by reflection, so a property added below
     * without an entry here throws instead of quietly taking its default (#186).
     *
     * @var list<string>
     */
    private const CARRIED_PROPERTIES = [
        'name',
        'slug',
        'isMfaRequired',
    ];

    public function __construct(
        public string $name,
        public string $slug,
        public bool $isMfaRequired = false,
    ) {}

    /**
     * The slug as given, or derived from the name when the key is omitted (`null`).
     * An explicitly blank string is left for the `required` rule — clearing the
     * field must not silently invent a slug. Non-strings pass through for validation.
     */
    public static function slugOrDerived(mixed $slug, mixed $name): mixed
    {
        if ($slug === null && is_string($name)) {
            return Str::slug($name);
        }

        return $slug;
    }

    /**
     * Builds the payload from one validated admin request: the web forms or the Admin REST API.
     *
     * Organisations have the same two doors as applications, and built this object
     * field by field on each (#186). Both construct here now, so a field reaches one
     * only by reaching the other.
     *
     * An absent slug key is derived from the name ({@see self::slugOrDerived()}).
     * A validated blank must not reach here (the required rule rejects it).
     *
     * @param  array<string, mixed>  $validated
     */
    public static function fromValidated(array $validated): self
    {
        self::guardEveryPropertyIsCarried(
            self::CARRIED_PROPERTIES,
            'both organisation doors — the web form requests and the Admin REST API validation '
            .'— and is read back from the organisation resources',
        );

        $name = (string) ($validated['name'] ?? '');
        $slug = array_key_exists('slug', $validated)
            ? (string) $validated['slug']
            : (string) self::slugOrDerived(null, $name);

        return new self(
            name: $name,
            slug: $slug,
            isMfaRequired: filter_var($validated['is_mfa_required'] ?? null, FILTER_VALIDATE_BOOLEAN),
        );
    }
}
