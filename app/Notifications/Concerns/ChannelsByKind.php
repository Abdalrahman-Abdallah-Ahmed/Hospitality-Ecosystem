<?php

namespace App\Notifications\Concerns;

use App\Enums\NotificationKind;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Channels from the notice's kind and the user's email preference (spec 037,
 * FR-007, FR-014 – FR-016), with retries and a logged failure (FR-012). The
 * billing notices use this alone; every other staff notice uses RoutedByKind,
 * which adds the delivery-time recheck.
 */
trait ChannelsByKind
{
    /** Attempts per channel before the notice is given up. */
    public int $tries = 3;

    /** @var list<int> seconds between attempts */
    public array $backoff = [10, 60];

    abstract public function kind(): NotificationKind;

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        $kind = $this->kind();

        return array_values(array_filter(
            $kind->channels(),
            fn (string $channel) => $channel !== 'mail' || $notifiable->wantsEmail($kind),
        ));
    }

    /** No notice text in the log: only what and to whom. */
    public function failed(Throwable $exception): void
    {
        Log::warning('A notification could not be delivered.', [
            'kind' => $this->kind()->value,
            'exception' => $exception::class,
        ]);
    }
}
