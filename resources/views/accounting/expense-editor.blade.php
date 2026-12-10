@php
    $expenseRecord = $expenseEditor['record'];
    $expenseMonth = $expenseEditor['month'];
    $expenseCategories = ['covered_salaries'=>'Salaries Included','other_salaries'=>'Other Salaries','covered_expenses'=>'Expenses Included','other_expenses'=>'Other Expenses'];
    $expenseItems = old('items',json_decode($expenseRecord?->items ?? '[]',true) ?? []);
    $expenseMode = old('mode',$expenseRecord?->items !== null ? 'items' : 'totals');
    $expenseMapping = json_decode($expenseRecord?->payroll_selection ?? '{}',true) ?? [];
    $returnParams = ['report'=>'profit','business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until'],'view'=>request('view','dashboard'),'compare'=>$filters['compare']??'none'];
@endphp
<section class="workbook-panel inline-expenses" id="expense-editor" aria-labelledby="expense-editor-heading">
    <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-pencil-square" class="h-5 w-5" /></span><div><h2 id="expense-editor-heading">{{ $expenseRecord ? 'Edit' : 'Add' }} Monthly Expenses</h2><small>{{ $businesses->get($businessId) }} · {{ \Illuminate\Support\Carbon::parse($expenseMonth.'-01')->format('F Y') }}</small></div></div>
    <p class="report-note">Enter one-time expenses here, excluding recurring items listed below. Salary settings are only needed if wages must be added from payroll.</p>
    <form method="post" action="{{ route('accounting.expenses.store') }}" x-data="{ mode: @js($expenseMode), entries: @js(array_values($expenseItems)) }">
        @csrf
        <input type="hidden" name="business_id" value="{{ $businessId }}">
        <input type="hidden" name="month" value="{{ $expenseMonth }}">
        <input type="hidden" name="return_to_report" value="1">
        @foreach(['from','until','view','compare'] as $field)
            <input type="hidden" name="return_{{ $field }}" value="{{ $returnParams[$field] }}">
        @endforeach
        <label>Entry method <select name="mode" x-model="mode"><option value="totals">Monthly totals</option><option value="items">Individual expenses</option></select></label>
        <div class="inline-expense-grid" x-show="mode==='totals'">
            @foreach($expenseCategories as $key=>$label)
                <label>{{ $label }}<input type="number" step=".01" min="0" max="99999999999.99" name="{{ $key }}" value="{{ old($key,$expenseRecord?->$key) }}" :disabled="mode!=='totals'" :required="mode==='totals'" placeholder="0.00"></label>
            @endforeach
        </div>
        <div x-show="mode==='items'" class="expense-items">
            <template x-for="(entry,index) in entries" :key="index">
                <div class="inline-expense-item">
                    <label>Category<select x-model="entry.category" :name="'items['+index+'][category]'" :disabled="mode!=='items'">@foreach($expenseCategories as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                    <label>Description<input x-model="entry.description" :name="'items['+index+'][description]'" :disabled="mode!=='items'" :required="mode==='items'" maxlength="250"></label>
                    <label>Amount<input type="number" min="0" step=".01" max="999999999.99" x-model="entry.amount" :name="'items['+index+'][amount]'" :disabled="mode!=='items'" :required="mode==='items'"></label>
                    <button class="secondary" type="button" @click="entries.splice(index,1)">Remove</button>
                </div>
            </template>
            <button type="button" class="secondary" @click="entries.push({category:'other_expenses',description:'',amount:''})">+ Add expense</button>
        </div>
        <details class="expense-advanced"><summary>Salary settings (advanced)</summary>
            <p class="report-note">Choose which salary category receives finalized wages. Avoid entering the same wages manually.</p>
            <div class="inline-expense-grid">
                @foreach(['show_hours'=>'Show wages','hourly'=>'Hourly wages','pwe_labels'=>'Packing / labels','package'=>'Package pay','flat_rate'=>'Flat rate','run_adjustment'=>'Other pay adjustments'] as $type=>$label)
                    <label>{{ $label }}<select name="payroll_selection[{{ $type }}]"><option value="external" @selected(old('payroll_selection.'.$type,$expenseMapping[$type]??'external')==='external')>Not added automatically</option><option value="covered_salaries" @selected(old('payroll_selection.'.$type,$expenseMapping[$type]??'external')==='covered_salaries')>Salaries Included</option><option value="other_salaries" @selected(old('payroll_selection.'.$type,$expenseMapping[$type]??'external')==='other_salaries')>Other Salaries</option></select></label>
                @endforeach
            </div>

        </details>
        <label>Notes / reason<input name="notes" value="{{ old('notes',$expenseRecord?->notes) }}" required maxlength="2000" placeholder="Monthly expense entry"></label>
        <div class="expense-actions"><button type="submit">Save Expenses</button><a href="{{ route('filament.admin.pages.accounting-reports',$returnParams) }}">Cancel</a></div>
    </form>
    <div class="expense-advanced">
        <h3>Recurring monthly expenses</h3>
        <p class="report-note">Set up regular expenses once. Stop a recurring item from the selected month onward; earlier months retain their amounts. Monthly totals must still be reviewed and saved.</p>
        <div class="table"><table><thead><tr><th>Description</th><th>Category</th><th>Monthly amount</th><th>Starts</th><th>Ends before</th><th>Action</th></tr></thead><tbody>
        @forelse($expenseEditor['recurring'] as $schedule)
            <tr><td>{{ $schedule->description }}</td><td>{{ $expenseCategories[$schedule->category] ?? $schedule->category }}</td><td class="amount">{{ '$'.number_format($schedule->amount,2) }}</td><td>{{ $schedule->starts_on }}</td><td>{{ $schedule->ends_before ?? 'Ongoing' }}</td><td>
            @if($schedule->ends_before===null && $schedule->starts_on <= $expenseMonth.'-01')
                <form method="post" action="{{ route('accounting.expenses.recurring') }}">@csrf<input type="hidden" name="business_id" value="{{ $businessId }}"><input type="hidden" name="month" value="{{ $expenseMonth }}"><input type="hidden" name="schedule_id" value="{{ $schedule->id }}"><button class="secondary" type="submit">Stop from {{ $expenseMonth }}</button></form>
            @else
                <span>{{ $schedule->ends_before ? 'Stopped' : 'Scheduled' }}</span>
            @endif
            </td></tr>
        @empty
            <tr><td colspan="6">No recurring expenses set up.</td></tr>
        @endforelse
        </tbody></table></div>
        <form method="post" action="{{ route('accounting.expenses.recurring') }}">@csrf
            <input type="hidden" name="business_id" value="{{ $businessId }}"><input type="hidden" name="month" value="{{ $expenseMonth }}">
            <div class="inline-expense-grid">
                <label>Expense name<input name="description" required maxlength="250" placeholder="Rent, internet, software"></label>
                <label>Category<select name="category">@foreach($expenseCategories as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                <label>Monthly amount<input type="number" name="amount" required min="0" step=".01" max="99999999999.99"></label>
            </div>
            <button type="submit">+ Add recurring expense</button>
        </form>
    </div>
</section>
