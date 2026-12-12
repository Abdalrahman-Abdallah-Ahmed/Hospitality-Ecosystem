<?php

namespace App\Evals\Fixtures;

use App\Models\Hotel;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * The records a case's fixture built, by the ref names the case gave them.
 */
final class FixtureRefs
{
    /** @var array<string, Model> */
    private array $records = [];

    public function put(string $ref, Model $record): void
    {
        $this->records[$ref] = $record;
    }

    public function has(string $ref): bool
    {
        return isset($this->records[$ref]);
    }

    public function get(string $ref): Model
    {
        return $this->records[$ref] ?? throw new InvalidArgumentException("The fixture has no record \"{$ref}\".");
    }

    public function id(string $ref): string
    {
        return (string) $this->get($ref)->getKey();
    }

    public function hotel(string $ref): Hotel
    {
        $hotel = $this->get($ref);

        return $hotel instanceof Hotel ? $hotel : throw new InvalidArgumentException("\"{$ref}\" is not a hotel.");
    }

    /**
     * Every ref and its record.
     *
     * @return array<string, Model>
     */
    public function all(): array
    {
        return $this->records;
    }
}
