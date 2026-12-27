<?php

namespace App\Services\Settings\Sections;

use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\TaskCategory;
use App\Models\Team;
use App\Services\Settings\SettingsSectionHandler;
use App\Support\Audit\EventLogger;
use App\Support\Localization\Words;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Exceptions\HttpResponseException;

/**
 * The Operations section (spec 039): the housekeeping and maintenance
 * defaults, inspection and guest memories, with the rules and effects they
 * had on PUT /api/hotel (moved from HotelController unchanged, FR-006).
 */
class OperationsSection extends SettingsSectionHandler
{
    private const DEFAULT_FIELDS = [
        'housekeeping_team_id', 'cleaning_task_category_id', 'inspection_task_category_id',
        'maintenance_team_id', 'maintenance_task_category_id',
    ];

    public function before(Hotel|HotelGroup $subject, array $values, array $next): array
    {
        /** @var Hotel $subject */
        $values = $this->withoutStrandedCategories($subject, $values);

        // In this hotel's scope: its teams are hotel-scoped.
        TenantContext::runForHotel($subject->getKey(), fn () => $this->refuseInvalidDefaults($subject, $values));

        // Turning inspection on starts the clock: rooms cleaned before then
        // still count as ready (SPEC-033 FR-006).
        if (($values['inspection_required'] ?? false) && ! $subject->inspection_required) {
            $subject->forceFill(['inspection_required_since' => now()]);
        }

        return $values;
    }

    public function after(Hotel|HotelGroup $subject, array $changes): void
    {
        // Still its own event: the guest memories history reads it (SPEC-084 FR-032).
        if (isset($changes['guest_memories_enabled'])) {
            EventLogger::record($subject, 'guest_memories_toggled', changes: [
                'guest_memories_enabled' => [
                    'from' => (bool) $changes['guest_memories_enabled']['from'],
                    'to' => (bool) $changes['guest_memories_enabled']['to'],
                ],
            ]);
        }
    }

    /**
     * Choosing another housekeeping or maintenance team without also choosing
     * its inspection or maintenance category clears the one left behind in
     * the old team, rather than refusing the change. The cleaning category
     * keeps its stricter rule (it must be chosen with the team, FR-013), and
     * a category sent with the request is always checked.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private function withoutStrandedCategories(Hotel $hotel, array $values): array
    {
        $dependents = [
            'housekeeping_team_id' => ['inspection_task_category_id'],
            'maintenance_team_id' => ['maintenance_task_category_id'],
        ];

        foreach ($dependents as $teamField => $categoryFields) {
            if (! array_key_exists($teamField, $values) || $values[$teamField] === $hotel->{$teamField}) {
                continue;
            }

            foreach ($categoryFields as $categoryField) {
                $current = $hotel->{$categoryField};

                if (! array_key_exists($categoryField, $values) && $current
                    && TaskCategory::withoutGlobalScope('hotel')->whereKey($current)->value('team_id') !== $values[$teamField]) {
                    $values[$categoryField] = null;
                }
            }
        }

        return $values;
    }

    /**
     * The defaults must be this hotel's own teams and categories (R8): each
     * team active, the cleaning and inspection categories in the
     * housekeeping team, the maintenance category in the maintenance team.
     * Checked against the values the hotel will have after the update.
     *
     * @param  array<string, mixed>  $values
     */
    private function refuseInvalidDefaults(Hotel $hotel, array $values): void
    {
        if (array_intersect(self::DEFAULT_FIELDS, array_keys($values)) === []) {
            return;
        }

        $after = fn (string $field) => array_key_exists($field, $values) ? $values[$field] : $hotel->{$field};

        foreach (['housekeeping_team_id', 'maintenance_team_id'] as $field) {
            if ($invalid = invalidRelation($hotel, ['teams' => $after($field)])) {
                $this->refuse(Words::notYours($invalid), 403);
            }
        }

        foreach (['cleaning_task_category_id', 'inspection_task_category_id', 'maintenance_task_category_id'] as $field) {
            if ($invalid = invalidRelation($hotel, ['taskCategories' => $after($field)])) {
                $this->refuse(Words::notYours($invalid), 403);
            }
        }

        $rules = [
            'housekeeping' => ['housekeeping_team_id', ['cleaning_task_category_id' => 'cleaning', 'inspection_task_category_id' => 'inspection']],
            'maintenance' => ['maintenance_team_id', ['maintenance_task_category_id' => 'maintenance']],
        ];

        foreach ($rules as $teamName => [$teamField, $categories]) {
            $teamId = $after($teamField);
            $team = $teamId ? Team::withoutGlobalScope('hotel')->find($teamId) : null;

            if ($team && ! $team->is_active) {
                $this->refuse(__('The :team team must be active.', ['team' => __("words.operations.{$teamName}")]), 422);
            }

            foreach ($categories as $categoryField => $label) {
                $categoryId = $after($categoryField);

                if ($categoryId && $teamId && TaskCategory::withoutGlobalScope('hotel')->whereKey($categoryId)->value('team_id') !== $teamId) {
                    $this->refuse(__('The :category task category must belong to the :team team.', [
                        'category' => __("words.operations.{$label}"),
                        'team' => __("words.operations.{$teamName}"),
                    ]), 422);
                }
            }
        }
    }

    private function refuse(string $message, int $code): never
    {
        throw new HttpResponseException(apiResponse($message, $code));
    }
}
