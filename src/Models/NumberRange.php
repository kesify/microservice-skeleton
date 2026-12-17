<?php

namespace Kesify\MicroserviceSkeleton\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class NumberRange extends Model
{
    use HasFactory;

    protected $connection = 'organization';

    protected $fillable = [
        'name',
        'number',
        'offset',
        'prefix',
        'suffix',
    ];

    protected $appends = ['formatted_prefix', 'formatted_suffix'];

    public function increase(): int
    {
        $this->increment('number');

        return (int) $this->number;
    }

    public function decrease(): int
    {
        $this->decrement('number');

        return (int) $this->number;
    }

    private function formatPlaceholders(?string $value): string
    {
        $now = now();

        return str_replace(
            ['{YYYY}', '{MM}'],
            [$now->format('Y'), $now->format('m')],
            (string) $value
        );
    }

    public function getFormattedPrefixAttribute(): string
    {
        return $this->formatPlaceholders($this->prefix);
    }

    public function getFormattedSuffixAttribute(): string
    {
        return $this->formatPlaceholders($this->suffix);
    }
}
