<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\FindsImportUpload;
use Illuminate\Foundation\Http\FormRequest;

class ShowImportUploadRequest extends FormRequest
{
    use FindsImportUpload;

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return $this->sheetRules();
    }
}
