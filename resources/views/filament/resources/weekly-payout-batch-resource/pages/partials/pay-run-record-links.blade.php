@php
    $links = $payRunLinks[$line->show_id] ?? [];
    $title = $line->show?->title ?? ($line->marketplace_order_id ? 'Marketplace #'.$line->marketplace_order_id : 'General payroll');
@endphp
<div class="flex flex-col gap-1">
    @if(isset($links['show']))
        <a data-vx-pay-run-show-link href="{{ $links['show'] }}" target="_blank" rel="noopener noreferrer" class="font-semibold underline underline-offset-2" aria-label="Open show: {{ $title }}">{{ $title }}</a>
    @else
        <span>{{ $title }}</span>
    @endif
    @if(isset($links['report']))
        <a data-vx-pay-run-report-link href="{{ $links['report'] }}" target="_blank" rel="noopener noreferrer" class="text-xs underline underline-offset-2" aria-label="Open show report: {{ $title }}">View report</a>
    @endif
</div>
