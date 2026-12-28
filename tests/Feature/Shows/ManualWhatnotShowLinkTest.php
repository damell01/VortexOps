<?php

namespace Tests\Feature\Shows;

use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Services\ManualWhatnotShowLink;
use App\Services\WhatnotApiShowImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ManualWhatnotShowLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_stages_exact_link_and_existing_import_matches_manual_record(): void
    {
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);
        $channel = WhatnotChannel::create(['name' => 'A', 'whatnot_username' => 'aaa', 'status' => 'active']);
        $show = Show::create(['title' => 'Unscheduled manual test', 'show_date' => today()->toDateString(),
            'whatnot_channel_id' => $channel->id, 'status' => 'draft', 'import_source' => 'manual', 'created_by' => $admin->id]);
        $streamer = Streamer::create(['name' => 'Streamer test', 'user_id' => User::factory()->create()->id,
            'whatnot_channel_id' => $channel->id, 'status' => 'active']);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);
        $report = StreamerLogEntry::create(['show_id' => $show->id, 'streamer_id' => $streamer->id, 'status' => 'pending']);
        $id = '12345678-1234-1234-1234-123456789abc';
        $link = 'https://www.whatnot.com/live/'.$id;

        app(ManualWhatnotShowLink::class)->stage($show, $link, true);
        app(ManualWhatnotShowLink::class)->stage($show, $link, true);
        $this->assertSame(1, \App\Models\ShowChangeLog::where('show_id', $show->id)->where('field_name', 'manual_whatnot_link')->count());
        $show->refresh();
        $this->assertNull($show->whatnot_show_id); // remote ID remains unverified
        $this->assertNull($show->detail_url);
        $this->assertSame($id, $show->raw_import_payload['_manual_whatnot_link']);
        $this->assertEquals($report->id, $show->streamerLogEntry->id);
        $this->assertEquals([$streamer->id], $show->streamers()->pluck('streamers.id')->all());
        $this->assertDatabaseHas('show_change_logs', ['show_id' => $show->id, 'field_name' => 'manual_whatnot_link']);
        $this->assertSame(['outcome' => 'linked', 'show_id' => $show->id],
            app(WhatnotApiShowImporter::class)->import($channel->id, [
                'id' => $id, 'title' => 'Different actual title', 'status' => 'scheduled',
                'scheduled_start_at' => now()->toIso8601String(),
            ], true));
        $this->assertSame(['outcome' => 'created', 'show_id' => null], app(WhatnotApiShowImporter::class)->import($channel->id, ['id' => '12345678-1234-1234-1234-123456789fff', 'title' => $show->title, 'status' => 'scheduled', 'scheduled_start_at' => now()->toIso8601String()], true));
        $this->assertDatabaseCount('shows', 1);
    }

    public function test_existing_whatnot_copy_is_never_reassigned_or_deleted(): void
    {
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);
        $channel = WhatnotChannel::create(['name' => 'B', 'whatnot_username' => 'bbb', 'status' => 'active']);
        $data = ['title' => 'Manual and imported', 'show_date' => today()->toDateString(),
            'whatnot_channel_id' => $channel->id, 'status' => 'draft', 'created_by' => $admin->id];
        $manual = Show::create($data + ['import_source' => 'manual']);
        $id = '12345678-1234-1234-1234-123456789abd';
        $copy = Show::create($data + ['import_source' => 'auto_whatnot', 'whatnot_show_id' => $id]);

        try {
            app(ManualWhatnotShowLink::class)->stage($manual, 'https://www.whatnot.com/live/'.$id, true);
            $this->fail('An existing identity must not be reused.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('whatnot_url', $e->errors());
        }
        $this->assertDatabaseCount('shows', 2);
        $this->assertNull($manual->fresh()->detail_url);
        $this->assertSame($id, $copy->fresh()->whatnot_show_id);
    }
}
