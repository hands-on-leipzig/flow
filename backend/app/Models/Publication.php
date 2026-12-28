<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Publication extends Model
{
    protected $table = 'publication';

    public $timestamps = false; // We use last_change instead of created_at/updated_at

    protected $fillable = [
        'event',
        'level',
        'last_change',
        'volunteer_public', // outputs name the teams that fill an empty place without being scored
    ];

    /**
     * Get the event that owns the publication.
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event');
    }

    /** The published level (1 to 4); 1 as long as nothing was published. */
    public static function levelOf(int $eventId): int
    {
        return (int) (self::query()
            ->where('event', $eventId)
            ->orderByDesc('last_change')
            ->orderByDesc('id')
            ->value('level') ?? 1);
    }

    /**
     * Scope to get latest publication for an event
     */
    public function scopeLatestForEvent($query, int $eventId)
    {
        return $query->where('event', $eventId)
            ->orderBy('last_change', 'desc')
            ->orderBy('id', 'desc')
            ->first();
    }

    /**
     * Scope to get all publications for an event (ordered)
     */
    public function scopeForEvent($query, int $eventId)
    {
        return $query->where('event', $eventId)
            ->orderBy('last_change', 'asc')
            ->orderBy('id', 'asc');
    }
}
