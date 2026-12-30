<?php

namespace App\Http\Requests;

use App\Enums\ImportKind;
use App\Http\Requests\Generic\GenericIndexRequest;
use Illuminate\Validation\Rule;

class ImportUploadIndexRequest extends GenericIndexRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [...parent::rules(), 'kind' => ['required', Rule::enum(ImportKind::class)]];
    }
}
