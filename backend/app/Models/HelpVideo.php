<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HelpVideo extends Model
{
    protected $table = 'help_video';

    public $timestamps = false;

    protected $fillable = ['title', 'url', 'image_path', 'sort_order'];

    public function toApiPayload(): array
    {
        return [
            'id' => $this->id,
            'title' => $this->title,
            'url' => $this->url,
            'image_url' => $this->image_path ? '/storage/'.$this->image_path : null,
        ];
    }
}
