@php
    $expenseRecord = $expenseEditor['record'];
    $expenseMonth = $expenseEditor['month'];
    $expenseCategories = ['covered_salaries'=>'Salaries Included','other_salaries'=>'Other Salaries','covered_expenses'=>'Expenses Included','other_expenses'=>'Other Expenses'];
    $expenseItems = old('items',json_decode($expenseRecord?->items ?? '[]',true) ?? []);
    // Preserve previously recorded aggregate amounts when converting to labeled entries.
    if ($expenseRecord && $expenseRecord->items === null && old('items') === null) {
        foreach ($expenseCategories as $key => $label) {
            if ((float) ($expenseRecord->$key ?? 0) !== 0.0) {
                $expenseItems[] = ['category' => $key, 'description' => $label.' (previously recorded total)', 'amount' => $expenseRecord->$key];
            }
        }
    }
    $expenseMapping = json_decode($expenseRecord?->payroll_selection ?? '{}',true) ?? [];
    $returnParams = ['report'=>'profit','business'=>$businessId,'from'=>$filters['from'],'until'=>$filters['until'],'view'=>request('view','dashboard'),'compare'=>$filters['compare']??'none'];
@endphp
<script>
window.vortexSaveExpense = async function(event) {
        const form=event.target;
        if (!(form instanceof HTMLFormElement)) return;
        if (form instanceof HTMLFormElement && form.elements.namedItem('notes') && !form.elements.namedItem('notes').value.trim()) form.elements.namedItem('notes').value='Monthly expense entry';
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
            for (const selector of ['.dashboard', '[aria-label="Monthly revenue totals"]', '[aria-label="Monthly expense reconciliation"]', '.workbook-panel .monthly-chart']) {
                const refreshed=next.querySelectorAll(selector);
                current.querySelectorAll(selector).forEach((section,index)=>{
                    if(refreshed[index]) section.innerHTML=refreshed[index].innerHTML;
                });
            }
            if(form.hasAttribute('data-new-recurring')) form.reset();
            this.message=data.message || 'Saved.';
        } catch(error) { this.failed=true; this.message=error.message || 'Unable to save expense.'; }
        finally { this.busy=false; }
    };
</script>
<section class="workbook-panel inline-expenses" id="expense-editor" aria-labelledby="expense-editor-heading" x-data="{frequency:'once', busy:false, message:'', failed:false}" @submit.prevent="window.vortexSaveExpense.call($data, $event)">
    <div class="panel-heading"><span class="report-icon"><x-filament::icon icon="heroicon-o-pencil-square" class="h-5 w-5" /></span><div><h2 id="expense-editor-heading">{{ $expenseRecord ? 'Edit' : 'Add' }} Monthly Expenses</h2><small>{{ $businesses->get($businessId) }} · {{ \Illuminate\Support\Carbon::parse($expenseMonth.'-01')->format('F Y') }}</small></div></div>
    <div class="expense-feedback" role="status" aria-live="polite" x-show="message" x-text="message" :class="failed ? 'error' : 'success'" x-cloak></div>
    <div class="expense-mode expense-frequency" role="group" aria-label="Expense frequency">
        <button type="button" class="secondary" :aria-pressed="frequency==='once'" @click="frequency='once'">Monthly entry</button>
        <button type="button" class="secondary" :aria-pressed="frequency==='monthly'" @click="frequency='monthly'">Recurring expenses</button>
    </div>
    <form method="post" action="{{ route('accounting.expenses.store') }}" x-show="frequency==='once'" x-data="{ entries: [], get total() { return this.entries.reduce((sum,row)=>sum+Math.round((Number(row.amount)||0)*100),0)/100 } }" x-init="entries = JSON.parse($el.dataset.entries)" data-entries="{{ json_encode(array_values($expenseItems), JSON_THROW_ON_ERROR) }}">
        @csrf
        <input type="hidden" name="business_id" value="{{ $businessId }}">
        <input type="hidden" name="month" value="{{ $expenseMonth }}">
        <input type="hidden" name="return_to_report" value="1">
        @foreach(['from','until','view','compare'] as $field)
            <input type="hidden" name="return_{{ $field }}" value="{{ $returnParams[$field] }}">
        @endforeach
        <input type="hidden" name="mode" value="items">
        <p class="report-note">Add each monthly expense by label and amount. Choose a category; the four totals update automatically. Do not duplicate recorded payroll. Finalized weekly burden allowances are automatically included in burden-covered salaries; do not enter them again in manual amounts.</p>
        <div class="expense-items">
            <p class="empty-note" x-show="entries.length===0">No expenses entered for this month. Add an expense below, or save to confirm zero.</p>
            <template data-expense-template x-for="(entry,index) in entries" :key="index">
                <div class="inline-expense-item">
                    <label>Expense label<input x-model="entry.description" :name="'items['+index+'][description]'" required maxlength="250" placeholder="e.g. Warehouse, Software"></label>
                    <label>Workbook category<select x-model="entry.category" :name="'items['+index+'][category]'" required><option value="" disabled>Select category</option>@foreach($expenseCategories as $key=>$label)<option value="{{ $key }}">{{ $label }}</option>@endforeach</select></label>
                    <label>Amount ($)<input type="number" inputmode="decimal" min="0" step=".01" max="99999999999.99" x-model="entry.amount" :name="'items['+index+'][amount]'" required placeholder="0.00"></label>
                    <button class="secondary" type="button" @click="entries.splice(index,1)">Remove</button>
                </div>
            </template>
            <button type="button" class="secondary" data-add-expense x-bind:disabled="busy" @click="entries.push({category:'',description:'',amount:''})">+ Add monthly expense</button>
        </div>
        {{-- Preserve existing payroll treatment without exposing allocation settings in monthly entry. --}}
        <details><summary>Automatic payroll expenses</summary><p>Only classify wages not already included in manual totals as automatic salary expenses. The weekly burden allowance is not configurable here.</p>
@foreach(['show_hours'=>'Show wages','hourly'=>'Hourly wages','clocked_time'=>'Clocked wages','pwe_labels'=>'Packing / labels','fulfillment_shipments'=>'Fulfillment shipment pay','package'=>'Package pay','flat_rate'=>'Flat rate','run_adjustment'=>'Other pay adjustments'] as $type=>$label)
@php
$category = old('payroll_selection.'.$type, $expenseMapping[$type] ?? '');
@endphp
<label>{{ $label }} <select name="payroll_selection[{{ $type }}]"><option value="" @selected($category==='')>Not classified</option><option value="external" @selected($category==='external')>Already included / external</option><option value="covered_salaries" @selected($category==='covered_salaries')>Burden-covered salaries</option><option value="other_salaries" @selected($category==='other_salaries')>Other salaries</option></select></label>
@endforeach
</details>
        <div class="expense-category-summary" aria-label="Workbook category totals">
            @foreach($expenseCategories as $key=>$label)
                <div><span>{{ $label }}</span><strong data-expense-total="{{ $key }}" x-text="entries.filter(row=>row.category==='{{ $key }}').reduce((sum,row)=>sum+Math.round((Number(row.amount)||0)*100),0)/100 === 0 ? '$0.00' : (entries.filter(row=>row.category==='{{ $key }}').reduce((sum,row)=>sum+Math.round((Number(row.amount)||0)*100),0)/100).toLocaleString('en-US',{style:'currency',currency:'USD'})"></strong></div>
            @endforeach
        </div>
        <div class="expense-entry-total"><span>Entered monthly total</span><strong data-expense-grand x-text="total.toLocaleString('en-US',{style:'currency',currency:'USD'})"></strong></div>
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

<script>
(function(){
function init(){
 const root=document.getElementById('expense-editor'); if(!root || root.dataset.nativeReady) return;
 const form=root.querySelector('form[data-entries]'); if(!form || form._x_dataStack) return;
 root.dataset.nativeReady='1';
 const template=form.querySelector('[data-expense-template]'), add=form.querySelector('[data-add-expense]');
 const money=n=>(n/100).toLocaleString('en-US',{style:'currency',currency:'USD'});
 function rows(){return [...form.querySelectorAll('.inline-expense-item')]}
 function totals(){const sums={}; rows().forEach((row,i)=>{const fields=row.querySelectorAll('input,select'); ['description','category','amount'].forEach((key,j)=>fields[j].name='items['+i+']['+key+']'); const k=fields[1].value; sums[k]=(sums[k]||0)+Math.round((Number(fields[2].value)||0)*100);}); form.querySelectorAll('[data-expense-total]').forEach(el=>el.textContent=money(sums[el.dataset.expenseTotal]||0)); form.querySelector('[data-expense-grand]').textContent=money(Object.values(sums).reduce((a,b)=>a+b,0)); form.querySelector('.empty-note').hidden=rows().length>0;}
 function append(entry){const row=template.content.firstElementChild.cloneNode(true); const fields=row.querySelectorAll('input,select'); fields[0].value=entry.description||''; fields[1].value=entry.category||''; fields[2].value=entry.amount??''; row.querySelector('button').addEventListener('click',()=>{row.remove();totals()}); add.before(row); totals();}
 JSON.parse(form.dataset.entries).forEach(append); add.addEventListener('click',()=>append({})); form.addEventListener('input',totals);form.addEventListener('change',totals);totals();
 const recurring=root.querySelector('.recurring-panel'); recurring.removeAttribute('x-cloak'); recurring.hidden=true;
 const buttons=root.querySelectorAll('.expense-frequency button'); buttons.forEach((b,i)=>b.addEventListener('click',()=>{form.hidden=!!i;recurring.hidden=!i;buttons.forEach((v,j)=>v.setAttribute('aria-pressed',String(i===j)));}));
}
if(document.readyState==='loading')document.addEventListener('DOMContentLoaded',()=>setTimeout(init,0),{once:true});else setTimeout(init,0);
})();
</script>