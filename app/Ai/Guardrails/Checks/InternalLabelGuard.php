<?php

namespace App\Ai\Guardrails\Checks;

use App\Ai\Guardrails\TurnEvidence;
use BackedEnum;
use Illuminate\Support\Str;

/**
 * A reply that shows internal names or ids (spec 042, FR-010; research R6):
 * a record id, a tool or section name, the message tag, or a status key.
 * Only tokens shaped like code are tested (an underscore, a tool's
 * CamelCase name, a UUID), so "checked in" in prose never matches
 * `checked_in`, and references guests see (R-1001, room 214) pass.
 */
final class InternalLabelGuard implements OutputCheck
{
    private const UUID = '/\b[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\b/i';

    /** @var array<string, true>|null */
    private static ?array $enumValues = null;

    public function fails(string $reply, TurnEvidence $evidence): bool
    {
        if (preg_match(self::UUID, $reply)) {
            return true;
        }

        if ($evidence->toolNames !== []
            && preg_match('/\b(?:'.implode('|', array_map(fn (string $tool) => preg_quote($tool, '/'), $evidence->toolNames)).')\b/', $reply)) {
            return true;
        }

        $labels = array_fill_keys([...$evidence->sectionNames, $evidence->messageTag], true) + self::enumValues();
        preg_match_all('/\b[a-z0-9]+(?:_[a-z0-9]+)+\b/i', $reply, $tokens);

        foreach ($tokens[0] as $token) {
            if (isset($labels[mb_strtolower($token)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The stored values with an underscore of every status, type and channel
     * enum, read once per process.
     *
     * @return array<string, true>
     */
    private static function enumValues(): array
    {
        if (self::$enumValues !== null) {
            return self::$enumValues;
        }

        $values = [];

        foreach (glob(app_path('Enums/*.php')) as $file) {
            $class = 'App\\Enums\\'.basename($file, '.php');

            if (! Str::endsWith($class, ['Status', 'Type', 'Channel']) || ! is_subclass_of($class, BackedEnum::class)) {
                continue;
            }

            foreach ($class::cases() as $case) {
                if (is_string($case->value) && str_contains($case->value, '_')) {
                    $values[mb_strtolower($case->value)] = true;
                }
            }
        }

        return self::$enumValues = $values;
    }
}
