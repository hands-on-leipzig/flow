<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Carbon\Carbon;
use App\Support\ProgramCatalog;
use Illuminate\Support\Facades\Crypt;

class Event extends Model
{
    protected $table = 'event';
    public $timestamps = false; // if your table doesn't use created_at / updated_at

    protected $fillable = [
        'id',
        'name',
        'slug',
        'slug_manual',
        'regional_partner',
        'level',
        'season',
        'date',
        'days',
        'link',
        'qrcode',
        'public_helper_search',
        'public_volunteer_data_entry',
        'public_team_data_entry',
        'volunteer_collect_t_shirt',
        'collect_meal',
        'check_in_enabled',
        'check_in_pin',
        'check_in_text_teams',
        'check_in_text_helpers',
        'check_in_show_team_photo',
        'check_in_show_team_meal',
        'check_in_show_helper_photo',
        'check_in_show_helper_meal',
        'check_in_show_helper_t_shirt',
        'cockpit_enabled',
        'cockpit_pin',
        'wifi_ssid',
        'wifi_password',
        'wifi_instruction',
        'wifi_qrcode',
        'needs_attention',
        'needs_attention_checked_at',
        'calendar_stale',
    ];

    protected $casts = [
        'slug_manual' => 'boolean',
        'public_helper_search' => 'boolean',
        'public_volunteer_data_entry' => 'boolean',
        'public_team_data_entry' => 'boolean',
        'volunteer_collect_t_shirt' => 'boolean',
        'collect_meal' => 'boolean',
        'check_in_enabled' => 'boolean',
        'check_in_show_team_photo' => 'boolean',
        'check_in_show_team_meal' => 'boolean',
        'check_in_show_helper_photo' => 'boolean',
        'check_in_show_helper_meal' => 'boolean',
        'check_in_show_helper_t_shirt' => 'boolean',
        'cockpit_enabled' => 'boolean',
        'results_auto_release' => 'boolean',
        'calendar_stale' => 'boolean',
    ];

    /** Whether the last day has passed. Events without a date yet have none or one in 1970. */
    public function isOver(): bool
    {
        if (! $this->date) {
            return false;
        }
        $lastDay = Carbon::parse($this->date)->addDays(max(1, (int) $this->days) - 1);

        return $lastDay->year > 1970 && $lastDay->toDateString() < now('Europe/Berlin')->toDateString();
    }

    public function checkIns()
    {
        return $this->hasMany(CheckIn::class, 'event');
    }

    public function inquiries()
    {
        return $this->hasMany(VolunteerInquiry::class, 'event');
    }

    protected $with = ['programs'];

    public function regionalPartner()
    {
        return $this->belongsTo(RegionalPartner::class, 'regional_partner');
    }

    public function seasonRel()
    {
        return $this->belongsTo(MSeason::class, 'season');
    }

    public function levelRel()
    {
        return $this->belongsTo(MLevel::class, 'level');
    }

    public function programs()
    {
        return $this->hasMany(EventProgram::class, 'event')
            // Catalog order lives on m_first_program.sequence, not event_program.first_program.
            ->orderByRaw(ProgramCatalog::sequenceOrderSql('event_program.first_program'))
            ->orderBy('first_program');
    }

    public function logos()
    {
        return $this->belongsToMany(Logo::class, 'event_logo', "event", "logo");
    }

    public function teams()
    {
        return $this->hasMany(Team::class, "event");
    }

    public function tableNames()
    {
        return $this->hasMany(TableEvent::class, 'event');
    }

    public function slideshows()
    {
        return $this->hasMany(SlideShow::class, 'event');
    }

    public function calendar()
    {
        return $this->hasOne(EventCalendar::class, 'event');
    }

    public function volunteerRoster()
    {
        return $this->hasMany(EventVolunteerRoster::class, 'event');
    }

    public function staffingRoles()
    {
        return $this->hasMany(EventStaffingRole::class, 'event');
    }

    /**
     * Stored wifi passwords are encrypted. Fall back to the raw value when
     * decrypt fails (plaintext leftovers or a rotated APP_KEY).
     */
    public static function decryptWifiPassword(?string $stored): string
    {
        if ($stored === null || $stored === '') {
            return '';
        }

        try {
            return Crypt::decryptString($stored);
        } catch (\Exception $e) {
            return $stored;
        }
    }

    public function decryptedWifiPassword(): string
    {
        return self::decryptWifiPassword($this->wifi_password);
    }

    /**
     * The WLAN for guests with its password; null if there is none.
     *
     * @return array{ssid: string, password: string, instruction: string, qrcode: string}|null
     */
    public function guestWifi(): ?array
    {
        $ssid = trim((string) $this->wifi_ssid);
        if ($ssid === '' || empty($this->wifi_qrcode)) {
            return null;
        }

        return [
            'ssid' => $ssid,
            'password' => $this->decryptedWifiPassword(),
            'instruction' => trim((string) $this->wifi_instruction),
            'qrcode' => 'data:image/png;base64,'.$this->wifi_qrcode,
        ];
    }

}
