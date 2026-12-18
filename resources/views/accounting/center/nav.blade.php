@php
    $centerScope = array_filter([
        'business' => $businessId ?? null,
        'from' => $filters['from'] ?? null,
        'until' => $filters['until'] ?? null,
    ]);
    $centerReport = ($historyMode ?? false) ? 'history' : ($report ?? 'profit');
    $centerCurrent = match (true) {
        $centerReport === 'overview' => 'overview',
        $centerReport === 'streamer' => 'streamers',
        $centerReport === 'history' => 'history',
        default => 'workbook',
    };
    $centerLinks = [
        'overview' => ['Overview', 'heroicon-o-squares-2x2', route('filament.admin.pages.accounting-reports', ['report' => 'overview'] + $centerScope)],
        'streamers' => ['Streamers', 'heroicon-o-user-group', route('filament.admin.pages.accounting-reports', ['report' => 'streamer'] + $centerScope)],
        'workbook' => ['Workbook', 'heroicon-o-table-cells', route('filament.admin.pages.accounting-reports', ['report' => 'profit'] + $centerScope)],
        'history' => ['Historical workbook', 'heroicon-o-document-text', route('filament.admin.pages.accounting-reports', ['history' => 1] + array_intersect_key($centerScope, ['business' => 1]))],
    ];
    if (\App\Filament\Pages\AccountingExpenses::canAccess()) {
        $centerLinks['expenses'] = ['Expenses', 'heroicon-o-receipt-percent', route('filament.admin.pages.accounting-expenses', array_filter(['business' => $businessId ?? null, 'month' => isset($filters['until']) ? substr($filters['until'], 0, 7) : null]))];
    }
@endphp
<nav class="vx-center-nav" aria-label="Accounting center">
    @foreach($centerLinks as $key => [$label, $icon, $href])
        <a href="{{ $href }}" @if($centerCurrent === $key) aria-current="page" @endif><x-filament::icon :icon="$icon" class="h-4 w-4 shrink-0" aria-hidden="true" /> {{ $label }}</a>
    @endforeach
</nav>
