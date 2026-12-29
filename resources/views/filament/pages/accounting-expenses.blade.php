<x-filament-panels::page>
<style>
.vx-expenses label{display:grid;gap:.35rem;margin:.75rem 0;font-weight:500}.vx-expenses input:not([type=hidden]),.vx-expenses select,.vx-expenses textarea{display:block;width:100%;max-width:36rem;min-height:2.5rem;border:1px solid #9ca3af;border-radius:.5rem;padding:.5rem .75rem;background:transparent;color:inherit}.vx-expenses fieldset{border:1px solid #9ca3af66;border-radius:.75rem;padding:1rem;margin:1rem 0}.vx-expenses fieldset[hidden]{display:none}.vx-expenses legend{padding:0 .5rem;font-weight:600}.vx-expenses button{background:#6941b5;color:white;border-radius:.5rem;padding:.5rem 1rem}.vx-expenses h2{font-size:1.25rem;font-weight:600;margin:1rem 0}.vx-expenses p{margin:.75rem 0}.vx-expenses .table{overflow:auto}.vx-expenses table{width:100%;border-collapse:collapse}.vx-expenses th,.vx-expenses td{padding:.75rem;text-align:left;border-bottom:1px solid #9ca3af44}.vx-expenses a{text-decoration:underline}
.vx-expenses .period-grid,.vx-expenses .expense-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem}.vx-expenses .period-grid label,.vx-expenses .expense-grid label{margin:0}.vx-expenses input:not([type=hidden]),.vx-expenses select,.vx-expenses textarea{max-width:none}.vx-expenses fieldset{padding:1.25rem;margin:1.25rem 0}.vx-expenses .form-intro{font-size:.875rem;opacity:.85}.vx-expenses .actions{display:flex;align-items:center;gap:1rem;flex-wrap:wrap;margin-top:1.25rem}.vx-expenses thead th{background:#9ca3af15;font-size:.8rem}.vx-expenses tbody tr:nth-child(even){background:#9ca3af0c}.vx-expenses .table{border:1px solid #9ca3af44;border-radius:.75rem}.vx-expenses nav a{display:inline-block;padding:.5rem .75rem;border:1px solid #9ca3af55;border-radius:.5rem;text-decoration:none}
.vx-expenses .quick-add{border:1px solid #6941b555;border-radius:.75rem;margin:1rem 0}.vx-expenses .quick-add>summary{list-style:none;cursor:pointer;display:inline-flex;align-items:center;gap:.4rem;background:#6941b5;color:#fff;border-radius:.5rem;padding:.55rem 1rem;margin:.75rem;font-weight:600}.vx-expenses .quick-add>summary::-webkit-details-marker{display:none}.vx-expenses .quick-add[open]>summary{margin-bottom:0}.vx-expenses .quick-add form{padding:0 1rem 1rem}.vx-expenses .quick-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,11rem),1fr));gap:.75rem;align-items:end}.vx-expenses .quick-grid label{margin:0}.vx-expenses .quick-grid .wide{grid-column:span 2}.vx-expenses .quick-hint{font-size:.8rem;opacity:.8;margin:.5rem 0 0}
</style>
<x-filament::section><div class="vx-expenses">
<nav><a href="{{ route('filament.admin.pages.accounting-reports',['report'=>'profit']) }}">← Totals / Profit</a></nav><p>Enter salaries and operating expenses not already included in VortexOps payroll. Use zero where no expense applies.</p>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
@php
$quickErrors = $errors->getBag('quick');
$quickBusiness = old('business_id', $edit?->business_id ?? request('business'));
$quickMonth = old('month', $edit ? substr($edit->month,0,7) : now()->format('Y-m'));
@endphp
<details class="quick-add" @if($quickErrors->any()) open @endif><summary>+ Add expense</summary>
<form method="post" action="{{ route('accounting.expenses.add') }}" aria-label="Add expense">@csrf
@foreach($quickErrors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<div class="quick-grid">
<label>Business <select name="business_id" required>@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected((string) $quickBusiness === (string) $id)>{{ $name }}</option>@endforeach</select></label>
<label>Month <input type="month" name="month" required value="{{ $quickMonth }}"></label>
<label>Category <select name="category" required><option value="" disabled @selected(!old('category'))>Select category</option>@foreach(\App\Http\Controllers\AccountingExpenseController::CATEGORIES as $key=>$label)<option value="{{ $key }}" @selected(old('category')===$key)>{{ $label }}</option>@endforeach</select></label>
<label class="wide">Expense label <input name="description" maxlength="250" required value="{{ old('description') }}" placeholder="What it was for"></label>
<label>Amount <input name="amount" type="number" step=".01" min="0" max="999999999.99" required value="{{ old('amount') }}"></label>
<label class="wide">Note (optional) <input name="note" maxlength="500" value="{{ old('note') }}" placeholder="Receipt, invoice or reason"></label>
<div><button type="submit">Save expense</button></div>
</div>
<p class="quick-hint">Adds one entry to that month. Entries already recorded for the month stay as they are. "Included" categories are paid from the burden collected; "Other" categories come out of profit.</p>
</form></details>
<form method="post" action="{{ route('accounting.expenses.store') }}">@csrf
<input type="hidden" name="mode" value="items" id="entry-mode"><fieldset><legend>Reporting period</legend><div class="period-grid"><label>Business <select name="business_id" required>@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected(old('business_id',$edit?->business_id) == $id)>{{ $name }}</option>@endforeach</select></label>
<label>Month <input type="month" name="month" required value="{{ old('month',$edit ? substr($edit->month,0,7) : now()->format('Y-m')) }}"></label>
</div></fieldset><fieldset id="expense-items"><legend>Monthly expenses</legend><p>Enter external expenses only. Do not duplicate recorded profit-share payments. Empty itemization confirms zero expenses.</p>
<div id="item-list"></div><button type="button" id="add-item">Add expense or salary</button>
<template id="item-template"><div style="border:1px solid #ccc;padding:.75rem;margin:.5rem 0"><label>Category <select data-field="category" required><option value="" disabled selected>Select category</option><option value="covered_salaries">Salaries Included</option><option value="covered_expenses">Expenses Included</option><option value="other_salaries">Other salary</option><option value="other_expenses">Other expense</option></select></label><label>Expense label <input data-field="description" maxlength="250" required></label><label>Amount <input data-field="amount" type="number" step=".01" min="0" max="999999999.99" required></label><button type="button" data-remove>Remove item</button></div></template>
</fieldset>
{{-- Preserve previously saved payroll mappings without requiring monthly configuration. --}}
<fieldset><legend>Automatic payroll expenses (optional)</legend><p>Only add wages not already included in manual salary totals. Finalized weekly burden allowances are automatically included in burden-covered salaries; do not enter them again in manual amounts.</p>
@foreach(['show_hours'=>'Show wages','hourly'=>'Hourly wages','clocked_time'=>'Clocked wages','pwe_labels'=>'Packing / labels','fulfillment_shipments'=>'Fulfillment shipment pay','package'=>'Package pay','flat_rate'=>'Flat rate','run_adjustment'=>'Other pay adjustments'] as $type=>$label)
@php
$category = old('payroll_selection.'.$type, json_decode($edit?->payroll_selection ?? '{}',true)[$type] ?? '');
@endphp
<label>{{ $label }} <select name="payroll_selection[{{ $type }}]"><option value="" @selected($category==='')>Not classified</option><option value="external" @selected($category==='external')>Already included / external</option><option value="covered_salaries" @selected($category==='covered_salaries')>Burden-covered salaries</option><option value="other_salaries" @selected($category==='other_salaries')>Other salaries</option></select></label>
@endforeach
</fieldset>
<fieldset><legend>Repeat and notes</legend><label>Repeat through (optional) <input type="month" name="repeat_through" value="{{ old('repeat_through') }}"></label><p>Copies the entered expenses and payroll mapping into missing months only, up to 24 months including the selected month. Existing later records are preserved. Enter only recurring amounts when using this option; review each month for changes.</p>
<label>Source / revision reason <textarea name="notes" required maxlength="2000">{{ old('notes',$edit?->notes ?? 'Monthly expense entry') }}</textarea></label></fieldset><div class="actions"><button type="submit">Save Expenses</button><a href="{{ route('filament.admin.pages.accounting-reports',['report'=>'profit']) }}">Back to report</a></div></form>
<h2>Recorded months</h2><div class="table"><table><thead><tr><th>Business</th><th>Month</th><th>Salaries Included</th><th>Expenses Included</th><th>Other Salaries</th><th>Other Expenses</th><th>Notes</th><th>Itemization</th><th>Action</th></tr></thead><tbody>@foreach($rows as $row)<tr><td>{{ $businesses[$row->business_id] ?? 'Unknown' }}</td><td>{{ $row->month }}</td>@foreach(['covered_salaries','covered_expenses','other_salaries','other_expenses','notes'] as $key)<td>{{ $row->$key }}</td>@endforeach<td>@if($row->items!==null)<details><summary>View items</summary>@foreach(json_decode($row->items,true) ?? [] as $item)<p>{{ $item['description'] }} · {{ str($item['category'])->headline() }} · {{ number_format($item['amount'],2) }}</p>@endforeach</details>@else Monthly totals @endif</td><td><a href="{{ route('filament.admin.pages.accounting-expenses',['business'=>$row->business_id,'month'=>substr($row->month,0,7)]) }}">Edit</a></td></tr>@endforeach</tbody></table></div><script>
const list=document.getElementById('item-list');
let index=0;

function addItem(data={}){const fragment=document.getElementById('item-template').content.cloneNode(true);const row=fragment.firstElementChild;row.querySelectorAll('[data-field]').forEach(input=>{const field=input.dataset.field;input.name='items['+index+']['+field+']';if(data[field]!==undefined)input.value=data[field];});index++;row.querySelector('[data-remove]').addEventListener('click',()=>row.remove());list.appendChild(fragment);}
document.getElementById('add-item').addEventListener('click',()=>addItem());
@php
$initialItems = old('items',json_decode($edit?->items ?? '[]',true) ?? []);
if ($edit && $edit->items === null && old('items') === null) {
    foreach (['covered_salaries'=>'Salaries Included','other_salaries'=>'Other Salaries','covered_expenses'=>'Expenses Included','other_expenses'=>'Other Expenses'] as $key=>$label) {
        if ((float) ($edit->$key ?? 0) !== 0.0) $initialItems[] = ['category'=>$key,'description'=>$label.' (previously recorded total)','amount'=>$edit->$key];
    }
}
@endphp
@foreach($initialItems as $item)
addItem(@js($item));
@endforeach

</script></div></x-filament::section>
</x-filament-panels::page>