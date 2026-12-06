<?php

namespace App\Jobs\Billing;

use App\Enums\GatewayEventStatus;
use App\Enums\QueueLane;
use App\Models\GatewayEvent;
use App\Services\Billing\GatewayEvents;
use App\Support\Observability\PlatformAlerts;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Applies one stored provider event (spec 036, R2). The webhook answers at
 * once and leaves the work here. Idempotent: an event that is no longer
 * `received` is skipped, so a retried or duplicate job changes nothing.
 *
 * Account-level billing data, so it runs outside any hotel's tenant context.
 */
class ProcessGatewayEventJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public int $timeout = 120;

    public function __construct(public string $eventId)
    {
        $this->onQueue(QueueLane::DEFAULT->value);
    }

    public function handle(GatewayEvents $events): void
    {
        DB::transaction(function () use ($events) {
            $event = GatewayEvent::query()->lockForUpdate()->find($this->eventId);

            if (! $event || $event->status !== GatewayEventStatus::RECEIVED) {
                return;
            }

            $events->apply($event);
        });
    }

    public function failed(?Throwable $e): void
    {
        $event = GatewayEvent::query()->find($this->eventId);

        if (! $event || $event->status !== GatewayEventStatus::RECEIVED) {
            return;
        }

        $event->forceFill(['status' => GatewayEventStatus::FAILED, 'error' => $e?->getMessage(), 'processed_at' => now()])->save();

        PlatformAlerts::send("billing:gateway:failed:{$event->id}", 60, 'A payment event could not be processed', [
            "Provider: {$event->provider}, event: {$event->provider_event_id}, type: {$event->type->value}",
            'Error: '.($e?->getMessage() ?? 'unknown'),
        ]);
    }
}
