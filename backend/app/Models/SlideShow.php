<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class SlideShow extends Model
{
    protected $table = 'slideshow';
    public $timestamps = false; // if your table doesn't use created_at / updated_at

    protected $fillable = [
        'id',
        'name',
        'event',
        'transition_time',
        'standard',
        'position',
        'show_season_logo',
        'show_event_logos',
        'show_qr_code',
    ];

    protected $casts = [
        'standard' => 'boolean',
        'position' => 'integer',
        'show_season_logo' => 'boolean',
        'show_event_logos' => 'boolean',
        'show_qr_code' => 'boolean',
    ];

    /** The order of the organiser; new ones have no position yet and come first. */
    public function scopeSorted(Builder $query): void
    {
        $query->orderBy('position')->orderByDesc('id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class, 'event');
    }

    public function slides()
    {
        return $this->hasMany(Slide::class, 'slideshow_id')->orderBy('order')->orderBy('id');
    }
}
