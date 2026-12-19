<?php declare(strict_types=1);

namespace Tests\Utils\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Primary key.
 *
 * @property string $barcode
 *
 * Attributes
 * @property string $uuid
 * @property string $name
 *
 * Foreign keys
 * @property int $color_id
 */
final class StringKeyModel extends Model
{
    protected $table = 'products';

    protected $primaryKey = 'barcode';

    protected $keyType = 'string';

    public $incrementing = false;

    /** @return \Illuminate\Database\Eloquent\Relations\BelongsTo<\Tests\Utils\Models\Color, $this> */
    public function color(): BelongsTo
    {
        return $this->belongsTo(Color::class);
    }
}
