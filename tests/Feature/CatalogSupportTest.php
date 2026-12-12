<?php

namespace Tests\Feature;

use App\Enums\Permission;
use App\Models\CatalogRelease;
use App\Models\CatalogSupportMessage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CatalogSupportTest extends TestCase
{
    use RefreshDatabase;

    private const MINE = '/api/catalog/tickets';

    private const ADMIN = '/api/admin/catalog/tickets';

    private User $admin;

    private User $owner;

    private User $other;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
        $this->owner = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true, 'role' => 'REGISTERED_USER']);
        $this->other = User::factory()->create(['is_plesconnect_user' => true, 'is_active' => true, 'role' => 'REGISTERED_USER']);
    }

    public function test_a_conversation_moves_between_open_and_answered_without_naming_staff(): void
    {
        $id = $this->openTicket();

        $this->actingAs($this->admin, 'api')->postJson(self::ADMIN."/$id/replies", ['message' => 'Checking.'])->assertCreated()->assertJsonPath('data.status', 'answered');
        $response = $this->actingAs($this->owner, 'api')->getJson(self::MINE."/$id")->assertOk()->assertJsonPath('data.messages.1.from_staff', true);
        $this->assertSame(['id', 'from_staff', 'body', 'created_at'], array_keys($response->json('data.messages.1')));
        $this->assertStringNotContainsString($this->admin->email, $response->getContent());

        $this->postJson(self::MINE."/$id/replies", ['message' => 'Thanks.'])->assertCreated()->assertJsonPath('data.status', 'open');
        $this->actingAs($this->admin, 'api')->putJson(self::ADMIN."/$id/status", ['status' => 'closed'])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->getJson(self::ADMIN.'?status=closed')->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.owner.email', $this->owner->email);
    }

    public function test_a_creator_reaches_only_their_own_tickets(): void
    {
        $id = $this->openTicket();

        $this->actingAs($this->other, 'api')->getJson(self::MINE)->assertOk()->assertJsonPath('meta.total', 0);
        $this->getJson(self::MINE."/$id")->assertNotFound();
        $this->postJson(self::MINE."/$id/replies", ['message' => 'x'])->assertNotFound();
        $this->getJson(self::ADMIN)->assertForbidden();
    }

    public function test_input_is_bounded_and_staff_need_the_support_permissions(): void
    {
        $this->actingAs($this->owner, 'api')->postJson(self::MINE, ['title' => str_repeat('a', 151), 'message' => str_repeat('a', 5001)])
            ->assertUnprocessable()->assertJsonValidationErrors(['title', 'message']);
        $id = $this->openTicket();
        $viewer = User::factory()->create(['role' => 'ADMIN', 'is_active' => true]);
        foreach ([Permission::ConsoleAccess, Permission::SupportView] as $permission) {
            $viewer->permissions()->create(['permission' => $permission->value, 'granted_at' => now()]);
        }

        $this->actingAs($viewer, 'api')->getJson(self::ADMIN."/$id")->assertOk();
        $this->postJson(self::ADMIN."/$id/replies", ['message' => 'x'])->assertForbidden();
        $this->putJson(self::ADMIN."/$id/status", ['status' => 'closed'])->assertForbidden();
    }

    public function test_a_long_thread_is_read_a_page_at_a_time(): void
    {
        $id = $this->openTicket();
        for ($i = 1; $i <= 50; $i++) {
            CatalogSupportMessage::create(['ticket_id' => $id, 'sender_id' => $this->owner->id, 'from_staff' => false, 'body' => "m$i"]);
        }

        $first = $this->actingAs($this->owner, 'api')->getJson(self::MINE."/$id")->assertOk()->assertJsonPath('data.has_earlier', true)
            ->assertJsonCount(50, 'data.messages')->assertJsonPath('data.messages.0.body', 'm1')->assertJsonPath('data.messages.49.body', 'm50');
        $this->getJson(self::MINE."/$id?before=".$first->json('data.messages.0.id'))->assertOk()
            ->assertJsonPath('data.has_earlier', false)->assertJsonCount(1, 'data.messages');
    }

    public function test_replies_survive_the_removal_of_the_staff_account_that_wrote_them(): void
    {
        $id = $this->openTicket();
        $staff = User::factory()->create(['role' => 'SUPER_ADMIN', 'is_active' => true]);
        $this->actingAs($staff, 'api')->postJson(self::ADMIN."/$id/replies", ['message' => 'Kept.'])->assertCreated()->assertJsonMissingPath('data.messages');

        $staff->forceDelete();

        $this->actingAs($this->owner, 'api')->getJson(self::MINE."/$id")->assertOk()->assertJsonPath('data.messages.1.body', 'Kept.');
    }

    public function test_an_oversized_ticket_id_is_not_found(): void
    {
        $this->actingAs($this->owner, 'api')->getJson(self::MINE.'/99999999999999999999')->assertNotFound();
    }

    public function test_suggested_names_come_only_from_the_accounts_own_releases(): void
    {
        $this->release($this->owner, ['artists' => [['name' => 'Dewi']], 'tracks' => [['contributors' => [['name' => 'Bima'], ['name' => 'dewi']], 'artists' => 'broken']]]);
        $this->release($this->other, ['artists' => [['name' => 'Secret']]]);

        $names = $this->actingAs($this->owner, 'api')->getJson('/api/catalog/options')->assertOk()->json('data.contributor_names');

        $this->assertCount(2, $names);
        $this->assertSame('bima', mb_strtolower($names[0]));
        $this->assertSame('dewi', mb_strtolower($names[1]));
    }

    private function openTicket(): int
    {
        return $this->actingAs($this->owner, 'api')->postJson(self::MINE, ['title' => 'Missing store', 'message' => 'Spotify is not there.'])
            ->assertCreated()->assertJsonPath('data.status', 'open')->json('data.id');
    }

    private function release(User $owner, array $metadata): void
    {
        CatalogRelease::create(['user_id' => $owner->id, 'type' => 'music', 'title' => 'T', 'metadata' => $metadata]);
    }
}
