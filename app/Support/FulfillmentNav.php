<?php

namespace App\Support;

/** The Fulfillment menu: the three main pages and the TV whiteboard, then the supporting tools. */
final class FulfillmentNav
{
    /** @return list<array{0:string,1:string,2?:string,3?:string,4?:bool}> [label, url, section, icon, opens in a new tab] */
    public static function links(): array
    {
        $user = auth()->user();

        return array_values(array_filter([
            ['Ready to Pack', \App\Filament\Pages\FulfillmentHome::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-home'],
            ['Packing Activity', \App\Filament\Pages\FulfillmentActivity::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-clipboard-document-list'],
            ['Reports', \App\Filament\Pages\FulfillmentReports::getUrl(panel: 'admin'), 'Fulfillment', 'heroicon-o-chart-bar'],
            // The whiteboard is a full-screen page for the shop TV, outside the
            // panel, so it opens in its own tab (the fifth item says so).
            FulfillmentAccess::moduleEnabled() && FulfillmentAccess::isMember($user) ? ['TV Whiteboard', route('fulfillment.whiteboard'), 'Fulfillment', 'heroicon-o-tv', true] : null,
            \App\Filament\Pages\ShipmentOverview::canAccess() ? ['Shipment Tracking', \App\Filament\Pages\ShipmentOverview::getUrl(panel: 'admin'), 'Management', 'heroicon-o-truck'] : null,
        ]));
    }
}
