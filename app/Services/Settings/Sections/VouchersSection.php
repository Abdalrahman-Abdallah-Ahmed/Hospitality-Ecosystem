<?php

namespace App\Services\Settings\Sections;

use App\Enums\VoucherLanguage;
use App\Models\Hotel;
use App\Models\HotelGroup;
use App\Models\VoucherTemplate;
use App\Services\Settings\SettingsSectionHandler;
use App\Services\Vouchers\VoucherTemplateService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;

/**
 * The Vouchers section (spec 039, FR-050). `default_templates` is not stored
 * here: it is each language's `is_default` voucher template, the same default
 * the voucher templates screen sets, written through VoucherTemplateService.
 */
class VouchersSection extends SettingsSectionHandler
{
    public function __construct(private readonly VoucherTemplateService $templates) {}

    public function before(Hotel|HotelGroup $subject, array $values, array $next): array
    {
        if (array_key_exists('default_templates', $values)) {
            /** @var Hotel $subject */
            TenantContext::runForHotel($subject->getKey(), fn () => $this->setDefaults((array) $values['default_templates']));
            unset($values['default_templates']);
        }

        return $values;
    }

    public function derived(Hotel|HotelGroup $subject): array
    {
        return $subject instanceof Hotel ? ['default_templates' => self::defaults($subject)] : [];
    }

    /**
     * The default template id per language, as the section shows it.
     *
     * @return array<string, ?string>
     */
    public static function defaults(Hotel $hotel): array
    {
        return TenantContext::runForHotel($hotel->getKey(), fn () => collect(VoucherLanguage::cases())
            ->mapWithKeys(fn (VoucherLanguage $language) => [
                $language->value => VoucherTemplate::query()->defaultFor($language)->value('id'),
            ])
            ->all());
    }

    /** @param array<string, ?string> $defaults */
    private function setDefaults(array $defaults): void
    {
        foreach ($defaults as $language => $templateId) {
            $language = VoucherLanguage::tryFrom((string) $language)
                ?? throw ValidationException::withMessages(['values.default_templates' => __('Unknown voucher language [:language].', ['language' => $language])]);

            if ($templateId === null) {
                VoucherTemplate::query()->defaultFor($language)->get()
                    ->each(fn (VoucherTemplate $template) => $this->templates->update($template, ['is_default' => false]));

                continue;
            }

            $template = VoucherTemplate::query()->whereKey($templateId)->where('language', $language->value)->first()
                ?? throw ValidationException::withMessages([
                    "values.default_templates.{$language->value}" => __('Choose one of this hotel\'s voucher templates in that language.'),
                ]);

            $this->templates->update($template, ['is_default' => true]);
        }
    }
}
