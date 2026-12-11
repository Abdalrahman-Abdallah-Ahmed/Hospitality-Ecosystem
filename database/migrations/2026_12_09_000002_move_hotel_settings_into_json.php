<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
| Spec 039 (research R1): branding and proactive settings become inheritable
| settings in `hotels.settings`; the free-form `ai_preferences` is replaced
| by the AI concierge persona fields and is not kept (FR-006).
|
| Proactive settings were stored whole; only the keys that differ from the
| defaults are copied, so a hotel inherits the rest from its account. The
| defaults are a copy of ProactiveSettings::defaults() as of this migration,
| so later changes to that class cannot change what this migration does.
*/
return new class extends Migration
{
    private const PROACTIVE_DEFAULTS = [
        'enabled' => false,
        'triggers' => [
            'first_morning' => true,
            'mid_stay' => true,
            'upcoming_activity' => true,
            'recommendation_approved' => true,
        ],
        'quiet_hours' => ['start' => '21:00', 'end' => '09:00'],
        'daily_cap' => 1,
        'milestone_time' => '10:00',
        'reminder' => ['morning_cutoff' => '12:00', 'evening_before_at' => '18:00', 'hours_before' => 4],
    ];

    public function up(): void
    {
        DB::table('hotels')->select(['id', 'branding', 'proactive_settings'])->orderBy('id')->each(function (object $hotel) {
            $settings = [];
            $branding = json_decode((string) $hotel->branding, true);
            $proactive = $this->differences(self::PROACTIVE_DEFAULTS, (array) json_decode((string) $hotel->proactive_settings, true));

            if (is_array($branding) && $branding !== []) {
                $settings['general']['branding'] = $branding;
            }

            if ($proactive !== []) {
                $settings['ai_concierge']['proactive'] = $proactive;
            }

            if ($settings !== []) {
                DB::table('hotels')->where('id', $hotel->id)->update(['settings' => json_encode($settings)]);
            }
        });

        Schema::table('hotels', function (Blueprint $table) {
            $table->dropColumn(['branding', 'ai_preferences', 'proactive_settings']);
        });
    }

    public function down(): void
    {
        Schema::table('hotels', function (Blueprint $table) {
            $table->json('branding')->nullable();
            $table->json('ai_preferences')->nullable();
            $table->json('proactive_settings')->nullable();
        });
    }

    /**
     * The keys of `$stored` whose values differ from `$defaults`, recursively.
     *
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>  $stored
     * @return array<string, mixed>
     */
    private function differences(array $defaults, array $stored): array
    {
        $differences = [];

        foreach ($stored as $key => $value) {
            if (is_array($value) && is_array($defaults[$key] ?? null)) {
                if ($nested = $this->differences($defaults[$key], $value)) {
                    $differences[$key] = $nested;
                }
            } elseif (! array_key_exists($key, $defaults) || $defaults[$key] !== $value) {
                $differences[$key] = $value;
            }
        }

        return $differences;
    }
};
