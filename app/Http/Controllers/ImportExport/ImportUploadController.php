<?php

namespace App\Http\Controllers\ImportExport;

use App\Enums\ImportKind;
use App\Enums\ImportUploadStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ImportUploadIndexRequest;
use App\Http\Requests\RunImportRequest;
use App\Http\Requests\ShowImportUploadRequest;
use App\Http\Requests\StoreImportUploadRequest;
use App\Http\Resources\ImportUploadResource;
use App\Models\ImportUpload;
use App\Services\Imports\ImportRunner;
use App\Support\Import\ImportScreenBuilder;
use App\Support\Import\Reservations\ImportFailed;
use App\Support\Import\SheetReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Imports of rooms, activities and sales from any spreadsheet (spec 055): upload
 * a file, match its columns, check it, and import it in the background.
 */
class ImportUploadController extends Controller
{
    public function __construct(
        private readonly ImportRunner $runner,
        private readonly ImportScreenBuilder $screen,
    ) {}

    public function store(StoreImportUploadRequest $request, SheetReader $reader): JsonResponse
    {
        $kind = $request->enum('kind', ImportKind::class);
        $this->authorize('create', [ImportUpload::class, $kind]);
        $hotel = resolveHotel($request->user()) ?? abort(apiResponse(__('You do not belong to any hotel.'), 403));

        // Read before storing, so an unusable file leaves nothing behind.
        $file = $request->file('file');
        $sheets = $this->sheets($reader, $file);

        $id = (string) Str::uuid7();
        $extension = strtolower($file->getClientOriginalExtension() ?: 'csv');

        $upload = (new ImportUpload)->forceFill(['id' => $id])->fill([
            'hotel_id' => $hotel->id,
            'kind' => $kind,
            'uploaded_by' => $request->user()->id,
            'file_name' => Str::limit($file->getClientOriginalName(), 250, ''),
            'file_path' => $file->storeAs("imports/{$hotel->id}", "{$id}.{$extension}", ImportUpload::disk()),
            'sheets' => $sheets,
            'expires_at' => now()->addHours(config('imports.ttl_hours')),
        ]);
        $upload->save();

        return $this->respond(__('Upload ready to match.'), 201, $upload);
    }

    public function index(ImportUploadIndexRequest $request): JsonResponse
    {
        $kind = $request->enum('kind', ImportKind::class);
        $this->authorize('viewAny', [ImportUpload::class, $kind]);

        $uploads = ImportUpload::query()
            // Not the sample rows and choices, which only the screen shows.
            ->select(['id', 'hotel_id', 'kind', 'uploaded_by', 'file_name', 'status', 'result', 'created_at', 'expires_at'])
            ->unexpired()
            ->where('kind', $kind)
            ->with('uploader')
            ->latest()
            ->orderByDesc('id')
            ->paginate($request->integer('per_page', 15));

        return apiResponse(__('Import uploads fetched successfully.'), 200, ImportUploadResource::collection($uploads));
    }

    public function show(ShowImportUploadRequest $request, ImportUpload $importUpload): JsonResponse
    {
        $number = fn (string $key) => $request->validated($key) === null ? null : (int) $request->validated($key);

        return $this->respond(__('Upload fetched successfully.'), 200, $importUpload, $number('sheet'), $number('header_row'));
    }

    public function check(RunImportRequest $request, ImportUpload $importUpload): JsonResponse
    {
        $this->runner->check($importUpload, $request->options(), $request->user());

        return $this->respond(__('The file was checked. Nothing was saved.'), 200, $importUpload);
    }

    public function import(RunImportRequest $request, ImportUpload $importUpload): JsonResponse
    {
        $this->runner->queue($importUpload, $request->options(), $request->user());

        return $this->respond(__('Import started.'), 202, $importUpload->refresh());
    }

    public function destroy(ImportUpload $importUpload): JsonResponse
    {
        $this->authorize('use', $importUpload);

        $this->runner->discard($importUpload);

        return apiResponse(__('Upload discarded.'), 200);
    }

    /**
     * @return list<array{name: string, last_row: int, rows: list<list<string>>}>
     */
    private function sheets(SheetReader $reader, mixed $file): array
    {
        try {
            $sheets = $reader->heads($file, null, config('imports.head_rows'), config('imports.max_sheets'), formulas: true);
        } catch (ImportFailed $e) {
            throw ValidationException::withMessages(['file' => $e->getMessage()]);
        }

        if (array_filter($sheets, ImportScreenBuilder::fits(...)) === []) {
            throw ValidationException::withMessages(['file' => array_sum(array_column($sheets, 'last_row')) === 0
                ? __('The file is empty.')
                : __('The file has more than :max rows. Split it and upload each part.', ['max' => number_format(config('imports.max_rows'))])]);
        }

        return $sheets;
    }

    private function respond(string $message, int $code, ImportUpload $upload, ?int $sheet = null, ?int $headerRow = null): JsonResponse
    {
        $screen = $upload->status === ImportUploadStatus::IMPORTED ? null : $this->screen->build($upload, $sheet, $headerRow);

        return apiResponse($message, $code, ImportUploadResource::make($upload->load('uploader'))->withScreen($screen));
    }
}
