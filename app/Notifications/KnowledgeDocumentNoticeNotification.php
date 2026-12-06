<?php

namespace App\Notifications;

use App\Enums\KnowledgeDocumentFailure;
use App\Enums\NotificationKind;
use App\Models\KnowledgeDocument;
use App\Notifications\Concerns\RoutedByKind;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * A knowledge document failed to index (spec 037): blocked by credits or the
 * subscription (N8, inbox and email), or failed for another reason (N10,
 * inbox only). Told to the uploader and to the holders of
 * knowledge_documents.update.
 */
class KnowledgeDocumentNoticeNotification extends Notification implements ShouldQueue
{
    use Queueable, RoutedByKind;

    public bool $deleteWhenMissingModels = true;

    public function __construct(public KnowledgeDocument $document, public KnowledgeDocumentFailure $failure)
    {
        $this->afterCommit();
    }

    /** Failures only the account can fix, by adding credits or choosing a plan. */
    public static function kindFor(KnowledgeDocumentFailure $failure): NotificationKind
    {
        return match ($failure) {
            KnowledgeDocumentFailure::CREDITS_EXHAUSTED,
            KnowledgeDocumentFailure::SUBSCRIPTION_INACTIVE,
            KnowledgeDocumentFailure::USAGE_LIMIT_REACHED => NotificationKind::KNOWLEDGE_BLOCKED,
            default => NotificationKind::KNOWLEDGE_FAILED,
        };
    }

    public function kind(): NotificationKind
    {
        return self::kindFor($this->failure);
    }

    public function hotelId(): ?string
    {
        return $this->document->hotel_id;
    }

    public function title(): string
    {
        return $this->kind() === NotificationKind::KNOWLEDGE_BLOCKED
            ? __('notifications.knowledge_blocked_title')
            : __('notifications.knowledge_failed_title');
    }

    public function body(): string
    {
        $replace = [
            'name' => $this->document->title ?? $this->document->original_filename,
            'hotel' => $this->hotelName(),
        ];

        return $this->kind() === NotificationKind::KNOWLEDGE_BLOCKED
            ? __('notifications.knowledge_blocked_body', $replace)
            : __('notifications.knowledge_failed_body', [...$replace, 'reason' => $this->failure->message()]);
    }

    public function link(): ?array
    {
        return ['resource' => 'knowledge-documents', 'id' => $this->document->id];
    }

    public function extra(): array
    {
        return ['failure' => $this->failure->value];
    }
}
