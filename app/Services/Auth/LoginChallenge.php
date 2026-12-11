<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * The second step of a two-factor login (spec 039, FR-037, FR-043): a random
 * challenge for one user, valid for five minutes and five attempts, used
 * once. Only its hash is a cache key.
 */
class LoginChallenge
{
    private const MINUTES = 5;

    private const ATTEMPTS = 5;

    public function issue(User $user, ?string $deviceName): string
    {
        $challenge = Str::random(40);

        Cache::put($this->key($challenge), [
            'user_id' => $user->getKey(),
            'device_name' => $deviceName,
            'attempts' => 0,
        ], now()->addMinutes(self::MINUTES));

        return $challenge;
    }

    /**
     * The user, when `$verify` accepts the code; null when it doesn't or the
     * challenge is gone (expired, used, or out of attempts).
     *
     * @param  callable(User): bool  $verify
     * @return array{0: User, 1: ?string}|null the user and the device name given at login
     */
    public function attempt(string $challenge, callable $verify): ?array
    {
        $key = $this->key($challenge);

        // One attempt at a time per challenge, so two requests cannot both
        // pass with it before it is forgotten.
        return Cache::lock($key.':lock', 10)->block(5, fn () => $this->attemptLocked($key, $verify));
    }

    /**
     * @param  callable(User): bool  $verify
     * @return array{0: User, 1: ?string}|null
     */
    private function attemptLocked(string $key, callable $verify): ?array
    {
        $state = Cache::get($key);
        $user = $state ? User::find($state['user_id']) : null;

        if (! $user) {
            return null;
        }

        if ($verify($user)) {
            Cache::forget($key);

            return [$user, $state['device_name']];
        }

        $state['attempts']++;
        $state['attempts'] >= self::ATTEMPTS
            ? Cache::forget($key)
            : Cache::put($key, $state, now()->addMinutes(self::MINUTES));

        return null;
    }

    private function key(string $challenge): string
    {
        return 'login-challenge:'.hash('sha256', $challenge);
    }
}
