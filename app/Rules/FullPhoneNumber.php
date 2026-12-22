<?php

namespace App\Rules;

use App\Support\PhoneNormalizer;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A phone number that can be saved with its country code (spec 047), checked
 * in a request. The models do the saving; this exists where the model would
 * speak of a different field: at sign-up the hotel is created after the user,
 * so its error would come back as `phone` instead of `hotel.phone`.
 */
class FullPhoneNumber implements ValidationRule
{
    /**
     * @param  ?string  $country  the country a number typed without one belongs to
     * @param  bool  $allowShort  accept a 3 to 6 digit hotline, as typed
     */
    public function __construct(
        private readonly ?string $country,
        private readonly bool $allowShort = false,
    ) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || trim($value) === '') {
            return;
        }

        if ($this->allowShort && PhoneNormalizer::isShortNumber($value)) {
            return;
        }

        $result = PhoneNormalizer::normalize($value, $this->country);

        if ($result['problem'] !== null) {
            $fail($result['problem']->message());
        }
    }
}
