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
    <p class="report-note">Enter external amounts only. Payroll already recorded in VortexOps can be included using the options below.</p>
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
        <details class="expense-advanced"><summary>Payroll allocation and recurring expenses</summary>
            <p class="report-note">Choose which salary category receives finalized wages. Avoid entering the same wages manually.</p>
            <div class="inline-expense-grid">
                @foreach(['show_hours'=>'Show wages','hourly'=>'Hourly wages','pwe_labels'=>'Packing / labels','package'=>'Package pay','flat_rate'=>'Flat rate','run_adjustment'=>'Other pay adjustments'] as $type=>$label)
                    <label>{{ $label }}<select name="payroll_selection[{{ $type }}]"><option value="external" @selected(old('payroll_selection.'.$type,$expenseMapping[$type]??'external')==='external')>Not added automatically</option><option value="covered_salaries" @selected(old('payroll_selection.'.$type,$expenseMapping[$type]??'external')==='covered_salaries')>Salaries Included</option><option value="other_salaries" @selected(old('payroll_selection.'.$type,$expenseMapping[$type]??'external')==='other_salaries')>Other Salaries</option></select></label>
                @endforeach
                <label>Repeat through (optional)<input type="month" name="repeat_through" value="{{ old('repeat_through') }}" min="{{ $expenseMonth }}"></label>
            </div>
            <p class="report-note">Repeating copies amounts into missing months only; existing months are not overwritten.</p>
        </details>
        <label>Notes / reason<input name="notes" value="{{ old('notes',$expenseRecord?->notes) }}" required maxlength="2000" placeholder="Monthly expense entry"></label>
        <div class="expense-actions"><button type="submit">Save Expenses</button><a href="{{ route('filament.admin.pages.accounting-reports',$returnParams) }}">Cancel</a></div>
    </form>
</section>
