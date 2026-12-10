<?php

namespace App\Filament\Resources\WhatnotLedgerResource\Pages;

use App\Filament\Resources\WhatnotLedgerResource;
use Filament\Resources\Pages\Page;

/**
 * Ledger chargebacks for covered streamers. Streamers see only their own
 * report on My Charges.
 */
class LedgerChargesReport extends Page
{
    protected static string $resource = WhatnotLedgerResource::class;

    protected static ?string $title = 'Ledger charges';

    public function getView(): string
    {
        return 'filament.resources.whatnot-ledger-resource.pages.ledger-charges';
    }

    public function getSubheading(): ?string
    {
        return 'Approved shipping charges, refunds and adjustments, including entries that have not been applied to pay.';
    }
}
