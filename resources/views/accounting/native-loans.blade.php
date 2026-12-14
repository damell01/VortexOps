@if($businessId && empty($expenseEditor) && !request()->hasAny(['classic','view','compare']))
    @include('accounting.workbook')
@else
@include('accounting.mockup-toolbar', ['nativeAccounting'=>$nativeAccounting ?? true])
@if ($errors->any())
    <ul class="errors" role="alert">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul>
@endif
@if($businesses->isEmpty())
    <p>No businesses are assigned to your Accounting account. Contact the owner for access.</p>
@else
@include('accounting.mockup-summary')
<details class="accounting-mockup-raw"><summary>Full loan details</summary>
<section class="workbook-panel">
    <h2>Loan details</h2>
    <p class="report-note">Balances reflect current records. Dates filter payments, not historical balances.</p>
    <div class="table" role="region" aria-label="Loan results" tabindex="0"><table><thead><tr>@foreach($columns as $heading)<th scope="col">{{ $heading }}</th>@endforeach</tr></thead><tbody>
    @forelse($rows as $row)
        <tr>@foreach($columns as $key=>$heading)<td @class(['amount'=>$loop->index>=5])>{{ $key==='current_status' ? str($row[$key])->headline() : ($loop->index>=5 ? \App\Support\AccountingDisplay::money($row[$key] ?? null) : ($row[$key] ?? '—')) }}</td>@endforeach</tr>
    @empty
        <tr><td colspan="{{ count($columns) }}">No loans found for this business.</td></tr>
    @endforelse
    </tbody></table></div>
</section>
</details>

@endif


@endif
