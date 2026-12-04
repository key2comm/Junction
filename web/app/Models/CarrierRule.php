<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A carrier rule (carrier page → Carrier rules): changes the number sent to
 * that one carrier. It matches a dialled number that starts with cut_digits
 * (empty: any) and whose length is within min_length..max_length (null: no
 * limit); the number sent is add_digits plus the rest of the number. The
 * longest matching cut wins, and replaces the carrier's strip digits; the
 * carrier's tech prefix still goes in front. softswitch_route() applies them
 * live, so nothing needs syncing.
 */
#[Fillable(['trunk_id', 'enabled', 'name', 'cut_digits', 'add_digits', 'min_length', 'max_length'])]
class CarrierRule extends Model
{
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'min_length' => 'integer',
            'max_length' => 'integer',
        ];
    }

    public function trunk(): BelongsTo
    {
        return $this->belongsTo(Trunk::class);
    }

    public function matches(string $number): bool
    {
        $length = strlen($number);

        return $this->enabled && str_starts_with($number, $this->cut_digits)
            && ($this->min_length === null || $length >= $this->min_length)
            && ($this->max_length === null || $length <= $this->max_length);
    }

    public function apply(string $number): string
    {
        return $this->add_digits.substr($number, strlen($this->cut_digits));
    }
}
