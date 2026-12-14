<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Catálogo de parámetros de signos vitales y antropometría (#24).
 *
 * @property string $code
 * @property string $label
 * @property string $unit
 * @property bool $is_numeric
 * @property float|null $plausible_min
 * @property float|null $plausible_max
 * @property float|null $normal_min
 * @property float|null $normal_max
 * @property int $sort_order
 * @property bool $is_active
 */
class ObservationCode extends Model
{
    protected $table = 'observation_codes';

    protected $primaryKey = 'code';

    public $incrementing = false;

    protected $keyType = 'string';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'is_numeric' => 'boolean',
            'is_active' => 'boolean',
            'plausible_min' => 'float',
            'plausible_max' => 'float',
            'normal_min' => 'float',
            'normal_max' => 'float',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return Collection<int, ObservationCode>
     */
    public static function activeCatalog(): Collection
    {
        return self::query()
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();
    }
}
