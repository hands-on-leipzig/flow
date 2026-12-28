<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class EventVolunteerRoster extends Model
{
    protected $table = 'event_volunteer_roster';

    public $timestamps = false;

    protected $fillable = [
        'event',
        'volunteer_person',
        'created_at',
        'cancelled_at',
    ];

    protected $casts = [
        'created_at' => 'datetime',
        'cancelled_at' => 'datetime',
    ];

    /** People who did not call off. */
    public function scopeAttending(Builder $query): void
    {
        $query->whereNull('cancelled_at');
    }

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(VolunteerPerson::class, 'volunteer_person');
    }

    public function detail(): HasOne
    {
        return $this->hasOne(EventVolunteerRosterDetail::class, 'event_volunteer_roster');
    }

    public function fieldValues(): HasMany
    {
        return $this->hasMany(EventVolunteerFieldValue::class, 'event_volunteer_roster');
    }

    /** Latest change of the answers on this list. Personal data does not count. */
    public function answersChangedAt(): ?CarbonInterface
    {
        return $this->fieldValues->pluck('updated_at')
            ->push($this->detail?->updated_at)
            ->filter()
            ->max();
    }
}
