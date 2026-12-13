import assert from 'node:assert/strict';
import {writeFileSync} from 'node:fs';

export async function audit(page,name) {
    await page.addScriptTag({path:'node_modules/axe-core/axe.min.js'});
    const findings=await page.evaluate(async()=>{
        const result=await window.axe.run({runOnly:{type:'tag',values:['wcag2a','wcag2aa','wcag21a','wcag21aa']}});
        return result.violations.map(v=>({rule:v.id,impact:v.impact,nodes:v.nodes.map(n=>n.target.join(' ')),detail:v.nodes[0].failureSummary}));
    });
    writeFileSync('evidence/'+name+'-axe.json',JSON.stringify(findings,null,2));
    console.log('AXE',name,JSON.stringify(findings).slice(0,2000));
    return findings;
}

export async function operations(admin,call,api) {
    const product='php/admin/products.php';
    async function change(form) {
        const response=await admin.request.post(product,{form,headers:{'X-Optica-Request':'products'}});
        const data=await response.json();
        assert.ok(data.success,data.message);
    }
    const example={action:'create',name:'Review sample',sku:'REVIEW-TEMP',category_id:1,product_type:'eyeglasses',price:'23.99',status:'draft'};
    await change(example);
    const search=async status=>(await call(admin,'admin/products.php?search=Review%20sample&status='+status)).products;
    const [item]=await search('draft');
    assert.equal(item.name,example.name);
    await change({...example,action:'update',product_id:item.id,status:'active',price:'24.99'});
    assert.equal(Number((await search('active'))[0].price),24.99);
    await change({action:'delete',product_id:item.id});
    assert.equal((await search('active')).length,0);
    console.log('PASS product create, search, update, filter, delete');
    const read=async s=>call(admin,api+s);
    async function save(s,data) {
        const {token}=await read(s);
        return call(admin,api+s,data,{'X-CSRF-Token':token});
    }
    await save('suppliers',{name:'Demo supplies'});
    const supplier_id=(await read('suppliers')).rows.find(r=>r.name==='Demo supplies').id;
    const first=(await read('inventory')).rows[0];
    const draft={supplier_id,variant_id:first.variant_id,store_id:first.store_id,quantity_ordered:3,unit_cost:5,status:'ordered'};
    await save('purchases',draft);
    const order=(await read('purchases')).rows.find(r=>r.supplier_id==supplier_id);
    const receipt={...draft,id:order.id,_status:'ordered',status:'received'};
    await save('purchases',receipt);
    await assert.rejects(save('purchases',receipt),/Status changed|Only open/);
    const updated=(await read('inventory')).rows.find(r=>r.id===first.id);
    assert.equal(Number(updated.quantity),Number(first.quantity)+3);
    await assert.rejects(save('inventory',{...updated,_quantity:updated.quantity,quantity:-1}),/Quantity/);
    await save('employees',{first_name:'Test',last_name:'Optician',email:'optician@example.test',role_id:3,status:'active',password:process.env.DEMO_PASS});
    const employee=(await read('employees')).rows.find(r=>r.email==='optician@example.test');
    assert.ok(employee.employee_code);
    await save('employees',{...employee,_status:'active',status:'blocked',role_id:4});
    await save('promotions',{name:'Review offer',discount_type:'percent',discount_value:12,starts_at:'2026-01-01T10:00',ends_at:'2030-01-01T12:00',active:1});
    const promotion=(await read('promotions')).rows.find(r=>r.name==='Review offer');
    await save('coupons',{code:'DEMO12',min_order_amount:0,promotion_id:promotion.id,active:1});
    await save('configuration',{id:1,open_hour:9,close_hour:18,max_days:45,approve_reviews:0});
    await assert.rejects(save('configuration',{id:1,open_hour:20,close_hour:18,max_days:45,approve_reviews:0}),/opening hours/);
    console.log('PASS stock receipt, duplicate rejection, employees, roles, promotions, coupons and settings');
}
