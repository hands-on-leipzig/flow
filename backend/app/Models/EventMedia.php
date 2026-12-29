<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EventMedia extends Model
{
    protected $table = 'event_media';

    public $timestamps = false;

    protected $fillable = [
        'event',
        'title',
        'path',
    ];

    protected $visible = [
        'id',
        'title',
        'url',
    ];

    protected $appends = ['url'];

    public function getUrlAttribute(): string
    {
        return '/storage/'.ltrim((string) $this->path, '/');
    }
}
