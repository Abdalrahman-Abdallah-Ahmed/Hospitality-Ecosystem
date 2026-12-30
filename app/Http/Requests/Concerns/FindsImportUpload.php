<?php

namespace App\Http\Requests\Concerns;

use App\Models\ImportUpload;
use Illuminate\Support\Facades\Gate;

/**
 * The upload a request works on (spec 055). Who may not use it is told so
 * before anything about it, and an expired one is gone whatever the body says.
 */
trait FindsImportUpload
{
    public function authorize(): bool
    {
        Gate::forUser($this->user())->authorize('use', $this->upload());
        abort_if($this->upload()->isExpired(), 410, __('This upload has expired. Upload the file again.'));

        return apiAuth();
    }

    /**
     * Which sheet, and which of its first rows holds the headings.
     *
     * @return array<string, list<string>>
     */
    protected function sheetRules(): array
    {
        return [
            'sheet' => ['nullable', 'integer', 'min:0', 'max:'.(count($this->upload()->sheets) - 1)],
            'header_row' => ['nullable', 'integer', 'min:1', 'max:'.config('imports.header_rows')],
        ];
    }

    protected function upload(): ImportUpload
    {
        return $this->route('importUpload');
    }
}
