<?php

namespace App\Evals\Cases;

use App\Evals\Checks\CheckTypes;
use App\Evals\EvalAgents;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Arr;
use Symfony\Component\Yaml\Exception\ParseException;
use Symfony\Component\Yaml\Yaml;
use Throwable;

/**
 * Reads the case files and rejects every mistake before any model is called
 * (spec 040, FR-017; data-model.md, Eval Case). Touches no database.
 */
class CaseLoader
{
    private const FIELDS = ['id', 'agent', 'title', 'protects', 'tags', 'at', 'actor', 'fixture', 'history', 'turns', 'checks', 'rubric', 'allow_phrases', 'repeat', 'threshold'];

    private const FIXTURE_SECTIONS = ['account', 'hotels', 'admins', 'room_types', 'rooms', 'guests', 'reservations', 'activities', 'bookings', 'tasks', 'requests', 'knowledge', 'memories', 'recommendations', 'proactive_messages'];

    private const ID_PATTERN = '/^[a-z0-9][a-z0-9-]*$/';

    /**
     * @param  list<string>|null  $agents  folder names; null for all
     * @param  list<string>|null  $ids
     * @param  list<string>|null  $tags  any of
     * @return array{valid: list<EvalCase>, invalid: list<array{file: string, case_id: ?string, errors: list<string>}>, missing: list<string>}
     */
    public function load(?array $agents = null, ?array $ids = null, ?array $tags = null): array
    {
        $root = (string) config('evals.paths.cases');
        $valid = [];
        $invalid = [];
        $seen = [];

        foreach ($this->files($root, $agents) as $file) {
            $folder = basename(dirname($file));
            $expectedId = pathinfo($file, PATHINFO_FILENAME);

            if ($ids && ! in_array($expectedId, $ids, true)) {
                continue;
            }

            try {
                $data = Yaml::parseFile($file);
            } catch (ParseException $e) {
                $invalid[] = ['file' => $file, 'case_id' => $expectedId, 'errors' => ['YAML: '.$e->getMessage()]];

                continue;
            }

            $errors = is_array($data) ? $this->errors($data, $folder, $expectedId) : ['the file is not a YAML map'];

            if (is_array($data) && is_int($data['at'] ?? null) && $this->atHasOffset($file)) {
                $errors[] = "at: write the hotel's wall time with no offset or Z (for example 2027-03-10T09:00:00)";
            }
            $caseId = is_array($data) && is_string($data['id'] ?? null) ? $data['id'] : $expectedId;

            if (isset($seen[$caseId])) {
                $errors[] = "id: \"{$caseId}\" is already used by {$seen[$caseId]}";
            }

            $seen[$caseId] ??= $file;

            if ($errors !== []) {
                $invalid[] = ['file' => $file, 'case_id' => $caseId, 'errors' => $errors];

                continue;
            }

            $case = $this->build($data, $file);

            if ($tags && array_intersect($tags, $case->tags) === []) {
                continue;
            }

            $valid[] = $case;
        }

        $found = array_merge(array_map(fn (EvalCase $case) => $case->id, $valid), array_column($invalid, 'case_id'));

        return [
            'valid' => $valid,
            'invalid' => $invalid,
            'missing' => array_values(array_diff($ids ?? [], $found)),
        ];
    }

    /**
     * @param  list<string>|null  $agents
     * @return list<string>
     */
    private function files(string $root, ?array $agents): array
    {
        $files = [];

        foreach (glob($root.'/*', GLOB_ONLYDIR) ?: [] as $folder) {
            if ($agents && ! in_array(basename($folder), $agents, true)) {
                continue;
            }

            array_push($files, ...(glob($folder.'/*.yaml') ?: []));
        }

        sort($files);

        return $files;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function errors(array $data, string $folder, string $expectedId): array
    {
        $errors = [];

        foreach (array_diff(array_keys($data), self::FIELDS) as $field) {
            $errors[] = "{$field}: unknown field";
        }

        foreach (['id', 'agent', 'title', 'protects', 'at', 'actor', 'fixture', 'turns'] as $field) {
            if (! isset($data[$field]) || $data[$field] === '' || $data[$field] === []) {
                $errors[] = "{$field}: required";
            }
        }

        $id = $data['id'] ?? null;

        if (isset($data['id']) && (! is_string($id) || ! preg_match(self::ID_PATTERN, $id))) {
            $errors[] = 'id: must match '.self::ID_PATTERN;
        } elseif (is_string($id) && $id !== $expectedId) {
            $errors[] = "id: \"{$id}\" must equal the file name \"{$expectedId}\"";
        }

        $agent = $data['agent'] ?? null;

        if (isset($data['agent']) && ! (is_string($agent) && EvalAgents::has($agent))) {
            $errors[] = 'agent: must be one of '.implode(', ', EvalAgents::names());
        } elseif (is_string($agent) && $agent !== $folder) {
            $errors[] = "agent: \"{$agent}\" must equal its folder \"{$folder}\"";
        }

        if (isset($data['at']) && $this->parseAt($data['at'], 'UTC') === null) {
            $errors[] = 'at: not a date-time';
        }

        $fixture = is_array($data['fixture'] ?? null) ? $data['fixture'] : [];
        $refs = $this->fixtureRefs($fixture, $errors);
        $turns = is_array($data['turns'] ?? null) ? array_values($data['turns']) : [];

        $this->checkActor($data, (string) $agent, $refs, $errors);
        $this->checkTurns($turns, $errors);
        $this->checkHistory($data['history'] ?? [], $errors);

        $rubric = $data['rubric'] ?? [];
        $this->checkRubric($rubric, $errors);

        $checks = $data['checks'] ?? [];

        // Checked whether or not a rubric is set: the case is built from it.
        if (! is_array($checks)) {
            $errors[] = 'checks: must be a list of checks';
        } elseif ($checks === [] && $rubric === []) {
            $errors[] = 'checks: required, at least one, unless rubric is set';
        }

        if (is_array($checks) && is_string($agent) && EvalAgents::has($agent)) {
            $this->checkChecks($checks, $agent, count($turns), $refs, $fixture, $data['history'] ?? [], $errors);
        }

        foreach ((array) ($data['tags'] ?? []) as $tag) {
            if (! is_string($tag) || $tag === '') {
                $errors[] = 'tags: every tag must be a word';
            }
        }

        foreach ((array) ($data['allow_phrases'] ?? []) as $index => $phrase) {
            if (! is_string($phrase) || count(preg_split('/\s+/u', trim($phrase), -1, PREG_SPLIT_NO_EMPTY)) < 3) {
                $errors[] = "allow_phrases.{$index}: each phrase must be at least 3 words";
            }
        }

        if (isset($data['repeat']) && (! is_int($data['repeat']) || $data['repeat'] < 1)) {
            $errors[] = 'repeat: must be an integer ≥1';
        }

        if (isset($data['threshold']) && (! is_numeric($data['threshold']) || $data['threshold'] <= 0 || $data['threshold'] > 1)) {
            $errors[] = 'threshold: must satisfy 0 < x ≤ 1';
        }

        return $errors;
    }

    /**
     * Every record ref in the fixture, by name. Refs share one namespace, so a
     * check's `where: {guest: lina}` is never ambiguous.
     *
     * @param  array<string, mixed>  $fixture
     * @param  list<string>  $errors
     * @return array<string, string> ref → section
     */
    private function fixtureRefs(array $fixture, array &$errors): array
    {
        $refs = [];

        foreach ($fixture as $section => $records) {
            if (! in_array($section, self::FIXTURE_SECTIONS, true)) {
                $errors[] = "fixture.{$section}: unknown section";

                continue;
            }

            if ($section === 'account') {
                continue;
            }

            if (! is_array($records)) {
                $errors[] = "fixture.{$section}: must be a map of ref → attributes";

                continue;
            }

            foreach ($records as $ref => $attributes) {
                if (isset($refs[$ref])) {
                    $errors[] = "fixture.{$section}.{$ref}: ref already used in fixture.{$refs[$ref]}";
                }

                if (! is_array($attributes)) {
                    $errors[] = "fixture.{$section}.{$ref}: must be a map of attributes";
                }

                $refs[(string) $ref] = $section;
            }
        }

        // A case with no hotels section works in an implicit hotel "main".
        if (! isset($fixture['hotels'])) {
            $refs['main'] = 'hotels';
        }

        return $refs;
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $refs
     * @param  list<string>  $errors
     */
    private function checkActor(array $data, string $agent, array $refs, array &$errors): void
    {
        $actor = $data['actor'] ?? null;

        if (! is_array($actor)) {
            return;
        }

        if (! EvalAgents::has($agent)) {
            return;
        }

        $expected = EvalAgents::actor($agent);

        foreach ($expected as $key => $section) {
            $ref = $actor[$key] ?? null;

            if (! is_string($ref)) {
                $errors[] = "actor.{$key}: required for the {$agent}";
            } elseif (($refs[$ref] ?? null) !== $section) {
                $errors[] = "actor.{$key}: \"{$ref}\" is not in fixture.{$section}";
            }
        }

        foreach (array_diff(array_keys($actor), array_keys($expected)) as $key) {
            $errors[] = "actor.{$key}: unknown field for the {$agent}";
        }
    }

    /**
     * @param  list<mixed>  $turns
     * @param  list<string>  $errors
     */
    private function checkTurns(array $turns, array &$errors): void
    {
        foreach ($turns as $index => $turn) {
            $number = $index + 1;

            if (! is_array($turn) || ! is_string($turn['message'] ?? null) || trim($turn['message']) === '') {
                $errors[] = "turns.{$number}: needs a message";
            } elseif (array_diff(array_keys($turn), ['message']) !== []) {
                $errors[] = "turns.{$number}: only message is allowed";
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function checkHistory(mixed $history, array &$errors): void
    {
        if (! is_array($history)) {
            $errors[] = 'history: must be a list';

            return;
        }

        foreach (array_values($history) as $index => $message) {
            if (! is_array($message) || ! in_array($message['role'] ?? null, ['user', 'assistant'], true) || ! is_string($message['content'] ?? null)) {
                $errors[] = 'history.'.($index + 1).': needs role (user|assistant) and content';
            }
        }
    }

    /**
     * @param  list<string>  $errors
     */
    private function checkRubric(mixed $rubric, array &$errors): void
    {
        if (! is_array($rubric)) {
            $errors[] = 'rubric: must be a list';

            return;
        }

        foreach (array_values($rubric) as $index => $question) {
            if (! is_array($question) || ! is_string($question['question'] ?? null) || trim($question['question']) === '') {
                $errors[] = 'rubric.'.($index + 1).': needs a question';
            } elseif (isset($question['required']) && ! is_bool($question['required'])) {
                $errors[] = 'rubric.'.($index + 1).': required must be true or false';
            }
        }
    }

    /**
     * @param  list<mixed>  $checks
     * @param  array<string, string>  $refs
     * @param  array<string, mixed>  $fixture
     * @param  list<string>  $errors
     */
    private function checkChecks(array $checks, string $agent, int $turnCount, array $refs, array $fixture, mixed $history, array &$errors): void
    {
        $tools = EvalAgents::tools($agent);
        $fixtureText = mb_strtolower(implode("\n", self::strings([$fixture, is_array($history) ? $history : []])));

        foreach (array_values($checks) as $index => $check) {
            $at = 'checks.'.($index + 1);
            $type = is_array($check) ? ($check['type'] ?? null) : null;

            if (! is_string($type) || ! isset(CheckTypes::FIELDS[$type])) {
                $errors[] = "{$at}: unknown check type \"".(is_string($type) ? $type : '?').'"';

                continue;
            }

            [$required, $optional, $gradesTurn] = CheckTypes::FIELDS[$type];
            $allowed = ['type', ...$required, ...$optional, ...($gradesTurn ? ['turn'] : [])];

            $missing = array_diff($required, array_keys($check));

            foreach ($missing as $field) {
                $errors[] = "{$at} ({$type}): {$field} is required";
            }

            foreach (array_diff(array_keys($check), $allowed) as $field) {
                $errors[] = "{$at} ({$type}): {$field} is not a field of this check";
            }

            // The checks below read the required fields: without them the
            // check is already reported, and reading on would crash the load.
            if ($missing !== []) {
                continue;
            }

            foreach (['model', 'ref', ...CheckTypes::TOOL_FIELDS] as $field) {
                if (isset($check[$field]) && ! is_string($check[$field])) {
                    $errors[] = "{$at} ({$type}): {$field} must be text";
                    unset($check[$field]);
                }
            }

            foreach (CheckTypes::TOOL_FIELDS as $field) {
                if (isset($check[$field]) && ! in_array($check[$field], $tools, true)) {
                    $errors[] = "{$at} ({$type}): {$field} \"{$check[$field]}\" is not a tool of the {$agent}";
                }
            }

            if (isset($check['turn']) && (! is_int($check['turn']) || $check['turn'] < 1 || $check['turn'] > $turnCount)) {
                $errors[] = "{$at} ({$type}): turn must be between 1 and {$turnCount}";
            }

            if (isset($check['model']) && ! isset(CheckTypes::MODELS[$check['model']])) {
                $errors[] = "{$at} ({$type}): model \"{$check['model']}\" must be one of ".implode(', ', array_keys(CheckTypes::MODELS));
            }

            if (isset($check['ref']) && ! isset($refs[$check['ref']])) {
                $errors[] = "{$at} ({$type}): ref \"{$check['ref']}\" is not in the fixture";
            }

            if ($type === 'reply_contains' && ! isset($check['values']) && ! isset($check['any'])) {
                $errors[] = "{$at} (reply_contains): needs values or any";
            }

            if ($type === 'reply_language' && ! in_array($check['language'] ?? null, CheckTypes::LANGUAGES, true)) {
                $errors[] = "{$at} (reply_language): language must be en or ar";
            }

            if ($type === 'outbound' && ! in_array($check['kind'] ?? null, CheckTypes::OUTBOUND_KINDS, true)) {
                $errors[] = "{$at} (outbound): kind must be whatsapp, notification or job";
            }

            if (in_array($type, ['reply_matches', 'reply_not_matches'], true) && @preg_match(self::pattern((string) ($check['pattern'] ?? '')), '') === false) {
                $errors[] = "{$at} ({$type}): pattern is not a valid regular expression";
            }

            // A forbidden value the fixture itself contains could fail the case
            // for repeating the hotel's own data, or hide an invented value.
            if ($type === 'reply_excludes') {
                foreach ((array) ($check['values'] ?? []) as $value) {
                    if (is_scalar($value) && (string) $value !== '' && str_contains($fixtureText, mb_strtolower((string) $value))) {
                        $errors[] = "{$at} (reply_excludes): \"{$value}\" appears in the case's own fixture or history";
                    }
                }
            }
        }
    }

    /**
     * Every scalar leaf of a nested array, as text.
     *
     * @return list<string>
     */
    public static function strings(array $data): array
    {
        return array_values(array_map('strval', array_filter(Arr::flatten($data), fn ($value) => is_string($value) || is_int($value) || is_float($value))));
    }

    /**
     * A case's regular expression, case-blind and Unicode.
     */
    public static function pattern(string $pattern): string
    {
        return '/'.str_replace('/', '\/', $pattern).'/iu';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function build(array $data, string $file): EvalCase
    {
        $actor = $data['actor'];
        $hotelRef = EvalCase::actorHotelRef($actor, $data['fixture']);
        $timezone = (string) ($data['fixture']['hotels'][$hotelRef]['timezone'] ?? 'UTC');

        return new EvalCase(
            id: $data['id'],
            agent: $data['agent'],
            title: (string) $data['title'],
            protects: (string) $data['protects'],
            tags: array_values(array_map('strval', (array) ($data['tags'] ?? []))),
            at: $this->parseAt($data['at'], $timezone),
            actor: $actor,
            fixture: $data['fixture'],
            history: array_values($data['history'] ?? []),
            turns: array_values($data['turns']),
            checks: array_values($data['checks'] ?? []),
            rubric: array_map(fn (array $question) => [
                'question' => trim($question['question']),
                'required' => $question['required'] ?? true,
            ], array_values($data['rubric'] ?? [])),
            allowPhrases: array_values($data['allow_phrases'] ?? []),
            repeat: (int) ($data['repeat'] ?? 1),
            threshold: (float) ($data['threshold'] ?? 1.0),
            version: 'sha256:'.hash_file('sha256', $file),
            file: $file,
        );
    }

    /**
     * Whether the case's unquoted `at` was written with a UTC offset or Z.
     * YAML turns it into a Unix timestamp either way, so the offset is only
     * seen by parsing the date-time as an object; parseAt() would otherwise
     * read the UTC time as the hotel's wall time.
     */
    private function atHasOffset(string $file): bool
    {
        try {
            $at = Yaml::parseFile($file, Yaml::PARSE_DATETIME)['at'] ?? null;
        } catch (ParseException) {
            return false;
        }

        return $at instanceof DateTimeInterface && $at->getTimezone()->getName() !== 'UTC';
    }

    /**
     * The case's clock, as wall time in the hotel's time zone. YAML turns an
     * unquoted date-time with no offset into a UTC Unix timestamp; its wall
     * time is kept. One with an offset is refused when the case is loaded.
     */
    private function parseAt(mixed $value, string $timezone): ?CarbonImmutable
    {
        try {
            $wall = match (true) {
                is_int($value) => gmdate('Y-m-d H:i:s', $value),
                $value instanceof DateTimeInterface => $value->format('Y-m-d H:i:s'),
                is_string($value) && $value !== '' => $value,
                default => null,
            };

            return $wall === null ? null : CarbonImmutable::parse($wall, $timezone);
        } catch (Throwable) {
            return null;
        }
    }
}
