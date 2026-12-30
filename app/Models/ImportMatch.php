<?php

namespace App\Models;

use App\Concerns\BelongsToHotel;
use App\Enums\ImportKind;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * How a hotel last matched one kind of file (spec 055): normalized heading =>
 * field, or null for a column left unmatched on purpose, and the names in its
 * cells => the hotel's own. Suggested for its next file of that kind.
 */
class ImportMatch extends Model
{
    use BelongsToHotel, HasUuids;

    protected $keyType = 'string';

    public $incrementing = false;

    protected $fillable = [
        'hotel_id',
        'kind',
        'header_row',
        'columns',
        'names',
        'date_order',
        'decimal_mark',
        'updated_by',
    ];

    protected $casts = [
        'kind' => ImportKind::class,
        'header_row' => 'integer',
        'columns' => 'array',
        'names' => 'array',
    ];

    public static function of(ImportUpload $upload): ?self
    {
        return self::where('hotel_id', $upload->hotel_id)->where('kind', $upload->kind)->first();
    }
}
