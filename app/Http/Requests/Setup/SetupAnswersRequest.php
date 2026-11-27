<?php

namespace App\Http\Requests\Setup;

use App\Enums\PropertyFacility;
use App\Enums\PropertySize;
use App\Enums\PropertyType;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * The setup answers (spec 033 FR-007): a property type, and for a hotel its
 * size and, optionally, its facilities. Authorization is the owner check in
 * HotelSetupController.
 */
class SetupAnswersRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return self::answerRules();
    }

    /**
     * The answer rules under a key prefix ('' or 'answers.').
     *
     * @return array<string, mixed>
     */
    public static function answerRules(string $prefix = ''): array
    {
        $type = "{$prefix}property_type";

        return [
            $type => ['required', Rule::enum(PropertyType::class)],
            "{$prefix}size" => ["required_if:{$type},hotel", "prohibited_unless:{$type},hotel", 'nullable', Rule::enum(PropertySize::class)],
            "{$prefix}facilities" => ["prohibited_unless:{$type},hotel", 'nullable', 'array'],
            "{$prefix}facilities.*" => ['distinct', Rule::enum(PropertyFacility::class)],
        ];
    }
}
