<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventScreen extends Model
{
    protected $table = 'event_screen';

    public $timestamps = false;

    protected $fillable = [
        'event',
        'number',
        'name',
        'slideshow',
        'livestream',
    ];

    protected $casts = [
        'number' => 'integer',
        'slideshow' => 'integer',
        'livestream' => 'boolean',
    ];
}
