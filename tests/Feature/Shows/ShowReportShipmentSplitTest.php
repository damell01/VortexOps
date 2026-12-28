<?php

namespace Tests\Feature\Shows;

use App\Filament\Pages\EndOfStreamForm;
use App\Models\Show;
use App\Models\Streamer;
use App\Models\StreamerLogEntry;
use App\Models\User;
use App\Models\WhatnotChannel;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Streamers only give hours (and items) on their show report: shipments are
 * counted from the show. An admin reviewing it can correct shipments and, for
 * someone paid per envelope and per package, the split.
 */
class ShowReportShipmentSplitTest extends TestCase
{
    use RefreshDatabase;

    private function reportFor(string $payoutType): array
    {
        Role::findOrCreate('streamer', 'web');
        $user = User::factory()->create(['email' => "{$payoutType}@example.com"]);
        $user->assignRole('streamer');
        $streamer = Streamer::updateOrCreate(['user_id' => $user->id], ['user_id' => $user->id, 'name' => 'Jay', 'email' => $user->email, 'status' => 'active', 'payout_type' => $payoutType]);
        $show = Show::create([
            'whatnot_channel_id' => WhatnotChannel::create(['name' => 'Estill', 'status' => 'active'])->id,
            'title' => 'Estill Night', 'show_date' => now()->subDay()->toDateString(), 'status' => 'mapping',
        ]);
        $show->streamers()->attach($streamer->id, ['is_primary' => true]);

        return [Livewire::actingAs($user->fresh())->test(EndOfStreamForm::class, ['showId' => (string) $show->id]), $show, $user];
    }

    public function test_streamers_only_give_hours_and_never_fill_in_shipments(): void
    {
        [$page] = $this->reportFor('shift_share');

        $page->assertSeeHtml('id="eos-hours"')->assertDontSeeHtml('id="eos-pwe"')->assertDontSeeHtml('id="eos-packages"')
            ->assertDontSeeHtml('wire:model.live.debounce.500ms="shipments"')->assertSee('Counted from the show for you');
    }

    public function test_an_admin_enters_envelopes_and_packages_for_an_hourly_streamer_and_they_save(): void
    {
        [, $show] = $this->reportFor('shift_share');
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $page = Livewire::actingAs($admin)->test(EndOfStreamForm::class, ['showId' => (string) $show->id]);

        $page->assertSeeHtml('id="eos-pwe"')->assertSeeHtml('id="eos-packages"')
            ->set('shipments', '15')->set('pweCount', '10')->set('labelCount', '5');

        $entry = StreamerLogEntry::where('show_id', $show->id)->first();
        $this->assertSame(10, $entry->pwe_count);
        $this->assertSame(5, $entry->label_count);
    }

    public function test_reopening_uses_complete_imports_but_preserves_saved_zero_on_incomplete_evidence(): void
    {
        [, $show] = $this->reportFor('shift_share');
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Livewire::actingAs($admin)->test(EndOfStreamForm::class, ['showId' => (string) $show->id]);

        $entry = StreamerLogEntry::where('show_id', $show->id)->sole();
        $entry->forceFill(['number_of_shipments' => 1, 'pwe_count' => 0, 'label_count' => 1])->save();
        $order = \App\Models\WhatnotShowOrder::create([
            'show_id' => $show->id,
            'whatnot_order_id' => 'synthetic-split-order-1',
            'buyer_username' => 'synthetic-buyer',
            'item_name' => 'Synthetic item',
            'quantity' => 1,
            'total_price' => 5,
            'status' => 'completed',
            'show_date' => $show->show_date,
        ]);
        $shipment = $show->shipments()->create([
            'whatnot_order_id' => $order->id,
            'status' => 'label_created',
            'raw_payload' => [
                'shipment_id' => 'synthetic-split-shipment-1',
            ],
        ]);

        $service = app(\App\Services\PayoutService::class);
        $this->assertNull($service->importedShipmentSplit($show->fresh()));
        $this->assertSame(['pwe' => 0, 'labels' => 1], $service->confirmedShipmentSplit($show->fresh(), $entry->fresh()));
        Livewire::actingAs($admin->fresh())->test(EndOfStreamForm::class, ['showId' => (string) $show->id])
            ->assertSetStrict('shipments', '1')
            ->assertSetStrict('pweCount', '0')
            ->assertSetStrict('labelCount', '1');

        // Once the same shipment has a recognized service, the complete
        // Whatnot split takes precedence in the reopened report.
        $shipment->update(['raw_payload' => [
            'shipment_id' => 'synthetic-split-shipment-1',
            'shipping_service' => 'usps_first_class_mail_letter',
        ]]);
        $this->assertSame(['pwe' => 1, 'labels' => 0], $service->importedShipmentSplit($show->fresh()));
        $this->assertSame(['pwe' => 1, 'labels' => 0], $service->confirmedShipmentSplit($show->fresh(), $entry->fresh()));
        Livewire::actingAs($admin->fresh())->test(EndOfStreamForm::class, ['showId' => (string) $show->id])
            ->assertSetStrict('shipments', '1')
            ->assertSetStrict('pweCount', '1')
            ->assertSetStrict('labelCount', '0');

        // Merely reopening the report never rewrites the stored manual split.
        $this->assertSame(0, $entry->fresh()->pwe_count);
        $this->assertSame(1, $entry->fresh()->label_count);
    }

    public function test_whatnot_service_names_are_told_apart_as_envelopes_or_packages(): void
    {
        foreach (['USPS Ground Advantage' => 'labels', 'usps_ground_advantage' => 'labels', 'First Class Package' => 'labels',
            'Priority Mail Flat Rate Envelope' => 'labels', 'UPS Ground' => 'labels', 'Standard' => 'labels',
            'First Class Mail Letter' => 'pwe', 'usps_first_class_mail_letter' => 'pwe', 'Plain White Envelope' => 'pwe',
            'PWE' => 'pwe', 'Stamped envelope' => 'pwe', '' => null, 'unknown' => null] as $service => $type) {
            $this->assertSame($type, \App\Services\PayoutService::classifyShippingService($service), "service: {$service}");
        }
    }

    public function test_shipments_are_counted_even_when_one_service_is_unknown_and_the_report_has_no_split(): void
    {
        [, $show] = $this->reportFor('shift_share');
        $entry = StreamerLogEntry::firstOrCreate(['show_id' => $show->id], ['streamer_id' => $show->streamers()->first()->id, 'status' => 'draft']);
        foreach (['s1' => 'USPS Ground Advantage', 's2' => 'First Class Mail Letter', 's3' => null] as $id => $service) {
            $show->shipments()->create(['status' => 'label_created', 'raw_payload' => array_filter(['shipment_id' => $id, 'shipping_service' => $service])]);
        }

        $service = app(\App\Services\PayoutService::class);
        $this->assertNull($service->importedShipmentSplit($show->fresh()), 'strict import still needs every service');
        $this->assertSame(['pwe' => 1, 'labels' => 2, 'assumed' => 1], $service->confirmedShipmentSplit($show->fresh(), $entry->fresh()));
    }

    public function test_conflicting_and_partial_imports_are_disclosed_without_changing_the_shipments_paid(): void
    {
        [, $show] = $this->reportFor('shift_share');
        $entry = StreamerLogEntry::firstOrCreate(['show_id' => $show->id], ['streamer_id' => $show->streamers()->first()->id, 'status' => 'draft']);
        $entry->forceFill(['number_of_shipments' => 7, 'pwe_count' => null, 'label_count' => null, 'hours_streamed' => 0, 'product_cost' => 0])->save();
        $streamer = $show->streamers()->first();
        $streamer->forceFill(['hourly_rate' => 0, 'pwe_rate' => 1, 'label_rate' => 3, 'payout_percentage' => 0, 'include_tips' => false])->save();
        foreach ([
            ['s1', 'Plain White Envelope'],
            ['s1', 'USPS Ground Advantage'],
            ['s2', 'Plain White Envelope'],
            ['s3', null],
        ] as [$id, $shippingService]) {
            $show->shipments()->create(['status' => 'label_created', 'raw_payload' => array_filter(['shipment_id' => $id, 'shipping_service' => $shippingService])]);
        }

        $service = app(\App\Services\PayoutService::class);
        $this->assertNull($service->importedShipmentSplit($show->fresh()));
        $this->assertSame(['pwe' => 1, 'labels' => 2, 'assumed' => 1, 'conflicting' => 1], $service->confirmedShipmentSplit($show->fresh(), $entry->fresh()));
        $working = $service->shiftShareWorking($show->fresh(), $streamer->fresh(), $entry->fresh(), 0, false);
        $this->assertSame(7.0, $working['columns']['shipment_pay']);
        $this->assertStringContainsString('1 with no known shipping service counted as packages', $working['note']);
        $this->assertStringContainsString('1 with conflicting shipping services counted as packages', $working['note']);
        $this->assertStringContainsString('shipment count used 3 differs from report total 7', $working['note']);

        // Valid manual counts retain their precedence, and aren't labelled
        // as machine assumptions.
        $entry->forceFill(['pwe_count' => 4, 'label_count' => 3])->save();
        $this->assertSame(['pwe' => 4, 'labels' => 3], $service->confirmedShipmentSplit($show->fresh(), $entry->fresh()));
        $manual = $service->shiftShareWorking($show->fresh(), $streamer->fresh(), $entry->fresh(), 0, false);
        $this->assertSame(13.0, $manual['columns']['shipment_pay']);
        $this->assertStringNotContainsString('counted as packages', $manual['note']);
        $this->assertStringNotContainsString('differs from report total', $manual['note']);

        // Strictly classified imports still win, even when their total is
        // below the report's manual total; disclose, do not change, the pay.
        $show->shipments()->delete();
        $show->shipments()->create(['status' => 'label_created', 'raw_payload' => ['shipment_id' => 'known-only', 'shipping_service' => 'Plain White Envelope']]);
        $this->assertSame(['pwe' => 1, 'labels' => 0], $service->importedShipmentSplit($show->fresh()));
        $strict = $service->shiftShareWorking($show->fresh(), $streamer->fresh(), $entry->fresh(), 0, false);
        $this->assertSame(1.0, $strict['columns']['shipment_pay']);
        $this->assertStringContainsString('shipment count used 1 differs from report total 7', $strict['note']);
        $this->assertSame(4, $entry->fresh()->pwe_count);
        $this->assertSame(3, $entry->fresh()->label_count);
    }

    public function test_a_profit_share_streamer_has_no_envelope_or_package_split(): void
    {
        [$page] = $this->reportFor('profit_share');

        $page->assertSeeHtml('eos-hours')->assertDontSeeHtml('id="eos-pwe"')->assertDontSeeHtml('id="eos-packages"');
    }
}
