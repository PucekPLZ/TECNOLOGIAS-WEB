import {audit,operations} from './checks.mjs';
import {chromium} from 'playwright';
import assert from 'node:assert/strict';
import {mkdirSync} from 'node:fs';
mkdirSync('evidence',{recursive:true});
const browser=await chromium.launch({channel:'chrome'});
const baseURL='http://127.0.0.1:8712/';
const errors=[];
async function profile() {
    const p=await browser.newPage({baseURL});
    p.on('pageerror',e=>errors.push(e.message));
    p.setDefaultTimeout(10000);
    return p;
}
async function call(p,path,data,headers={}) {
    const req=p.request;
    const r=data?await req.post('php/'+path,{data,headers}):await req.get('php/'+path);
    const body=await r.text();
    assert.ok(r.ok(),path+' '+body.slice(0,250));
    return JSON.parse(body);
}
async function visit(p,path,selector) {
    await p.goto(path);
    await p.locator(selector).first().waitFor();
    if (await p.locator('#navbar-container').count()) await p.waitForSelector('#navbar-container nav');
}
async function login(p,email,password) {
    await visit(p,'login.html','#email');
    await p.fill('#email',email);
    await p.fill('#password',password);
    await p.click('button[type=submit]');
    await p.waitForURL(/(index|dashboard)\.html(\?.*)?$/);
}
async function capture(p,name) {
    for(const width of [390,768,1440]) {
        await p.setViewportSize({width,height:900});
        await p.screenshot({path:'evidence/'+name+'-'+width+'.png',fullPage:true});
        const overflow=await p.evaluate(()=>document.documentElement.scrollWidth-innerWidth);
        if(overflow>2) errors.push(name+' '+width+'px overflow '+overflow);
    }
    const findings=await audit(p,name);
    for (const f of findings) errors.push(name+' '+f.rule);
    console.log('Captured',name);
}
try {
    const guest=await profile(),buyer=await profile(),admin=await profile();
    const api='admin/operations.php?section=';
    await visit(guest,'index.html','#categoryTiles a');
    await guest.getByText('Session only',{exact:true}).click();
    await capture(guest,'visitor');
    assert.equal((await guest.request.get('php/'+api+'orders')).status(),403);
    const date=new Date(Date.now()+2*86400000).toISOString().slice(0,10);
    const booking={action:'book',service:'eye_exam',date,time:'11:00',store_id:1,contact_name:'Demo Guest',contact_email:'guest@example.test'};
    await visit(guest,'appointments.html','#aptDate');
    if (await guest.inputValue("#aptStore") !== "1") {
        const switched=guest.waitForResponse(r=>r.url().includes("action=slots") && r.url().includes("store_id=1"));
        await guest.selectOption("#aptStore","1");
        await switched;
    }
    const slots=guest.waitForResponse(r=>r.url().includes('action=slots') && r.url().includes(date));
    await guest.fill('#aptDate',date);
    await slots;
    await guest.click('label[for="slot-11:00"]');
    await guest.fill('#aptName',booking.contact_name);
    await guest.fill('#aptEmail',booking.contact_email);
    await guest.click('#aptSubmitBtn');
    await guest.getByText('Booking request submitted',{exact:false}).first().waitFor();
    assert.equal((await guest.request.post('php/appointments.php',{data:booking})).status(),409);
    await login(buyer,'customer@optica.test','Customer123!');
    assert.equal((await buyer.request.get('php/'+api+'orders')).status(),403);
    await call(buyer,'appointments.php',{...booking,time:'12:00'});
    await call(buyer,'cart.php',{action:'add',variant_id:process.env.VARIANT,quantity:1});
    await visit(buyer,'cart.html','#couponForm');
    await capture(buyer,'cart');
    await visit(buyer,'checkout.html','#placeOrder');
    await capture(buyer,'checkout');
    await buyer.click('#placeOrder');
    await buyer.waitForSelector('#payButton');
    const number=Number(new URL(buyer.url()).searchParams.get('number'));
    const paid=buyer.waitForResponse(r=>r.url().endsWith('/php/payment.php'));
    await buyer.click('#payButton');
    assert.ok((await paid).ok());
    await buyer.waitForSelector('#emailInvoiceBtn');
    assert.ok(buyer.url().includes('paid=1'));
    const mail=await (await fetch('http://127.0.0.1:8025/api/v1/messages')).json();
    const raw=await (await fetch('http://127.0.0.1:8025/api/v1/message/'+mail.messages[0].ID+'/raw')).text();
    assert.match(raw,/application\/pdf/i);
    assert.match(raw,/JVBER/);
    console.log('Booking, duplicate rejection, payment, invoice PDF and mail passed');
    await login(admin,'admin@example.test',process.env.DEMO_PASS);
    await admin.waitForSelector('.metrics a');
    await capture(admin,'dashboard');
    const sections=await admin.locator('a[data-page]').evaluateAll(nodes=>nodes.map(n=>n.dataset.page));
    assert.ok(sections.length>=16);
    for(const section of sections.filter(s=>!['products','prescriptions'].includes(s))) {
        await call(admin,api+section);
    }
    assert.equal((await admin.request.post('php/'+api+'orders',{data:{}})).status(),403);
    async function update(section,choose,fields) {
        const {rows,token}=await call(admin,api+section);
        const row=rows.find(choose);
        assert.ok(row);
        await call(admin,api+section,{...row,_status:row.status,...fields},{'X-CSRF-Token':token});
    }
    await visit(admin,'admin/dashboard.html?section=appointments','.dates .day');
    await capture(admin,'calendar');
    await update('appointments',r=>r.starts_at.includes('12:00'),{status:'confirmed'});
    await visit(buyer,'appointments.html','#appointmentForm');
    await buyer.getByText('Confirmed',{exact:true}).first().waitFor();
    await capture(buyer,'buyer-bookings');
    for(const status of ['processing','ready','shipped','delivered']) {
        await update('orders',r=>Number(r.order_number)===number,{status,carrier:'Demo carrier',tracking_number:'DEMO-123'});
    }
    await visit(buyer,'order-confirmation.html?number='+number,'#emailInvoiceBtn');
    await buyer.getByText('DEMO-123',{exact:false}).first().waitFor();
    await capture(buyer,'buyer-order');
    await visit(admin,'admin/dashboard.html?section=inventory','#workspace td');
    await capture(admin,'inventory');
    await visit(admin,'admin/products.html','#productsTableBody tr');
    await admin.waitForSelector('#productsTableBody button');
    await capture(admin,'products');
    await visit(guest,'contact.html','#contactForm');
    await guest.click('#contactButton');
    await guest.waitForSelector('.is-invalid');
    await capture(guest,'contact');
    await visit(buyer,'account.html?tab=prescriptions','#rxForm');
    await capture(buyer,'prescriptions');
    const rx={action:'save',issued_at:new Date().toISOString().slice(0,10),eyes:{OD:{sphere:-1.25},OI:{sphere:-1}}};
    const saved=await call(buyer,'prescriptions.php',rx);
    assert.ok(saved.prescription_id);
    await call(buyer,'cart.php',{action:'add',variant_id:process.env.RX_VARIANT,quantity:1});
    const delivery={action:'place_order',delivery_method:'standard',address_id:(await call(buyer,'checkout.php?action=init')).addresses[0].id};
    assert.equal((await buyer.request.post('php/checkout.php',{data:delivery})).status(),422);
    await call(buyer,'checkout.php',{...delivery,prescriptions:{[process.env.RX_VARIANT]:saved.prescription_id}});
    assert.equal((await buyer.request.post('php/prescriptions.php',{data:{...rx,id:saved.prescription_id}})).status(),409);
    console.log('PASS prescription required, purchase link and edit protection');
    // Exercise both delegated roles against the real PHP endpoints in disposable CI.
    for (const [role,role_id,allowed] of [
        ['optician',3,['appointments','prescriptions']],
        ['staff',4,['orders','inventory','messages']]
    ]) {
        const email=role+'-panel@example.test';
        const employees=await call(admin,api+'employees');
        const headers={'X-CSRF-Token':employees.token};
        await call(admin,api+'employees',{first_name:'Demo',last_name:role,email,role_id,
            status:'active',password:process.env.DEMO_PASS},headers);
        const p=await profile();
        await login(p,email,process.env.DEMO_PASS);
        await p.waitForSelector('a[data-page]');
        assert.deepEqual((await p.locator('a[data-page]').evaluateAll(ns=>ns.map(n=>n.dataset.page))).sort(),[...allowed].sort());
        const {token}=await call(p,'admin/check_access.php');
        for (const section of sections.filter(s=>!['products','prescriptions'].includes(s))) {
            const path='php/'+api+section;
            assert.equal((await p.request.get(path)).status(),allowed.includes(section)?200:403,section);
            if (!allowed.includes(section)) assert.equal((await p.request.post(path,
                {headers:{'X-CSRF-Token':token},data:{}})).status(),403);
        }
        const patient={patient_email:'customer@optica.test',panel_token:token,action:'lookup'};
        const visitData={...booking,time:'14:00',contact_email:patient.patient_email,panel_token:token};
        if (role==='optician') {
            await p.click('#create');
            await p.waitForSelector('#aptEmail');
            assert.equal(await p.inputValue('#aptEmail'),'');
            const {appointment}=await call(p,'appointments.php',visitData);
            const schedule=await call(p,api+'appointments');
            const row=schedule.rows.find(r=>r.id===appointment.id);
            await call(p,'appointments.php',{...visitData,time:'15:00',move:row.id,original_start:row.starts_at});
            assert.ok((await call(buyer,'appointments.php?action=list')).upcoming.some(r=>r.id===row.id && r.starts_at.includes('15:00')));
            await call(p,api+'appointments',{...row,_status:row.status,status:'confirmed'},{'X-CSRF-Token':token});
            await visit(p,'account.html?clinical=1','#patient');
            await p.fill('#patient',patient.patient_email);
            await p.click('#lookup button');
            await p.waitForSelector('#rxForm');
            const {patient_id}=await call(p,'prescriptions.php',patient);
            const added=await call(p,'prescriptions.php',{...patient,patient_id,...rx});
            assert.ok(added.prescriptions.some(r=>r.id===added.prescription_id && r.is_clinical));
            assert.equal((await buyer.request.post('php/prescriptions.php',{data:{...rx,id:added.prescription_id}})).status(),404);
        } else {
            assert.equal((await p.request.post('php/prescriptions.php',{data:patient})).status(),403);
            assert.equal((await p.request.post('php/appointments.php',{data:visitData})).status(),403);
            const stock=await call(p,api+'inventory');
            const item=stock.rows[0];
            await call(p,api+'inventory',{...item,_quantity:item.quantity,reorder_level:3},{'X-CSRF-Token':stock.token});
        }
        const employee=(await call(admin,api+'employees')).rows.find(r=>r.email===email);
        await call(admin,api+'employees',{...employee,_status:'active',status:'blocked'},headers);
        assert.equal((await p.request.get('php/'+api+allowed[0])).status(),403);
        await p.close();
    }
    console.log('PASS delegated menus, bookings, rescheduling, prescriptions, stock, denials and revocation');
    await operations(admin,call,api);
    await visit(admin,'admin/dashboard.html?section=configuration','#workspace td');
    await admin.locator('#workspace button').first().click();
    await admin.fill('[name=open_hour]','8');
    await admin.click('#save');
    await admin.getByText('Changes saved.').waitFor();
    assert.equal(Number((await call(admin,api+'configuration')).rows[0].open_hour),8);
    await visit(guest,'legal.html','#cookies');
    await guest.getByText('Cookie settings',{exact:true}).first().click();
    await guest.getByText('Remember choice',{exact:true}).click();
    assert.ok((await guest.context().cookies()).some(c=>c.name==='optica_choice'));
    await guest.getByText('Cookie settings',{exact:true}).first().click();
    await guest.getByText('Session only',{exact:true}).click();
    assert.ok(!(await guest.context().cookies()).some(c=>c.name==='optica_choice'));
    console.log('PASS settings dialog and browser cookie choices');
    for (const [path,selector] of [['register','[name=confirm_password]'],['login','#password'],['forgot-password','main'],['about','main'],['locations','#storesList a'],['brands','#brandsList a'],['catalog','#productGrid a']]) {
        await visit(guest,path+'.html',selector);
        await capture(guest,path);
    }
    const productPath=await guest.locator('#productGrid a').first().getAttribute('href');
    await visit(guest,productPath,'#addToCart');
    await capture(guest,'product');
    await visit(buyer,'orders.html','#orderStatusFilter');
    await capture(buyer,'orders');
    assert.deepEqual(errors,[]);
} finally { await browser.close(); }
