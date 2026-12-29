<?php

namespace Tests\Feature\Shows;

use App\Filament\Resources\ShowResource;
use App\Filament\Resources\ShowResource\Pages\EditShow;
use App\Filament\Resources\ShowResource\Pages\ListShows;
use App\Filament\Resources\ShowResource\Pages\ViewShow;
use App\Services\AdminShowDeletion;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use App\Services\ManualWhatnotShowLink;
use App\Services\WhatnotShowMergePreflight;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;
use Livewire\Livewire;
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
        $copy->streamers()->attach($streamer->id, ['is_primary' => true]);
        $copy->update(['gross_revenue' => 125]);
        $before = [$show->fresh()->getRawOriginal(), $copy->fresh()->getRawOriginal()];
        $review = app(WhatnotShowMergePreflight::class)->inspect($show);
        $this->assertSame('blocked', $review['status']);
        $this->assertTrue($review['scan_complete']);
        $references = collect($review['dependencies'])->keyBy('reference');
        $this->assertSame(1, $references['streamer_log_entries.show_id']['manual']);
        $this->assertSame(1, $references['show_streamer.show_id']['manual']);
        $this->assertSame(1, $references['show_streamer.show_id']['imported']);
        $this->assertContains('One or both shows have persisted sales, inventory or financial figures.', $review['reasons']);
        $this->assertSame($before, [$show->fresh()->getRawOriginal(), $copy->fresh()->getRawOriginal()]);
        $this->assertDatabaseCount('shows', 3);
        $this->assertEquals($report->id, $show->fresh()->streamerLogEntry->id);
    }
    public function test_imported_candidate_cannot_be_reserved_twice_and_clear_preserves_history(): void
    {
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);
        $channel = WhatnotChannel::create(['name' => 'A', 'whatnot_username' => 'aaa', 'status' => 'active']);
        $base = ['show_date' => today()->toDateString(), 'whatnot_channel_id' => $channel->id,
            'status' => 'draft', 'import_source' => 'manual', 'created_by' => $admin->id];
        $first = Show::create($base + ['title' => 'First', 'raw_import_payload' => ['preserved' => true]]);
        $second = Show::create($base + ['title' => 'Second']);
        $copy = Show::create(array_merge($base, ['title' => 'Imported', 'import_source' => 'auto_whatnot',
            'whatnot_show_id' => '12345678-1234-1234-1234-123456789abc']));
        $service = app(ManualWhatnotShowLink::class);
        Livewire::test(ViewShow::class, ['record' => $first->id])
            ->assertActionVisible('linkWhatnotShow')
            ->callAction('linkWhatnotShow', data: ['candidate_id' => $copy->id, 'confirmed' => true])
            ->assertHasNoErrors();
        $this->assertEquals($copy->id, data_get($first->fresh()->raw_import_payload, '_manual_whatnot_review.show_id'));
        try {
            $service->stage($second, $copy->id, true);
            $this->fail('Competing proposal must be denied.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('candidate_id', $e->errors());
        }
        $this->assertNull(data_get($second->fresh()->raw_import_payload, '_manual_whatnot_review'));
        $copyBefore = $copy->fresh()->getRawOriginal();

        Livewire::test(ViewShow::class, ['record' => $first->id])
            ->assertActionVisible('reviewWhatnotMerge')
            ->assertActionVisible('clearWhatnotMatch')
            ->callAction('clearWhatnotMatch')
            ->assertHasNoErrors();
        $service->clear($first);
        $this->assertSame(['preserved' => true], $first->fresh()->raw_import_payload);
        $service->stage($second, $copy->id, true);
        $this->assertEquals($copy->id, data_get($second->fresh()->raw_import_payload, '_manual_whatnot_review.show_id'));
        $this->assertSame($copyBefore, $copy->fresh()->getRawOriginal());
        $this->assertDatabaseCount('shows', 3);
        $this->assertSame(2, \App\Models\ShowChangeLog::where('show_id', $first->id)->where('field_name', 'manual_whatnot_review')->count());
        $this->assertNull($first->fresh()->whatnot_show_id);
        $this->assertNull($second->fresh()->whatnot_show_id);
    }
    public function test_reporting_discovery_and_no_show_cleanup_preserve_staged_match(): void
    {
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);
        $channel = WhatnotChannel::create(['name' => 'A', 'whatnot_username' => 'aaa', 'status' => 'active']);
        $date = today()->subDays(5)->toDateString();
        $uuid = '12345678-1234-1234-1234-123456789abc';
        $newUuid = '12345678-1234-1234-1234-123456789abd';
        $manual = Show::create(['title' => 'Same title', 'show_date' => $date,
            'whatnot_channel_id' => $channel->id, 'status' => 'draft', 'import_source' => 'manual',
            'detail_url' => 'https://www.whatnot.com/dashboard/live/'.$newUuid,
            'raw_import_payload' => ['_analytics_csv' => true],
            'notes' => \App\Services\NoShowCleanupService::FLAGGED_FOR_REVIEW_NOTE]);
        $copy = Show::create(['title' => 'Selected import', 'show_date' => $date,
            'whatnot_channel_id' => $channel->id, 'status' => 'draft', 'import_source' => 'auto_whatnot',
            'whatnot_show_id' => $uuid]);
        $staleManual = $manual->fresh();
        $service = app(ManualWhatnotShowLink::class);
        $service->stage($manual, $copy->id, true);
        $proposal = data_get($manual->fresh()->raw_import_payload, '_manual_whatnot_review');

        $scraper = \Mockery::mock(\App\Services\WhatnotScraper::class);
        $scraper->shouldReceive('fetchSellerHubIndex')->twice()->andReturn([
            'past' => [['live_id' => $newUuid, 'title' => 'Same title', 'show_date' => $date,
                '_manual_whatnot_review' => ['show_id' => $copy->id]]],
        ]);
        $reporting = new \App\Services\WhatnotReportingReconciler($scraper, app(\App\Services\WhatnotDataNormalizer::class));
        $reporting->discoverShows($channel);
        $reporting->discoverShows($channel);
        $new = Show::query()->where('whatnot_show_id', $newUuid)->sole();
        $this->assertNotSame($manual->id, $new->id);
        $this->assertNull($new->created_by);
        $this->assertNull(data_get($new->raw_import_payload, '_manual_whatnot_review'));
        $this->assertNull($manual->fresh()->whatnot_show_id);
        $this->assertSame($proposal, data_get($manual->fresh()->raw_import_payload, '_manual_whatnot_review'));

        $cleanup = app(\App\Services\NoShowCleanupService::class);
        try {
            $cleanup->deleteFlaggedReview($staleManual);
            $this->fail('A cleanup page opened before staging may not delete the manual show.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('proposed Whatnot match', $e->getMessage());
        }
        $copy->update(['status' => 'cancelled', 'analytics_sync_status' => 'unavailable',
            'analytics_sync_note' => 'Automatically excluded: Whatnot reported a 0-minute duration.']);
        $result = $cleanup->deleteAllClear();
        $this->assertSame(0, $result['deleted']);
        $this->assertContains($copy->id, collect($result['skipped'])->pluck('id')->all());
        $this->assertDatabaseHas('shows', ['id' => $manual->id]);
        $this->assertDatabaseHas('shows', ['id' => $copy->id]);
        $this->assertSame($proposal, data_get($manual->fresh()->raw_import_payload, '_manual_whatnot_review'));
        $service->clear($manual);
        $cleanup->delete($copy->fresh());
        $this->assertDatabaseMissing('shows', ['id' => $copy->id]);
        $this->assertDatabaseHas('shows', ['id' => $manual->id]);
    }

    public function test_admin_deletion_rechecks_both_proposed_shows_and_bulk_skips_them(): void
    {
        $this->enableAdminModules();
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create()->assignRole('admin');
        $this->actingAs($admin);
        $channel = WhatnotChannel::create(['name' => 'Deletion channel', 'status' => 'active']);
        $base = ['show_date' => today()->toDateString(), 'whatnot_channel_id' => $channel->id,
            'status' => 'draft', 'import_source' => 'manual', 'created_by' => $admin->id];
        $manual = Show::create($base + ['title' => 'Manual deletion guard']);
        $copy = Show::create(array_merge($base, ['title' => 'Imported deletion guard', 'import_source' => 'auto_whatnot',
            'whatnot_show_id' => '12345678-1234-1234-1234-123456789fac']));
        $empty = Show::create($base + ['title' => 'Empty deletion guard']);
        $staleManual = $manual->fresh();
        $staleCopy = $copy->fresh();
        $this->assertTrue(ShowResource::canDelete($staleManual));
        $this->assertTrue(ShowResource::canDelete($staleCopy));

        $link = app(ManualWhatnotShowLink::class);
        $link->stage($manual, $copy->id, true);
        $deleter = app(AdminShowDeletion::class);
        $this->assertFalse($deleter->delete($staleManual));
        $this->assertFalse($deleter->delete($staleCopy));
        $this->assertFalse(ShowResource::canDelete($manual->fresh()));
        $this->assertFalse(ShowResource::canDelete($copy->fresh()));
        Livewire::test(EditShow::class, ['record' => $manual->id])
            ->assertActionHidden('delete');
        Livewire::test(ListShows::class)
            ->set('activeTab', 'all')
            ->callTableBulkAction('delete', [$manual->id, $copy->id, $empty->id])
            ->assertHasNoErrors();
        $this->assertDatabaseMissing('shows', ['id' => $empty->id]);
        $this->assertDatabaseHas('shows', ['id' => $manual->id]);
        $this->assertDatabaseHas('shows', ['id' => $copy->id]);
        $this->assertEquals($copy->id, data_get($manual->fresh()->raw_import_payload, '_manual_whatnot_review.show_id'));

        $link->clear($manual);
        Livewire::test(EditShow::class, ['record' => $copy->id])
            ->assertActionVisible('delete')
            ->callAction('delete')
            ->assertHasNoErrors();
        $this->assertDatabaseMissing('shows', ['id' => $copy->id]);
        $this->assertDatabaseHas('shows', ['id' => $manual->id]);
    }
}
