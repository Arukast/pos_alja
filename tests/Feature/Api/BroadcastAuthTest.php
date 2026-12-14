<?php

declare(strict_types=1);

namespace Tests\Feature\Api;

use App\Events\OrderUpdated;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use Tests\Traits\CreatesBranchesAndUsers;

class BroadcastAuthTest extends TestCase
{
    use CreatesBranchesAndUsers;
    use RefreshDatabase;

    private Branch $branchOne;

    private Branch $branchTwo;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'pusher',
            'broadcasting.connections.pusher.key' => 'test-key',
            'broadcasting.connections.pusher.secret' => 'test-secret',
            'broadcasting.connections.pusher.app_id' => 'test-app',
            'broadcasting.connections.pusher.options.cluster' => 'mt1',
        ]);

        require base_path('routes/channels.php');

        $this->branchOne = $this->branch('Branch One');
        $this->branchTwo = $this->branch('Branch Two');
    }

    public function test_owner_can_authorize_branch_and_owner_channels(): void
    {
        $owner = $this->user('owner', null);

        $this->authorizeChannel($owner, 'private-branch.'.$this->branchOne->id)->assertOk();
        $this->authorizeChannel($owner, 'private-branch.'.$this->branchTwo->id)->assertOk();
        $this->authorizeChannel($owner, 'private-owners')->assertOk();
    }

    public function test_branch_user_can_authorize_only_own_branch(): void
    {
        $cashier = $this->user('cashier', $this->branchOne);

        $this->authorizeChannel($cashier, 'private-branch.'.$this->branchOne->id)->assertOk();
        $this->authorizeChannel($cashier, 'private-branch.'.$this->branchTwo->id)->assertForbidden();
        $this->authorizeChannel($cashier, 'private-owners')->assertForbidden();
    }

    public function test_manager_uses_the_same_branch_channel_rule(): void
    {
        $manager = $this->user('manager', $this->branchOne);

        $this->authorizeChannel($manager, 'private-branch.'.$this->branchOne->id)->assertOk();
        $this->authorizeChannel($manager, 'private-branch.'.$this->branchTwo->id)->assertForbidden();
    }

    public function test_deactivated_user_cannot_authorize_a_channel(): void
    {
        $cashier = $this->user('cashier', $this->branchOne);
        $cashier->forceFill(['is_active' => false])->save();

        $this->authorizeChannel($cashier, 'private-branch.'.$this->branchOne->id)->assertUnauthorized();
    }

    public function test_user_of_inactive_branch_cannot_authorize_a_channel(): void
    {
        $this->branchOne->forceFill(['is_active' => false])->save();
        $cashier = $this->user('cashier', $this->branchOne);

        $this->authorizeChannel($cashier, 'private-branch.'.$this->branchOne->id)->assertUnauthorized();
    }

    public function test_user_of_soft_deleted_branch_cannot_authorize_a_channel(): void
    {
        $cashier = $this->user('cashier', $this->branchOne);
        $this->branchOne->delete();

        $this->authorizeChannel($cashier, 'private-branch.'.$this->branchOne->id)->assertUnauthorized();
    }

    public function test_user_required_to_change_password_cannot_authorize_a_channel(): void
    {
        $cashier = $this->user('cashier', $this->branchOne);
        $cashier->forceFill(['must_change_password' => true])->save();

        $this->authorizeChannel($cashier, 'private-branch.'.$this->branchOne->id)
            ->assertForbidden()
            ->assertJsonPath('message', 'Anda harus mengganti kata sandi terlebih dahulu.')
            ->assertJsonPath('code', 'PASSWORD_CHANGE_REQUIRED');

        $manager = $this->user('manager', $this->branchOne);

        $this->authorizeChannel($manager, 'private-branch.'.$this->branchOne->id)->assertOk();
    }

    public function test_guest_cannot_authorize_a_channel(): void
    {
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => 'private-branch.'.$this->branchOne->id,
        ])->assertUnauthorized();
    }

    public function test_order_updated_broadcasts_on_branch_and_owner_channels(): void
    {
        $event = new OrderUpdated($this->branchOne->id);
        $names = array_map(fn ($channel): string => $channel->name, $event->broadcastOn());

        $this->assertContains('private-branch.'.$this->branchOne->id, $names);
        $this->assertContains('private-owners', $names);
    }

    public function test_global_order_updated_broadcasts_only_to_owners(): void
    {
        $event = new OrderUpdated;
        $names = array_map(fn ($channel): string => $channel->name, $event->broadcastOn());

        $this->assertSame(['private-owners'], $names);
    }

    private function authorizeChannel(User $user, string $channel)
    {
        return $this->actingAs($user)->postJson('/broadcasting/auth', [
            'socket_id' => '1234.5678',
            'channel_name' => $channel,
        ]);
    }
}
