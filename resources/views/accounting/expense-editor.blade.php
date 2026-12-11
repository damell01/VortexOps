@php
    $expenseRecord = $expenseEditor['record'];
    $expenseMonth = $expenseEditor['month'];
    $expenseCategories = ['covered_salaries'=>'Salaries Included','other_salaries'=>'Other Salaries','covered_expenses'=>'Expenses Included','other_expenses'=>'Other Expenses'];
    $expenseItems = old('items',json_decode($expenseRecord?->items ?? '[]',true) ?? []);
    $expenseMode = old('mode', $expenseRecord && $expenseRecord->items !== null ? 'items' : 'totals');
    $expenseMapping = json_decode($expenseRecord?->payroll_selection ?? '{}',true) ?? [];
    $returnParams = ['report'=>'profit','business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until'],'view'=>request('view','dashboard'),'compare'=>$filters['compare']??'none'];
@endphp
<section class="workbook-panel inline-expenses" id="expense-editor" aria-labelledby="expense-editor-heading" x-data="{frequency:'once', busy:false, message:'', failed:false, async save(event) {
        const form=event.target;
        if (form instanceof HTMLFormElement && form.elements.namedItem('notes') && !form.elements.namedItem('notes').value.trim()) form.elements.namedItem('notes').value='Monthly expense entry';
        if (!(form instanceof HTMLFormElement)) return;
        event.preventDefault();
        if (this.busy) return;
        this.busy=true; this.message='Saving…'; this.failed=false;
        try {
            const response=await fetch(form.action,{method:'POST',body:new FormData(form),headers:{Accept:'application/json','X-Requested-With':'XMLHttpRequest'},credentials:'same-origin'});
            const data=await response.json().catch(()=>({message:'Session expired or server returned an unexpected response.'}));
            if (!response.ok || response.redirected) throw new Error(Object.values(data.errors || {}).flat().join(' ') || data.message || 'Unable to save expense.');
            const fresh=await fetch(window.location.href,{headers:{Accept:'text/html'},credentials:'same-origin',cache:'no-store'});
            if (!fresh.ok) throw new Error('Saved, but report refresh failed. Refresh manually to see new totals.');
            const parsed=new DOMParser().parseFromString(await fresh.text(),'text/html');
            const current=document.querySelector('.vx-accounting');
            const next=parsed.querySelector('.vx-accounting');
            if (!current || !next) throw new Error('Saved, but report refresh failed. Refresh manually to see new totals.');
            const editor=parsed.querySelector('#expense-editor');
            const liveEditor=document.querySelector('#expense-editor');
            if (!editor || !liveEditor) throw new Error('Saved, but expense editor could not refresh.');
            const recurring=liveEditor.querySelector('[data-recurring-list]');
            const newRecurring=editor.querySelector('[data-recurring-list]');
            if(recurring && newRecurring) recurring.innerHTML=newRecurring.innerHTML;
            for (const selector of ['.dashboard', '[aria-label=\x22Monthly revenue totals\x22]', '[aria-label=\x22Monthly expense reconciliation\x22]', '.workbook-panel .monthly-chart']) {
                const refreshed=next.querySelectorAll(selector);
                current.querySelectorAll(selector).forEach((section,index)=>{
                    if(refreshed[index]) section.innerHTML=refreshed[index].innerHTML;
                });
            }
            if(form.hasAttribute('data-new-recurring')) form.reset();
            this.message=data.message || 'Saved.';
        } catch(error) { this.failed=true; this.message=error.message || 'Unable to save expense.'; }
        finally { this.busy=false; }
    }}" @submit.prevent="save($event)">
    <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-pencil-square" class="h-5 w-5" /></span><div><h2 id="expense-editor-heading">{{ $expenseRecord ? 'Edit' : 'Add' }} Monthly Expenses</h2><small>{{ $businesses->get($businessId) }} · {{ \Illuminate\Support\Carbon::parse($expenseMonth.'-01')->format('F Y') }}</small></div></div>
    <div class="expense-feedback" role="status" aria-live="polite" x-show="message" x-text="message" :class="failed ? 'error' : 'success'" x-cloak></div>
    <div class="expense-mode expense-frequency" role="group" aria-label="Expense frequency">
        <button type="button" class="secondary" :aria-pressed="frequency==='once'" @click="frequency='once'">Monthly entry</button>
        <button type="button" class="secondary" :aria-pressed="frequency==='monthly'" @click="frequency='monthly'">Recurring expenses</button>
    </div>
    <form method="post" action="{{ route('accounting.expenses.store') }}" x-show="frequency==='once'" x-data="{ mode: @js($expenseMode), entries: @js(array_values($expenseItems)), amounts: @js(collect($expenseCategories)->mapWithKeys(fn($label,$key)=>[$key=>old($key,$expenseRecord?->$key ?? 0)])->all()), get total() { return this.mode==='items' ? this.entries.reduce((sum,row)=>sum+Math.round((Number(row.amount)||0)*100),0)/100 : Object.values(this.amounts).reduce((sum,value)=>sum+Math.round((Number(value)||0)*100),0)/100 } }">
        @csrf
        <input type="hidden" name="business_id" value="{{ $businessId }}">
        <input type="hidden" name="month" value="{{ $expenseMonth }}">
        <input type="hidden" name="return_to_report" value="1">
        @foreach(['from','until','view','compare'] as $field)
            <input type="hidden" name="return_{{ $field }}" value="{{ $returnParams[$field] }}">
        @endforeach
        <div class="expense-entry-toolbar"><p class="report-note">Enter the monthly amounts from the workbook. Use zero if a category does not apply; do not enter the same payroll twice.</p><label>Entry method <select name="mode" x-model="mode"><option value="totals">Monthly totals</option><option value="items">Individual expenses</option></select></label></div>
        <div x-show="mode==='items' && entries.length===0" class="report-note">Add each expense below, or select Monthly totals to enter category amounts.</div>
        <div class="inline-expense-grid" x-show="mode==='totals'">
            @foreach($expenseCategories as $key=>$label)
                <label class="expense-amount-row"><span>{{ $label }}</span><span class="expense-currency"><span aria-hidden="true">$</span><input type="number" inputmode="decimal" step=".01" min="0" max="99999999999.99" name="{{ $key }}" x-model="amounts['{{ $key }}']" value="{{ old($key,$expenseRecord?->$key ?? 0) }}" :disabled="mode!=='totals'" :required="mode==='totals'" placeholder="0.00"></span></label>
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
        {{-- Preserve existing payroll treatment without exposing allocation settings in monthly entry. --}}
        @foreach($expenseMapping as $type=>$category)
            <input type="hidden" name="payroll_selection[{{ $type }}]" value="{{ $category }}">
        @endforeach
        <div class="expense-entry-total"><span>Entered monthly total</span><strong x-text="total.toLocaleString('en-US',{style:'currency',currency:'USD'})"></strong></div>
        <details class="expense-notes"><summary>Notes (optional)</summary><label>Notes / reason<input name="notes" value="{{ old('notes',$expenseRecord?->notes ?? 'Monthly expense entry') }}" maxlength="2000" placeholder="Monthly expense entry" @blur="if(!$el.value.trim()) $el.value='Monthly expense entry'"></label></details>
        <div class="expense-actions"><button type="submit" :disabled="busy">Save monthly expenses</button><a href="{{ route('filament.admin.pages.accounting-reports',$returnParams) }}">Cancel</a></div>
    </form>
    <div class="expense-advanced recurring-panel" x-show="frequency==='monthly'" x-cloak>
        <h3>Recurring Expenses</h3>
        <p class="report-note">Schedules start in the selected month. Edits and stops apply from that month onward. Review and save each month’s totals when ready.</p>
        <form data-new-recurring method="post" action="{{ route('accounting.expenses.recurring') }}">@csrf
            <input type="hidden" name="business_id" value="{{ $businessId }}"><input type="hidden" name="month" value="{{ $expenseMonth }}">
            <div class="inline-expense-grid">
                <label>Expense name<input name="description" required maxlength="250" placeholder="Rent, internet, software"></label>
                <label>Category<select name="category">@foreach($expenseCategories as $key=>$label)<option value="{{ $key }}" @selected($key==='other_expenses')>{{ $label }}</option>@endforeach</select></label>
                <label>Monthly amount<input type="number" name="amount" required min="0" step=".01" max="99999999999.99"></label>
            </div>
            <button type="submit" :disabled="busy">Save monthly expense</button>
        </form>
        <div class="table" data-recurring-list><table><thead><tr><th class="text-heading">Description</th><th>Category</th><th>Monthly amount</th><th>Starts</th><th>Ends before</th><th>Action</th></tr></thead><tbody>
        @forelse($expenseEditor['recurring'] as $schedule)
            <tr><td>{{ $schedule->description }}</td><td>{{ $expenseCategories[$schedule->category] ?? $schedule->category }}</td><td class="amount">{{ '$'.number_format($schedule->amount,2) }}</td><td>{{ $schedule->starts_on }}</td><td>{{ $schedule->ends_before ?? 'Ongoing' }}</td><td>
            @if($schedule->ends_before===null && $schedule->starts_on <= $expenseMonth.'-01')
                <div class="recurring-actions">
                    <form method="post" action="{{ route('accounting.expenses.recurring') }}">@csrf<input type="hidden" name="business_id" value="{{ $businessId }}"><input type="hidden" name="month" value="{{ $expenseMonth }}"><input type="hidden" name="schedule_id" value="{{ $schedule->id }}"><input type="hidden" name="action" value="stop"><button class="secondary" type="submit" :disabled="busy">Stop</button></form>
                    <details><summary>Edit</summary>
                    <form method="post" action="{{ route('accounting.expenses.recurring') }}">@csrf
                        <input type="hidden" name="business_id" value="{{ $businessId }}"><input type="hidden" name="month" value="{{ $expenseMonth }}"><input type="hidden" name="schedule_id" value="{{ $schedule->id }}"><input type="hidden" name="action" value="edit">
                        <label>Name<input name="description" value="{{ $schedule->description }}" required maxlength="250"></label>
                        <label>Category<select name="category">@foreach($expenseCategories as $key=>$label)<option value="{{ $key }}" @selected($key===$schedule->category)>{{ $label }}</option>@endforeach</select></label>
                        <label>Monthly amount<input name="amount" type="number" step=".01" min="0" max="99999999999.99" value="{{ $schedule->amount }}" required></label>
                        <button type="submit" :disabled="busy">Save from {{ $expenseMonth }}</button>
                    </form></details>
                </div>
            @elseif($schedule->ends_before!==null && $schedule->ends_before <= $expenseMonth.'-01' && !$expenseEditor['recurring']->contains(fn($other)=>$other->id>$schedule->id && $other->description===$schedule->description && $other->category===$schedule->category))
                <form method="post" action="{{ route('accounting.expenses.recurring') }}">@csrf<input type="hidden" name="business_id" value="{{ $businessId }}"><input type="hidden" name="month" value="{{ $expenseMonth }}"><input type="hidden" name="schedule_id" value="{{ $schedule->id }}"><input type="hidden" name="action" value="restart"><button class="secondary" type="submit" :disabled="busy">Restart</button></form>
            @else
                <span>{{ $schedule->ends_before ? 'Historical' : 'Scheduled' }}</span>
            @endif
            </td></tr>
        @empty
            <tr><td colspan="6">No recurring expenses set up.</td></tr>
        @endforelse
        </tbody></table></div>

    </div>
</section>
