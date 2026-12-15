'use strict';
const byId = id => document.getElementById(id);
const section = new URLSearchParams(location.search).get('section') || 'dashboard';
const endpoint = '../php/admin/operations.php?section=' + encodeURIComponent(section);
const label = key => key.replaceAll('_', ' ').replace(/ id$/, '').replace(/^./, c => c.toUpperCase());
const titles = {appointments:'Appointment calendar',orders:'Orders & shipping',purchases:'Purchase orders',configuration:'Shop settings'};
const hints = {
    dashboard:'Open any metric to review the records behind it.',
    purchases:'Order one SKU at a time. Receiving a purchase adds the units to stock once.',
    roles:'Edit role labels here. Assign roles under Customers or Employees. Opticians manage visits and prescriptions. Staff manage orders, stock and messages.',
    employees:'Use a unique initial password and ask the employee to change it in My Account.',
    configuration:'Local opening and closing hours (0–23), booking window in days and automatic review approval.',
    inventory:'Quantity includes reserved units. Each adjustment is recorded.',
    appointments:'Choose a day to see its schedule or show all visits.',
    orders:'Payment confirms an order. Prepare it, mark it ready, then ship or complete pickup.',
    customers:'Use the role field to promote a customer. Blocking prevents access.',
    messages:'Review messages and update their status after replying outside ESVISION.'
};
let data, day = '', search = '', page = 0;
const now = new Date();
let month = new Date(now.getFullYear(), now.getMonth(), 1);
const iso = d => [d.getFullYear(),String(d.getMonth()+1).padStart(2,'0'),String(d.getDate()).padStart(2,'0')].join('-');
function el(tag, text, cls) {
    const n = document.createElement(tag);
    if (text !== undefined) n.textContent = text;
    if (cls) n.className = cls;
    return n;
}
function button(text, fn, cls='btn btn-outline-secondary') {
    const b = el('button',text,cls);
    b.type = 'button';
    b.onclick = fn;
    return b;
}
function display(key, value) {
    if (value == null || value === '') return '—';
    if (data.options?.[key]) return data.options[key][value] || 'Unavailable';
    if (data.fields?.[key] === 'bool') return Number(value) ? 'Yes' : 'No';
    if (/^(total|grand_total|unit_cost)$/.test(key)) return '€' + Number(value).toFixed(2);
    return String(value).replace(/(\d\d:\d\d):\d\d(\.\d+)?$/, '$1').replaceAll('_',' ');
}
function table(rows, edit=true) {
    if (!rows.length) return el('p','No records to show.','admin-card');
    const box = el('div',undefined,'table-box');
    const grid = el('table');
    grid.setAttribute('aria-label',byId('heading').textContent);
    const keys = Object.keys(rows[0]).filter(k=>k!=='id').slice(0,6);
    const head = grid.createTHead().insertRow();
    for (const key of [...keys,...(edit?['action']:[])]) {
        const th=el('th',label(key)); th.scope='col'; head.append(th);
    }
    const body=grid.createTBody();
    for (const row of rows) {
        const tr=body.insertRow();
        for (const key of keys) {
            const cell=tr.insertCell();
            cell.dataset.key=label(key);
            const value=display(key,row[key]);
            if (key==='status') cell.append(el('span',value,'pill'));
            else cell.textContent=value;
        }
        if (edit) {
            const b=button('Open',()=>editor(row));
            b.setAttribute('aria-label','Open '+keys.slice(0,2).map(k=>display(k,row[k])).join(' '));
            tr.insertCell().append(b);
        }
    }
    box.append(grid);
    return box;
}
function calendar() {
    const wrap=el('section',undefined,'calendar');
    const bar=el('div',undefined,'actions');
    function shift(n) {month.setMonth(month.getMonth()+n);day='';page=0;render();}
    bar.append(button('Previous',()=>shift(-1)),el('strong',month.toLocaleDateString('en-GB',{month:'long',year:'numeric'})),button('Next',()=>shift(1)));
    const dates=el('div',undefined,'dates');
    for (const name of ['Mon','Tue','Wed','Thu','Fri','Sat','Sun']) dates.append(el('small',name));
    for (let i=0;i<(month.getDay()+6)%7;i++) dates.append(el('span'));
    const counts={};
    for (const row of data.rows) {
        const date=row.starts_at.slice(0,10);
        counts[date]=(counts[date]||0)+1;
    }
    for (let d=new Date(month);d.getMonth()===month.getMonth();d.setDate(d.getDate()+1)) {
        const date=iso(d);
        const b=button(d.getDate(),()=>{day=date;page=0;render();byId('date-'+date).focus();},'day');
        b.id='date-'+date;
        b.setAttribute('aria-label',date+', '+(counts[date]||0)+' appointments');
        b.setAttribute('aria-pressed',String(day===date));
        if (date===iso(now)) b.setAttribute('aria-current','date');
        if (counts[date]) b.append(el('small',counts[date]));
        dates.append(b);
    }
    wrap.append(bar,dates,button('All visits',()=>{day='';page=0;render();}),el('strong',day));
    return wrap;
}
function render() {
    const host=byId('workspace');
    host.replaceChildren();
    if (section==='dashboard') {
        const metrics=el('div',undefined,'metrics');
        const labels={orders:'Open orders',appointments:'Booking requests',inventory:'Low stock',messages:'Unread messages',reviews:'Unapproved reviews',products:'Active products'};
        for (const [k,v] of Object.entries(data.counts)) {
            const link=el('a',labels[k],'admin-card');
            link.href=k==='products'?'products.html':'dashboard.html?section='+k;
            link.append(el('strong',v));
            metrics.append(link);
        }
        host.append(metrics,el('h2','Latest orders'),table(data.rows,false));
        return;
    }
    const rows=data.rows.filter(r=>(!day || r.starts_at.startsWith(day)) &&
        Object.entries(r).some(([k,v])=>display(k,v).toLowerCase().includes(search)));
    if (section==='appointments') host.append(calendar());
    const pages=Math.max(1,Math.ceil(rows.length/15));
    page=Math.min(page,pages-1);
    host.append(table(rows.slice(page*15,page*15+15)));
    const bar=el('div',undefined,'actions');
    if(page>0) bar.append(button('Previous page',()=>{page--;render();}));
    bar.append(el('span',rows.length+' records · Page '+(page+1)+' of '+pages));
    if(page+1<pages) bar.append(button('Next page',()=>{page++;render();}));
    host.append(bar);
}
function editor(row) {
    const form=byId('record'), fields=byId('fields'), details=byId('details');
    fields.replaceChildren(); details.replaceChildren();
    byId('failure').textContent='';
    byId('editTitle').textContent=(row?'Review ':'Add · ')+byId('heading').textContent;
    const schema={...data.fields};
    if (section==='appointments' && ['requested','confirmed'].includes(row.status)) {
        const move=el('a','Reschedule appointment','btn btn-outline-secondary');
        move.href='../appointments.html?panel=1&move='+encodeURIComponent(row.id);
        details.append(move);
    }
    if (!row && section==='employees') schema.password='password:72';
    for (const [key,val] of Object.entries(row||{})) {
        if (key!=='id' && !(key in schema) && val!=null) details.append(el('p',label(key)+' · '+display(key,val)));
    }
    const locked=section==='orders' && ['pending','cancelled','delivered','refunded'].includes(row.status)
        || section==='purchases' && row && row.status!=='ordered';
    byId('save').hidden=Boolean(locked);
    for(const [key,spec] of Object.entries(schema)) {
        const [type,max]=spec.replace(/^\?/,'').split(':');
        const wrapper=el('label',label(key)+(spec.startsWith('?')?' (optional)':''));
        let choices=data.options[key];
        if(key==='role_id' && !row) choices=Object.fromEntries(Object.entries(choices).filter(([id])=>id!=='1'));
        if(type==='bool') choices={1:'Yes',0:'No'};
        if(type.includes('|')) choices=Object.fromEntries(type.split('|').map(v=>[v,label(v)]));
        if(key==='status' && section==='appointments') {
            const next={requested:['confirmed','cancelled'],confirmed:['completed','cancelled','no_show']};
            choices=Object.fromEntries([row.status,...(next[row.status]||[])].map(v=>[v,label(v)]));
        }
        if(key==='status' && section==='orders' && !locked) {
            const next={confirmed:'processing',processing:'ready',ready:row.delivery_method==='pickup'?'delivered':'shipped',shipped:'delivered'};
            choices={[row.status]:label(row.status),[next[row.status]]:label(next[row.status])};
        }
        if(key==='status' && section==='purchases') choices=row?{received:'Receive stock',cancelled:'Cancel purchase'}:{ordered:'Ordered'};
        const input=el(choices?'select':type==='memo'?'textarea':'input');
        input.name=key;
        input.required=!spec.startsWith('?');
        if(choices) {
            if(type.startsWith('@') || (row && section==='purchases' && key==='status')) input.add(new Option('Choose…',''));
            for(const [v,title] of Object.entries(choices)) input.add(new Option(title,v));
        } else {
            input.type=['money','positive','number'].includes(type)?'number':type;
            if(input.type==='number') {input.min=type==='positive'?1:0;input.step=type==='money'?'0.01':'1';}
            if(max) input.maxLength=Number(max);
            if(type==='password') {input.minLength=12;input.autocomplete='new-password';}
            if(type==='slug') input.placeholder='lowercase-with-hyphens';
        }
        if(row && row[key]!=null && !(section==='purchases' && key==='status' && !locked)) {
            if(choices && !(row[key] in choices)) input.add(new Option(label(String(row[key])),row[key]));
            input.value=type==='datetime-local'?row[key].slice(0,16).replace(' ','T'):row[key];
        } else if(!row && type==='bool') input.value='1';
        input.disabled=Boolean(locked || (row && section==='purchases' && key!=='status') ||
            (row && section==='inventory' && key.endsWith('_id')) ||
            (section==='orders' && row.delivery_method==='pickup' && key!=='status'));
        wrapper.append(input);fields.append(wrapper);
    }
    form.onsubmit=async event=>{
        event.preventDefault();
        if(locked || byId('save').disabled) return;
        const payload={id:row?.id,_status:row?.status,_quantity:row?.quantity};
        for(const input of fields.querySelectorAll('[name]')) payload[input.name]=input.value;
        byId('save').disabled=true;
        try {
            const response=await fetch(endpoint,{method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':data.token},body:JSON.stringify(payload)});
            const result=await response.json();
            if(!result.success) throw Error(result.message || 'Check your entries and try again.');
            byId('editor').close();
            byId('admin-alert').textContent='Changes saved.';
            await load();
        } catch(e) {byId('failure').textContent=e.message;}
        finally {byId('save').disabled=false;}
    };
    byId('editor').showModal();
}
async function load() {
    try {
        const res=await fetch(endpoint,{cache:'no-store'});
        data=await res.json();
        if(!res.ok) throw Error(data.message);
        byId('heading').textContent=titles[section]||label(section);
        document.title=byId('heading').textContent+' | ESVISION Admin';
        document.querySelector('.topbar-title').textContent='ESVISION';
        byId('hint').textContent=hints[section]||'Search records and open a row to edit it.';
        byId('create').hidden=!data.create && section!=='appointments';
        if (section==='appointments') {
            byId('create').textContent='New appointment';
            byId('create').onclick=()=>location.assign('../appointments.html?panel=1');
        }
        if(data.fields && !byId('tools').children.length) {
            const input=el('input'); input.type='search';input.placeholder='Search records';
            input.setAttribute('aria-label','Search records');
            input.oninput=()=>{search=input.value.toLowerCase().trim();page=0;render();};
            byId('tools').append(input);
        }
        render();
    } catch(e) {byId('workspace').textContent=e.message||'Unable to load records.';}
}
byId('dismiss').onclick=()=>byId('editor').close();
byId('create').onclick=()=>editor(null);
load();
