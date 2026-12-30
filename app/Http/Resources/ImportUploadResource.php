<?php

namespace App\Http\Resources;

use App\Models\ImportUpload;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * An uploaded import file (spec 055). The matching screen is only included when
 * the controller built it, so the list of open uploads stays light.
 *
 * @mixin ImportUpload
 */
class ImportUploadResource extends JsonResource
{
    private bool $hasScreen = false;

    /** @var array<string, mixed>|null */
    private ?array $screen = null;

    /** @param array<string, mixed>|null $screen null once the file is imported */
    public function withScreen(?array $screen): static
    {
        $this->hasScreen = true;
        $this->screen = $screen;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'kind' => $this->kind->value,
            'file_name' => $this->file_name,
            'status' => $this->status->value,
            'uploaded_by' => $this->uploader ? ['id' => $this->uploader->id, 'name' => $this->uploader->name] : null,
            'created_at' => $this->created_at,
            'expires_at' => $this->expires_at,
            'result' => $this->result,
            'screen' => $this->when($this->hasScreen, $this->screen),
        ];
    }
}
