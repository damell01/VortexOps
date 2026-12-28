<?php

namespace Tests\Feature\Shows;

use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Services\ManualWhatnotShowLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ManualWhatnotShowLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_selects_same_channel_imported_show_without_collapsing_records(): void
    {
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);
        $channel = WhatnotChannel::create(['name' => 'A', 'whatnot_username' => 'aaa', 'status' => 'active']);
        $other = WhatnotChannel::create(['name' => 'B', 'whatnot_username' => 'bbb', 'status' => 'active']);
        $show = Show::create(['title' => 'Unscheduled manual test', 'show_date' => today()->toDateString(),
            'whatnot_channel_id' => $channel->id, 'status' => 'draft', 'import_source' => 'manual', 'created_by' => $admin->id]);
        $streamer = Streamer::create(['name' => 'Streamer test', 'user_id' => User::factory()->create()->id,
            'whatnot_channel_id' => $channel->id, 'status' => 'active']);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $report = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'pending']);
        $copy = Show::create(['title' => 'Actual imported title', 'show_date' => today()->toDateString(),
            'whatnot_channel_id' => $channel->id, 'status' => 'draft', 'import_source' => 'auto_whatnot',
            'whatnot_show_id' => '12345678-1234-1234-1234-123456789abc']);
        $foreign = Show::create(['title' => 'Foreign show', 'show_date' => today()->toDateString(),
            'whatnot_channel_id' => $other->id, 'status' => 'draft', 'import_source' => 'auto_whatnot',
            'whatnot_show_id' => '12345678-1234-1234-1234-123456789abd']);
        $options = ManualWhatnotShowLink::options($show, 'Actual');
        $this->assertArrayHasKey($copy->id, $options);
        $this->assertArrayNotHasKey($foreign->id, ManualWhatnotShowLink::options($show));

        try {
            app(ManualWhatnotShowLink::class)->stage($show, $foreign->id, true);
            $this->fail('Cross-channel selection must be denied.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('candidate_id', $e->errors());
        }
        app(ManualWhatnotShowLink::class)->stage($show, $copy->id, true);
        app(ManualWhatnotShowLink::class)->stage($show, $copy->id, true);
        $show->refresh();
        $this->assertNull($show->whatnot_show_id);
        $this->assertEquals($copy->id, $show->raw_import_payload['_manual_whatnot_review']['show_id']);
        $this->assertSame($copy->whatnot_show_id, $show->raw_import_payload['_manual_whatnot_review']['uuid']);
        $this->assertEquals($report->id, $show->streamerLogEntry->id);
        $this->assertEquals([$streamer->id], $show->streamers()->pluck('streamers.id')->all());
        $this->assertSame(1, \App\Models\ShowChangeLog::where('show_id', $show->id)->where('field_name', 'manual_whatnot_review')->count());
        $this->assertDatabaseCount('shows', 3);
        $this->assertSame($copy->whatnot_show_id, $copy->fresh()->whatnot_show_id);
    }
}
