<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Monthly expenses · VortexOps</title><style>body{font:16px/1.5 system-ui;max-width:70rem;margin:2rem auto;padding:1rem}label{display:block;margin:1rem 0}input,select,textarea,button{font:inherit;padding:.5rem}table{border-collapse:collapse}td,th{padding:.5rem;border:1px solid #ccc}.table{overflow:auto}</style></head><body>
<h1>Monthly operating expenses</h1><p>Enter complete monthly totals, including explicit zeros. Do not enter profit-share payments again. Saving replaces the selected business and month's totals and records an audit event.</p>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<form method="post" action="{{ route('accounting.expenses.store') }}">@csrf
<label>Entry method <select name="mode" id="entry-mode"><option value="totals">Monthly totals</option><option value="items" @selected(old('mode')==='items')>Itemized expenses and salaries</option></select></label>
<label>Business <select name="business_id" required>@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected(old('business_id') == $id)>{{ $name }}</option>@endforeach</select></label>
<label>Month <input type="month" name="month" required value="{{ old('month',now()->format('Y-m')) }}"></label>
<fieldset id="monthly-totals"><legend>Monthly totals</legend>
@foreach(['covered_salaries'=>'Burden-covered salaries','covered_expenses'=>'Burden-covered expenses','other_salaries'=>'Other salaries','other_expenses'=>'Other expenses'] as $key=>$label)
<label>{{ $label }} <input name="{{ $key }}" type="number" step=".01" min="0" required value="{{ old($key) }}"></label>@endforeach
</fieldset>
<fieldset id="expense-items" hidden><legend>Itemized expenses</legend><p>Enter external expenses only. Do not duplicate recorded profit-share payments. Empty itemization confirms zero expenses.</p>
<div id="item-list"></div><button type="button" id="add-item">Add expense or salary</button>
<template id="item-template"><div style="border:1px solid #ccc;padding:.75rem;margin:.5rem 0"><label>Category <select data-field="category"><option value="covered_salaries">Burden-covered salary</option><option value="covered_expenses">Burden-covered expense</option><option value="other_salaries">Other salary</option><option value="other_expenses">Other expense</option></select></label><label>Description <input data-field="description" maxlength="250" required></label><label>Amount <input data-field="amount" type="number" step=".01" min="0" max="999999999.99" required></label><button type="button" data-remove>Remove item</button></div></template>
</fieldset>
<fieldset><legend>Automatic payroll expenses (optional)</legend><p>Choose categories only for payroll not already included in the manual amounts above. Finalized wages are assigned by pay period end; tips and profit-share lines are excluded. Mixed or sales-based compensation is not included here.</p>
@foreach(['show_hours'=>'Show wages','hourly'=>'Hourly wages','pwe_labels'=>'Packing / labels','package'=>'Package pay','flat_rate'=>'Flat rate'] as $type=>$label)
<label>{{ $label }} <select name="payroll_selection[{{ $type }}]"><option value="external" @selected(old('payroll_selection.'.$type,'external')==='external')>Do not add automatically</option><option value="covered_salaries" @selected(old('payroll_selection.'.$type)==='covered_salaries')>Add to burden-covered salaries</option><option value="other_salaries" @selected(old('payroll_selection.'.$type)==='other_salaries')>Add to other salaries</option></select></label>
@endforeach
</fieldset>
<label>Repeat through (optional) <input type="month" name="repeat_through" value="{{ old('repeat_through') }}"></label><p>Copies the entered expenses and payroll mapping into missing months only, up to 24 months including the selected month. Existing later records are preserved. Enter only recurring amounts when using this option; review each month for changes.</p>
<label>Source / revision reason <textarea name="notes" required maxlength="2000">{{ old('notes') }}</textarea></label><button>Save monthly totals</button></form>
<h2>Recorded months</h2><div class="table"><table><thead><tr><th>Business</th><th>Month</th><th>Covered salaries</th><th>Covered expenses</th><th>Other salaries</th><th>Other expenses</th><th>Notes</th><th>Itemization</th><th>Payroll mapping</th></tr></thead><tbody>@foreach($rows as $row)<tr><td>{{ $businesses[$row->business_id] ?? 'Unknown' }}</td><td>{{ $row->month }}</td>@foreach(['covered_salaries','covered_expenses','other_salaries','other_expenses','notes'] as $key)<td>{{ $row->$key }}</td>@endforeach<td>@if($row->items!==null)<details><summary>View items</summary>@foreach(json_decode($row->items,true) ?? [] as $item)<p>{{ $item['description'] }} · {{ str($item['category'])->headline() }} · {{ number_format($item['amount'],2) }}</p>@endforeach</details>@else Monthly totals @endif</td><td>@foreach(json_decode($row->payroll_selection ?? "{}",true) ?: [] as $type=>$category) @if($category!=='external')<div>{{ str($type)->headline() }} → {{ str($category)->headline() }}</div>@endif @endforeach</td></tr>@endforeach</tbody></table></div><script>
const mode=document.getElementById('entry-mode'), totals=document.getElementById('monthly-totals'), items=document.getElementById('expense-items'), list=document.getElementById('item-list');
let index=0;
function sync(){const itemMode=mode.value==='items';totals.hidden=itemMode;totals.disabled=itemMode;items.hidden=!itemMode;items.disabled=!itemMode;}
function addItem(data={}){const fragment=document.getElementById('item-template').content.cloneNode(true);const row=fragment.firstElementChild;row.querySelectorAll('[data-field]').forEach(input=>{const field=input.dataset.field;input.name='items['+index+']['+field+']';if(data[field]!==undefined)input.value=data[field];});index++;row.querySelector('[data-remove]').addEventListener('click',()=>row.remove());list.appendChild(fragment);}
document.getElementById('add-item').addEventListener('click',()=>addItem());mode.addEventListener('change',sync);
@foreach(old('items',[]) as $item)
addItem(@js($item));
@endforeach
sync();
</script></body></html>