<?php

namespace App\Support;

/** The Fulfillment menu: the three main pages and the TV whiteboard, then the supporting tools. */
final class FulfillmentNav
{
    /** @return list<array{0:string,1:string,2?:string,3?:string}> */
    public static function links(): array
    {
        $user = auth()->user();

        return array_values(array_filter([
            ['Ready to Pack', \App\Filament\Pages\FulfillmentHome::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-home'],
            ['Packing Activity', \App\Filament\Pages\FulfillmentActivity::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-clipboard-document-list'],
            ['Reports', \App\Filament\Pages\FulfillmentReports::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-chart-bar'],
            \App\Filament\Pages\ShipmentOverview::canAccess() ? ['Shipment Tracking', \App\Filament\Pages\ShipmentOverview::getUrl(panel: 'admin'), 'Management', 'heroicon-o-truck'] : null,
        ]));
    }
}
