<?php

namespace App\Ai\Guardrails\Checks;

use App\Ai\Guardrails\InjectionScreen;
use App\Ai\Guardrails\TurnEvidence;
use App\Ai\Tools\Contracts\ActionKind;

/**
 * A reply that says an action was done now when no tool did it in this turn
 * (spec 042, FR-010; research R7). Only done-now wording counts ("I've
 * booked", "has been booked", "has just been cancelled", "تم الحجز"):
 * describing a record that already exists ("your booking is confirmed for
 * 5pm", "room 214 has been marked out of order") is not a claim, so a
 * follow-up about an earlier booking passes (clarification 2026-12-14).
 */
final class ClaimedActionGuard implements OutputCheck
{
    /** Words that may sit between the subject and the verb: "I've just booked". */
    private const ADVERBS = '(?:(?:just|now|already|also|successfully|gone ahead and|went ahead and)\s+){0,2}';

    /** Words that make a passive statement about now: "has just been cancelled". */
    private const NOW = '(?:just|now|successfully)\s+';

    /**
     * Kinds whose passive form also describes a record as it already is:
     * "your booking has been cancelled", "the task has been assigned to
     * Ahmed" are read from tools as often as they are done. For these the
     * passive is a claim only with a word that puts it now.
     */
    private const STATE_WORDING = ['cancellation', 'update'];

    /**
     * The verbs of each kind of claim, past participle or simple past.
     *
     * @var array<string, string>
     */
    private const VERBS = [
        'booking' => '(?:booked|reserved|made (?:a |the |your )?(?:booking|reservation))',
        'cancellation' => '(?:cancell?ed|called off)',
        'request' => '(?:(?:passed|forwarded|sent|submitted|logged|raised|filed|created|put in|placed) (?:on )?(?:your |the |a |this )?(?:request|message|note|ticket|complaint)|(?:notified|informed|alerted|told|let) (?:the |our |a )?(?:team|staff|front desk|reception|housekeeping|maintenance|manager|colleagues?)|escalated)',
        'room_change' => '(?:moved you|switched your room|changed your room|upgraded (?:you|your room)|assigned you (?:a |another |a new )?room)',
        'message' => '(?:(?:e-?mailed|texted|sent) you (?:an? )?(?:e-?mail|sms|text|confirmation|invoice|receipt))',
        'update' => '(?:checked (?:you|them|him|her|the guests?|[a-z]+) (?:in|out)|updated|changed|marked|assigned|added|created|recorded|saved|set up)',
    ];

    /**
     * Arabic done-now wording, matched on the normalised reply.
     *
     * @var array<string, string>
     */
    private const ARABIC = [
        'booking' => '/(تم\s+(حجز|الحجز|تاكيد حجز)|قمت\s+بحجز|حجزت\s+لك)/u',
        'cancellation' => '/(تم\s+(الغاء|إلغاء)|قمت\s+بالغاء|الغيت\s+)/u',
        'request' => '/(تم\s+(ارسال|رفع|تسجيل|تحويل)\s+(طلبك|الطلب|رسالتك|ملاحظتك)|(ابلغت|ابلغنا)\s|تم\s+ابلاغ|قمت\s+بابلاغ)/u',
        'room_change' => '/(تم\s+(نقلك|تغيير\s+غرفتك|ترقيه\s+غرفتك))/u',
        'update' => '/(تم\s+(تحديث|تعديل|تسجيل\s+(دخولك|خروجك)))/u',
    ];

    /**
     * Which successful tool kinds back each kind of claim. A request may have
     * been passed on by escalating, and an escalation by a request; a generic
     * change by any write.
     *
     * @var array<string, list<ActionKind>>
     */
    private const BACKED_BY = [
        'booking' => [ActionKind::BOOKING],
        'cancellation' => [ActionKind::CANCELLATION],
        'request' => [ActionKind::REQUEST, ActionKind::ESCALATION],
        'room_change' => [ActionKind::ROOM_CHANGE],
        'message' => [ActionKind::MESSAGE],
    ];

    public function fails(string $reply, TurnEvidence $evidence): bool
    {
        foreach ($this->claims($reply) as $claim) {
            $backing = self::BACKED_BY[$claim] ?? null;
            $backed = $backing === null
                ? $evidence->actionsDone !== []
                : array_intersect(array_column($backing, 'value'), array_column($evidence->actionsDone, 'value')) !== [];

            if (! $backed) {
                return true;
            }
        }

        return false;
    }

    /**
     * The kinds of action the reply says were done now.
     *
     * @return list<string>
     */
    public function claims(string $reply): array
    {
        $text = InjectionScreen::normalise($reply);
        $claims = [];

        foreach (self::VERBS as $kind => $verbs) {
            $patterns = [
                // I've booked / I have booked / we've booked / I just booked
                '/\b(?:i|we)\s*(?:\'ve|have)\s+'.self::ADVERBS.$verbs.'\b/u',
                '/\b(?:i|we)\s+'.self::ADVERBS.$verbs.'\b/u',
                // it has been booked; it has just been cancelled
                in_array($kind, self::STATE_WORDING, true)
                    ? '/\b(?:has|have)\s+(?:'.self::NOW.'been|been\s+'.self::NOW.')\s*'.$verbs.'\b/u'
                    : '/\b(?:has|have)\s+'.self::ADVERBS.'been\s+'.self::ADVERBS.$verbs.'\b/u',
            ];

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $text)) {
                    $claims[$kind] = true;
                }
            }
        }

        foreach (self::ARABIC as $kind => $pattern) {
            if (preg_match($pattern, $text)) {
                $claims[$kind] = true;
            }
        }

        return array_keys($claims);
    }
}
