<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One of the user's own sessions (spec 039, FR-035). Never the token itself.
 */
class SessionResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => (string) $this->id,
            'device_name' => $this->device_name,
            'user_agent' => $this->user_agent,
            'ip_address' => $this->ip_address,
            'last_ip' => $this->last_ip,
            'last_used_at' => $this->last_used_at,
            'created_at' => $this->created_at,
            'current' => $request->user() && currentTokenId($request->user()) === $this->id,
        ];
    }
}
