<?php

namespace App\Ai\Tools\Admin\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Tools\Request;

/**
 * For a cancel tool the Advisor offers when an admin asks to delete
 * (spec 041, contracts/delete-confirmation.md): an optional
 * admin_asked_to_delete argument that only changes the confirmation text,
 * which then says deleting is not possible and this is the cancellation
 * instead. What the tool does is the same either way.
 */
trait WordsDeleteRequests
{
    /**
     * @return array<string, mixed>
     */
    protected function deleteRequestSchema(JsonSchema $schema, string $what): array
    {
        return [
            'admin_asked_to_delete' => $schema->boolean()->description(
                "True only when the admin asked to delete the {$what}: it cannot be deleted, and the confirmation tells them this cancels it instead."
            ),
        ];
    }

    protected function withDeleteNotice(Request $request, string $locale, string $summary): string
    {
        return $request->boolean('admin_asked_to_delete')
            ? __('advisor.delete_not_possible', [], $locale).' '.$summary
            : $summary;
    }
}
