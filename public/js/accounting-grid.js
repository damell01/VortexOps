(() => {
'use strict';
const textFields = new Set('streamer channel source type title status label month date created_date current_status from until run line loan_id member_type work_title work_date order_id transaction_type category'.split(' '));
const number = k => !textFields.has(k);
const cash = new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'});
const format = (k,v) => v == null ? '—' : !number(k) ? String(v)
    : ['hours','recorded_hours'].includes(k) ? (+v).toFixed(2) : k==='margin' ? (+v).toFixed(2)+'%'
    : ['lines','missing','shows','shipments','recorded_shipments','pwe_count','label_count'].includes(k) ? String(v) : cash.format(v);

// Work snapshots on different payout lines can refer to the same work. Do not sum them.
const lineOnly = new Set(['recorded_hours','recorded_shipments','pwe_count','label_count']);
function totals(rows, keys) {
    const result = {};
    for (const k of keys.filter(number)) {
        if (['profit_hour','sales_hour','margin'].includes(k)||lineOnly.has(k)) continue;
        const source = k==='hours' && keys.includes('shows') ? rows.filter(r=>r.shows) : rows;
        result[k] = !source.length || source.some(r=>r[k]==null) ? null :
            source.reduce((sum,r)=>sum+(k==='hours'? +r[k] : Math.round(+r[k]*100)),0)/(k==='hours'?1:100);
    }
    const shows = rows.filter(r=>r.shows);
    const revenue = keys.includes('shows') ? (shows.some(r=>r.sales_revenue==null) ? null :
        shows.reduce((sum,r)=>sum+Number(r.sales_revenue),0)) : result.gross;
    result.sales_hour = result.hours>0 && revenue!=null ? revenue/result.hours : null;
    result.profit_hour = result.hours>0 && result.business!=null ? result.business/result.hours : null;
    result.margin = result.gross>0 && result.business!=null ? 100*result.business/result.gross : null;
    return result;
}
const columnOrder = {
    profit:['month','streamer','gross','cost','basis','hours','sales_hour','business','burden','profit_hour','margin','lines','missing'],
    sales:['title','date','streamer','channel','shows','gross','fees','net','settled','sales_revenue','tips','hours','sales_hour','status','source','refunds','corrections'],
    payroll:['streamer','from','until','sales_pay','tips_pay','profit_share_pay','other_pay','compensation','loan','ledger','net','status','channel','type','line','member_type','work_date','work_title','recorded_hours','recorded_shipments','pwe_count','label_count','run','tips'],
    loans:['streamer','loan_id','created_date','current_status','original_amount','current_balance','period_manual_payments','period_payroll_payments','period_other_payments','period_total_payments','label','lifetime_recorded_payments','unreconciled_balance_difference'],
    expenses:['month','business_revenue','burden','covered_salaries','other_salaries','covered_expenses','other_expenses','inventory_promotion','inventory_donation','burden_balance','profit','recorded_compensation','status'],
    refunds:['date','order_id','channel','streamer','category','transaction_type','amount'],
    fulfillment:['streamer','work_date','work_title','from','until','status','type','recorded_hours','recorded_shipments','pwe_count','label_count','compensation','loan','ledger','net','line','channel','member_type','run','sales_pay','tips_pay','profit_share_pay','other_pay','tips']
};
const optionalColumns = {profit:['lines','missing'],sales:[],payroll:['run','tips'],loans:['label','lifetime_recorded_payments','unreconciled_balance_difference'],expenses:[],refunds:[],fulfillment:['run','tips','sales_pay','tips_pay','profit_share_pay','other_pay','member_type']};
const defaultGroup = {profit:'month',sales:'channel streamer',payroll:'streamer',loans:'',expenses:'',refunds:'month streamer',fulfillment:'streamer month'};
const groups = {
    sales:['channel streamer','streamer','streamer month week day','month streamer','year quarter month','month week day','week day','day','channel','source'],
    profit:['month','year month','streamer month','month streamer','streamer','quarter'],
    payroll:['streamer','streamer run','run streamer','month streamer','channel streamer','type','run'],
    loans:['streamer','current_status streamer'], expenses:['year month','year','quarter','month'],refunds:['month streamer','channel streamer','streamer','category','month'],fulfillment:['streamer month','month streamer','run streamer','streamer','type']
};
const iso = d=>d.toISOString().slice(0,10);
function bucket(r,k) {
    const day=String(r.date||r.month||r.until||r.created_date||'').slice(0,10);
    if(['year','quarter','month','day','week'].includes(k)&&(!day||!Number.isFinite(new Date(day).getTime()))) return 'Undated';
    if(k==='year') return day.slice(0,4);
    if(k==='quarter') return day.slice(0,4)+' Q'+Math.ceil(+day.slice(5,7)/3);
    if(k==='month') return day.slice(0,7);
    if(k==='day') return day;
    if(k==='week'){
        const d=new Date(day);
        if(!Number.isFinite(d.getTime()))return 'Undated';
        d.setUTCDate(d.getUTCDate()-(d.getUTCDay()+6)%7);
        return 'Week of '+iso(d);
    }
    if(k==='run') return '#'+r.run+' · '+r.from+' – '+r.until;
    return r[k]??'Unassigned';
}
const prettyLabel = value => String(value).replaceAll('_',' ').replace(/\b\w/g,c=>c.toUpperCase());
const groupLabel = value => value.split(' ').map(prettyLabel).join(' › ');
function dateLabel(value){
    if(/^\d{4}-\d{2}(?:-\d{2})?$/.test(String(value))) {
        const day=String(value).length===7?value+'-01':value;
        return new Date(day+'T00:00:00Z').toLocaleDateString('en-US',{month:'short',...(String(value).length===10?{day:'numeric'}:{}),year:'numeric',timeZone:'UTC'});
    }
    return String(value);
}
function node(tag,label,cls) {
    const el=document.createElement(tag);
    if(label!=null) el.textContent=label;
    if(cls) el.className=cls;
    return el;
}
function mount(root) {
    if(root.dataset.ready) return;
    root.dataset.ready='1';
    const $=s=>root.querySelector(s), form=$('form'), grid=$('.viewport'), body=$('[data-body]');
    const group=$('[data-grouping]'), level=$('[data-level]'), find=$('[data-find]'), output=$('output');
    const url=key=>root.dataset.url.replace(/sales$/,key)+'?'+scope;
    let tab=root.dataset.tab, scope=new URLSearchParams(new FormData(form)).toString();
    let data, keys, cols, rows, visible, summary, current, widths={}, start, end, drag, request=0, timer;
    const person=$('[data-person]');let selectedPerson='';
    const state=new Map();
    const worker=$('[data-worker]');
    let rowHeight=33;
    const toggleFilters=$('[data-toggle-filters]'), filterPanel=$('.book-filter-panel');
    function showFilters(open){
        filterPanel.hidden=!open;
        toggleFilters.setAttribute('aria-expanded',String(open));
    }
    toggleFilters.onclick=()=>showFilters(filterPanel.hidden);
    filterPanel.addEventListener('keydown',event=>{
        if(event.key==='Escape'&&!filterPanel.querySelector('details[open]')){
            showFilters(false);
            toggleFilters.focus();
        }
    });
    const params=new URLSearchParams(location.search);
    let detail=false, workerId=params.get('worker_id')||'', detailMonth=params.get('work_month')||'';
    function rememberWorker(){
        const link=new URL(location.href);
        for(const [key,value] of [['worker_id',workerId],['work_month',detailMonth]]){
            if(value)link.searchParams.set(key,value);
            else link.searchParams.delete(key);
        }
        history.replaceState(history.state,'',link);
    }
    const family=key=>({refunds:'sales',fulfillment:'payroll'})[key]||key;
    function navigation(){
        const roomy=detail||tab==='payroll'||tab==='fulfillment';
        rowHeight=roomy?42:33;
        root.toggleAttribute('data-roomy',roomy);
        root.style.setProperty('--row-height',rowHeight+'px');
        const active=detail?'streamer':family(tab);
        root.querySelectorAll('[data-sheet]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.sheet===active)));
        const tabs=$('.tabs'), selectedTab=$('[data-sheet][aria-pressed=true]');
        if(selectedTab&&tabs.scrollWidth>tabs.clientWidth){
            const delta=selectedTab.getBoundingClientRect().left-tabs.getBoundingClientRect().left;
            tabs.scrollLeft+=delta-(tabs.clientWidth-selectedTab.offsetWidth)/2;
        }
        $('[data-related]').hidden=!['sales','payroll'].includes(active);
        root.querySelectorAll('[data-related-sheet]').forEach(b=>{
            b.hidden=family(b.dataset.relatedSheet)!==active;
            b.setAttribute('aria-pressed',String(b.dataset.relatedSheet===tab));
        });
        $('[data-streamer-tools]').hidden=!detail;
        person.hidden=detail;
        root.querySelectorAll('[data-detail]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.detail===tab)));
        if(!detail)return;
        const people=new Map((data.filterOptions?.people||[]).map(p=>[String(p.id),p.name]));
        for(const row of data.rows)if(row.streamer_id)people.set(String(row.streamer_id),row.streamer);
        worker.replaceChildren(new Option('Select streamer',''),...[...people].map(([id,name])=>new Option(name+' · #'+id,id)));
        if(!workerId)workerId=String(data.rows.find(r=>r.streamer_id)?.streamer_id||people.keys().next().value||'');
        worker.value=workerId;
        if(workerId&&!worker.value){
            worker.add(new Option('No matching worker',workerId));
            worker.value=workerId;
        }
        rememberWorker();
        $('[data-month-reset]').hidden=!detailMonth;
        $('[data-month-reset]').textContent=dateLabel(detailMonth)+' ×';
    }
    const dashboard=$('[data-dashboard]');
    let mode='sheet';
    try{if(localStorage.getItem('vx.accounting.view.'+root.dataset.pref)==='dashboard')mode='dashboard'}catch{}
    function setMode(next){
        mode=next;
        root.dataset.view=mode;
        root.querySelectorAll('[data-view-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.viewMode===mode)));
        if(dashboard)dashboard.hidden=mode!=='dashboard'||grid.hidden||!rows?.length;
        try{localStorage.setItem('vx.accounting.view.'+root.dataset.pref,mode)}catch{}
        if(!grid.hidden&&rows){if(mode==='sheet')requestAnimationFrame(()=>{calculateWidths();render($('.head'),{},-1,'head');render($('.foot'),{r:totals(rows,keys),label:'Filtered total',foot:true},-1,'foot');paint()});else renderDashboard();}
    }
    root.querySelectorAll('[data-view-mode]').forEach(b=>b.onclick=()=>setMode(b.dataset.viewMode));
    setMode(mode);
    function renderDashboard(){
        if(!dashboard||mode!=='dashboard')return;
        dashboard.replaceChildren();
        const grouping=group.value.split(' ').filter(Boolean);
        const dimensions={sales:'channel',payroll:'streamer',loans:'streamer',profit:'streamer',expenses:'month',refunds:'category',fulfillment:'streamer'};
        const dimension=grouping[0]||dimensions[tab];
        const sets=new Map();
        for(const row of rows){const label=bucket(row,dimension);if(!sets.has(label))sets.set(label,[]);sets.get(label).push(row)}
        const heading=node('h3','Breakdown by '+dimension.replaceAll('_',' '));
        const intro=node('div',null,'dashboard-heading');intro.append(heading,node('p','Select a group to review its underlying records in the spreadsheet.','dashboard-note'));dashboard.append(intro);
        const table=node('table'),thead=node('thead'),tr=node('tr');
        const metrics=detail&&tab==='sales'?['gross','cost','compensation','business']:({sales:['gross','net','sales_revenue','tips'],payroll:['sales_pay','tips_pay','profit_share_pay','other_pay','net'],loans:['original_amount','period_total_payments','current_balance'],profit:['gross','cost','business'],expenses:['business_revenue','recorded_compensation','profit'],refunds:['amount'],fulfillment:['compensation','loan','ledger','net']}[tab]||[]).filter(k=>keys.includes(k));
        const chartMetric=detail&&tab==='sales'?'business':({sales:'sales_revenue',payroll:'net',loans:'current_balance',profit:'business',expenses:'profit',refunds:'amount',fulfillment:'net'})[tab];
        const chartRows=[...sets].map(([label,part])=>({label,value:totals(part,keys)[chartMetric]})).filter(x=>x.value!=null&&Number.isFinite(x.value));
        if(chartRows.length){
            const visuals=node('div',null,'dashboard-visuals'), chart=node('section',null,'dashboard-chart'), breakdown=node('section',null,'dashboard-chart');
            chart.append(node('h4',data.columns[chartMetric]||'Report totals'));
            const sorted=chartRows.slice().sort((a,b)=>Math.abs(b.value)-Math.abs(a.value));
            const max=sorted.reduce((m,x)=>Math.max(m,Math.abs(x.value)),1);
            for(const x of sorted.slice(0,6)){
                const line=node('div',null,'dashboard-bar-row'), text=node('div',null,'dashboard-bar-label');
                text.append(node('span',String(x.label)),node('strong',format(chartMetric,x.value)));
                const track=node('div',null,'dashboard-track'),fill=node('div',null,'dashboard-fill'+(x.value<0?' loss':''));
                fill.style.width=(100*Math.abs(x.value)/max)+'%';track.setAttribute('aria-hidden','true');track.append(fill);line.append(text,track);chart.append(line);
            }
            if(sorted.length>6)chart.append(node('p','Showing 6 of '+sorted.length+' groups. All groups are listed below.','dashboard-note'));
            breakdown.append(node('h4','Selected period totals'));
            const total=totals(rows,keys);
            for(const k of metrics){const line=node('div',null,'dashboard-total-line');line.append(node('span',data.columns[k]),node('strong',format(k,total[k])));breakdown.append(line)}
            visuals.append(chart,breakdown);dashboard.append(visuals);
        }
        for(const label of [dimension.replaceAll('_',' '),...metrics.map(k=>data.columns[k])]){const th=node('th',label);th.scope='col';tr.append(th)}
        thead.append(tr);table.append(thead);
        const tbody=node('tbody');
        for(const [label,part] of sets){
            const row=node('tr'),th=node('th');th.scope='row';
            const button=node('button',String(label)+' ›');button.type='button';
            button.onclick=()=>{
                if(grouping[0]!==dimension){const option=[...group.options].find(o=>o.value===dimension)||[...group.options].find(o=>o.value.split(' ')[0]===dimension);if(option)group.value=option.value;else{setMode('sheet');return}}
                current.depth=99;current.expanded.clear();
                // Expand the selected branch only; keep siblings collapsed.
                for(const other of sets.keys())if(other!==label)current.expanded.add(JSON.stringify([other]));
                current.by=group.value;save();rebuild();setMode('sheet');
                const index=visible.findIndex(line=>line.label===String(label)&&line.depth===0);
                if(index>=0){grid.scrollTop=index*rowHeight;paint()}
            };
            th.append(button);row.append(th);
            const values=totals(part,keys);
            for(const k of metrics)row.append(node('td',format(k,values[k])));
            tbody.append(row);
        }
        table.append(tbody);
        const foot=node('tfoot'),totalRow=node('tr'),label=node('th','Filtered total');label.scope='row';totalRow.append(label);
        const values=totals(rows,keys);
        for(const k of metrics)totalRow.append(node('td',format(k,values[k])));
        foot.append(totalRow);table.append(foot);
        const wrap=node('div',null,'dashboard-table');wrap.append(table);dashboard.append(wrap);
        dashboard.hidden=mode!=='dashboard'||grid.hidden||!rows.length;
    }
    const preference=()=> 'vx.sheet.'+root.dataset.pref+'.'+(detail?'detail.':'')+tab;
    function save(){
        try{ localStorage.setItem(preference(),JSON.stringify({width:current.width,hide:current.hide,by:group.value})); }catch{}
    }
    async function open(key,initial=null,inDetail=false){
        const id=++request;
        root.querySelectorAll('[data-person], [data-filters], [data-find], [data-grouping], [data-level], [data-expand], [data-collapse], [data-reset]').forEach(el=>el.inert=true);
        clearTimeout(timer);
        if(current && !grid.hidden) Object.assign(current,{top:grid.scrollTop,left:grid.scrollLeft,query:find.value});
        root.querySelectorAll('[data-csv],[data-summary],[data-detail-export]').forEach(b=>b.disabled=true);
        grid.hidden=true;if(dashboard)dashboard.hidden=true;
        if($('[data-empty]'))$('[data-empty]').hidden=true;
        if($('[data-quick-groups]'))$('[data-quick-groups]').replaceChildren();
        if($('[data-kpis]')){$('[data-kpis]').replaceChildren();$('[data-kpis]').hidden=true;}
        output.textContent='Loading worksheet…';hideFormula();
        try{
            const next=(inDetail&&key==='sales'?null:initial)||await fetch(url(inDetail&&key==='sales'?'streamer':key),{headers:{Accept:'application/json'},cache:'no-store'}).then(r=>{
                if(!r.ok) throw Error(); return r.json();
            });
            if(id!==request) return;
            tab=key; data=next; detail=inDetail;
            const dates=new URLSearchParams(scope), dateLabel=$('[data-date-label]');
            if(dateLabel){const fmt=v=>new Date(v+'T00:00:00Z').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric',timeZone:'UTC'});dateLabel.textContent=fmt(dates.get('from'))+' – '+fmt(dates.get('until'));}
            const yearPicker=$('[data-year]');
            if(yearPicker){
                const y=dates.get('from').slice(0,4);
                yearPicker.value=dates.get('from')===y+'-01-01'&&dates.get('until')===y+'-12-31'?y:'';
            }
            const dateMenu=$('.book-date');if(dateMenu)dateMenu.open=false;
            const classic=new URL($('[data-classic]').href);
            const report=({expenses:'profit',refunds:'sales',fulfillment:'payroll'})[key]||key;
            if(classic.pathname.includes('/accounting/reports/')||classic.pathname.endsWith('/accounting/loans')){
                classic.pathname=classic.pathname.replace(/accounting\/(reports\/[^/]+|loans)$/, 'accounting/'+(report==='loans'?'loans':'reports/'+report));
            }
            classic.search=scope+'&classic=1&report='+report;
            $('[data-classic]').href=classic;
            $('[data-classic]').hidden=key==='refunds'||key==='fulfillment';
            $('[data-book]').href=url('xlsx');
            const historical=$('[data-history]');if(historical){const link=new URL(historical.href);link.searchParams.set('business',dates.get('business'));historical.href=link;}
            const editor=$('[data-editor]');
            if(editor)editor.href=editor.href.split('?')[0]+'?'+scope+'&report=profit&expense_month='+new URLSearchParams(scope).get('until').slice(0,7);
            if(!initial) {
                classic.searchParams.delete('classic');
                if(detail)classic.searchParams.set('worksheet','streamer');
                if(['expenses','refunds','fulfillment'].includes(key))classic.searchParams.set('worksheet',key);
                history.replaceState(history.state,'',classic);
            }
            const available=Object.keys(data.columns);
            const people=[...new Set([...(data.filterOptions?.streamer||[]),...data.rows.map(r=>r.streamer).filter(Boolean),...(selectedPerson?[selectedPerson]:[])])].sort((a,b)=>a.localeCompare(b));
            person.replaceChildren(new Option('All streamers / workers',''),...people.map(name=>new Option(name,name)));
            person.value=selectedPerson;person.disabled=!available.includes('streamer');
            if(person.disabled)person.replaceChildren(new Option('Business-wide report',''));
            keys=detail&&tab==='sales'?['title',...available.filter(k=>k!=='title')]:[...columnOrder[tab].filter(k=>available.includes(k)),...available.filter(k=>!columnOrder[tab].includes(k))];
            let config={};
            try{config=JSON.parse(localStorage.getItem(preference()))||{}}catch{}
            const stateKey=detail?'detail.'+tab:tab;
            const grouping=detail?'':defaultGroup[tab];
            current=state.get(stateKey)||{width:{},hide:optionalColumns[tab],by:grouping,...config,filters:{},expanded:new Set(),depth:tab==='profit'&&(!config.by||config.by==='month')?0:1,query:''};
            state.set(stateKey,current);
            find.value=current.query;
            group.replaceChildren();
            for(const g of [...groups[tab],'']) group.add(new Option('Group by: '+(g?groupLabel(g):'None'),g));
            const preset={timeline:'streamer month week day',streamer:'streamer',none:''}[root.dataset.group];
            if(initial && preset!==undefined && key==='sales') current.by=preset;
            if([...group.options].some(o=>o.value===current.by)) group.value=current.by;
            current.by=group.value;
            navigation();
            const heading=$('[data-report-heading]');if(heading)heading.textContent=detail?'Streamer detail':({profit:'Totals / Profit',sales:'Sales',payroll:'Payroll',loans:'Loans',expenses:'Expenses',refunds:'Refunds & Shipping',fulfillment:'Fulfillment'})[key];
            $('[data-note]').textContent={
                profit:'Monthly streamer totals · Profit/hr and margin use business revenue. See Expenses for final profit after costs.',
                sales:detail?'Show and marketplace lines from Totals / Profit. Unrecorded costs or payouts remain unavailable.':'Gross Rev uses completed earnings when available, otherwise estimated net. Sales/hr excludes Marketplace.',
                payroll:'Finalized runs by period end. Other pay includes mixed compensation without a recorded split. Tips are shown separately.',
                loans:'Balances are current. Expand a loan for payments in this period.',
                expenses:'Monthly reconciliation · Partial months and missing expenses remain unavailable.',
                refunds:'Approved refund and shipping ledger entries by transaction date and recorded business. Signed amounts are shown for review, not deducted again.',
                fulfillment:'Finalized fulfillment payroll transactions. PWE, label and hour counts are recorded per payout line, not summed across lines.'
            }[tab]+'  — means unavailable. Select a dotted figure to see how it was calculated.';
            if(data.allocations && !detail){
                const cost=value=>value==null?'Missing cost':cash.format(value);
                $('[data-note]').textContent += ' Business inventory for this period · Promotions '+cost(data.allocations.inventory_promotion)+' · Donations '+cost(data.allocations.inventory_donation)+' · Included automatically in expenses. Excluded from sales.';
            }
            filters();
            root.querySelectorAll('[inert]').forEach(el=>el.inert=false);
            grid.hidden=false;
            rebuild();
            grid.scrollTop=current.top||0; grid.scrollLeft=current.left||0;
            paint();
            const exportDetails=$('[data-detail-export]');
            exportDetails.hidden=!data.items&&!data.payments;
            exportDetails.textContent=tab==='loans'?'Loan payments · CSV':'Expense items · CSV';
            root.querySelectorAll('[data-csv],[data-summary],[data-detail-export]').forEach(b=>b.disabled=false);
        }catch(e){
            if(id===request){root.querySelectorAll('[inert]').forEach(el=>el.inert=false);grid.hidden=true;if(dashboard)dashboard.hidden=true;if($('[data-kpis]'))$('[data-kpis]').hidden=true;console.error(e);output.textContent='Unable to load worksheet. Check dates and access, then apply again.'}
        }
    }
    function filters(){
        const bar=$('[data-filters]');
        bar.replaceChildren();
        for(const k of ['channel','source','status','current_status','type','member_type','category','columns']){
            const columns=k==='columns';
            if(!columns&&!keys.includes(k)) continue;
            const defaults=tab==='payroll'&&k==='status'?['finalized','submitted_to_adp','paid']:[];
            const options=columns?keys.slice(1):[...new Set([...defaults,...(data.filterOptions?.[k]||[]),...data.rows.map(r=>String(r[k]??'Unassigned'))])].sort();
            if(!columns && current.filters[k]){
                const valid=new Set([...current.filters[k]].filter(v=>options.includes(v)));
                if(valid.size===options.length) delete current.filters[k];
                else current.filters[k]=valid;
            }
            const menu=node('details'), title=node('summary',columns?'Columns':data.columns[k]), panel=node('div');
            const search=node('input'), list=node('section');
            search.placeholder='Search '+title.textContent;
            search.oninput=()=>[...list.children].forEach(l=>l.style.display=l.textContent.toLowerCase().includes(search.value.toLowerCase())?'':'none');
            menu.ontoggle=()=>{if(menu.open) bar.querySelectorAll('details').forEach(m=>{if(m!==menu)m.open=false})};
            const all=node('button','Select all'), none=node('button','Clear'), apply=node('button','Apply');
            for(const button of [all,none,apply]) button.type='button';
            search.type='search'; search.setAttribute('aria-label','Search '+title.textContent);
            all.onclick=()=>list.querySelectorAll('input').forEach(i=>i.checked=true);
            none.onclick=()=>list.querySelectorAll('input').forEach(i=>i.checked=false);
            const label=title.textContent;
            const actions=node('div',null,'sheet-filter-actions');actions.append(all,none,apply);
            const update=()=>title.textContent=columns?label+' ('+keys.filter(k=>!current.hide.includes(k)||k===keys[0]).length+')':label+': '+(current.filters[k] ? (current.filters[k].size===1?[...current.filters[k]][0]:current.filters[k].size+' selected') : 'All');
            update();
            for(const value of options){
                const l=node('label'), input=node('input');
                input.type='checkbox';input.value=value;
                input.checked=columns?!current.hide.includes(value):!current.filters[k]||current.filters[k].has(value);
                l.append(input,columns?data.columns[value]:k==='status'?value.replaceAll('_',' ').replace(/^./,c=>c.toUpperCase()):value);list.append(l);
            }
            apply.onclick=()=>{
                const chosen=new Set([...list.querySelectorAll('input:checked')].map(i=>i.value));
                if(columns) current.hide=options.filter(v=>!chosen.has(v));
                else if(chosen.size===options.length) delete current.filters[k];
                else current.filters[k]=chosen;
                menu.open=false;update();save();rebuild();
            };
            if(options.length>8) panel.append(search);
            if(!options.length) list.append(node('p','No options available for this date range.','sheet-filter-empty'));
            panel.append(list,actions);menu.append(title,panel);bar.append(menu);
        }
    }
    function rebuild(){
        const quick=$('[data-quick-groups]');
        if(quick){quick.replaceChildren();for(const [label,value] of (tab==='sales'?[['Channel','channel streamer'],['Streamer','streamer'],['Show',''],['Day','day'],['Week','week day'],['Month','month week day']]:groups[tab].slice(0,4).map(g=>[g.replaceAll(' ',' / '),g]))){const b=node('button',label);b.type='button';b.setAttribute('aria-pressed',String(group.value===value));b.onclick=()=>{group.value=value;group.dispatchEvent(new Event('change'))};quick.append(b)}}
        start=end=null;
        grid.scrollTop=0;
        const search=find.value.trim().toLowerCase();
        const conditions=Object.entries(current.filters);
        const count=conditions.length+Number(!detail&&!person.disabled&&!!selectedPerson);
        $('[data-filter-label]').textContent=count?'Filters ('+count+')':'Filters';
        rows=data.rows.filter(r=>(detail
            ? workerId && String(r.streamer_id)===workerId && (!detailMonth||bucket(r,'month')===detailMonth)
            : !selectedPerson||!keys.includes('streamer')||r.streamer===selectedPerson)&&conditions.every(([k,set])=>set.has(String(r[k]??'Unassigned'))) &&
            (!search||Object.values(r).join(' ').toLowerCase().includes(search)));
        const k=current.sort;
        if(k) rows.sort((a,b)=>current.dir*(number(k)?a[k]-b[k]:String(a[k]).localeCompare(String(b[k]))));
        const levels=group.value?group.value.split(' '):[];
        level.replaceChildren(new Option('Expand to',''));
        levels.forEach((v,i)=>level.add(new Option(v,String(i))));
        level.add(new Option('Details',String(levels.length)));
        cols=keys.filter((k,i)=>!i||!current.hide.includes(k));
        visible=[];summary=[];
        function walk(items,path){
            const depth=path.length;
            if(depth===levels.length){
                for(const r of items){
                    const children=data.payments?.[r.loan_id]||data.items?.[r.month];
                    const id=tab==='loans'?'loan'+r.loan_id:'expense'+r.month;
                    const opened=current.expanded.has(id)!==(depth<current.depth);
                    visible.push({r,depth,id:children?.length?id:null,opened});
                    if(children&&opened) for(const p of children) {
                        const expense=tab==='expenses';
                        visible.push({r:expense?{[p.category]:p.amount}:{period_total_payments:p.amount},
                            depth:depth+1,label:expense?p.description:p.date+' · '+p.source,detail:true});
                    }
                }
                return;
            }
            const sets=new Map();
            for(const r of items){
                const name=bucket(r,levels[depth]);
                if(!sets.has(name)) sets.set(name,[]);
                sets.get(name).push(r);
            }
            for(const [name,part] of sets){
                const branch=[...path,name], id=JSON.stringify(branch);
                const opened=current.expanded.has(id)!==(depth<current.depth);
                const line={id,opened,depth,label:String(name),count:part.length,r:totals(part,keys),rows:part};
                visible.push(line);
                if(!depth) summary.push(line);
                if(opened) walk(part,branch);
            }
        }
        walk(rows,[]);
        const total=totals(rows,keys);
        const metrics=detail&&tab==='sales'?['gross','hours','cost','compensation','business']:{sales:['gross','fees','net','settled','tips','shows'],payroll:['compensation','sales_pay','tips_pay','profit_share_pay','other_pay','net'],profit:['gross','cost','business','burden','margin'],loans:['original_amount','current_balance','period_total_payments','period_payroll_payments','period_manual_payments'],expenses:['business_revenue','burden','covered_expenses','other_expenses','recorded_compensation','profit'],refunds:['amount'],fulfillment:['compensation','loan','ledger','net']}[tab];
        const strip=$('[data-kpis]');
        if(strip){
            strip.replaceChildren();
            const iconKeys={cost:'cost',burden:'rate',margin:'rate',tips:'tips',tips_pay:'tips',shows:'count',profit:'profit',business:'profit',current_balance:'balance',net:'balance',recorded_compensation:'money',covered_expenses:'cost',other_expenses:'cost',fees:'cost'};
            const emphasis={profit:'profit',sales:'settled',payroll:'net',loans:'current_balance',expenses:'profit',refunds:'amount',fulfillment:'net'}[tab];
            const addMetric=(k,label,display)=>{
                const item=node('div',null,k===emphasis?'metric-highlight':'');
                const icon=node('span',null,'book-metric-icon');icon.setAttribute('aria-hidden','true');
                const template=$('template[data-metric-icon="'+(iconKeys[k]||'money')+'"]');if(template)icon.append(template.content.cloneNode(true));
                const copy=node('div',null,'metric-copy');copy.append(node('span',label),node('strong',display));
                item.append(icon,copy);strip.append(item);
            };
            for(const k of metrics.filter(k=>keys.includes(k))) addMetric(k,data.columns[k],format(k,total[k]));
            if(tab==='loans')addMetric('shows','Active loans',String(rows.filter(row=>row.current_status==='active').length));
            if(tab==='profit'&&!detail&&data.reconciliation?.length&&!selectedPerson&&!search&&!conditions.length){
                const reconciliation=totals(data.reconciliation,['profit']);
                addMetric('profit','Business profit / loss',format('profit',reconciliation.profit));
            }
            strip.hidden=!strip.children.length;
        }
        
        if(!summary.length) summary.push({label:'Filtered total',r:total});
        grid.style.setProperty('--sheet-content-height',(44+rowHeight*(visible.length+1)+18)+'px');
        calculateWidths();
        render($('.head'),{},-1,'head');
        render($('.foot'),{r:total,label:'Filtered total',foot:true},-1,'foot');
        const parts=[rows.length+' records'];
        for(const k of ['channel','streamer'])if(keys.includes(k)){const count=new Set(rows.map(row=>row[k]).filter(Boolean)).size;if(count)parts.push(count+' '+k+(count===1?'':'s'));}
        if(group.value)parts.push(visible.length+' visible rows');
        output.textContent=parts.join(' · ');
        const empty=$('[data-empty]');
        if(empty){empty.hidden=rows.length>0;empty.textContent=data.rows.length?'No records match the selected filters. Reset filters to see available records.':'No records available for this business and date range. Try another date range or report.';}
        grid.classList.toggle('is-empty',!rows.length);
        if(dashboard&&!rows.length)dashboard.hidden=true;
        renderDashboard();
        paint();
    }
    function value(line,k,j){
        if(!j&&line.label!=null)return line.detail?line.label:dateLabel(line.label);
        if(line.detail&&line.r[k]==null)return '';
        if(line.r[k]!=null&&['date','month','from','until','created_date','work_date'].includes(k))return dateLabel(line.r[k]);
        if(line.r[k]!=null&&['status','current_status','type','member_type'].includes(k))return prettyLabel(line.r[k]);
        return format(k,line.r[k]);
    }
    function calculateWidths(){
        widths=Object.fromEntries(cols.map((k,j)=>[k,current.width[k]||(!j?(group.value?(tab==='profit'?168:220):k==='title'?245:156):k==='streamer'?185:Math.max(105,Math.min(220,data.columns[k].length*6+28)))]));
        if(grid.clientWidth<700)widths[cols[0]]=Math.min(widths[cols[0]],Math.max(100,Math.floor(grid.clientWidth*.44)));
        const extra=grid.clientWidth-Object.values(widths).reduce((a,b)=>a+b,0);
        const flexible=cols.filter(k=>!current.width[k]);
        if(extra>0&&flexible.length){const each=Math.floor(extra/flexible.length);flexible.forEach((k,i)=>widths[k]+=each+(i===0?extra-each*flexible.length:0));}
    }
    function render(el,line,i,kind){
        el.replaceChildren();el.setAttribute('role','row');
        cols.forEach((k,j)=>{
            const cell=node('div');
            cell.style.width=(widths[k]||current.width[k]||140)+'px';
            cell.setAttribute('role',kind==='head'?'columnheader':'gridcell');
            if(j&&number(k)) cell.classList.add('cell-number');
            if(kind==='head'){
                const grip=node('i');
                const label=!j&&group.value?groupLabel(group.value)+(group.value.split(' ').includes(k)?'':' / '+data.columns[k]):data.columns[k];
                cell.title=label;
                cell.append(node('span',label,'cell-text'),node('span',current.sort===k?(current.dir===1?'↑':'↓'):'↕','sort-mark'),grip);
                cell.setAttribute('aria-sort',current.sort===k?(current.dir===1?'ascending':'descending'):'none');
                cell.tabIndex=0;
                cell.onclick=e=>{
                    if(e.target===grip)return;
                    current.dir=current.sort===k?-current.dir:1;current.sort=k;rebuild();
                };
                cell.onkeydown=e=>{if(e.key==='Enter')cell.click()};
                grip.onpointerdown=e=>{
                    const x=e.clientX,w=cell.offsetWidth;
                    grip.setPointerCapture(e.pointerId);
                    grip.onpointermove=ev=>{
                        const width=Math.max(84,w+ev.clientX-x);
                        current.width[k]=width;widths[k]=width;
                        grid.querySelectorAll('.gridline > :nth-child('+(j+1)+')').forEach(c=>c.style.width=width+'px');
                    };
                    grip.onlostpointercapture=()=>{grip.onpointermove=null;save()};
                };
            }else{
                if(!j&&!kind){
                    const spacer=node('span',null,'sheet-indent');spacer.style.width=line.depth*16+'px';spacer.setAttribute('aria-hidden','true');cell.append(spacer);
                    if(line.id){
                        const btn=node('button',line.opened?'⌄':'›');
                        btn.type='button';
                        btn.setAttribute('aria-expanded',String(line.opened));
                        btn.setAttribute('aria-label','Toggle '+(line.label||line.r.label));
                        btn.onclick=()=>{
                            const y=grid.scrollTop;
                            if(!current.expanded.delete(line.id))current.expanded.add(line.id);
                            rebuild();grid.scrollTop=y;paint();grid.focus({preventScroll:true});
                        };
                        cell.append(btn);
                    }
                }
                cell.title=value(line,k,j);
                const status=!kind&&!line.label&&!line.detail&&['status','current_status'].includes(k)&&line.r[k]!=null;
                const complete=['active','paid_off','finalized','submitted_to_adp','paid','reconciled','completed','complete','recorded inputs complete'].includes(String(line.r[k]).toLowerCase());
                cell.append(node('span',cell.title,status?'cell-text status-badge'+(complete?' is-complete':''):'cell-text'));
                if(!kind&&!detail&&tab==='profit'&&k==='streamer'&&line.r.streamer_id){
                    const drill=node('button','Shows ›','drill');
                    drill.type='button';
                    drill.setAttribute('aria-label','Shows for '+line.r.streamer+' in '+dateLabel(line.r.month));
                    drill.onclick=()=>{
                        workerId=String(line.r.streamer_id);
                        detailMonth=line.r.month;
                        state.delete('detail.sales');
                        open('sales',null,true);
                    };
                    cell.append(drill);
                }
                if(number(k)&&line.r[k]<0)cell.classList.add('negative');
                if(j&&explainable(line,k)){cell.classList.add('has-formula');if(kind==='foot')cell.dataset.foot=k;}
                if(k==='profit' && line.r[k]>0)cell.classList.add('positive');
                if(!kind){cell.dataset.pos=i+','+j;if(selected(i,j))cell.classList.add('selected')}
            }
            el.append(cell);
        });
    }
    // Formula breakdown: what a calculated cell is made of, as the server computed it.
    // Rules come from the code that computes each column (data.formulas); values are the
    // row's own figures, never recomputed here.
    const panel=$('[data-formula]');
    const labelOf=k=>data?.columns?.[k]||data?.formulas?.[k]?.label||prettyLabel(k);
    const rowName=r=>[r.month&&dateLabel(r.month),r.date&&dateLabel(r.date),r.until&&!r.date&&('Period ending '+dateLabel(r.until)),r.streamer,r.title||r.work_title,r.category&&prettyLabel(r.category),r.loan_id&&('Loan #'+r.loan_id)].filter(Boolean).join(' · ')||'Record';
    function explainable(line,k){
        if(!number(k)||!data||line.detail)return false;
        return !!(data.formulas?.[k]||line.rows||line.foot);
    }
    function hideFormula(){if(panel){panel.hidden=true;panel.replaceChildren();}}
    function factRow(list,sign,label,valueText,strong){
        const item=node('li',null,strong?'formula-result':'');
        item.append(node('span',sign,'formula-sign'),node('span',label),node('strong',valueText));list.append(item);
    }
    function explain(line,k){
        if(!panel)return;
        const f=data.formulas?.[k];
        panel.replaceChildren();
        const head=node('header'),titles=node('div'),close=node('button','Close');
        close.type='button';close.onclick=()=>{hideFormula();grid.focus({preventScroll:true})};
        const aggregate=!!line.rows||!!line.foot;
        titles.append(node('h3',labelOf(k)),node('p',line.foot?'Filtered total':aggregate?dateLabel(line.label)+' · '+line.count+' records':rowName(line.r)));
        head.append(titles,close);
        panel.append(head,node('p',format(k,line.r[k]),'formula-value'));
        const list=node('ul',null,'formula-terms');
        if(aggregate){
            const source=line.rows||rows;
            if(f?.ratio){
                const [num,den,scale]=f.ratio;
                panel.append(node('p','Ratio of this group\'s totals'+(scale===100?', × 100':'')+'. '+(f.rule||''),'formula-rule'));
                factRow(list,'',labelOf(num),format(num,line.r[num]));
                factRow(list,'÷',labelOf(den),format(den,line.r[den]));
                factRow(list,'=',labelOf(k),format(k,line.r[k]),true);
            }else if(lineOnly.has(k)||['profit_hour','sales_hour','margin'].includes(k)){
                panel.append(node('p','Not added up: this figure is recorded per line, so a group total would count the same work more than once.','formula-rule'));
            }else{
                panel.append(node('p','Sum of '+source.length+' record'+(source.length===1?'':'s')+'. Shows — when any of them has no value yet.'+(f?.rule?' Each record: '+f.rule:''),'formula-rule'));
                const top=source.filter(r=>r[k]!=null).slice().sort((a,b)=>Math.abs(b[k])-Math.abs(a[k]));
                top.slice(0,8).forEach((r,i)=>factRow(list,i?'+':'',rowName(r),format(k,r[k])));
                if(top.length>8)factRow(list,'+',(top.length-8)+' more records','');
                const missing=source.filter(r=>r[k]==null).length;
                if(missing)factRow(list,'',missing+' record'+(missing===1?'':'s')+' with no value','—');
                factRow(list,'=',labelOf(k),format(k,line.r[k]),true);
            }
        }else{
            const r=line.r;
            panel.append(node('p',f?.rule||'Recorded value, not calculated on this worksheet.','formula-rule'));
            if(f?.terms){
                f.terms.forEach(([sign,term],i)=>factRow(list,i?(sign<0?'−':'+'):(sign<0?'−':''),labelOf(term),format(term,r[term])));
                factRow(list,'=',labelOf(k),format(k,r[k]),true);
            }else if(f?.ratio){
                const [num,den,scale]=f.ratio;
                factRow(list,'',labelOf(num),format(num,r[num]));
                factRow(list,'÷',labelOf(den),format(den,r[den]));
                if(scale===100)factRow(list,'×','100','');
                factRow(list,'=',labelOf(k),format(k,r[k]),true);
            }else if(f?.pick){
                f.pick.forEach(term=>factRow(list,'',labelOf(term),format(term,r[term])));
                factRow(list,'→',labelOf(k),format(k,r[k]),true);
            }
            const category=tab==='expenses'&&['covered_salaries','other_salaries','covered_expenses','other_expenses','inventory_promotion','inventory_donation'].includes(k);
            if(category){
                const items=(data.items?.[r.month]||[]).filter(item=>item.category===k);
                if(items.length){
                    panel.append(node('p','Entries recorded for this month:','formula-rule'));
                    const entries=node('ul',null,'formula-terms');
                    items.forEach(item=>factRow(entries,'',item.description,format(k,item.amount)));
                    panel.append(entries);
                }
            }
            if(tab==='profit'&&r.streamer_id&&root.dataset.center){
                const scopeParams=new URLSearchParams(scope),link=new URL(root.dataset.center,location.href);
                const monthStart=r.month+'-01',monthEnd=iso(new Date(Date.UTC(+r.month.slice(0,4),+r.month.slice(5,7),0)));
                link.search=new URLSearchParams({report:'streamer',streamer:r.streamer_id,business:scopeParams.get('business'),
                    from:scopeParams.get('from')>monthStart?scopeParams.get('from'):monthStart,until:scopeParams.get('until')<monthEnd?scopeParams.get('until'):monthEnd}).toString();
                const a=node('a','Show-by-show breakdown for '+r.streamer+' →','formula-link');a.href=link.toString();
                panel.append(list,a);panel.hidden=false;close.focus({preventScroll:true});return;
            }
        }
        if(list.children.length)panel.append(list);
        panel.hidden=false;close.focus({preventScroll:true});
    }
    grid.addEventListener('click',e=>{
        if(e.target.closest('button'))return;
        const footCell=e.target.closest('[data-foot]');
        if(footCell){explain({r:totals(rows,keys),foot:true,label:'Filtered total'},footCell.dataset.foot);return;}
        const cell=e.target.closest('.has-formula[data-pos]');
        if(!cell||(start&&end&&(start[0]!==end[0]||start[1]!==end[1])))return;
        const [i,j]=cell.dataset.pos.split(',').map(Number);
        if(visible[i]&&j)explain(visible[i],cols[j]);
    });
    function paint(){
        if(!visible||grid.hidden||mode!=='sheet')return;
        const a=Math.min(visible.length,Math.max(0,Math.floor(grid.scrollTop/rowHeight)-6));
        const b=Math.min(visible.length,a+Math.ceil(grid.clientHeight/rowHeight)+14);
        body.style.paddingTop=a*rowHeight+'px';body.style.paddingBottom=(visible.length-b)*rowHeight+'px';
        const fragment=document.createDocumentFragment();
        for(let i=a;i<b;i++){
            const el=node('div',null,'gridline'+(visible[i].id?' group':'')+' depth-'+Math.min(visible[i].depth,3));
            render(el,visible[i],i);fragment.append(el);
        }
        body.replaceChildren(fragment);
    }
    let frame;
    grid.onscroll=()=>{cancelAnimationFrame(frame);frame=requestAnimationFrame(paint)};
    function selected(i,j){
        return start&&i>=Math.min(start[0],end[0])&&i<=Math.max(start[0],end[0])&&j>=Math.min(start[1],end[1])&&j<=Math.max(start[1],end[1]);
    }
    function selection(copy=false){
        const lines=[];
        let sum=0,min=Infinity,max=-Infinity,n=0;
        for(let i=Math.min(start[0],end[0]);i<=Math.max(start[0],end[0]);i++){
            const cells=[];
            for(let j=Math.min(start[1],end[1]);j<=Math.max(start[1],end[1]);j++){
                const k=cols[j],v=visible[i].r[k];
                if(number(k)&&v!=null){sum+=+v;min=Math.min(min,v);max=Math.max(max,v);n++}
                if(copy)cells.push(safe(value(visible[i],k,j)).replace(/[\t\r\n]/g,' '));
            }
            if(copy)lines.push(cells.join('\t'));
        }
        if(copy)return lines.join('\n');
        output.textContent=n?'Count '+n+' · Sum '+sum.toFixed(2)+' · Average '+(sum/n).toFixed(2)+' · Min '+min.toFixed(2)+' · Max '+max.toFixed(2):rows.length+' matching records';
        body.querySelectorAll('[data-pos]').forEach(c=>c.classList.toggle('selected',selected(...c.dataset.pos.split(',').map(Number))));
    }
    grid.onpointerdown=grid.onpointerover=e=>{
        if(e.target.closest('button')||e.pointerType==='touch'&&e.type==='pointerover')return;
        const cell=e.target.closest('[data-pos]');
        if(!cell)return;
        if(e.type==='pointerdown'){
            grid.focus({preventScroll:true});drag=true;
            if(!e.shiftKey||!start)start=cell.dataset.pos.split(',').map(Number);
        }else if(!drag||!e.buttons)return;
        end=cell.dataset.pos.split(',').map(Number);selection();
    };
    grid.onkeydown=e=>{
        if(e.key==='Enter'&&end&&visible[end[0]]&&end[1]){const k=cols[end[1]];if(explainable(visible[end[0]],k)){e.preventDefault();explain(visible[end[0]],k);}return;}
        if(!visible.length||!e.key.startsWith('Arrow'))return;
        e.preventDefault();
        const [i,j]=end||[0,0];
        end=[Math.min(visible.length-1,Math.max(0,i+(e.key==='ArrowDown')-(e.key==='ArrowUp'))),
            Math.min(cols.length-1,Math.max(0,j+(e.key==='ArrowRight')-(e.key==='ArrowLeft')))];
        if(!start||!e.shiftKey)start=end;
        const top=end[0]*rowHeight;
        if(top<grid.scrollTop)grid.scrollTop=top;
        const chrome=$('.head').offsetHeight+$('.foot').offsetHeight+rowHeight;
        if(top+chrome>grid.scrollTop+grid.clientHeight)grid.scrollTop=top+chrome-grid.clientHeight;
        paint();selection();
        const cell=body.querySelector('[data-pos="'+end+'"]');
        if(cell&&end[1]){
            const x=cell.offsetLeft, frozen=$('.head').children[0].offsetWidth;
            if(x<grid.scrollLeft+frozen)grid.scrollLeft=x-frozen;
            else if(x+cell.offsetWidth>grid.scrollLeft+grid.clientWidth)grid.scrollLeft=x+cell.offsetWidth-grid.clientWidth;
        }
    };
    grid.oncopy=e=>{if(start){e.preventDefault();e.clipboardData.setData('text/plain',selection(true))}};
    function safe(v){
        const s=String(v??'');
        return /^\s*[=+@-]/.test(s)&&!Number.isFinite(Number(s))?"'"+s:s;
    }
    function csvFile(headings,records,suffix){
        const csv=[headings,...records].map(line=>line.map(v=>'"'+safe(v).replaceAll('"','""')+'"').join(',')).join('\r\n');
        const a=node('a');a.href=URL.createObjectURL(new Blob(['\ufeff',csv],{type:'text/csv;charset=utf-8'}));
        a.download=(detail?'streamer-'+workerId+'-':'')+tab+'-'+suffix+'.csv';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000);
        $('.book-export-menu').open=false;
    }
    function download(grouped){
        clearTimeout(timer);const y=grid.scrollTop;rebuild();grid.scrollTop=y;paint();
        if(grouped){
            const numeric=cols.filter(k=>number(k)&&!lineOnly.has(k));
            const heading=group.value?prettyLabel(group.value.split(' ')[0]):'Group';
            csvFile([heading,...numeric.map(k=>data.columns[k])],summary.map(x=>[x.label,...numeric.map(k=>x.r[k])]),'summary');
        }else{
            // Export original filtered records, not rollups, hidden columns or UI-only cells.
            csvFile(cols.map(k=>data.columns[k]),rows.map(row=>cols.map(k=>row[k])),'details');
        }
    }
    function downloadDetails(){
        clearTimeout(timer);rebuild();
        if(tab==='loans'){
            csvFile(['Streamer','Loan ID','Payment date','Source','Amount'],rows.flatMap(r=>(data.payments?.[r.loan_id]||[]).map(p=>[r.streamer,r.loan_id,p.date,p.source,p.amount])),'payments');
        }else if(tab==='expenses'){
            csvFile(['Month','Category','Description','Amount'],rows.flatMap(r=>(data.items?.[r.month]||[]).map(p=>[r.month,p.category,p.description,p.amount])),'items');
        }
    }
    $('[data-csv]').onclick=()=>download(false);
    $('[data-summary]').onclick=()=>download(true);
    $('[data-detail-export]').onclick=downloadDetails;
    $('[data-full]').onclick=async()=>{if(document.fullscreenElement)await document.exitFullscreen();else await root.requestFullscreen();paint()};
    function expand(depth){current.depth=depth;current.expanded.clear();rebuild()}
    $('[data-expand]').onclick=()=>expand(99);
    $('[data-collapse]').onclick=()=>expand(0);
    level.onchange=()=>expand(+level.value);
    group.onchange=()=>{current.by=group.value;save();expand(0)};
    find.oninput=()=>{clearTimeout(timer);timer=setTimeout(rebuild,180)};
    worker.onchange=()=>{workerId=worker.value;rememberWorker();rebuild()};
    $('[data-month-reset]').onclick=()=>{detailMonth='';navigation();rebuild()};
    person.onchange=()=>{selectedPerson=person.value;if(data&&current)rebuild();};
    $('[data-reset]').onclick=()=>{
        selectedPerson='';person.value='';detailMonth='';navigation();
        Object.assign(current,{filters:{},width:{},hide:optionalColumns[tab],sort:null,by:detail?'':defaultGroup[tab]});
        group.value=current.by;find.value='';filters();save();expand(0);
    };
    const period=$('[data-period]');
    const year=$('[data-year]');
    if(year){
        const thisYear=Number(root.dataset.today.slice(0,4));
        for(let y=thisYear;y>=thisYear-10;y--)year.add(new Option(String(y),String(y)));
        year.onchange=()=>{
            if(!year.value)return;
            form.elements.from.value=year.value+'-01-01';
            form.elements.until.value=year.value+'-12-31';
            period.selectedIndex=0;
            form.requestSubmit();
        };
    }
    period.onchange=()=>{
        if(period.value==='Custom')return;
        const d=new Date(root.dataset.today), from=new Date(d), to=new Date(d);
        const last=period.value.startsWith('Last');
        if(period.value==='Yesterday'){from.setUTCDate(d.getUTCDate()-1);to.setTime(+from)}
        if(period.value.endsWith('week'))from.setUTCDate(d.getUTCDate()-(d.getUTCDay()+6)%7);
        if(period.value.endsWith('month'))from.setUTCDate(1);
        if(period.value.endsWith('quarter'))from.setUTCMonth(Math.floor(d.getUTCMonth()/3)*3,1);
        if(period.value.endsWith('year'))from.setUTCMonth(0,1);
        if(last){
            to.setTime(+from-86400000);
            if(period.value==='Last week')from.setUTCDate(from.getUTCDate()-7);
            else from.setUTCMonth(from.getUTCMonth()-(period.value==='Last month'?1:period.value==='Last quarter'?3:12));
        }
        form.elements.from.value=period.value==='All time'?'1970-01-01':iso(from);
        form.elements.until.value=iso(to);
    };
    form.querySelectorAll('input').forEach(input=>input.onchange=()=>period.selectedIndex=0);
    form.onsubmit=e=>{
        e.preventDefault();
        if(!form.elements.from.value||!form.elements.until.value){output.textContent='Choose both start and end dates.';return}
        if(form.elements.until.value<form.elements.from.value){output.textContent='End date must follow start date.';return}
        const query=new URLSearchParams(new FormData(form));
        if(new URLSearchParams(scope).get('business')!==query.get('business')){selectedPerson='';workerId=''}
        detailMonth='';
        scope=query.toString();
        state.clear();
        current=null;
        open(tab,null,detail);
    };
    form.elements.business.onchange=()=>form.requestSubmit();
    root.querySelectorAll('[data-sheet],[data-related-sheet],[data-detail]').forEach(b=>b.onclick=()=>{
        if(scope!==new URLSearchParams(new FormData(form)).toString()){output.textContent='Apply business and date changes first.';return}
        showFilters(false);
        if(!b.dataset.detail)detailMonth='';
        const isDetail=b.dataset.sheet==='streamer'||!!b.dataset.detail;
        open(b.dataset.detail||b.dataset.relatedSheet||(isDetail?'sales':b.dataset.sheet),null,isDetail);
    });
    root.addEventListener('click',e=>{
        root.querySelectorAll('details[open]').forEach(menu=>{if(!menu.contains(e.target))menu.open=false});
    });
    root.addEventListener('keydown',e=>{if(e.key==='Escape'){root.querySelectorAll('details').forEach(m=>m.open=false);hideFormula();}});
    if(window.ResizeObserver){const observer=new ResizeObserver(()=>{if(!root.isConnected){observer.disconnect();return}if(!grid.hidden&&mode==='sheet'&&cols){calculateWidths();render($('.head'),{},-1,'head');render($('.foot'),{r:totals(rows,keys),label:'Filtered total',foot:true},-1,'foot');paint()}});observer.observe(grid);}
    const worksheet=new URLSearchParams(location.search).get('worksheet');
    const first=['expenses','refunds','fulfillment'].includes(worksheet)?worksheet:tab;
    open(first,first===tab?JSON.parse($('script').textContent):null,worksheet==='streamer'&&['sales','profit','payroll'].includes(first));
}
function init(){document.querySelectorAll('.book[data-tab]').forEach(mount)}
init();
document.addEventListener('livewire:navigated',init);
})();
