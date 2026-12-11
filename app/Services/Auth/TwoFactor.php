<?php

namespace App\Services\Auth;

use App\Models\User;
use App\Notifications\TwoFactorResetNotification;
use App\Services\Notifications\NotificationRecipients;
use App\Services\Notifications\StaffNotices;
use App\Support\Audit\EventLogger;
use App\Support\Settings\AccountSettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PragmaRX\Google2FA\Google2FA;

/**
 * Two-factor login with an authenticator app (spec 039, FR-036 – FR-039,
 * research R11). The only writer of the two-factor columns. The secret is
 * stored encrypted and never logged; recovery codes are shown once and kept
 * only as hashes, each usable once.
 */
class TwoFactor
{
    private const RECOVERY_CODES = 8;

    public function __construct(
        private readonly Google2FA $google2fa,
        private readonly StaffNotices $notices,
        private readonly NotificationRecipients $recipients,
    ) {}

    /**
     * A new secret, stored but not yet confirmed, and the URI for the app's QR
     * code. Null when two-factor is already on.
     *
     * @return array{otpauth_uri: string, secret: string}|null
     */
    public function start(User $user): ?array
    {
        if ($user->hasTwoFactor()) {
            return null;
        }

        $secret = $this->google2fa->generateSecretKey(32);
        $user->forceFill(['two_factor_secret' => $secret, 'two_factor_recovery_codes' => null])->save();

        return [
            'otpauth_uri' => $this->google2fa->getQRCodeUrl((string) config('app.name'), $user->email, $secret),
            'secret' => $secret,
        ];
    }

    /**
     * Turns two-factor on with a first valid code. Returns the recovery codes,
     * shown this once, or null for a wrong code or nothing started.
     *
     * @return list<string>|null
     */
    public function confirm(User $user, string $code): ?array
    {
        if ($user->hasTwoFactor() || ! $user->two_factor_secret || ! $this->validCode($user, $code)) {
            return null;
        }

        $codes = $this->newRecoveryCodes($user, ['two_factor_confirmed_at' => now()]);
        EventLogger::record($user, 'two_factor_enabled');

        return $codes;
    }

    /**
     * Whether the user must have two-factor: an admin, or the owner, of an
     * account whose owner requires it (FR-038). Employees never must.
     */
    public function required(User $user): bool
    {
        if (! $user->isAdmin() && ! $user->isOwner()) {
            return false;
        }

        $account = $user->account();

        return $account !== null && (bool) AccountSettings::for($account)->get('security.require_two_factor_for_admins');
    }

    /** A valid authenticator code, or an unused recovery code (used up here). */
    public function verify(User $user, ?string $code, ?string $recoveryCode): bool
    {
        if (! $user->hasTwoFactor()) {
            return false;
        }

        if ($code !== null) {
            return $this->validCode($user, $code);
        }

        return $recoveryCode !== null && $this->useRecoveryCode($user, $recoveryCode);
    }

    /** @return list<string> */
    public function regenerateCodes(User $user): array
    {
        $codes = $this->newRecoveryCodes($user);
        EventLogger::record($user, 'recovery_codes_regenerated');

        return $codes;
    }

    public function disable(User $user): void
    {
        $this->clear($user);
        EventLogger::record($user, 'two_factor_disabled');
    }

    /** Another user's two-factor, reset by someone allowed to edit them (FR-039). */
    public function reset(User $target, User $actor): void
    {
        $this->clear($target);
        $this->holdToRule($target);
        EventLogger::record($target, 'two_factor_reset', context: ['reset_by' => $actor->getKey()]);

        $this->notices->deliver(
            'two-factor-reset:'.$target->getKey().':'.now()->getTimestamp(),
            $this->recipients->account($target),
            new TwoFactorResetNotification($actor->name),
        );
    }

    /**
     * A code from a later time step than the last one this user used, so an
     * observed code cannot be used again. Under a lock per user, so two
     * requests cannot both take the same step.
     */
    /**
     * Cuts the user's sessions down to enrol-only when the rule now applies to
     * them and they have not enrolled: the same token a login would give them
     * (FR-038). A support session is left alone; it cannot enrol.
     */
    public function holdToRule(User $user): void
    {
        if ($user->hasTwoFactor() || ! $this->required($user)) {
            return;
        }

        $user->tokens()->whereNull('impersonator_id')->update(['abilities' => json_encode([SessionIssuer::ENROL_ONLY])]);
    }

    private function validCode(User $user, string $code): bool
    {
        $key = 'two-factor-step:'.$user->getKey();

        return (bool) Cache::lock($key.':lock', 10)->block(5, function () use ($user, $code, $key) {
            // Never null: with no previous step the library answers true, not the step.
            $step = $this->google2fa->verifyKeyNewer((string) $user->two_factor_secret, $code, (int) Cache::get($key, 0), 1);

            if ($step === false) {
                return false;
            }

            // Past the ±1-step window, an old step can no longer verify.
            Cache::put($key, $step, now()->addMinutes(5));

            return true;
        });
    }

    /** Under the user's row lock, so a code cannot be used twice at once. */
    private function useRecoveryCode(User $user, string $given): bool
    {
        return DB::transaction(function () use ($user, $given) {
            $locked = User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();
            $hashes = (array) $locked->two_factor_recovery_codes;

            foreach ($hashes as $i => $hash) {
                if (Hash::check($given, $hash)) {
                    unset($hashes[$i]);
                    $locked->forceFill(['two_factor_recovery_codes' => array_values($hashes)])->save();

                    return true;
                }
            }

            return false;
        });
    }

    /**
     * @param  array<string, mixed>  $also
     * @return list<string>
     */
    private function newRecoveryCodes(User $user, array $also = []): array
    {
        $codes = array_map(fn () => Str::lower(Str::random(10)), range(1, self::RECOVERY_CODES));

        $user->forceFill([
            'two_factor_recovery_codes' => array_map(fn (string $code) => Hash::make($code), $codes),
            ...$also,
        ])->save();

        return $codes;
    }

    private function clear(User $user): void
    {
        $user->forceFill([
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ])->save();
    }
}
