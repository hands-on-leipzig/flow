<?php

namespace Tests\Support;

use App\Models\User;
use Mockery;

/** Signs in an account without a user table: $events are the events it belongs to. */
trait ActsAsEventUser
{
    /** @param list<int> $events */
    protected function actingAsEventUser(array $events, bool $admin = false): void
    {
        $user = Mockery::mock(User::class)->makePartial();
        $user->shouldReceive('isFlowAdmin')->andReturn($admin);
        $user->shouldReceive('hasEventAccess')->andReturnUsing(fn (int $id) => $admin || in_array($id, $events, true));
        $this->actingAs($user);
    }
}
