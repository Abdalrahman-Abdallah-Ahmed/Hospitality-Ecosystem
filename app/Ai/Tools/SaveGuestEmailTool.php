<?php

namespace App\Ai\Tools;

use App\Ai\Tools\Contracts\ActionKind;
use App\Ai\Tools\Contracts\Performs;
use App\Ai\Tools\Contracts\WritesData;
use App\Models\Guest;
use App\Services\GuestIdentityService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Stringable;

/**
 * Saves the email address a guest gives in chat, so booking updates reach
 * them once WhatsApp's window has closed (spec 048, FR-031 to FR-033).
 *
 * Nobody checked that the address is theirs, so it is marked as typed in chat
 * and never identifies them: otherwise a guest naming someone else's address
 * would later be given that person's reservation (GuestIdentityService).
 */
#[Performs(ActionKind::UPDATE)]
class SaveGuestEmailTool implements Tool, WritesData
{
    public function __construct(
        private readonly Guest $guest,
    ) {}

    public function description(): Stringable|string
    {
        return 'Save the email address this guest gives you, so the hotel can send them updates about their bookings. Only an address the guest typed themselves in this chat. It cannot replace an address the hotel already has.';
    }

    public function handle(Request $request): Stringable|string
    {
        $email = GuestIdentityService::normalizeEmail($request->string('email')->toString());

        if (Validator::make(['email' => $email], ['email' => ['required', 'string', 'email', 'max:255']])->fails()) {
            return 'That is not a valid email address, so nothing was saved. The guest\'s booking is not affected. You may ask them once to check it.';
        }

        $saved = DB::transaction(function () use ($email) {
            $guest = Guest::withoutGlobalScope('hotel')
                ->where('hotel_id', $this->guest->hotel_id)
                ->lockForUpdate()
                ->findOrFail($this->guest->id);

            if (filled($guest->email)) {
                return false;
            }

            return $guest->forceFill(['email' => $email, 'email_from_chat' => true])->save();
        });

        return $saved
            ? 'Saved. Updates about the guest\'s bookings can now also reach them by email.'
            : 'The hotel already has an email address for this guest, so nothing was changed. Staff can change it for them.';
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'email' => $schema->string()->description('The address exactly as the guest typed it.')->required(),
        ];
    }
}
