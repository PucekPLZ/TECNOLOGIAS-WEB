<?php
// Only server-defined columns are writable. A leading ? denotes an optional field.
function resources(): array {
    $people = ['first_name'=>'text:100','last_name'=>'text:100','email'=>'email:254','phone'=>'?tel:30',
        'role_id'=>'@roles','status'=>'active|blocked|pending'];
    $label = ['name'=>'text:100','slug'=>'slug:120','description'=>'?memo:2000'];
    return [
        'orders'=>['orders',false,['status'=>'confirmed|processing|ready|shipped|delivered','carrier'=>'?text:80','tracking_number'=>'?text:120'],
            "SELECT o.id,o.order_number,o.customer_email,o.status,o.delivery_method,o.grand_total,o.placed_at,
             s.carrier,s.tracking_number,s.status AS shipment,o.customer_note,
             a.recipient_name,a.street,a.street_extra,a.city,a.postal_code,a.phone,st.name AS pickup_store
             FROM orders o LEFT JOIN shipments s ON s.order_id=o.id
             LEFT JOIN addresses a ON a.id=o.shipping_address_id LEFT JOIN stores st ON st.id=o.pickup_store_id ORDER BY o.placed_at DESC"],
        'appointments'=>['appointments',false,['status'=>'requested|confirmed|completed|cancelled|no_show','assigned_to'=>'?@employees','internal_notes'=>'?memo:2000'],
            "SELECT a.id,a.starts_at,a.ends_at,a.appointment_type,a.status,s.name AS store,a.contact_name,a.contact_email,
              a.contact_phone,a.booking_reference,a.store_id,a.assigned_to,a.reason,a.internal_notes
              FROM appointments a JOIN stores s ON s.id=a.store_id ORDER BY a.starts_at"],
        'customers'=>['users',false,$people,"SELECT u.id,u.first_name,u.last_name,u.email,u.status,u.phone,u.role_id FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code='customer'"],
        'employees'=>['users',true,$people+['employee_code'=>'?text:30','job_title'=>'?text:100'],
            "SELECT u.id,u.first_name,u.last_name,u.email,u.status,u.role_id,u.phone,e.employee_code,e.job_title
             FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN employee_profiles e ON e.user_id=u.id WHERE r.code<>'customer'"],
        'roles'=>['roles',false,['name'=>'text:80','description'=>'?memo:500'],'SELECT id,code,name,description FROM roles'],
        'promotions'=>['promotions',true,['name'=>'text:120','discount_type'=>'percent|fixed','discount_value'=>'money','starts_at'=>'datetime-local','ends_at'=>'datetime-local','active'=>'bool','description'=>'?memo:2000']],
        'coupons'=>['coupons',true,['code'=>'code:40','promotion_id'=>'@promotions','min_order_amount'=>'money','usage_limit'=>'?positive','active'=>'bool'],'SELECT id,code,promotion_id,active,usage_count,usage_limit,min_order_amount FROM coupons'],
        'categories'=>['categories',true,$label+['sort_order'=>'number','active'=>'bool']],
        'brands'=>['brands',true,$label+['website'=>'?url:500']],
        'inventory'=>['inventory',true,['store_id'=>'@stores','variant_id'=>'@variants','quantity'=>'number','reorder_level'=>'number'],
            'SELECT id,store_id,variant_id,quantity,reserved_quantity,reorder_level,quantity-reserved_quantity AS available FROM inventory ORDER BY available'],
        'suppliers'=>['suppliers',true,['name'=>'text:160','contact_name'=>'?text:120','email'=>'?email:254','phone'=>'?tel:30','tax_id'=>'?text:40','notes'=>'?memo:2000']],
        'purchases'=>['purchase_orders',true,['supplier_id'=>'@suppliers','store_id'=>'@stores','variant_id'=>'@variants','quantity_ordered'=>'positive','unit_cost'=>'money','status'=>'ordered|received|cancelled'],
            'SELECT p.id,p.supplier_id,p.store_id,p.status,p.total,p.ordered_at,i.variant_id,i.quantity_ordered,i.unit_cost,p.received_at
             FROM purchase_orders p JOIN purchase_order_items i ON i.purchase_order_id=p.id ORDER BY p.created_at DESC'],
        'stores'=>['stores',true,['name'=>'text:120','street'=>'text:180','city'=>'text:100','postal_code'=>'text:20','phone'=>'?tel:30','email'=>'?email:254','active'=>'bool']],
        'configuration'=>['shop_settings',false,['open_hour'=>'number','close_hour'=>'positive','max_days'=>'positive','approve_reviews'=>'bool']],
        'messages'=>['contact_messages',false,['status'=>'new|read|answered'],'SELECT id,created_at,name,subject,status,email,message FROM contact_messages ORDER BY created_at DESC'],
        'reviews'=>['reviews',false,['approved'=>'bool'],'SELECT r.id,p.name AS product,r.rating,r.title,r.approved,r.body,r.created_at FROM reviews r JOIN products p ON p.id=r.product_id ORDER BY r.created_at DESC']
    ];
}
function choices(array $fields): array {
    $sources = [
        'roles'=>'SELECT id,name FROM roles',
        'stores'=>'SELECT id,name FROM stores',
        'variants'=>'SELECT id,sku FROM product_variants',
        'promotions'=>'SELECT id,name FROM promotions',
        'suppliers'=>'SELECT id,name FROM suppliers',
        'employees'=>"SELECT u.id,u.email FROM users u JOIN roles r ON r.id=u.role_id WHERE r.code<>'customer' AND u.status='active'"
    ];
    $result=[];
    foreach ($fields as $field=>$type) {
        if (str_contains($type,'@')) {
            $result[$field]=sqlRun($sources[ltrim($type,'?@')])->fetchAll(PDO::FETCH_KEY_PAIR);
        }
    }
    return $result;
}
function validateFields(array $schema,array $input,array $options): array {
    $out=[];
    foreach ($schema as $key=>$spec) {
        $label=ucfirst(str_replace('_',' ',$key));
        $v=$input[$key] ?? '';
        if (!is_scalar($v)) problem("Invalid $label.");
        $v=trim((string)$v);
        if ($v==='' && str_starts_with($spec,'?')) { $out[$key]=null; continue; }
        if ($v==='') problem("$label is required.");
        [$kind,$max]=array_pad(explode(':',ltrim($spec,'?')),2,null);
        if ($max && mb_strlen($v)>(int)$max) problem("$label allows at most $max characters.");
        if ($kind==='code') $v=strtoupper($v);
        $valid=match(true) {
            isset($options[$key])=>isset($options[$key][$v]),
            str_contains($kind,'|')=>in_array($v,explode('|',$kind),true),
            $kind==='bool'=>in_array($v,['0','1'],true),
            $kind==='email'=>(bool)filter_var($v,FILTER_VALIDATE_EMAIL),
            $kind==='url'=>filter_var($v,FILTER_VALIDATE_URL) && in_array(parse_url($v,PHP_URL_SCHEME),['http','https']),
            $kind==='slug'=>preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D',$v),
            $kind==='code'=>preg_match('/^[A-Z0-9_-]+$/D',$v),
            $kind==='tel'=>preg_match('/^[+0-9 ().-]{6,30}$/D',$v) && strlen(preg_replace('/\D/','',$v))>=6,
            $kind==='positive',$kind==='number'=>ctype_digit($v) && (int)$v<=10000000 && ($kind==='number'|| (int)$v>0),
            $kind==='money'=>preg_match('/^\d{1,8}(\.\d{1,2})?$/D',$v),
            $kind==='datetime-local'=>(DateTime::createFromFormat('Y-m-d\TH:i',$v) ?: null)?->format('Y-m-d\TH:i')===$v,
            default=>true
        };
        if (!$valid) problem("Check the value for $label.");
        $out[$key]=$kind==='datetime-local'?str_replace('T',' ',$v):$v;
    }
    return $out;
}
