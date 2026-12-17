(() => {
'use strict';
const textFields = new Set('streamer channel source type title status label month date created_date current_status from until run line loan_id'.split(' '));
const number = k => !textFields.has(k);
const cash = new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'});
const format = (k,v) => v == null ? '—' : !number(k) ? String(v)
    : k==='hours' ? (+v).toFixed(2) : k==='margin' ? (+v).toFixed(2)+'%'
    : ['lines','missing','shows'].includes(k) ? String(v) : cash.format(v);

function totals(rows, keys) {
    const result = {};
    for (const k of keys.filter(number)) {
        if (['profit_hour','sales_hour','margin'].includes(k)) continue;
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
const groups = {
    sales:['channel streamer','streamer','streamer month week day','month streamer','year quarter month','month week day','week day','day','channel','source'],
    profit:['year month','streamer month','month streamer','streamer','quarter'],
    payroll:['streamer run','run streamer','month streamer','channel streamer','type','run'],
    loans:['streamer','current_status streamer'], expenses:['year','quarter','month']
};
const iso = d=>d.toISOString().slice(0,10);
// Row height of the virtual grid; keep in step with .gridline height in workbook-styles.
const ROW = 36;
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
function columnLetter(index){let label='';for(let n=index+1;n>0;n=Math.floor((n-1)/26))label=String.fromCharCode(65+(n-1)%26)+label;return label;}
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
    let data, keys, cols, rows, visible, summary, current, start, end, drag, request=0, timer, prior=null, kpiMetrics=null;
    const state=new Map();
    const dashboard=$('[data-dashboard]');
    let mode='sheet';
    try{if(localStorage.getItem('vx.accounting.view.'+root.dataset.pref)==='dashboard')mode='dashboard'}catch{}
    function setMode(next){
        mode=next;
        root.dataset.view=mode;
        root.querySelectorAll('[data-view-mode]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.viewMode===mode)));
        if(dashboard)dashboard.hidden=mode!=='dashboard'||grid.hidden||!rows?.length;
        try{localStorage.setItem('vx.accounting.view.'+root.dataset.pref,mode)}catch{}
        if(!grid.hidden&&rows){if(mode==='sheet')requestAnimationFrame(paint);else renderDashboard();}
    }
    root.querySelectorAll('[data-view-mode]').forEach(b=>b.onclick=()=>setMode(b.dataset.viewMode));
    setMode(mode);
    // Presentation only: every figure below comes from totals() over the rows
    // already loaded for this sheet; nothing here changes how a value is counted.
    const svgNS='http://www.w3.org/2000/svg';
    function svg(tag,attrs={}){const el=document.createElementNS(svgNS,tag);for(const [k,v] of Object.entries(attrs))el.setAttribute(k,v);return el}
    const compact=v=>{const a=Math.abs(v),s=v<0?'-$':'$';return a>=1e6?s+(a/1e6).toFixed(a>=1e7?0:1)+'M':a>=1e3?s+(a/1e3).toFixed(a>=1e4?0:1)+'k':s+Math.round(a)};
    const label=k=>data.columns[k]||k.replaceAll('_',' ');
    function icon(name,cls){
        const holder=root.querySelector('template[data-icons]');
        const found=holder&&(holder.content.querySelector('[data-icon="'+name+'"]')||holder.content.querySelector('[data-icon="chart"]'));
        const el=found?found.cloneNode(true):node('span');
        el.removeAttribute('data-icon');el.className=cls||'';el.setAttribute('aria-hidden','true');
        return el;
    }
    function panel(title,cls){const el=node('section',null,'vxa-panel'+(cls?' '+cls:''));el.append(node('h4',title));return el}
    function openGroup(dimension,name,sets){
        const grouping=group.value.split(' ').filter(Boolean);
        if(grouping[0]!==dimension){const option=[...group.options].find(o=>o.value===dimension)||[...group.options].find(o=>o.value.split(' ')[0]===dimension);if(option)group.value=option.value;else{setMode('sheet');return}}
        current.depth=99;current.expanded.clear();
        // Expand the selected branch only; keep siblings collapsed.
        for(const other of sets.keys())if(other!==name)current.expanded.add(JSON.stringify([other]));
        current.by=group.value;save();rebuild();setMode('sheet');
        const index=visible.findIndex(line=>line.label===String(name)&&line.depth===0);
        if(index>=0){grid.scrollTop=index*ROW;paint()}
    }
    function trendChart(){
        const series=({sales:['gross','sales_revenue'],profit:['gross','basis','business'],payroll:['compensation','net'],expenses:['business_revenue','profit']}[tab]||[]).filter(k=>keys.includes(k));
        if(!series.length)return null;
        const days=new Set(rows.map(r=>bucket(r,'day')));
        const unit=tab==='sales'||tab==='payroll'?(days.size<=62?'day':'month'):'month';
        const sets=new Map();
        for(const r of rows){const b=bucket(r,unit);if(b==='Undated')continue;if(!sets.has(b))sets.set(b,[]);sets.get(b).push(r)}
        const points=[...sets.keys()].sort().map(b=>({b,v:totals(sets.get(b),keys)}));
        if(points.length<2)return null;
        const values=points.flatMap(p=>series.map(k=>p.v[k])).filter(v=>v!=null&&Number.isFinite(+v)).map(Number);
        if(!values.length)return null;
        let lo=Math.min(0,...values),hi=Math.max(0,...values);if(hi===lo)hi=lo+1;
        const W=640,H=230,L=58,R=12,T=12,B=28,x=i=>L+i*(W-L-R)/(points.length-1),y=v=>T+(hi-v)*(H-T-B)/(hi-lo);
        const chart=svg('svg',{viewBox:'0 0 '+W+' '+H,class:'vxa-trend',role:'img','aria-label':series.map(label).join(', ')+' by '+unit+' for the filtered rows'});
        for(let g=0;g<=4;g++){const v=lo+(hi-lo)*g/4,yy=y(v);chart.append(svg('line',{x1:L,x2:W-R,y1:yy,y2:yy,class:'vxa-grid'+(v===0?' is-zero':'')}));const t=svg('text',{x:L-8,y:yy+4,class:'vxa-axis','text-anchor':'end'});t.textContent=compact(v);chart.append(t)}
        const step=Math.max(1,Math.ceil(points.length/7));
        points.forEach((p,i)=>{if(i%step&&i!==points.length-1)return;const t=svg('text',{x:x(i),y:H-8,class:'vxa-axis','text-anchor':i===0?'start':i===points.length-1?'end':'middle'});const d=new Date((p.b.length===7?p.b+'-01':p.b)+'T00:00:00Z');t.textContent=Number.isFinite(d.getTime())?d.toLocaleDateString('en-US',unit==='day'?{month:'short',day:'numeric',timeZone:'UTC'}:{month:'short',year:'2-digit',timeZone:'UTC'}):p.b;chart.append(t)});
        series.forEach((k,s)=>{
            const known=points.map((p,i)=>[i,p.v[k]]).filter(([,v])=>v!=null&&Number.isFinite(+v));
            if(!known.length)return;
            const d=known.map(([i,v],n)=>(n?'L':'M')+x(i).toFixed(1)+' '+y(+v).toFixed(1)).join(' ');
            if(!s)chart.append(svg('path',{d:d+' L'+x(known.at(-1)[0]).toFixed(1)+' '+y(Math.max(lo,0))+' L'+x(known[0][0]).toFixed(1)+' '+y(Math.max(lo,0))+' Z',class:'vxa-area'}));
            chart.append(svg('path',{d,class:'vxa-line s'+s}));
            for(const [i,v] of known){const c=svg('circle',{cx:x(i),cy:y(+v),r:3,class:'vxa-dot s'+s});const tip=svg('title');tip.textContent=points[i].b+' · '+label(k)+': '+format(k,v);c.append(tip);chart.append(c)}
        });
        const box=panel(series.length>1?'Trend':label(series[0])+' trend','vxa-panel--trend');
        const legend=node('div',null,'vxa-legend');series.forEach((k,s)=>{const item=node('span');item.append(node('i',null,'s'+s),label(k));legend.append(item)});
        box.firstChild.append(legend);box.append(chart);
        return box;
    }
    function shareChart(dimension,sets,metric){
        if(!metric||!keys.includes(metric))return null;
        const parts=[...sets].map(([name,part])=>({name:String(name),v:totals(part,keys)[metric]})).filter(p=>p.v!=null&&Number.isFinite(+p.v));
        if(parts.length<2||parts.some(p=>+p.v<0))return null;
        parts.sort((a,b)=>b.v-a.v);
        const shown=parts.slice(0,5),rest=parts.slice(5);
        if(rest.length)shown.push({name:rest.length+' more',v:rest.reduce((s,p)=>s+Number(p.v),0)});
        const sum=shown.reduce((s,p)=>s+Number(p.v),0);
        if(!(sum>0))return null;
        const box=panel(label(metric)+' by '+dimension.replaceAll('_',' '),'vxa-panel--share');
        const wrap=node('div',null,'vxa-share'),ring=svg('svg',{viewBox:'0 0 120 120',class:'vxa-donut',role:'img','aria-label':label(metric)+' share by '+dimension.replaceAll('_',' ')});
        const C=2*Math.PI*48;let offset=0;
        ring.append(svg('circle',{cx:60,cy:60,r:48,class:'vxa-donut-track'}));
        shown.forEach((p,i)=>{const len=C*p.v/sum;const c=svg('circle',{cx:60,cy:60,r:48,class:'vxa-donut-seg c'+i,'stroke-dasharray':len.toFixed(2)+' '+(C-len).toFixed(2),'stroke-dashoffset':(-offset).toFixed(2),transform:'rotate(-90 60 60)'});const tip=svg('title');tip.textContent=p.name+': '+format(metric,p.v);c.append(tip);ring.append(c);offset+=len});
        const center=node('div',null,'vxa-donut-center');center.append(node('strong',compact(sum)),node('span','Total'));
        const figure=node('div',null,'vxa-donut-wrap');figure.append(ring,center);
        const list=node('ul',null,'vxa-share-list');
        shown.forEach((p,i)=>{const li=node('li');li.append(node('i',null,'c'+i),node('span',p.name),node('em',(100*p.v/sum).toFixed(1)+'%'),node('strong',format(metric,p.v)));list.append(li)});
        wrap.append(figure,list);box.append(wrap);
        return box;
    }
    function rankChart(sets,metric){
        if(!metric||!keys.includes(metric))return null;
        const parts=[...sets].map(([name,part])=>({name:String(name),v:totals(part,keys)[metric]})).filter(p=>p.v!=null&&Number.isFinite(+p.v));
        if(!parts.length)return null;
        parts.sort((a,b)=>Math.abs(b.v)-Math.abs(a.v));
        const max=parts.reduce((m,p)=>Math.max(m,Math.abs(p.v)),0)||1;
        const box=panel('Top by '+label(metric));
        for(const p of parts.slice(0,6))box.append(bar(p.name,metric,p.v,max));
        if(parts.length>6)box.append(node('p','Showing 6 of '+parts.length+' groups. All groups are listed below.','dashboard-note'));
        return box;
    }
    function bar(name,k,v,max){
        const line=node('div',null,'dashboard-bar-row'),text=node('div',null,'dashboard-bar-label');
        text.append(node('span',name),node('strong',format(k,v)));
        const track=node('div',null,'dashboard-track'),fill=node('div',null,'dashboard-fill'+(v<0?' loss':'')+(k==='profit'||k==='business'?' gain':''));
        fill.style.width=(v==null?0:100*Math.abs(v)/max)+'%';track.setAttribute('aria-hidden','true');track.append(fill);line.append(text,track);
        return line;
    }
    function totalsPanel(metrics){
        const total=totals(rows,keys);
        const listed=metrics.filter(k=>keys.includes(k));
        if(!listed.length)return null;
        const max=listed.reduce((m,k)=>Math.max(m,Math.abs(+total[k]||0)),0)||1;
        const box=panel('Selected period totals','vxa-panel--totals');
        for(const k of listed)box.append(bar(label(k),k,total[k],max));
        return box;
    }
    function payrollRuns(){
        const runs=new Map();
        for(const r of rows)if(r.run!=null&&!runs.has(r.run))runs.set(r.run,r);
        if(!runs.size)return null;
        const steps=[['Review',null],['Finalized','finalized'],['Sent to ADP','submitted_to_adp'],['Paid','paid']];
        const order=['finalized','submitted_to_adp','paid'];
        const box=panel(runs.size===1?'Pay run status':'Pay run status · '+runs.size+' runs','vxa-panel--runs');
        for(const r of [...runs.values()].sort((a,b)=>String(b.until).localeCompare(String(a.until))).slice(0,4)){
            const reached=order.indexOf(r.status);
            const line=node('div',null,'vxa-run');
            line.append(node('span','#'+r.run+' · '+r.from+' – '+r.until,'vxa-run-label'));
            const track=node('ol',null,'vxa-steps');
            steps.forEach(([name,status],i)=>{const done=i===0||order.indexOf(status)<=reached&&reached>=0;const li=node('li',name,done?'is-done':'');if(i&&order.indexOf(status)===reached)li.setAttribute('aria-current','step');track.append(li)});
            line.append(track);box.append(line);
        }
        if(runs.size>4)box.append(node('p','Showing the 4 latest of '+runs.size+' runs.','dashboard-note'));
        return box;
    }
    function payrollPeople(sets){
        const box=node('section',null,'vxa-people');
        const head=node('div',null,'dashboard-heading');head.append(node('h3','People in this period'),node('p',sets.size+' '+(sets.size===1?'person':'people')+' · select View lines to open their pay lines in the spreadsheet.','dashboard-note'));
        box.append(head);
        const fields=['sales_pay','tips_pay','profit_share_pay','other_pay','compensation','loan','ledger'].filter(k=>keys.includes(k));
        const people=[...sets].map(([name,part])=>({name,part,t:totals(part,keys)})).sort((a,b)=>(+b.t.net||0)-(+a.t.net||0));
        people.forEach((p,i)=>{
            const card=node('details',null,'vxa-person');if(!i)card.open=true;
            const summary=node('summary'),who=node('span',null,'vxa-person-who');
            const initials=String(p.name).trim().split(/\s+/).slice(0,2).map(s=>s[0]||'').join('').toUpperCase();
            who.append(node('span',initials,'book-avatar'),node('strong',String(p.name)));
            const types=[...new Set(p.part.map(r=>r.type).filter(Boolean))];
            for(const t of types.slice(0,3))who.append(node('span',String(t).replaceAll('_',' '),'vxa-chip'));
            if(+p.t.ledger>0)who.append(node('span','Ledger deductions '+format('ledger',p.t.ledger),'vxa-chip is-bad'));
            if(+p.t.loan>0)who.append(node('span','Loan deductions '+format('loan',p.t.loan),'vxa-chip is-warn'));
            const pay=node('span',null,'vxa-person-pay');pay.append(node('small',label('net')),node('strong',format('net',p.t.net)));
            summary.append(who,pay);card.append(summary);
            const grid2=node('div',null,'vxa-person-grid');
            for(const k of fields){const cell=node('div',null,(k==='ledger'||k==='loan')&&+p.t[k]>0?'is-bad':'');cell.append(node('span',label(k)),node('strong',format(k,p.t[k])));grid2.append(cell)}
            const more=node('button',p.part.length+' pay '+(p.part.length===1?'line':'lines')+' · View lines','vxa-link');more.type='button';more.onclick=()=>openGroup('streamer',p.name,sets);
            card.append(grid2,more);box.append(card);
        });
        return box;
    }
    function renderDashboard(){
        if(!dashboard||mode!=='dashboard')return;
        dashboard.replaceChildren();
        const grouping=group.value.split(' ').filter(Boolean);
        const dimensions={sales:'channel',payroll:'streamer',loans:'streamer',profit:'streamer',expenses:'month'};
        const dimension=grouping[0]||dimensions[tab];
        const sets=new Map();
        for(const row of rows){const name=bucket(row,dimension);if(!sets.has(name))sets.set(name,[]);sets.get(name).push(row)}
        const metrics=({sales:['gross','net','sales_revenue','tips'],payroll:['sales_pay','tips_pay','profit_share_pay','other_pay','net'],loans:['original_amount','period_total_payments','current_balance'],profit:['gross','cost','business'],expenses:['business_revenue','recorded_compensation','profit']}[tab]||[]).filter(k=>keys.includes(k));
        const chartMetric=({sales:'sales_revenue',payroll:'net',loans:'current_balance',profit:'business',expenses:'profit'})[tab];
        const breakdown=({sales:['gross','fees','net','settled','sales_revenue','tips'],payroll:['compensation','sales_pay','tips_pay','profit_share_pay','other_pay','loan','ledger','net'],loans:['original_amount','period_total_payments','current_balance'],profit:['gross','cost','basis','burden','business'],expenses:['business_revenue','covered_salaries','other_salaries','covered_expenses','other_expenses','burden_balance','profit']})[tab]||metrics;
        const visuals=node('div',null,'dashboard-visuals');
        const runs=tab==='payroll'?payrollRuns():null;
        // The trend already shows time, so a time grouping shares by the sheet's own dimension instead.
        const shareBy=['year','quarter','month','week','day'].includes(dimension)?dimensions[tab]:dimension;
        let shareSets=sets;
        if(shareBy!==dimension){shareSets=new Map();for(const row of rows){const name=bucket(row,shareBy);if(!shareSets.has(name))shareSets.set(name,[]);shareSets.get(name).push(row)}}
        const panels=[trendChart(),shareBy!=='month'?(shareChart(shareBy,shareSets,chartMetric)||rankChart(shareSets,chartMetric)):null,totalsPanel(breakdown)].filter(Boolean);
        for(const p of panels)visuals.append(p);
        visuals.dataset.count=String(panels.length);
        if(runs)dashboard.append(runs);
        if(panels.length)dashboard.append(visuals);
        if(tab==='payroll'&&dimension==='streamer'){
            dashboard.append(payrollPeople(sets));
        }else{
            const intro=node('div',null,'dashboard-heading');intro.append(node('h3','Breakdown by '+dimension.replaceAll('_',' ')),node('p','Select a group to review its underlying records in the spreadsheet.','dashboard-note'));dashboard.append(intro);
            const table=node('table'),thead=node('thead'),tr=node('tr');
            for(const text of [dimension.replaceAll('_',' '),...metrics.map(k=>data.columns[k])]){const th=node('th',text);th.scope='col';tr.append(th)}
            thead.append(tr);table.append(thead);
            const tbody=node('tbody');
            for(const [name,part] of sets){
                const row=node('tr'),th=node('th');th.scope='row';
                const button=node('button',String(name)+' ›');button.type='button';
                button.onclick=()=>openGroup(dimension,name,sets);
                th.append(button);row.append(th);
                const values=totals(part,keys);
                for(const k of metrics){const td=node('td',format(k,values[k]));if(+values[k]<0)td.className='negative';else if((k==='profit'||k==='business')&&+values[k]>0)td.className='positive';row.append(td)}
                tbody.append(row);
            }
            table.append(tbody);
            const foot=node('tfoot'),totalRow=node('tr'),head=node('th','Filtered total');head.scope='row';totalRow.append(head);
            const values=totals(rows,keys);
            for(const k of metrics)totalRow.append(node('td',format(k,values[k])));
            foot.append(totalRow);table.append(foot);
            const wrap=node('div',null,'dashboard-table');wrap.append(table);dashboard.append(wrap);
        }
        dashboard.hidden=mode!=='dashboard'||grid.hidden||!rows.length;
    }
    const preference=()=> 'vx.sheet.'+root.dataset.pref+'.'+tab;
    function save(){
        try{ localStorage.setItem(preference(),JSON.stringify({width:current.width,hide:current.hide,by:group.value})); }catch{}
    }
    async function open(key,initial=null){
        const id=++request;
        prior=null;
        root.querySelectorAll('[data-filters], [data-find], [data-grouping], [data-level], [data-expand], [data-collapse], [data-reset]').forEach(el=>el.inert=true);
        clearTimeout(timer);
        if(current && !grid.hidden) Object.assign(current,{top:grid.scrollTop,left:grid.scrollLeft,query:find.value});
        root.querySelectorAll('[data-csv],[data-summary]').forEach(b=>b.disabled=true);
        grid.hidden=true;if(dashboard)dashboard.hidden=true;
        if($('[data-empty]'))$('[data-empty]').hidden=true;
        if($('[data-quick-groups]'))$('[data-quick-groups]').replaceChildren();
        if($('[data-kpis]')){$('[data-kpis]').replaceChildren();$('[data-kpis]').hidden=true;}
        output.textContent='Loading worksheet…';
        try{
            const next=initial||await fetch(url(key),{headers:{Accept:'application/json'},cache:'no-store'}).then(r=>{
                if(!r.ok) throw Error(); return r.json();
            });
            if(id!==request) return;
            tab=key; data=next;
            const dates=new URLSearchParams(scope), dateLabel=$('[data-date-label]');
            if(dateLabel){const fmt=v=>new Date(v+'T00:00:00Z').toLocaleDateString('en-US',{month:'short',day:'numeric',year:'numeric',timeZone:'UTC'});dateLabel.textContent=fmt(dates.get('from'))+' – '+fmt(dates.get('until'));}
            const dateMenu=$('.book-date');if(dateMenu)dateMenu.open=false;
            const classic=new URL($('[data-classic]').href);
            const report=key==='expenses'?'profit':key;
            if(classic.pathname.includes('/accounting/reports/')||classic.pathname.endsWith('/accounting/loans')){
                classic.pathname=classic.pathname.replace(/accounting\/(reports\/[^/]+|loans)$/, 'accounting/'+(report==='loans'?'loans':'reports/'+report));
            }
            classic.search=scope+'&classic=1&report='+report;
            $('[data-classic]').href=classic;
            $('[data-book]').href=url('xlsx');
            const editor=$('[data-editor]');
            if(editor)editor.href=editor.href.split('?')[0]+'?'+scope+'&report=profit&expense_month='+new URLSearchParams(scope).get('until').slice(0,7);
            if(!initial) {
                classic.searchParams.delete('classic');
                if(key==='expenses')classic.searchParams.set('worksheet','expenses');
                history.replaceState(history.state,'',classic);
            }
            keys=Object.keys(data.columns);
            let config={};
            try{config=JSON.parse(localStorage.getItem(preference()))||{}}catch{}
            current=state.get(tab)||{width:{},hide:[],...config,filters:{},expanded:new Set(),depth:0,query:''};
            state.set(tab,current);
            find.value=current.query;
            group.replaceChildren();
            for(const g of [...groups[tab],'']) group.add(new Option('Group by · '+(g?g.replaceAll(' ',' › '):'None'),g));
            const preset={timeline:'streamer month week day',streamer:'streamer',none:''}[root.dataset.group];
            if(initial && preset!==undefined && key==='sales') current.by=preset;
            if([...group.options].some(o=>o.value===current.by)) group.value=current.by;
            current.by=group.value;
            root.querySelectorAll('[data-sheet]').forEach(b=>b.setAttribute('aria-pressed',String(b.dataset.sheet===key)));
            const heading=$('[data-report-heading]');if(heading)heading.textContent=({profit:'Totals / Profit',sales:'Sales',payroll:'Payroll',loans:'Loans',expenses:'Expenses'})[key];
            $('[data-note]').textContent={
                profit:'Monthly streamer totals · Profit/hr and margin use business revenue. See Expenses for final profit after costs.',
                sales:'Gross Rev uses completed earnings when available, otherwise estimated net. Sales/hr excludes Marketplace.',
                payroll:'Finalized runs by period end · Tips are included in pay. Unsplit pay after tips is classified as Other.',
                loans:'Balances are current. Expand a loan for payments in this period.',
                expenses:'Monthly reconciliation · Partial months and missing expenses remain unavailable.'
            }[tab]+'  — means unavailable.';
            filters();
            root.querySelectorAll('[inert]').forEach(el=>el.inert=false);
            grid.hidden=false;
            rebuild();
            grid.scrollTop=current.top||0; grid.scrollLeft=current.left||0;
            paint();
            root.querySelectorAll('[data-csv],[data-summary]').forEach(b=>b.disabled=false);
            const businessName=$('[data-business-name]');
            if(businessName)businessName.textContent=form.elements.business.selectedOptions[0]?.textContent||'';
            loadPrior(key);
        }catch(e){
            if(id===request){root.querySelectorAll('[inert]').forEach(el=>el.inert=false);grid.hidden=true;if(dashboard)dashboard.hidden=true;if($('[data-kpis]'))$('[data-kpis]').hidden=true;console.error(e);output.textContent='Unable to load worksheet. Check dates and access, then apply again.'}
        }
    }
    function filters(){
        const bar=$('[data-filters]');
        bar.replaceChildren();
        for(const k of ['streamer','channel','source','status','current_status','type','columns']){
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
            const update=()=>title.textContent=columns?label:label+': '+(current.filters[k] ? (current.filters[k].size===1?[...current.filters[k]][0]:current.filters[k].size+' selected') : 'All');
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
    // One filter predicate for the sheet and for the prior-period comparison rows.
    function matcher(){
        const search=find.value.trim().toLowerCase();
        const conditions=Object.entries(current.filters);
        return r=>conditions.every(([k,set])=>set.has(String(r[k]??'Unassigned'))) &&
            (!search||Object.values(r).join(' ').toLowerCase().includes(search));
    }
    // Prior period follows AccountingReportController's "compare to previous"
    // rule: whole calendar months compare with the same number of preceding
    // months, any other range with the same number of preceding days.
    function priorRange(){
        const q=new URLSearchParams(scope),a=new Date(q.get('from')+'T00:00:00Z'),b=new Date(q.get('until')+'T00:00:00Z');
        if(!Number.isFinite(a.getTime())||!Number.isFinite(b.getTime())||b-a>400*86400000)return null;
        const end=new Date(+a-86400000),lastOfMonth=new Date(Date.UTC(b.getUTCFullYear(),b.getUTCMonth()+1,0)).getUTCDate();
        let begin;
        if(a.getUTCDate()===1&&b.getUTCDate()===lastOfMonth){begin=new Date(a);begin.setUTCMonth(a.getUTCMonth()-((b.getUTCFullYear()-a.getUTCFullYear())*12+b.getUTCMonth()-a.getUTCMonth()+1))}
        else begin=new Date(+end-Math.round((b-a)/86400000)*86400000);
        return [iso(begin),iso(end)];
    }
    function loadPrior(key){
        prior=null;
        const range=key==='loans'?null:priorRange();
        if(!range)return;
        const q=new URLSearchParams(scope);q.set('from',range[0]);q.set('until',range[1]);
        const id=request;
        // Same workbook endpoint, same totals() below: only the dates differ.
        fetch(root.dataset.url.replace(/sales$/,key)+'?'+q,{headers:{Accept:'application/json'},cache:'no-store'})
            .then(r=>r.ok?r.json():null).then(d=>{
                if(!d||!Array.isArray(d.rows)||id!==request||tab!==key||!rows)return;
                prior={range,rows:d.rows};drawKpis(totals(rows,keys));
            }).catch(()=>{});
    }
    const costLike=new Set(['fees','cost','burden','covered_salaries','other_salaries','covered_expenses','other_expenses','current_balance']);
    const kpiIcons={gross:'cash',sales_revenue:'cash',business_revenue:'cash',settled:'check',net:'scale',basis:'scale',fees:'receipt',burden:'receipt',covered_expenses:'receipt',other_expenses:'receipt',tips:'gift',tips_pay:'gift',shows:'video',cost:'cube',business:'building',margin:'percent',compensation:'users',recorded_compensation:'users',sales_pay:'cash',profit_share_pay:'trend',other_pay:'more',profit:'trend',original_amount:'card',current_balance:'card',period_total_payments:'check'};
    function delta(k,now,before){
        if(!prior||now==null||before==null||!Number.isFinite(+now)||!Number.isFinite(+before))return null;
        const pp=k==='margin',diff=pp?now-before:(+before?100*(now-before)/Math.abs(before):null);
        if(diff==null||!Number.isFinite(diff))return null;
        const up=diff>=0,good=tab==='payroll'||Math.abs(diff)<.05?null:costLike.has(k)?!up:up;
        const wrap=node('span',null,'vxa-delta-row');
        const chip=node('small',(up?'▲ ':'▼ ')+Math.abs(diff).toFixed(1)+(pp?' pp':'%'),'vxa-delta'+(good===null?'':good?' is-up':' is-down'));
        wrap.title='Compared with '+prior.range[0]+' – '+prior.range[1];
        wrap.append(chip,node('span','vs prior period'));
        return wrap;
    }
    function drawKpis(total){
        const strip=$('[data-kpis]');
        if(!strip||!kpiMetrics)return;
        const before=prior?totals(prior.rows.filter(matcher()),keys):null;
        strip.replaceChildren();
        for(const k of kpiMetrics.filter(k=>keys.includes(k))){
            const item=node('div',null,'vxa-kpi'+(+total[k]<0?' is-negative':'')),body=node('div',null,'vxa-kpi-body');
            body.append(node('span',data.columns[k],'vxa-kpi-label'),node('strong',format(k,total[k]),'vxa-kpi-value'));
            const chip=before&&delta(k,total[k],before[k]);
            if(chip)body.append(chip);
            item.append(icon(kpiIcons[k]||'chart','vxa-kpi-icon'),body);strip.append(item);
        }
        strip.hidden=!strip.children.length;
    }
    function rebuild(){
        const quick=$('[data-quick-groups]');
        if(quick){quick.replaceChildren();for(const [label,value] of (tab==='sales'?[['Channel','channel streamer'],['Streamer','streamer'],['Show',''],['Day','day'],['Week','week day'],['Month','month week day']]:groups[tab].slice(0,4).map(g=>[g.replaceAll(' ',' / '),g]))){const b=node('button',label);b.type='button';b.setAttribute('aria-pressed',String(group.value===value));b.onclick=()=>{group.value=value;group.dispatchEvent(new Event('change'))};quick.append(b)}}
        start=end=null;
        grid.scrollTop=0;
        rows=data.rows.filter(matcher());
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
                const line={id,opened,depth,label:String(name),r:totals(part,keys)};
                visible.push(line);
                if(!depth) summary.push(line);
                if(opened) walk(part,branch);
            }
        }
        walk(rows,[]);
        const total=totals(rows,keys);
        const metrics={sales:['gross','fees','net','settled','tips','shows'],payroll:['compensation','sales_pay','tips_pay','profit_share_pay','other_pay','net'],profit:['gross','cost','business','burden','margin'],loans:['original_amount','current_balance','period_total_payments'],expenses:['business_revenue','burden','covered_expenses','other_expenses','recorded_compensation','profit']}[tab];
        kpiMetrics=metrics;drawKpis(total);

        if(!summary.length) summary.push({label:'Filtered total',r:total});
        render($('.head'),{},-1,'head');
        render($('.foot'),{r:total,label:'Filtered total'},-1,'foot');
        output.textContent=rows.length+' matching records · '+visible.length+' visible rows';
        const empty=$('[data-empty]');
        if(empty){empty.hidden=rows.length>0;empty.textContent=data.rows.length?'No records match the selected filters. Reset filters to see available records.':'No records available for this business and date range. Try another date range or report.';}
        grid.classList.toggle('is-empty',!rows.length);
        if(dashboard&&!rows.length)dashboard.hidden=true;
        renderDashboard();
        paint();
    }
    function value(line,k,j){return !j&&line.label!=null?line.label:line.detail&&line.r[k]==null?'':format(k,line.r[k])}
    function render(el,line,i,kind){
        el.replaceChildren();el.setAttribute('role','row');
        const gutter=node('div',kind==='head'?'1':kind==='foot'?'':String(i+2),'sheet-gutter');
        gutter.setAttribute('role','presentation'); gutter.setAttribute('aria-hidden','true'); el.append(gutter);
        cols.forEach((k,j)=>{
            const cell=node('div');
            cell.style.width=(current.width[k]||(!j?300:Math.min(220,Math.max(112,data.columns[k].length*6+28))))+'px';
            cell.setAttribute('role',kind==='head'?'columnheader':'gridcell');
            if(j&&number(k)) cell.style.textAlign='right';
            if(kind==='head'){
                const grip=node('i');
                cell.append(node('small',columnLetter(j)),(!j&&group.value?group.value.split(' ').map(s=>s[0].toUpperCase()+s.slice(1)).join(' / ')+' / '+data.columns[k]:data.columns[k])+(current.sort===k?(current.dir===1?' ↑':' ↓'):''),grip);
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
                        current.width[k]=width;
                        grid.querySelectorAll('.gridline > :nth-child('+(j+2)+')').forEach(c=>c.style.width=width+'px');
                    };
                    grip.onlostpointercapture=()=>{grip.onpointermove=null;save()};
                };
            }else{
                if(!j&&!kind){
                    const spacer=node('span',null,'sheet-indent');spacer.style.width=line.depth*16+'px';spacer.setAttribute('aria-hidden','true');cell.append(spacer);
                    if(line.id){
                        const btn=node('button',line.opened?'−':'+');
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
                    if(line.label && !line.detail && line.id && group.value.split(' ')[line.depth]==='streamer'){
                        const initials=line.label.trim().split(/\s+/).slice(0,2).map(s=>s[0]||'').join('').toUpperCase();
                        const avatar=node('span',initials,'book-avatar');avatar.setAttribute('aria-hidden','true');cell.append(avatar);
                    }else if(line.label && line.id && group.value.split(' ')[line.depth]==='channel'){
                        const mark=node('span',(line.label.trim()[0]||'#').toUpperCase(),'book-channel-mark');mark.setAttribute('aria-hidden','true');cell.append(mark);
                    }
                }
                cell.title=value(line,k,j);cell.append(cell.title);
                if(number(k)&&line.r[k]<0)cell.classList.add('negative');
                if(k==='profit' && line.r[k]>0)cell.classList.add('positive');
                if(!kind){cell.dataset.pos=i+','+j;if(selected(i,j))cell.classList.add('selected')}
            }
            el.append(cell);
        });
    }
    function paint(){
        if(!visible||grid.hidden||mode!=='sheet')return;
        const a=Math.min(visible.length,Math.max(0,Math.floor(grid.scrollTop/ROW)-6));
        const b=Math.min(visible.length,a+Math.ceil(grid.clientHeight/ROW)+14);
        body.style.paddingTop=a*ROW+'px';body.style.paddingBottom=(visible.length-b)*ROW+'px';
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
        if(!visible.length||!e.key.startsWith('Arrow'))return;
        e.preventDefault();
        const [i,j]=end||[0,0];
        end=[Math.min(visible.length-1,Math.max(0,i+(e.key==='ArrowDown')-(e.key==='ArrowUp'))),
            Math.min(cols.length-1,Math.max(0,j+(e.key==='ArrowRight')-(e.key==='ArrowLeft')))];
        if(!start||!e.shiftKey)start=end;
        const top=end[0]*ROW;
        if(top<grid.scrollTop)grid.scrollTop=top;
        if(top+116>grid.scrollTop+grid.clientHeight)grid.scrollTop=top+116-grid.clientHeight;
        paint();selection();
        const cell=body.querySelector('[data-pos="'+end+'"]');
        if(cell&&end[1]){
            const x=cell.offsetLeft, frozen=$('.head').children[0].offsetWidth+$('.head').children[1].offsetWidth;
            if(x<grid.scrollLeft+frozen)grid.scrollLeft=x-frozen;
            else if(x+cell.offsetWidth>grid.scrollLeft+grid.clientWidth)grid.scrollLeft=x+cell.offsetWidth-grid.clientWidth;
        }
    };
    grid.oncopy=e=>{if(start){e.preventDefault();e.clipboardData.setData('text/plain',selection(true))}};
    function safe(v){
        const s=String(v??'');
        return /^\s*[=+@-]/.test(s)&&!Number.isFinite(Number(s))?"'"+s:s;
    }
    function download(grouped){
        clearTimeout(timer);const y=grid.scrollTop;rebuild();grid.scrollTop=y;paint();
        const records=grouped?summary.map(x=>[x.label,...keys.slice(1).map(k=>x.r[k])]):rows.map(r=>keys.map(k=>r[k]));
        const headings=Object.values(data.columns);
        if(!grouped && (data.items||data.payments)) {
            headings.push('Detail type','Detail date','Detail description','Detail amount');
            const details=[];
            rows.forEach((r,i)=>{
                const id=r.loan_id??r.month;
                const children=data.items?.[r.month]||data.payments?.[r.loan_id]||[];
                for(const p of children) details.push([id,...keys.slice(1).map(()=>null),p.category||p.source,p.date||r.month,p.description,p.amount]);
            });
            for(const record of records) record.push(null,null,null,null);
            for(const record of details) records.push(record);
        }
        if(grouped)headings[0]='Group';
        const csv=[headings,...records].map(line=>line.map(v=>'"'+safe(v).replaceAll('"','""')+'"').join(',')).join('\r\n');
        const a=node('a');a.href=URL.createObjectURL(new Blob(['\ufeff',csv],{type:'text/csv;charset=utf-8'}));
        a.download=tab+(grouped?'-summary':'-details')+'.csv';a.click();setTimeout(()=>URL.revokeObjectURL(a.href),5000);
    }
    $('[data-csv]').onclick=()=>download(false);
    $('[data-summary]').onclick=()=>download(true);
    $('[data-full]').onclick=async()=>{if(document.fullscreenElement)await document.exitFullscreen();else await root.requestFullscreen();paint()};
    function expand(depth){current.depth=depth;current.expanded.clear();rebuild()}
    $('[data-expand]').onclick=()=>expand(99);
    $('[data-collapse]').onclick=()=>expand(0);
    level.onchange=()=>expand(+level.value);
    group.onchange=()=>{current.by=group.value;save();expand(0)};
    find.oninput=()=>{clearTimeout(timer);timer=setTimeout(rebuild,180)};
    $('[data-reset]').onclick=()=>{
        Object.assign(current,{filters:{},width:{},hide:[],sort:null,by:groups[tab][0]});
        group.value=current.by;find.value='';filters();save();expand(0);
    };
    const period=$('[data-period]');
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
        scope=query.toString();
        state.clear();
        current=null;
        open(tab);
    };
    form.elements.business.onchange=()=>form.requestSubmit();
    root.querySelectorAll('[data-sheet]').forEach(b=>b.onclick=()=>{
        if(scope!==new URLSearchParams(new FormData(form)).toString()){output.textContent='Apply business and date changes first.';return}
        open(b.dataset.sheet);
    });
    root.addEventListener('click',e=>{
        root.querySelectorAll('details[open]').forEach(menu=>{if(!menu.contains(e.target))menu.open=false});
    });
    root.addEventListener('keydown',e=>{if(e.key==='Escape')root.querySelectorAll('details').forEach(m=>m.open=false)});
    if(window.ResizeObserver){const observer=new ResizeObserver(()=>{if(!root.isConnected){observer.disconnect();return}if(!grid.hidden)paint()});observer.observe(grid);}
    const first=new URLSearchParams(location.search).get('worksheet')==='expenses'?'expenses':tab;
    open(first,first===tab?JSON.parse($('script').textContent):null);
}
function init(){document.querySelectorAll('.book[data-tab]').forEach(mount)}
init();
document.addEventListener('livewire:navigated',init);
})();
