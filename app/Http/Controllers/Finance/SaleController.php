<?php

namespace App\Http\Controllers\Finance;

use App\Http\Controllers\Controller;
use App\Http\Requests\ImportSalesRequest;
use App\Http\Requests\PayBookingRequest;
use App\Http\Requests\PayReservationRequest;
use App\Http\Requests\SaleIndexRequest;
use App\Http\Requests\SaleStayOptionsRequest;
use App\Http\Requests\StoreSaleRequest;
use App\Http\Requests\VoidSaleRequest;
use App\Http\Resources\SaleResource;
use App\Models\Booking;
use App\Models\Hotel;
use App\Models\Reservation;
use App\Models\Sale;
use App\Models\Stay;
use App\Services\Sales\SaleService;
use App\Support\HotelTime;
use App\Support\RequestRules\GenericQuery;
use App\Support\Sales\SaleImportFile;
use App\Support\Sales\SaleImportTemplate;
use App\Support\Sales\SaleQuery;
use App\Support\Stays\RoomOccupancy;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\Response;

/**
 * What guests bought and what the hotel earned (spec 049).
 *
 * Always the hotel the request works in. There is no edit and no delete: a
 * mistake is voided. The totals and the guest options have no model behind
 * them, so they return plain arrays.
 */
class SaleController extends Controller
{
    private const MAX_STAY_OPTIONS = 20;

    public function __construct(private readonly SaleService $sales) {}

    public function index(SaleIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', Sale::class);

        $sort = $request->validated('sort') ?? '-sold_at';

        $query = SaleQuery::for($this->hotel($request), $request->validated())
            ->with(SaleResource::RELATIONS)
            ->when($request->filled('voided'), fn ($query) => $request->boolean('voided') ? $query->voided() : $query->active())
            ->orderBy(ltrim($sort, '-'), str_starts_with($sort, '-') ? 'desc' : 'asc')
            // Sales at the same moment keep their order from page to page.
            ->orderBy('id');

        return apiResponse(__('Sales fetched successfully.'), 200, SaleResource::collection(GenericQuery::paginate($query, $request)));
    }

    /**
     * Totals by currency and category, for the same filters as the list.
     */
    public function summary(SaleIndexRequest $request): JsonResponse
    {
        $this->authorize('viewAny', Sale::class);

        return apiResponse(__('Sales summary fetched successfully.'), 200, SaleQuery::totals($this->hotel($request), $request->validated()));
    }

    public function show(Sale $sale): JsonResponse
    {
        $this->authorize('view', $sale);

        return $this->respond(__('Sale fetched successfully.'), 200, $sale);
    }

    public function store(StoreSaleRequest $request): JsonResponse
    {
        $this->authorize('create', Sale::class);

        return $this->respond(__('Sale added successfully.'), 201, $this->sales->add($this->hotel($request), $request->user(), $request->validated()));
    }

    /**
     * The guests a sale can be given to: those in the house at the time of
     * sale, by name or room number.
     */
    public function stayOptions(SaleStayOptionsRequest $request): JsonResponse
    {
        $this->authorize('create', Sale::class);

        $hotel = $this->hotel($request);
        $at = HotelTime::read($request->validated('sold_at') ?? now(), $hotel->timezone);
        $search = mb_strtolower(trim((string) $request->validated('search')));
        $occupancy = RoomOccupancy::forPeriod($hotel, $at, $at);

        $options = $occupancy->staysAt($at)
            ->load('guest:id,first_name,last_name')
            ->map(fn (Stay $stay) => [
                'stay_id' => $stay->id,
                'guest_name' => trim("{$stay->guest?->first_name} {$stay->guest?->last_name}") ?: null,
                'room_number' => $occupancy->roomNumberAt($stay, $at),
            ])
            ->filter(fn (array $option) => $search === '' || str_contains(mb_strtolower("{$option['guest_name']} {$option['room_number']}"), $search))
            ->sortBy('room_number', SORT_NATURAL)
            ->take(self::MAX_STAY_OPTIONS)
            ->values();

        return apiResponse(__('Guests fetched successfully.'), 200, $options);
    }

    /**
     * Records the full payment of an activity booking as a sale.
     */
    public function pay(PayBookingRequest $request, Booking $booking): JsonResponse
    {
        $this->authorize('create', Sale::class);
        $this->authorize('view', $booking);

        return $this->respond(__('Booking marked as paid.'), 201, $this->sales->payBooking(
            $booking,
            $request->user(),
            $request->validated('amount'),
            $request->validated('sold_at'),
        ));
    }

    /**
     * Records a payment on a reservation: part of its value, or what is left.
     */
    public function payReservation(PayReservationRequest $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('create', Sale::class);
        $this->authorize('view', $reservation);

        return $this->respond(__('Payment recorded.'), 201, $this->sales->payReservation(
            $reservation,
            $request->user(),
            $request->validated('amount'),
            $request->validated('sold_at'),
            $request->validated('currency'),
            $request->validated('covered_amount'),
        ));
    }

    public function void(VoidSaleRequest $request, Sale $sale): JsonResponse
    {
        $this->authorize('void', $sale);

        return $this->respond(__('Sale voided successfully.'), 200, $this->sales->void($sale, $request->user(), $request->validated('reason')));
    }

    public function importTemplate(): Response
    {
        $this->authorize('create', Sale::class);

        return Excel::download(new SaleImportTemplate, 'sales-template.xlsx');
    }

    /**
     * Adds every sale in a filled-in template, or none: a file with any wrong
     * row is refused with all of them listed.
     */
    public function import(ImportSalesRequest $request): JsonResponse
    {
        $this->authorize('create', Sale::class);

        $hotel = $this->hotel($request);
        $file = SaleImportFile::check($hotel, $request->file('file'));

        if ($file->errors !== []) {
            return apiResponse(__('Nothing was imported. Fix the rows listed and upload the file again.'), 422, ['errors' => $file->errors]);
        }

        return apiResponse(__('Sales imported successfully.'), 200, $this->sales->import($hotel, $request->user(), $file->rows, $file->alreadyImported));
    }

    private function hotel(Request $request): Hotel
    {
        return resolveHotel($request->user()) ?? abort(apiResponse(__('You do not belong to any hotel.'), 403));
    }

    private function respond(string $message, int $code, Sale $sale): JsonResponse
    {
        return apiResponse($message, $code, SaleResource::make($sale->load(SaleResource::RELATIONS)));
    }
}
