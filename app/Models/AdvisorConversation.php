<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\ConversationChannel;
use Illuminate\Database\Eloquent\SoftDeletes;
use Laravel\Ai\Models\Conversation;

/**
 * An admin's chat with the Advisor, as the history lists it (spec 043).
 *
 * The same row the laravel/ai package stores, seen through the hotel scope and
 * a soft delete. Every dashboard path that names an advisor conversation goes
 * through this model, so a deleted one is not found. The package's own store
 * ignores `deleted_at`: it only keeps touching a conversation whose reply was
 * already running when it was deleted, and never brings it back.
 *
 * Rows are created by AdvisorTurn through the package store, never through
 * this model. Guest and evaluation conversations have no channel and are
 * never reached from here.
 */
class AdvisorConversation extends Conversation
{
    use BelongsToHotel;
    use SoftDeletes;

    /** The longest title, automatic or renamed, counting any "..." (spec 043). */
    public const TITLE_LENGTH = 50;

    protected $guarded = ['*'];

    protected $casts = [
        'channel' => ConversationChannel::class,
    ];
}
