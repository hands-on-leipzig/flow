<?php

namespace App\Models;

use App\Models\Concerns\ExcludesFinaleCatalog;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

/**
 * Catalog match-plan row (m_match). Not live plan pairings — those stay in `match`.
 */
class MMatch extends Model
{
    use ExcludesFinaleCatalog;

    protected $table = 'm_match';

    public $timestamps = false;

    protected $fillable = [
        'first_program',
        'teams',
        'lanes',
        'tables',
        'game_rounds',
        'comment',
        'round',
        'match_no',
        'table_1',
        'table_2',
        'table_1_team',
        'table_2_team',
    ];

    protected $casts = [
        'first_program' => 'integer',
        'teams' => 'integer',
        'lanes' => 'integer',
        'tables' => 'integer',
        'game_rounds' => 'integer',
        'round' => 'integer',
        'match_no' => 'integer',
        'table_1' => 'integer',
        'table_2' => 'integer',
        'table_1_team' => 'integer',
        'table_2_team' => 'integer',
    ];

    /**
     * The match plan stored for one combination, in playing order.
     * Rows without game_rounds are the only plan of their combination (column not filled yet).
     * With $finale the finale plan, which regular events never see.
     *
     * @return Collection<int, self>
     */
    public static function storedPlan(int $program, int $teams, int $lanes, int $tables, int $gameRounds, bool $finale = false): Collection
    {
        $rows = static::query()
            ->forCombination($program, $teams, $lanes, $tables, $gameRounds, $finale)
            ->orderBy('round')
            ->orderBy('match_no')
            ->get();
        $exact = $rows->whereNotNull('game_rounds');

        return ($exact->isNotEmpty() ? $exact : $rows)->values();
    }

    public function scopeForCombination(Builder $query, int $program, int $teams, int $lanes, int $tables, int $gameRounds, bool $finale = false): void
    {
        if ($finale) {
            $query->withoutGlobalScope(self::FINALE_SCOPE)->where($this->qualifyColumn('finale'), true);
        }
        $query
            ->where('first_program', $program)
            ->where('teams', $teams)
            ->where('lanes', $lanes)
            ->where('tables', $tables)
            ->where(fn (Builder $query) => $query->where('game_rounds', $gameRounds)->orWhereNull('game_rounds'));
    }
}
