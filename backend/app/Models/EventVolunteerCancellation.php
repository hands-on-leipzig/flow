<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Cancellation of a person who is not on the roster of the event. */
class EventVolunteerCancellation extends Model
{
    protected $table = 'event_volunteer_cancellation';

    public $timestamps = false;

    protected $fillable = [
        'event',
        'volunteer_person',
        'cancelled_at',
    ];

    protected $casts = [
        'cancelled_at' => 'datetime',
    ];
}
