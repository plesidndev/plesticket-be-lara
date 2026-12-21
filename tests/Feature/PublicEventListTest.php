<?php

namespace Tests\Feature;

use App\Models\Event;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicEventListTest extends TestCase
{
    use RefreshDatabase;

    public function test_ended_events_leave_the_public_list_but_keep_their_page(): void
    {
        $this->travelTo('2026-12-21 18:00:00');
        $organizer = User::create(['uid' => 'U000001', 'name' => 'Andi', 'email' => 'andi@example.com', 'password' => 'secret', 'role' => 'REGISTERED_USER', 'is_organizer' => true]);
        // 18:00 UTC is already the 22nd in Jakarta, so an event ending on the 21st is over.
        foreach (['Yesterday' => '2026-12-21', 'Today' => '2026-12-22', 'Next year' => '2027-02-20'] as $title => $day) {
            Event::create(['user_id' => $organizer->id, 'event_id' => 'EVT'.crc32($title), 'title' => $title, 'slug' => str($title)->slug(), 'start_date' => $day, 'end_date' => $day, 'pic_name' => 'PIC', 'pic_identity_type' => 'ktp', 'pic_identity_number' => '0', 'verification_status' => 'verified', 'show_status' => true]);
        }

        foreach (['', '?sort=date_desc', '?sort=newest'] as $query) {
            $titles = collect($this->getJson('/api/events'.$query)->assertOk()->json('data'))->pluck('title');
            $this->assertEqualsCanonicalizing(['Today', 'Next year'], $titles->all());
        }
        $this->getJson('/api/events/yesterday')->assertOk();
    }
}
