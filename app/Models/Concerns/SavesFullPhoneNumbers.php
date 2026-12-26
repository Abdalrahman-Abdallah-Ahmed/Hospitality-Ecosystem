<?php

namespace App\Models\Concerns;

use App\Support\PhoneNormalizer;
use App\Support\PhoneNumber;
use Illuminate\Validation\ValidationException;

/**
 * A phone number is saved with its country code, or not saved (spec 047).
 *
 * Whoever writes the model, whether a screen, the Admin AI, an import or a
 * service, goes through here, so no entry point can leave an incomplete number
 * behind: WhatsApp sends "201121212122" and compares it with what is saved.
 *
 * - A number that was typed or changed is completed with the country of the
 *   hotel it belongs to, or refused with a ValidationException on its column.
 * - A number that was not changed is completed when it can be, and otherwise
 *   left as it is, so a record that holds an old incomplete number can still
 *   be saved (FR-009).
 *
 * Runs on `saving`, which fires before the model's own hooks (the guest's
 * identity hash) and before BelongsToHotel stamps the hotel on a new row.
 */
trait SavesFullPhoneNumbers
{
    public static function bootSavesFullPhoneNumbers(): void
    {
        static::saving(fn (self $model) => $model->saveFullPhoneNumbers());
    }

    /** @return list<string> */
    abstract protected function phoneColumns(): array;

    /** The country a number typed without one belongs to, or null. */
    abstract protected function countryForPhones(): ?string;

    /** A 3 to 6 digit hotline kept as typed: only a hotel's contact phone. */
    protected function allowsShortPhone(string $column): bool
    {
        return false;
    }

    /** Whether somebody else already holds this full number (digits only). */
    protected function phoneIsTaken(string $column, string $digits): bool
    {
        return false;
    }

    private function saveFullPhoneNumbers(): void
    {
        $country = false;

        foreach ($this->phoneColumns() as $column) {
            $typed = trim((string) $this->getAttribute($column));

            if ($typed === '') {
                $this->setAttribute($column, null);

                continue;
            }

            $changed = ! $this->exists || $this->isDirty($column);

            // Already full and not touched: nothing to read or look up.
            if (! $changed && str_starts_with($typed, '+')) {
                continue;
            }

            if ($changed && $this->allowsShortPhone($column) && PhoneNormalizer::isShortNumber($typed)) {
                $this->setAttribute($column, $typed);

                continue;
            }

            // One lookup at most, and none for a number that names its country.
            if (PhoneNormalizer::isInternational($typed)) {
                $result = PhoneNormalizer::normalize($typed, null);
            } else {
                $country = $country === false ? $this->countryForPhones() : $country;
                $result = PhoneNormalizer::normalize($typed, $country);
            }

            $refusal = $result['problem']?->message()
                ?? ($this->phoneIsTaken($column, (string) PhoneNumber::digits($result['phone']))
                    ? __('validation.unique', ['attribute' => __("validation.attributes.{$column}")])
                    : null);

            if ($refusal !== null) {
                // A number left untouched is never refused: the record must stay savable.
                if ($changed) {
                    throw ValidationException::withMessages([$column => $refusal]);
                }

                continue;
            }

            $this->setAttribute($column, $result['phone']);
        }
    }
}
