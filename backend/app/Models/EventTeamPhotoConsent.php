<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EventTeamPhotoConsent extends Model
{
    protected $table = 'event_team_photo_consent';

    protected $fillable = [
        'team',
        'person_kind',
        'person_key',
        'person_label',
        'status',
        'source',
        'document',
        'updated_by',
    ];

    protected $casts = [
        'document' => 'integer',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    public function team(): BelongsTo
    {
        return $this->belongsTo(Team::class, 'team');
    }
}
