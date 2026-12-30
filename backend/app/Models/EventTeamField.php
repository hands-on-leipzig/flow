<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EventTeamField extends Model
{
    protected $table = 'event_team_field';

    protected $fillable = [
        'event',
        'field_key',
        'label',
        'question',
        'type',
        'options',
        'sequence',
        'public_form',
        'check_in_show',
    ];

    protected $casts = [
        'options' => 'array',
        'sequence' => 'integer',
        'public_form' => 'boolean',
        'check_in_show' => 'boolean',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event');
    }

    public function values(): HasMany
    {
        return $this->hasMany(EventTeamFieldValue::class, 'event_team_field');
    }
}
