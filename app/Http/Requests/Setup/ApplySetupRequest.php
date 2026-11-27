<?php

namespace App\Http\Requests\Setup;

/**
 * Applying a preset (spec 033): the answers that led to it plus the plan.
 */
class ApplySetupRequest extends RoomPreviewRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'answers' => ['required', 'array'],
            ...SetupAnswersRequest::answerRules('answers.'),
            ...parent::rules(),
        ];
    }
}
