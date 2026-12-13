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
    await p.waitForURL(/(index|dashboard)\.html$/);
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
    const payment=await (await paid).json();
    await buyer.waitForSelector('#emailInvoiceBtn');
    assert.equal(payment.invoice_email.sent,true);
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
    for(const section of sections.filter(s=>s!=='products')) {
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
