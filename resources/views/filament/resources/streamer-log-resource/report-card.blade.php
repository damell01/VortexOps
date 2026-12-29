@php
    /** @var \App\Models\StreamerLogEntry $record */
    $record = $getRecord();
    $show = $record->show;
    [$statusLabel, $statusColor] = \App\Filament\Resources\StreamerLogResource::inboxStatus($record);
    $note = \App\Filament\Resources\StreamerLogResource::inboxNote($record);
    $payDetails = \App\Filament\Resources\StreamerLogResource::inboxPayDetails($record);
    $pay = $payDetails['amount'] ?? null;
    $payLabel = ($payDetails['provisional'] ?? false) ? 'Est. pay (provisional)' : match ($payDetails['state'] ?? null) { 'paid' => 'Paid', 'final' => 'On pay run', 'draft' => 'Pay (draft)', default => 'Est. pay' };
    $waitReason = $payDetails === null ? \App\Filament\Resources\StreamerLogResource::inboxPayWaitReason($record) : null;
    $sales = $record->currentReportSales();
    $usd = fn ($v) => $v === null ? '—' : '$'.number_format((float) $v, 2);
    $tones = [
        'success' => 'background:#ecfdf5;color:#047857;border-color:#a7f3d0',
        'danger' => 'background:#fff1f2;color:#be123c;border-color:#fecdd3',
        'warning' => 'background:#fffbeb;color:#b45309;border-color:#fde68a',
        'info' => 'background:#eff6ff;color:#1d4ed8;border-color:#bfdbfe',
        'gray' => 'background:#f3f4f6;color:#374151;border-color:#e5e7eb',
    ];
@endphp
<div class="vxi-rc">
    <div class="vxi-rc-top">
        <div class="vxi-rc-date" aria-hidden="true">
            <b>{{ $show?->show_date?->format('j') ?? '–' }}</b>
            <small>{{ $show?->show_date?->format('M') ?? '' }}</small>
        </div>
        <div class="vxi-rc-head">
            <div class="vxi-rc-title" title="{{ $show?->title }}">{{ $show?->title ?: 'Report #'.$record->id }}</div>
            <div class="vxi-rc-sub">{{ $show?->channel?->name ?: 'No channel' }} · {{ $show?->show_date?->format('D, M j, Y') ?: 'No date' }}</div>
        </div>
    </div>

    <div class="vxi-rc-line">
        <span class="vxi-rc-streamer">
            <x-filament::icon icon="heroicon-m-user" class="h-4 w-4" />
            {{ $record->streamer?->name ?? 'Unassigned' }}
        </span>
        <span class="vxi-rc-badge" style="{{ $tones[$statusColor] ?? $tones['gray'] }}">{{ $statusLabel }}</span>
    </div>

    <div class="vxi-rc-nums">
        <div><small>Sales</small><b>{{ $usd($sales) }}</b></div>
        <div><small>Product cost</small><b>{{ $usd($record->product_cost) }}</b></div>
        <div><small>{{ $payLabel }}</small><b>{{ $usd($pay) }}</b></div>
    </div>

    @if($waitReason)
        <p class="vxi-rc-note">{{ $waitReason }}</p>
    @elseif($payDetails['provisional'] ?? false)
        <p class="vxi-rc-note">Estimate may change as earnings, shipment counts or weekly wages are confirmed.</p>
    @endif
    @if($note)
        <p @class(['vxi-rc-note', 'is-alert' => $record->hasPendingRevisionRequest()])>{{ $note }}</p>
    @endif
</div>
