<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** Frozen copy (ONErpm label => representative IANA code) so later app changes cannot alter this migration. */
    private const MAP = [
        // No zone at -12:00 exists in tzdata (Kwajalein is +12:00 today), so this one entry cannot match its offset.
        '(GMT -12:00) Eniwetok, Kwajalein' => 'Pacific/Kwajalein',
        '(GMT -11:00) Midway Island, Samoa' => 'Pacific/Midway',
        '(GMT -10:00) Hawaii Standard Time' => 'Pacific/Honolulu',
        '(GMT -9:00) Hawaii Daylight Time' => 'Pacific/Gambier',
        // Only DST-free -9:00 zone is Pacific/Gambier, used by the Hawaii entry above.
        '(GMT -9:00) Alaska Standard Time' => 'America/Anchorage',
        '(GMT -8:00) Alaska Daylight Time' => 'Pacific/Pitcairn',
        // Pacific/Pitcairn is used by the entry above; no other DST-free -8:00 zone.
        '(GMT -8:00) Pacific Standard Time (US & Canada)' => 'America/Los_Angeles',
        '(GMT -7:00) Pacific Daylight Time (US & Canada)' => 'America/Whitehorse',
        '(GMT -7:00) Mountain Standard Time (US & Canada)' => 'America/Phoenix',
        '(GMT -6:00) Mountain Daylight Time (US & Canada)' => 'America/Regina',
        '(GMT -6:00) Central Standard Time (US & Canada), Mexico City' => 'America/Mexico_City',
        '(GMT -5:00) Central Daylight Time (US & Canada), Mexico City' => 'America/Jamaica',
        '(GMT -5:00) Eastern Standard Time (US & Canada), Bogota, Lima' => 'America/Bogota',
        '(GMT -4:00) Eastern Daylight Time (US & Canada), Bogota, Lima' => 'America/Puerto_Rico',
        '(GMT -4:00) Atlantic Time (Canada), Caracas, La Paz' => 'America/La_Paz',
        // No DST-free zone exists at -3:30.
        '(GMT -3:30) Newfoundland' => 'America/St_Johns',
        '(GMT -3:00) Brazil, Buenos Aires, Georgetown' => 'America/Sao_Paulo',
        '(GMT -2:00) Mid-Atlantic' => 'Atlantic/South_Georgia',
        '(GMT -1:00) Azores, Cape Verde Islands' => 'Atlantic/Cape_Verde',
        '(GMT) Western Europe Time, London, Lisbon, Casablanca' => 'Africa/Abidjan',
        '(GMT +1:00) Brussels, Copenhagen, Madrid, Paris' => 'Africa/Lagos',
        '(GMT +2:00) Kaliningrad, South Africa' => 'Africa/Johannesburg',
        '(GMT +3:00) Baghdad, Riyadh, Moscow, St. Petersburg' => 'Europe/Moscow',
        '(GMT +3:30) Tehran' => 'Asia/Tehran',
        '(GMT +4:00) Abu Dhabi, Muscat, Baku, Tbilisi' => 'Asia/Dubai',
        '(GMT +4:30) Kabul' => 'Asia/Kabul',
        '(GMT +5:00) Ekaterinburg, Islamabad, Karachi, Tashkent' => 'Asia/Karachi',
        '(GMT +5:30) Bombay, Calcutta, Madras, New Delhi' => 'Asia/Kolkata',
        '(GMT +5:45) Kathmandu' => 'Asia/Kathmandu',
        '(GMT +6:00) Almaty, Dhaka, Colombo' => 'Asia/Dhaka',
        '(GMT +7:00) Bangkok, Hanoi, Jakarta' => 'Asia/Jakarta',
        '(GMT +8:00) Beijing, Perth, Singapore, Hong Kong' => 'Asia/Singapore',
        '(GMT +9:00) Tokyo, Seoul, Osaka, Sapporo, Yakutsk' => 'Asia/Tokyo',
        '(GMT +9:30) Adelaide, Darwin' => 'Australia/Darwin',
        '(GMT +10:00) Eastern Australia, Guam, Vladivostok' => 'Australia/Brisbane',
        '(GMT +11:00) Magadan, Solomon Islands, New Caledonia' => 'Pacific/Noumea',
        '(GMT +12:00) Auckland, Wellington, Fiji, Kamchatka' => 'Pacific/Tarawa',
    ];

    /**
     * One-time switch to ONErpm's 37 GMT-offset timezone entries. Each is stored as a
     * representative IANA zone and named with ONErpm's label; every other zone is deactivated,
     * never deleted, so existing drafts and submission snapshots keep resolving their labels.
     */
    public function up(): void
    {
        $order = 0;
        foreach (self::MAP as $label => $code) {
            $row = ['name' => $label, 'is_active' => true, 'sort_order' => $order++, 'updated_at' => now()];
            if (DB::table('catalog_timezones')->where('code', $code)->exists()) {
                DB::table('catalog_timezones')->where('code', $code)->update($row);
            } else {
                DB::table('catalog_timezones')->insert($row + ['code' => $code, 'created_at' => now()]);
            }
        }
        DB::table('catalog_timezones')->whereNotIn('code', array_values(self::MAP))->update(['is_active' => false]);
    }

    public function down(): void
    {
        DB::table('catalog_timezones')->whereNotIn('code', array_values(self::MAP))->update(['is_active' => true]);
    }
};
