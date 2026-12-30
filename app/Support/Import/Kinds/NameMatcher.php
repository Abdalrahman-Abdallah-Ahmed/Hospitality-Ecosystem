<?php

namespace App\Support\Import\Kinds;

use Closure;

/**
 * Finds which of the hotel's own names a cell means (spec 055, research R6):
 * the name itself when exactly one has it, then the match the user sent, then
 * the one remembered from an earlier file. Nothing is ever created or guessed.
 */
class NameMatcher
{
    /** @var array<string, list<string>> name => the values that have it */
    private array $own = [];

    /** @var array<string, array{name: string, rows: int}> */
    private array $unknown = [];

    /** @var array<string, array{name: string, value: string, remembered: bool}> */
    private array $matched = [];

    /** @var array<string, ?string> name => the value the user sent, or null for none */
    private readonly array $sent;

    /** @var array<string, string> name => the value remembered from earlier files */
    private readonly array $remembered;

    /**
     * @param  array<string, string>  $labels  the values that may be chosen => their label
     * @param  list<array{string, string}>|null  $own  pairs of name and value; the labels when not given
     * @param  Closure(string): string|null  $normalize  how the platform's own names are compared
     */
    public function __construct(
        private readonly string $field,
        private readonly array $labels,
        ImportInput $input,
        ?array $own = null,
        private readonly ?Closure $normalize = null,
    ) {
        $this->sent = $input->names[$field] ?? [];
        $this->remembered = $input->remembered[$field] ?? [];

        foreach ($own ?? array_map(null, array_values($labels), array_keys($labels)) as [$name, $value]) {
            $key = $this->ownKey($name);
            $this->own[$key] = array_values(array_unique([...($this->own[$key] ?? []), $value]));
        }
    }

    /** Names are compared without case and surrounding or repeated spaces. */
    public static function key(string $name): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name)));
    }

    /** The value a name stands for, or null when nothing says. */
    public function match(string $name): ?string
    {
        $own = $this->own[$this->ownKey($name)] ?? [];

        if (count($own) === 1) {
            return $own[0];
        }

        $key = self::key($name);
        $isSent = array_key_exists($key, $this->sent);
        $chosen = $isSent ? $this->sent[$key] : ($this->remembered[$key] ?? null);

        if ($chosen === null || ! array_key_exists($chosen, $this->labels)) {
            $this->unknown[$key] ??= ['name' => trim($name), 'rows' => 0];
            $this->unknown[$key]['rows']++;

            return null;
        }

        $this->matched[$key] ??= ['name' => trim($name), 'value' => $chosen, 'remembered' => ! $isSent];

        return $chosen;
    }

    /** @return list<array{field: string, name: string, rows: int}> */
    public function unknown(): array
    {
        return array_map(fn (array $name) => ['field' => $this->field, ...$name], array_values($this->unknown));
    }

    /** @return list<array{field: string, name: string, value: string, label: string, remembered: bool}> */
    public function matched(): array
    {
        return array_map(fn (array $match) => [
            'field' => $this->field,
            'name' => $match['name'],
            'value' => $match['value'],
            'label' => $this->labels[$match['value']],
            'remembered' => $match['remembered'],
        ], array_values($this->matched));
    }

    private function ownKey(string $name): string
    {
        return $this->normalize ? ($this->normalize)($name) : self::key($name);
    }
}
