<?php

namespace App\Http\Resources\Settings;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One settings section as the field envelope of contracts/settings-api.md:
 * each field's value, its source and, at hotel level for inheritable fields,
 * the value a reset would give (`account_value`). Extras a section adds
 * (usage, warnings) are merged in beside the fields.
 *
 * @property array{fields: array<string, array<string, mixed>>, extra: array<string, mixed>} $resource
 */
class SettingsSectionResource extends JsonResource
{
    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $extra
     */
    public static function fromFields(array $fields, array $extra = []): self
    {
        return new self(['fields' => $fields, 'extra' => $extra]);
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [...$this->resource['fields'], ...$this->resource['extra']];
    }
}
