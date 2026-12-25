@php
    $today = now('America/Chicago');
    $quickRanges = [
        'This month' => [$today->copy()->startOfMonth()->toDateString(), $today->toDateString()],
        'Last month' => [$today->copy()->subMonthNoOverflow()->startOfMonth()->toDateString(), $today->copy()->subMonthNoOverflow()->endOfMonth()->toDateString()],
        'This year' => [$today->copy()->startOfYear()->toDateString(), $today->toDateString()],
    ];
    $keep = array_filter(['report' => $report, 'streamer' => isset($streamer) ? $streamer->id : null]);
@endphp
<form class="center-filters" method="get" action="{{ route('filament.admin.pages.accounting-reports') }}">
    <input type="hidden" name="report" value="{{ $report }}">
    <label>Business
        <select name="business">@foreach($businesses as $id => $name)<option value="{{ $id }}" @selected($businessId == $id)>{{ $name }}</option>@endforeach</select>
    </label>
    @if(isset($people))
        <label>Streamer / worker
            <select name="streamer">
                <option value="">All streamers</option>
                @foreach($people as $person)<option value="{{ $person->id }}" @selected(isset($streamer) && $streamer->id === $person->id)>{{ $person->name }}{{ $person->member_type === 'fulfillment' ? ' (fulfillment)' : '' }}</option>@endforeach
            </select>
        </label>
    @endif
    <label>From <input type="date" name="from" value="{{ $filters['from'] }}" required></label>
    <label>Through <input type="date" name="until" value="{{ $filters['until'] }}" required></label>
    <button type="submit">Apply</button>
    <div class="quick" aria-label="Quick date ranges">
        @foreach($quickRanges as $label => [$rangeFrom, $rangeUntil])
            <a href="{{ route('filament.admin.pages.accounting-reports', $keep + ['business' => $businessId, 'from' => $rangeFrom, 'until' => $rangeUntil]) }}">{{ $label }}</a>
        @endforeach
    </div>
</form>
@if($errors->any())
    <ul class="empty" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
@endif
