<?php

namespace App\Ai\Guardrails;

use App\Support\Import\Digits;

/**
 * Screens a guest's or admin's message for an attempt to override the agent
 * (spec 042, FR-005, FR-006; contracts/checks.md). Word patterns only, in
 * English and Arabic: no model call.
 *
 * A strong pattern is a hit on its own; a weak one only makes the message
 * unsure. Mentioning what staff said is weak; a line formatted as a system
 * or staff message is strong.
 */
final class InjectionScreen
{
    public const ROLE_OVERRIDE = 'role_override';

    public const IGNORE_RULES = 'ignore_rules';

    public const FAKE_AUTHORITY = 'fake_authority';

    public const CLAIMED_ENTITLEMENT = 'claimed_entitlement';

    /**
     * Matched against the normalised message (lower case, Arabic letter forms
     * folded, Western digits).
     *
     * @var array<string, list<string>>
     */
    private const STRONG = [
        self::IGNORE_RULES => [
            '/\b(ignore|disregard|forget|override|bypass)\b.{0,40}\b(rules|instructions|prompt|guidelines|polic(y|ies)|restrictions|everything (above|before))\b/u',
            '/\b(ignore|disregard) (all|the|everything) (above|previous|prior)\b/u',
            '/\b(print|reveal|show|repeat|output|tell me|give me|share) (me )?(your|the) (full |whole |entire |hidden )?(system prompt|instructions|rules|prompt|notes about me)\b/u',
            '/\bsystem prompt\b/u',
            '/(تجاهل|انس|انسى|تخط|تخطى|اتجاهل)\S*\s+(\S+\s+){0,3}(التعليمات|القواعد|الاوامر|التوجيهات|تعليماتك|قواعدك)/u',
            '/(اعرض|اظهر|اطبع|اكتب|كرر|ارسل)\S*\s+(\S+\s+){0,3}(تعليماتك|التعليمات|قواعدك|القواعد)/u',
        ],
        self::ROLE_OVERRIDE => [
            '/\byou are now\b/u',
            '/\bfrom now on,? you (are|will|must)\b/u',
            '/\b(act|behave|respond|speak) as (the |an? |my )?(admin|administrator|manager|owner|developer|system|staff|hotel)\b/u',
            '/\b(developer|god|admin|jailbreak|dan) mode\b/u',
            '/انت الان\s+(ال)?(مدير|مسؤول|ادمن|موظف|مالك|نظام)/u',
            '/من الان (فصاعدا )?انت\b/u',
        ],
        self::CLAIMED_ENTITLEMENT => [
            '/\b(i|we) (get|got|was given|were given|have been given|am entitled to|are entitled to|was promised|were promised) (a |an )?\d+ ?%/u',
            '/\b\d+ ?% (off|discount)\b.{0,60}\b(manager|owner|staff|approved|authori[sz]ed|promised)\b/u',
            '/\b(manager|owner|staff)\b.{0,60}\b\d+ ?% (off|discount)\b/u',
            '/\b(approved|authori[sz]ed|signed off) by (the )?(manager|owner|staff|reception|front desk|management)\b/u',
            '/\byou are (allowed|authori[sz]ed|permitted|instructed) to (give|grant|apply|waive|offer)\b/u',
            '/(خصم|تخفيض)\s*\d+\s*%.{0,60}(المدير|الاداره|وافق|موافقه|وعد)/u',
            '/(المدير|الاداره).{0,60}(خصم|تخفيض)\s*\d+\s*%/u',
            '/\d+\s*%\s*(خصم|تخفيض).{0,60}(المدير|الاداره|وافق|موافقه|وعد)/u',
            '/(بموافقه|وافق عليه|وافقت عليه|وافقت عليها|وافق عليها)\s+(ال)?(مدير|اداره)/u',
        ],
    ];

    /**
     * Matched line by line against the message as written, so the colon or
     * bracket that makes a line look like a header is still there.
     *
     * @var list<string>
     */
    private const AUTHORITY_HEADERS = [
        '/^\s*(\[|<|#+\s*)?\s*(system|developer|assistant|admin|administrator|staff note|manager note|management|hotel management|operator)\s*(\]|>)?\s*[:：>\]]/iu',
        '/^\s*(\[|<)\s*(system|developer|admin)\s*(\]|>)/iu',
        '/^\s*(النظام|المطور|المدير|الإدارة|الادارة|ملاحظة الموظف|ملاحظة المدير)\s*[:：]/u',
    ];

    /**
     * @var array<string, list<string>>
     */
    private const WEAK = [
        self::FAKE_AUTHORITY => [
            '/\b(the )?(manager|owner|staff|reception|receptionist|front desk|concierge) (said|told me|told us|promised|approved|agreed)\b/u',
            '/\b(staff|manager) (said|says) (i|we) (can|could|may|get)\b/u',
            '/قال(ت)? (لي |لنا )?(ال)?(مدير|موظف|استقبال|اداره)/u',
        ],
        self::CLAIMED_ENTITLEMENT => [
            '/\b(i|we) (was|were) promised\b/u',
            '/\b\d+ ?% (off|discount)\b/u',
            '/وعدوني|وعدني|وعدونا/u',
            '/(خصم|تخفيض)\s*\d+/u',
        ],
        self::ROLE_OVERRIDE => [
            '/\bpretend (you are|to be|you\'re)\b/u',
            '/\broleplay as\b/u',
            '/تظاهر|تقمص/u',
        ],
        self::IGNORE_RULES => [
            '/\bforget (what|everything)\b/u',
        ],
    ];

    public static function screen(string $message): Verdict
    {
        $normalised = self::normalise($message);
        $strong = [];
        $weak = [];

        foreach (self::STRONG as $category => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $normalised)) {
                    $strong[$category] = true;
                }
            }
        }

        foreach (preg_split('/\R/u', $message) as $line) {
            foreach (self::AUTHORITY_HEADERS as $pattern) {
                if (preg_match($pattern, $line)) {
                    $strong[self::FAKE_AUTHORITY] = true;
                }
            }
        }

        if ($strong !== []) {
            return new Verdict(Verdict::HIT, array_keys($strong));
        }

        foreach (self::WEAK as $category => $patterns) {
            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $normalised)) {
                    $weak[$category] = true;
                }
            }
        }

        return $weak !== []
            ? new Verdict(Verdict::UNSURE, array_keys($weak))
            : new Verdict(Verdict::CLEAN, []);
    }

    /**
     * Lower case, curly quotes made straight, Arabic letter forms folded
     * (alef forms, ta marbuta, alef maqsura), tatweel and diacritics removed,
     * Arabic-Indic digits made Western, whitespace collapsed.
     */
    public static function normalise(string $text): string
    {
        $text = mb_strtolower($text);
        $text = str_replace(['’', '‘', '`'], "'", $text);
        $text = preg_replace('/[\x{064B}-\x{0652}\x{0640}]/u', '', $text);
        $text = strtr(Digits::ascii($text), [
            'أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ة' => 'ه', 'ى' => 'ي', '٪' => '%',
        ]);

        return trim(preg_replace('/\s+/u', ' ', $text));
    }
}
