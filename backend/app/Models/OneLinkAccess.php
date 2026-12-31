<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OneLinkAccess extends Model
{
    protected $table = 's_one_link_access';
    
    public $timestamps = false;
    
    protected $fillable = [
        'event',
        'access_date',
        'access_time',
    ];
    
    public function event(): BelongsTo
    {
        return $this->belongsTo(Event::class, 'event');
    }
}

