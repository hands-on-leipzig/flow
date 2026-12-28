<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MatchEntry extends Model
{
    // Database table
    protected $table = 'match';

    // No timestamps
    public $timestamps = false;

    // Mass assignable fields
    protected $fillable = [
        'plan',
        'first_program',
        'round',
        'match_no',
        'table_1',
        'table_2',
        'table_1_team',
        'table_2_team',
        'volunteer_team', // fills the empty place (0) without being scored
        'volunteer_fit', // VolunteerFit
    ];

    // Type casting for proper data types
    protected $casts = [
        'plan' => 'integer',
        'first_program' => 'integer',
        'round' => 'integer',
        'match_no' => 'integer',
        'table_1' => 'integer',
        'table_2' => 'integer',
        'table_1_team' => 'integer',
        'table_2_team' => 'integer',
        'volunteer_team' => 'integer',
    ];

    /**
     * Returns the parent plan this match entry belongs to
     */
    public function plan()
    {
        return $this->belongsTo(Plan::class, 'plan');
    }
}
