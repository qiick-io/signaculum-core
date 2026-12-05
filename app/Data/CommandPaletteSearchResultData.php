<?php

declare(strict_types=1);

namespace App\Data;

/**
 * One command-palette search hit returned to the browser.
 */
readonly class CommandPaletteSearchResultData
{
    public function __construct(
        public string $id,
        public string $label,
        public string $url,
        public ?string $description = null,
    ) {}

    /**
     * @return array{id: string, label: string, url: string, description?: string}
     */
    public function toArray(): array
    {
        return array_filter([
            'id' => $this->id,
            'label' => $this->label,
            'url' => $this->url,
            'description' => $this->description,
        ], static fn (mixed $value): bool => $value !== null);
    }
}
