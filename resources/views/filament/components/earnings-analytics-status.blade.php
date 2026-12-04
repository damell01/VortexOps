@php
    $earningsState = $show->earningsAnalyticsDisplayState();
    $earningsBadge = match ($earningsState) {
        'waiting' => ['Waiting for Whatnot to finalize earnings', 'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200'],
        'awaiting' => ['Awaiting analytics sync', 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200'],
        'received' => ['Analytics received', 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-200'],
        'failed' => ['Analytics sync needs attention', 'bg-rose-50 text-rose-800 dark:bg-rose-950/50 dark:text-rose-200'],
        'unavailable' => ['Analytics unavailable', 'bg-gray-100 text-gray-700 dark:bg-gray-800 dark:text-gray-200'],
        default => null,
    };
@endphp
@if($earningsBadge)
    <span class="inline-flex max-w-full items-center gap-1 rounded-lg px-2 py-1 text-xs font-semibold leading-snug {{ $earningsBadge[1] }}">
        @if($earningsState === 'waiting')<x-filament::icon icon="heroicon-o-clock" class="h-4 w-4 shrink-0" />@endif
        <span class="min-w-0 break-words">{{ $earningsBadge[0] }}</span>
    </span>
@endif
