<?php

namespace Tests\Feature\Shows;

use App\Livewire\CreateManualShow;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Tests\TestCase;

class CreateManualShowTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_hand_added_show_saves_with_a_status_the_database_accepts(): void
    {
        $user = User::factory()->create();
        $streamer = Streamer::create(['name' => 'Austin', 'status' => 'active']);

        Livewire::actingAs($user)->test(CreateManualShow::class, ['streamer' => $streamer])
            ->call('openModal')
            ->set('title', 'Late night breaks')
            ->set('startTime', '21:00')->set('endTime', '23:30')
            ->call('createShow')->assertHasNoErrors();

        $show = Show::where('title', 'Late night breaks')->firstOrFail();
        // The column is an enum in MySQL: 'completed' was refused there ("Data truncated").
        $allowed = ['draft', 'pending_review', 'mapping', 'pending_approval', 'reconciled', 'closed', 'cancelled'];
        $this->assertContains(DB::table('shows')->where('id', $show->id)->value('status'), $allowed);
        $this->assertSame('draft', $show->status);
        $this->assertSame('manual', $show->import_source);
        $this->assertSame($user->id, $show->created_by);
        $this->assertSame([$streamer->id], $show->streamers()->pluck('streamers.id')->all());
    }
}
