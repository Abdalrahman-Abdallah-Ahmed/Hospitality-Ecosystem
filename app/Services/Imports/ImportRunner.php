<?php

namespace App\Services\Imports;

use App\Enums\ImportDateOrder;
use App\Enums\ImportDecimalMark;
use App\Enums\ImportUploadStatus;
use App\Exceptions\DomainRuleException;
use App\Jobs\RunImportJob;
use App\Models\Hotel;
use App\Models\ImportMatch;
use App\Models\ImportUpload;
use App\Models\User;
use App\Support\Import\ColumnScreen;
use App\Support\Import\Kinds\CheckedRows;
use App\Support\Import\Kinds\ImportField;
use App\Support\Import\Kinds\ImportInput;
use App\Support\Import\Kinds\KindImport;
use App\Support\Import\Kinds\NameMatcher;
use App\Support\Import\Reservations\ImportFailed;
use App\Support\Import\SheetReader;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Checks and imports an uploaded file of rooms, activities or sales (spec 055).
 * A file is saved whole or not at all, and an import checks it again itself:
 * the hotel may have changed since the user did.
 */
class ImportRunner
{
    public function __construct(private readonly SheetReader $reader) {}

    /**
     * Checks the file, and saves nothing but the choices and the result.
     *
     * @param  array<string, mixed>  $options  RunImportRequest::options()
     */
    public function check(ImportUpload $upload, array $options, User $user): void
    {
        $this->whileFree($upload, function (ImportUpload $upload) use ($options, $user) {
            $this->confirm($upload, $options, $user);
            $upload->fill(['status' => ImportUploadStatus::WAITING])->save();
        });

        [$checked, $result] = $this->read($upload);

        $upload->update(['result' => $this->result($checked, $result, checkedOnly: true)]);
    }

    /**
     * Starts the import in the background, in the user's name.
     *
     * @param  array<string, mixed>  $options  RunImportRequest::options()
     */
    public function queue(ImportUpload $upload, array $options, User $user): void
    {
        $this->whileFree($upload, function (ImportUpload $upload) use ($options, $user) {
            $this->confirm($upload, $options, $user);
            $upload->fill(['status' => ImportUploadStatus::QUEUED, 'result' => null, 'imported_by' => $user->id])->save();
        });

        RunImportJob::dispatch($upload->id);
    }

    public function discard(ImportUpload $upload): void
    {
        $this->whileFree($upload, fn (ImportUpload $upload) => $upload->delete(), evenImported: true);
        $upload->deleteFile();
    }

    /**
     * Imports the file, once, whoever retries it. An upload already `running`
     * is taken up again: the worker that left it there died, and its
     * transaction was rolled back.
     */
    public function import(ImportUpload $upload, User $user): void
    {
        ImportUpload::whereKey($upload->id)->where('status', ImportUploadStatus::QUEUED)->update(['status' => ImportUploadStatus::RUNNING]);

        try {
            DB::transaction(function () use ($upload, $user) {
                // One import of a kind at a time in a hotel: two could both add
                // the same new activity, whose name no index protects.
                DB::select('select pg_advisory_xact_lock(hashtextextended(?, 0))', ["import:{$upload->kind->value}:{$upload->hotel_id}"]);

                $upload->refresh();
                if ($upload->status !== ImportUploadStatus::RUNNING) {
                    return;
                }

                [$checked, $facts] = $this->read($upload);

                if (! $checked->hasErrors()) {
                    $facts += $upload->kind->importer()->write($this->hotel($upload), $user, $checked);
                }

                $upload->update([
                    'status' => $checked->hasErrors() ? ImportUploadStatus::FAILED : ImportUploadStatus::IMPORTED,
                    'result' => $this->result($checked, $facts, checkedOnly: false),
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $this->fail($upload, __('Someone else just added some of these records. Nothing was saved; import the file again.'));
        } catch (DomainRuleException $e) {
            if ($e->status !== 409) {
                throw $e;
            }
            $this->fail($upload, $e->getMessage());
        }

        if ($upload->refresh()->status === ImportUploadStatus::IMPORTED) {
            $upload->deleteFile();
            $upload->update(['file_path' => null]);
        }
    }

    /** Ends an import that saved nothing. The file stays, to be tried again. */
    public function fail(ImportUpload $upload, string $why): void
    {
        $checked = new CheckedRows;
        $checked->error(null, null, $why);

        $upload->update(['status' => ImportUploadStatus::FAILED, 'result' => $this->result($checked, [], checkedOnly: false)]);
    }

    /**
     * Changes the upload while nothing else can, so two clicks on Import start
     * one import.
     *
     * @param  Closure(ImportUpload): mixed  $change
     */
    private function whileFree(ImportUpload $upload, Closure $change, bool $evenImported = false): void
    {
        DB::transaction(function () use ($upload, $change, $evenImported) {
            $locked = ImportUpload::whereKey($upload->id)->lockForUpdate()->firstOrFail();

            if ($locked->status->isBusy()) {
                throw new DomainRuleException(__('This file is being imported. Wait until it has finished.'), 409, 'import_running');
            }
            if ($locked->status === ImportUploadStatus::IMPORTED && ! $evenImported) {
                throw new DomainRuleException(__('This file has already been imported. Upload it again to import it once more.'), 409, 'already_imported');
            }

            $change($locked);
            $upload->setRawAttributes($locked->getAttributes(), sync: true);
        });
    }

    /**
     * Keeps the user's choices on the upload, and as the hotel's suggestion for
     * its next file of this kind.
     *
     * @param  array<string, mixed>  $options  RunImportRequest::options()
     */
    private function confirm(ImportUpload $upload, array $options, User $user): void
    {
        $upload->options = $options;

        $header = $upload->sheets[$options['sheet']]['rows'][$options['header_row'] - 1] ?? [];
        $names = ImportMatch::of($upload)?->names ?? [];
        foreach ($options['names'] as $match) {
            $key = NameMatcher::key($match['name']);

            // A name left unmatched is forgotten; one from an earlier file stays.
            if ($match['value'] === null) {
                unset($names[$match['field']][$key]);
            } else {
                $names[$match['field']][$key] = $match['value'];
            }
        }

        ImportMatch::updateOrCreate(['hotel_id' => $upload->hotel_id, 'kind' => $upload->kind], [
            'header_row' => $options['header_row'],
            'columns' => ColumnScreen::remember($header, $options['columns']),
            'names' => $names,
            'date_order' => $options['date_order'],
            'decimal_mark' => $options['decimal_mark'],
            'updated_by' => $user->id,
        ]);
    }

    /**
     * @return array{CheckedRows, array<string, mixed>} what was found, and what the result says about the file
     */
    private function read(ImportUpload $upload): array
    {
        $options = $upload->options;
        $importer = $upload->kind->importer();
        $columns = array_filter($options['columns'], fn (?string $field) => $field !== null);

        try {
            $sheet = $this->reader->rows($upload->file_path, ImportUpload::disk(), $options['sheet']);
        } catch (ImportFailed $e) {
            $checked = new CheckedRows;
            $checked->error(null, null, $e->getMessage());

            return [$checked, []];
        }

        $rows = [];
        foreach ($sheet as $number => $cells) {
            $values = [];
            foreach ($columns as $position => $field) {
                $values[$field] = $cells[$position] ?? null;
            }

            // Rows above the header (report titles) are not data.
            if ($number > $options['header_row'] && ! SheetReader::isBlank($values)) {
                $rows[$number] = $values;
            }
        }

        unset($sheet);

        $checked = $importer->check(new ImportInput(
            hotel: $this->hotel($upload),
            rows: $rows,
            defaults: $options['defaults'],
            names: $this->sentNames($options['names']),
            remembered: ImportMatch::of($upload)?->names ?? [],
            dateOrder: ImportDateOrder::tryFrom((string) $options['date_order']) ?? ImportDateOrder::DAY_FIRST,
            decimalMark: ImportDecimalMark::tryFrom((string) $options['decimal_mark']) ?? ImportDecimalMark::DOT,
        ));

        if ($rows === []) {
            $checked->error(null, null, __('The file has no rows to import.'));
        }

        $header = $upload->sheets[$options['sheet']]['rows'][$options['header_row'] - 1] ?? [];
        $ignored = array_filter($header, fn (string $text, int $position) => $text !== '' && ! isset($columns[$position]), ARRAY_FILTER_USE_BOTH);

        return [$checked, [
            'ignored_columns' => array_values(array_unique($ignored)),
            'assumed' => $this->assumed($importer, $columns, $options),
            ...$checked->extra,
        ]];
    }

    /**
     * The formats the user did not choose although a matched column needed one.
     *
     * @param  array<int, string>  $columns
     * @param  array<string, mixed>  $options
     * @return list<string>
     */
    private function assumed(KindImport $importer, array $columns, array $options): array
    {
        $formats = [];
        foreach ($importer->fields() as $field) {
            if ($field->format !== null && in_array($field->key, $columns, true)) {
                $formats[$field->format] = true;
            }
        }

        return array_values(array_filter([
            isset($formats[ImportField::DATE]) && $options['date_order'] === null ? 'date_order' : null,
            isset($formats[ImportField::AMOUNT]) && $options['decimal_mark'] === null ? 'decimal_mark' : null,
        ]));
    }

    /**
     * @param  list<array{field: string, name: string, value: ?string}>  $names
     * @return array<string, array<string, ?string>>
     */
    private function sentNames(array $names): array
    {
        $sent = [];
        foreach ($names as $match) {
            $sent[$match['field']][NameMatcher::key($match['name'])] = $match['value'];
        }

        return $sent;
    }

    /**
     * @param  array<string, mixed>  $facts
     * @return array<string, mixed>
     */
    private function result(CheckedRows $checked, array $facts, bool $checkedOnly): array
    {
        return [
            'checked_only' => $checkedOnly,
            'finished_at' => now()->toJSON(),
            ...$checked->counts(),
            'ignored_columns' => [],
            'assumed' => [],
            'unknown_names' => $checked->names?->unknown() ?? [],
            'matched_names' => $checked->names?->matched() ?? [],
            ...$facts,
            'errors' => $checked->errors(),
        ];
    }

    private function hotel(ImportUpload $upload): Hotel
    {
        return Hotel::findOrFail($upload->hotel_id);
    }
}
