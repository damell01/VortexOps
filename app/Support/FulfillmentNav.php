<?php

namespace App\Support;

/**
 * The Fulfillment menu. Managers get the floor tools; workers get only the
 * work they do (My Shows, Ready to Pack) and their own packing report.
 */
final class FulfillmentNav
{
    /** @return list<array{0:string,1:string,2?:string,3?:string,4?:bool}> [label, url, section, icon, opens in a new tab] */
    public static function links(): array
    {
        $user = auth()->user();

        if (! FulfillmentAccess::isManager($user)) {
            return [
                ['Ready to Pack', \App\Filament\Pages\FulfillmentHome::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-home'],
                ['My Packing Report', \App\Filament\Pages\FulfillmentMyReport::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-chart-bar'],
            ];
        }

        return array_values(array_filter([
            ['Ready to Pack', \App\Filament\Pages\FulfillmentHome::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-home'],
            ['Reports', \App\Filament\Pages\FulfillmentReports::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-chart-bar'],
            \App\Filament\Pages\FulfillmentUsers::canAccess() ? ['Users', \App\Filament\Pages\FulfillmentUsers::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-users'] : null,
            FulfillmentAccess::isMember($user) ? ['Show Schedule', \App\Filament\Pages\FulfillmentHome::getUrl(['packing' => 'upcoming'], panel: 'admin'), 'Fulfillment', 'heroicon-o-calendar-days'] : null,
            \App\Filament\Pages\ShipmentOverview::canAccess() ? ['Shipment Tracking', \App\Filament\Pages\ShipmentOverview::getUrl(panel: 'admin'), 'Management', 'heroicon-o-truck'] : null,
        ]));
    }
}
