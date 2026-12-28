<?php

namespace App\Support\Export;

use App\Support\Localization\Locale;
use Maatwebsite\Excel\Events\AfterSheet;

/**
 * Sets a sheet written in Arabic right to left (spec 053). For exports that
 * implement Maatwebsite's WithEvents.
 */
trait ReadsRightToLeft
{
    /** @return array<class-string, callable> */
    public function registerEvents(): array
    {
        return [
            AfterSheet::class => fn (AfterSheet $event) => $event->sheet->getDelegate()->setRightToLeft(Locale::isRtl()),
        ];
    }
}
