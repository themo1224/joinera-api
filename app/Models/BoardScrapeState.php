<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

#[Fillable(['last_success_at'])]
class BoardScrapeState extends Model
{
    public const SINGLETON_ID = 1;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_success_at' => 'datetime',
        ];
    }

    public static function current(): self
    {
        $row = self::query()->find(self::SINGLETON_ID);

        if ($row !== null) {
            return $row;
        }

        return self::query()->forceCreate([
            'id' => self::SINGLETON_ID,
            'last_success_at' => null,
        ]);
    }

    public function markSuccessful(?Carbon $at = null): void
    {
        $this->last_success_at = $at ?? Carbon::now();
        $this->save();
    }
}
