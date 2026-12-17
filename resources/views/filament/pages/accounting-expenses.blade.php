<x-filament-panels::page>
<style>
.vx-expenses label{display:grid;gap:.35rem;margin:.75rem 0;font-weight:500}.vx-expenses input:not([type=hidden]),.vx-expenses select,.vx-expenses textarea{display:block;width:100%;max-width:36rem;min-height:2.5rem;border:1px solid #9ca3af;border-radius:.5rem;padding:.5rem .75rem;background:transparent;color:inherit}.vx-expenses fieldset{border:1px solid #9ca3af66;border-radius:.75rem;padding:1rem;margin:1rem 0}.vx-expenses fieldset[hidden]{display:none}.vx-expenses legend{padding:0 .5rem;font-weight:600}.vx-expenses button{background:#6941b5;color:white;border-radius:.5rem;padding:.5rem 1rem}.vx-expenses h2{font-size:1.25rem;font-weight:600;margin:1rem 0}.vx-expenses p{margin:.75rem 0}.vx-expenses .table{overflow:auto}.vx-expenses table{width:100%;border-collapse:collapse}.vx-expenses th,.vx-expenses td{padding:.75rem;text-align:left;border-bottom:1px solid #9ca3af44}.vx-expenses a{text-decoration:underline}
.vx-expenses .period-grid,.vx-expenses .expense-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,16rem),1fr));gap:1rem}.vx-expenses .period-grid label,.vx-expenses .expense-grid label{margin:0}.vx-expenses input:not([type=hidden]),.vx-expenses select,.vx-expenses textarea{max-width:none}.vx-expenses fieldset{padding:1.25rem;margin:1.25rem 0}.vx-expenses .form-intro{font-size:.875rem;opacity:.85}.vx-expenses .actions{display:flex;align-items:center;gap:1rem;flex-wrap:wrap;margin-top:1.25rem}.vx-expenses thead th{background:#9ca3af15;font-size:.8rem}.vx-expenses tbody tr:nth-child(even){background:#9ca3af0c}.vx-expenses .table{border:1px solid #9ca3af44;border-radius:.75rem}.vx-expenses nav a{display:inline-block;padding:.5rem .75rem;border:1px solid #9ca3af55;border-radius:.5rem;text-decoration:none}
/* Same tokens and shapes as the accounting reports (accounting/workbook-styles). */
.vx-expenses{color:var(--vxw-text);font-size:14px}
.vx-expenses fieldset{border:1px solid var(--vxw-border);border-radius:var(--vxw-radius,14px);background:var(--vxw-surface);box-shadow:var(--vxw-shadow);padding:16px 18px}
.vx-expenses legend{padding:0 6px;font-size:15px;font-weight:700}
.vx-expenses label{font-size:13px;font-weight:600;color:var(--vxw-muted)}
.vx-expenses input:not([type=hidden]),.vx-expenses select,.vx-expenses textarea{min-height:38px;border:1px solid var(--vxw-border);border-radius:var(--vxw-radius-sm,10px);background-color:var(--vxw-surface);color:var(--vxw-text);font-size:14px;font-weight:500}
.vx-expenses :is(input,select,textarea):focus{outline:none;border-color:var(--vxw-accent);box-shadow:var(--vxw-ring)}
.vx-expenses button{min-height:38px;padding:0 16px;border:1px solid var(--vxw-accent);border-radius:var(--vxw-radius-sm,10px);background:var(--vxw-accent);color:#fff;font-weight:650}
.vx-expenses button[type=button]{background:var(--vxw-surface);color:var(--vxw-accent-ink);border-color:var(--vxw-border)}
.vx-expenses button[data-remove]{color:var(--vxw-bad)}
.vx-expenses #item-list>div{border:1px solid var(--vxw-border)!important;border-radius:var(--vxw-radius-sm,10px);background:var(--vxw-surface-2)}
.vx-expenses nav a,.vx-expenses .actions a{display:inline-flex;align-items:center;min-height:36px;padding:0 12px;border:1px solid var(--vxw-border);border-radius:var(--vxw-radius-sm,10px);background:var(--vxw-surface);color:var(--vxw-accent-ink);font-weight:600;text-decoration:none}
.vx-expenses h2{font-size:17px;font-weight:700}
.vx-expenses p{color:var(--vxw-muted)}
.vx-expenses .table{border:1px solid var(--vxw-border);border-radius:var(--vxw-radius,14px);background:var(--vxw-surface);box-shadow:var(--vxw-shadow)}
.vx-expenses thead th{background:color-mix(in oklab,var(--vxw-accent) 6%,var(--vxw-surface));color:var(--vxw-muted);font-size:12px;font-weight:700;white-space:nowrap}
.vx-expenses :is(th,td){border-bottom-color:var(--vxw-border)}
.vx-expenses tbody td:nth-child(n+3):nth-child(-n+6),.vx-expenses thead th:nth-child(n+3):nth-child(-n+6){text-align:right;font-variant-numeric:tabular-nums}
.vx-expenses tbody tr:hover{background:color-mix(in oklab,var(--vxw-accent) 5%,var(--vxw-surface))}
.vx-expenses td a{color:var(--vxw-accent-ink);font-weight:600}
@media(max-width:700px){.vx-expenses :is(input:not([type=hidden]),select,button,nav a,.actions a){min-height:44px}}
</style>
<x-filament::section><div class="vx-expenses">
<nav><a href="{{ route('filament.admin.pages.accounting-reports',['report'=>'profit']) }}">← Totals / Profit</a></nav><p>Enter salaries and operating expenses not already included in VortexOps payroll. Use zero where no expense applies.</p>
@if(session('status'))<p role="status">{{ session('status') }}</p>@endif
@foreach($errors->all() as $error)<p role="alert">{{ $error }}</p>@endforeach
<form method="post" action="{{ route('accounting.expenses.store') }}">@csrf
<input type="hidden" name="mode" value="items" id="entry-mode"><fieldset><legend>Reporting period</legend><div class="period-grid"><label>Business <select name="business_id" required>@foreach($businesses as $id=>$name)<option value="{{ $id }}" @selected(old('business_id',$edit?->business_id) == $id)>{{ $name }}</option>@endforeach</select></label>
<label>Month <input type="month" name="month" required value="{{ old('month',$edit ? substr($edit->month,0,7) : now()->format('Y-m')) }}"></label>
</div></fieldset><fieldset id="expense-items"><legend>Monthly expenses</legend><p>Enter external expenses only. Do not duplicate recorded profit-share payments. Empty itemization confirms zero expenses.</p>
<div id="item-list"></div><button type="button" id="add-item">Add expense or salary</button>
<template id="item-template"><div style="border:1px solid #ccc;padding:.75rem;margin:.5rem 0"><label>Category <select data-field="category" required><option value="" disabled selected>Select category</option><option value="covered_salaries">Salaries Included</option><option value="covered_expenses">Expenses Included</option><option value="other_salaries">Other salary</option><option value="other_expenses">Other expense</option></select></label><label>Expense label <input data-field="description" maxlength="250" required></label><label>Amount <input data-field="amount" type="number" step=".01" min="0" max="999999999.99" required></label><button type="button" data-remove>Remove item</button></div></template>
</fieldset>
{{-- Preserve previously saved payroll mappings without requiring monthly configuration. --}}
<fieldset><legend>Automatic payroll expenses (optional)</legend><p>Only add wages not already included in manual salary totals.</p>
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