<?php

use App\Enums\KnowledgeDocumentFailure;
use App\Enums\Permission;
use App\Models\KnowledgeDocument;
use App\Models\User;
use App\Notifications\KnowledgeDocumentNoticeNotification;
use App\Services\Notifications\StaffNotices;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;

/*
| Spec 037, N8 and N10: a knowledge document that could not be indexed, to
| its uploader and to the knowledge_documents.update holders.
*/

uses(RefreshDatabase::class);

beforeEach(function () {
    putenv('API_KEY=test-api-key');
    config(['app.api_key' => 'test-api-key']);
    Notification::fake();
});

/** @return array{0: User, 1: User, 2: User, 3: KnowledgeDocument} */
function kdnDocument(): array
{
    [$hotel] = fdHotel(1);
    $uploader = fdEmployee($hotel, [Permission::KNOWLEDGE_DOCUMENTS_CREATE]);
    $editor = fdEmployee($hotel, [Permission::KNOWLEDGE_DOCUMENTS_UPDATE]);
    $other = fdEmployee($hotel, [Permission::TASKS_VIEW]);
    $document = KnowledgeDocument::create([
        'hotel_id' => $hotel->id,
        'uploaded_by' => $uploader->id,
        'title' => 'House Rules',
        'original_filename' => 'rules.pdf',
        'path' => 'knowledge/'.$hotel->id.'/doc/rules.pdf',
        'mime_type' => 'application/pdf',
        'size' => 10,
        'content_hash' => hash('sha256', uniqid()),
    ]);

    return [$uploader, $editor, $other, $document];
}

it('tells the uploader and the editors on both channels when billing blocked indexing', function (KnowledgeDocumentFailure $failure) {
    [$uploader, $editor, $other, $document] = kdnDocument();

    app(StaffNotices::class)->knowledgeDocumentFailed($document, $failure);
    app(StaffNotices::class)->knowledgeDocumentFailed($document, $failure);

    Notification::assertSentToTimes($uploader, KnowledgeDocumentNoticeNotification::class, 1);
    Notification::assertSentTo([$uploader, $editor], KnowledgeDocumentNoticeNotification::class,
        fn ($n, $channels) => $n->kind()->value === 'knowledge.blocked' && $channels === ['database', 'mail']);
    Notification::assertNotSentTo($other, KnowledgeDocumentNoticeNotification::class);
})->with([
    'credits' => KnowledgeDocumentFailure::CREDITS_EXHAUSTED,
    'subscription' => KnowledgeDocumentFailure::SUBSCRIPTION_INACTIVE,
    'usage limit' => KnowledgeDocumentFailure::USAGE_LIMIT_REACHED,
]);

it('tells them in the inbox only about any other failure, with the reason', function () {
    [$uploader, , , $document] = kdnDocument();

    app(StaffNotices::class)->knowledgeDocumentFailed($document, KnowledgeDocumentFailure::ENCRYPTED);

    Notification::assertSentTo($uploader, KnowledgeDocumentNoticeNotification::class, function ($n, $channels) use ($uploader) {
        return $n->kind()->value === 'knowledge.failed'
            && $channels === ['database']
            && str_contains($n->toArray($uploader)['body'], KnowledgeDocumentFailure::ENCRYPTED->message());
    });
});

it('tells nobody about a global document', function () {
    [, , , $document] = kdnDocument();
    $document->forceFill(['hotel_id' => null]);

    app(StaffNotices::class)->knowledgeDocumentFailed($document, KnowledgeDocumentFailure::CREDITS_EXHAUSTED);

    Notification::assertNothingSent();
});
