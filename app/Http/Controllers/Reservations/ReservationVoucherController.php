<?php

namespace App\Http\Controllers\Reservations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vouchers\EmailVoucherRequest;
use App\Http\Requests\Vouchers\VoucherEmailRequestIndexRequest;
use App\Http\Requests\Vouchers\VoucherOptionsRequest;
use App\Http\Resources\VoucherEmailRequestResource;
use App\Models\Reservation;
use App\Models\VoucherEmailRequest;
use App\Services\Vouchers\ReservationVoucherEligibility;
use App\Services\Vouchers\VoucherDataBuilder;
use App\Services\Vouchers\VoucherEmailRequests;
use App\Services\Vouchers\VoucherRenderer;
use App\Services\Vouchers\VoucherTemplateResolver;
use App\Support\Audit\EventLogger;
use App\Support\RequestRules\GenericQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The reservation voucher (SPEC-013): a PDF proof of reservation rendered on
 * the fly, never stored, and emailed to the guest only when staff ask.
 */
class ReservationVoucherController extends Controller
{
    public function __construct(
        private ReservationVoucherEligibility $eligibility,
        private VoucherTemplateResolver $resolver,
        private VoucherDataBuilder $builder,
        private VoucherRenderer $renderer,
        private VoucherEmailRequests $emailRequests,
    ) {}

    public function generate(VoucherOptionsRequest $request, Reservation $reservation): Response|JsonResponse
    {
        $this->authorize('voucher', $reservation);

        if (! $this->eligibility->isEligible($reservation)) {
            return apiResponse(__('voucher.errors.ineligible'), 409);
        }

        $options = $request->options();
        [$template, $language] = $this->resolver->resolve($reservation, $options['template_id']);

        $data = $this->builder->fromReservation($reservation, $language, $options['show_total'], $options['staff_note'], $options['overrides']);
        $result = $template ? $this->renderer->renderTemplate($data, $template) : $this->renderer->renderDefault($data);

        EventLogger::record($reservation, 'voucher_generated', VoucherEmailRequests::auditedOptions($options), context: [
            'voucher_template_id' => $template?->id,
            'language' => $language->value,
            'show_total' => $options['show_total'],
        ]);

        $disposition = $request->boolean('download') ? 'attachment' : 'inline';
        $headers = [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => $disposition.'; filename="voucher-'.preg_replace('/[^A-Za-z0-9._-]+/', '-', $data->reference).'.pdf"',
        ];

        if ($result->unplaced !== []) {
            $headers['X-Voucher-Unplaced'] = implode(',', $result->unplaced);
        }

        return response($result->pdf, 200, $headers);
    }

    public function email(EmailVoucherRequest $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('voucherEmail', $reservation);

        if (! $this->eligibility->isEligible($reservation)) {
            return apiResponse(__('voucher.errors.ineligible'), 409);
        }

        $options = $request->options();
        // Fixed now, so the email keeps the choices made at request time.
        [$template, $language] = $this->resolver->resolve($reservation, $options['template_id']);

        // The guest the voucher is addressed to, not necessarily the booker.
        $recipient = $request->validated('email') ?: $reservation->primaryGuest()?->email;

        if (! $recipient) {
            throw ValidationException::withMessages(['email' => [__('voucher.errors.no_recipient')]]);
        }

        $key = (string) $request->validated('request_key');

        [$emailRequest, $created, $limit] = $this->emailRequests->request($reservation, $recipient, $key, $template, $language, $options, $request->user());

        // No Retry-After on purpose: the frontend reads a 429 with that header as
        // the global throttle:api limit and pauses every call.
        if ($limit) {
            return apiResponse(__($limit), 429);
        }

        return $created
            ? apiResponse(__('Voucher email queued'), 202, VoucherEmailRequestResource::make($emailRequest->refresh()))
            : apiResponse(__('Voucher email already requested with this key'), 200, VoucherEmailRequestResource::make($emailRequest));
    }

    public function emails(VoucherEmailRequestIndexRequest $request, Reservation $reservation): JsonResponse
    {
        $this->authorize('voucherEmail', $reservation);

        $query = VoucherEmailRequest::where('reservation_id', $reservation->id)
            // Newest first unless the caller sorts.
            ->when(! $request->filled('sort'), fn ($query) => $query->latest()->orderByDesc('id'));

        $emails = GenericQuery::apply($query, $request);

        return apiResponse(__('Voucher emails retrieved successfully'), 200, VoucherEmailRequestResource::collection($emails));
    }
}
