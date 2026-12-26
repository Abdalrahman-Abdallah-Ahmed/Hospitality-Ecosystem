<?php

namespace App\Exceptions;

use App\Enums\RoomRefusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * A room refusal a client acts on, not only shows (spec 053, R3). A
 * ValidationException, so every caller that handles line errors handles it
 * too; the API response adds `reasons`, keyed as `errors` is, with the code and
 * its facts.
 */
class RoomRefusedException extends ValidationException
{
    private RoomRefusal $refusal;

    /** @var array<string, string|int|null> */
    private array $facts;

    /**
     * @param  array<string, string|int|null>  $facts
     */
    public static function because(string $field, RoomRefusal $refusal, array $facts = []): self
    {
        $exception = static::withMessages([$field => $refusal->text($facts)]);
        $exception->refusal = $refusal;
        $exception->facts = $facts;

        return $exception;
    }

    /**
     * The same refusal under another field, for a caller whose request names
     * its fields differently.
     */
    public function under(string $field): self
    {
        return self::because($field, $this->refusal, $this->facts);
    }

    public function render(Request $request): ?JsonResponse
    {
        if (! $request->expectsJson() && ! $request->is('api/*')) {
            return null;
        }

        return response()->json([
            'message' => $this->getMessage(),
            'errors' => $this->errors(),
            'reasons' => [array_key_first($this->errors()) => ['code' => $this->refusal->value, ...$this->facts]],
        ], $this->status);
    }
}
