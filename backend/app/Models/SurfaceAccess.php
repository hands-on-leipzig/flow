<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SurfaceAccess extends Model
{
    protected $table = 's_surface_access';

    public $timestamps = false;

    protected $fillable = [
        'event',
        'kind',
        'access_date',
        'access_time',
    ];

    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event');
    }
}
