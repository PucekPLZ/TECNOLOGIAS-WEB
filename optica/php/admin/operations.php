<?php
require_once __DIR__.'/../session.php';
require_once __DIR__.'/../database.php';
require_once __DIR__.'/resources.php';
header('Content-Type: application/json; charset=utf-8');

function sqlRun(string $query,array $params=[]): PDOStatement {
    global $pdo;
    $stmt=$pdo->prepare($query);
    $stmt->execute($params);
    return $stmt;
}
function reply(array $data,int $code=200): never {
    http_response_code($code);
    exit(json_encode($data,JSON_INVALID_UTF8_SUBSTITUTE));
}
function problem(string $message,int $code=422): never {
    throw new DomainException($message,$code);
}
// Table and column names come exclusively from resources.php or literal arrays.
function writeRow(string $table,array $values,?string $id=null): void {
    $keys=array_keys($values);
    if ($id!==null) {
        sqlRun("UPDATE $table SET ".implode('=?,',$keys)."=? WHERE id=?",[...array_values($values),$id]);
    } else {
        $columns=implode(',',$keys);
        $marks=implode(',',array_fill(0,count($keys),'?'));
        sqlRun("INSERT INTO $table ($columns) VALUES ($marks)",array_values($values));
    }
}
function newId(): string {return sqlRun('SELECT UUID()')->fetchColumn();}

function saveOrder(string $id,array $old,array $data): void {
    $pickup=$old['delivery_method']==='pickup';
    $from=$old['status'];
    $to=$data['status'];
    $next=['confirmed'=>'processing','processing'=>'ready','ready'=>$pickup?'delivered':'shipped','shipped'=>'delivered'];
    if (!isset($next[$from]) || !in_array($to,[$from,$next[$from]],true)) {
        problem('Refresh and follow the next order step. Payment and closed orders are locked.',409);
    }
    if (!$pickup) {
        if (in_array($to,['shipped','delivered']) && (!$data['carrier'] || !$data['tracking_number'])) {
            problem('Enter both carrier and tracking number before shipping.');
        }
        $shipment=sqlRun('SELECT * FROM shipments WHERE order_id=? FOR UPDATE',[$id])->fetch();
        $values=['carrier'=>$data['carrier'],'tracking_number'=>$data['tracking_number'],
            'status'=>in_array($to,['shipped','delivered'])?$to:'pending'];
        if ($to==='shipped' && $from!==$to) $values['shipped_at']=date('Y-m-d H:i:s');
        if ($to==='delivered') $values['delivered_at']=date('Y-m-d H:i:s');
        if ($shipment) writeRow('shipments',$values,$shipment['id']);
        else writeRow('shipments',$values+['id'=>newId(),'order_id'=>$id,'shipping_cost'=>$old['shipping_total']]);
    } else {
        sqlRun('UPDATE shipments SET status=? WHERE order_id=?',[$to,$id]);
    }
    if ($from!==$to) {
        writeRow('orders',['status'=>$to],$id);
        // trg_order_status_history creates the row.
        sqlRun('UPDATE order_status_history SET changed_by=? WHERE order_id=? AND new_status=? ORDER BY id DESC LIMIT 1',[$_SESSION['user_id'],$id,$to]);
    }
}
function savePerson(?string $id,array $data,array $input): void {
    $staff=sqlRun('SELECT code FROM roles WHERE id=?',[$data['role_id']])->fetchColumn()!=='customer';
    if ($id===($_SESSION['user_id']??'')) problem('Another administrator must edit your account.');
    $code=$data['employee_code']??null;
    $title=$data['job_title']??null;
    unset($data['employee_code'],$data['job_title']);
    if (!$id) {
        $password=$input['password']??'';
        if (!$staff || !is_string($password) || strlen($password)<12 || strlen($password)>72) {
            problem('Choose an employee role and enter a password of 12–72 bytes.');
        }
        $id=newId();
        writeRow('users',$data+['id'=>$id,'password_hash'=>password_hash($password,PASSWORD_DEFAULT)]);
    } else writeRow('users',$data,$id);
    $profile=sqlRun('SELECT employee_code FROM employee_profiles WHERE user_id=?',[$id])->fetchColumn();
    if ($staff) {
        $code=$code?:($profile?:'EMP-'.substr($id,0,12));
        $active=(int)($data['status']==='active');
        if ($profile) sqlRun('UPDATE employee_profiles SET employee_code=?,job_title=?,active=? WHERE user_id=?',[$code,$title,$active,$id]);
        else writeRow('employee_profiles',['user_id'=>$id,'employee_code'=>$code,'job_title'=>$title,'active'=>$active]);
    } else {
        sqlRun('UPDATE employee_profiles SET active=0 WHERE user_id=?',[$id]);
        if (!sqlRun('SELECT user_id FROM customer_profiles WHERE user_id=?',[$id])->fetchColumn()) {
            writeRow('customer_profiles',['user_id'=>$id]);
        }
    }
}
function stock(array $data,?array $old,?string $purchase=null): void {
    global $pdo;
    if ($old && ($data['store_id']!=(string)$old['store_id'] || $data['variant_id']!==$old['variant_id'])) {
        problem('Create a separate stock row for a different store or SKU.');
    }
    if ($data['quantity']<($old['reserved_quantity']??0)) problem('Quantity cannot fall below reserved stock.');
    $delta=$data['quantity']-($old['quantity']??0);
    writeRow('inventory',$data,$old['id']??null);
    $inventory=$old['id']??$pdo->lastInsertId();
    if ($delta) writeRow('inventory_movements',['inventory_id'=>$inventory,'movement_type'=>$purchase?'purchase':'adjustment',
        'quantity_change'=>$delta,'reference_type'=>$purchase?'purchase_order':'admin','reference_id'=>$purchase,'created_by'=>$_SESSION['user_id']]);
}
function purchase(?string $id,?array $old,array $data): void {
    if (!$id) {
        $total=round($data['quantity_ordered']*$data['unit_cost'],2);
        if ($data['status']!=='ordered' || $total>99999999.99) problem('Start with an ordered purchase and check the total.');
        $id=newId();
        writeRow('purchase_orders',['id'=>$id,'store_id'=>$data['store_id'],'supplier_id'=>$data['supplier_id'],'status'=>'ordered',
            'ordered_at'=>date('Y-m-d H:i:s'),'created_by'=>$_SESSION['user_id'],'total'=>$total]);
        writeRow('purchase_order_items',['purchase_order_id'=>$id,'variant_id'=>$data['variant_id'],'quantity_ordered'=>$data['quantity_ordered'],'unit_cost'=>$data['unit_cost']]);
        return;
    }
    if ($old['status']!=='ordered' || !in_array($data['status'],['received','cancelled'])) problem('Only open purchases can be received or cancelled.',409);
    if ($data['status']==='cancelled') {writeRow('purchase_orders',['status'=>'cancelled'],$id);return;}
    $lines=sqlRun('SELECT * FROM purchase_order_items WHERE purchase_order_id=? FOR UPDATE',[$id])->fetchAll();
    if (!$lines) problem('No purchase lines found.');
    foreach ($lines as $line) {
        $row=sqlRun('SELECT * FROM inventory WHERE store_id=? AND variant_id=? FOR UPDATE',[$old['store_id'],$line['variant_id']])->fetch()?:null;
        $amount=$line['quantity_ordered']-$line['quantity_received'];
        if ($amount<=0) problem('This line has already been received.');
        stock(['store_id'=>$old['store_id'],'variant_id'=>$line['variant_id'],'quantity'=>($row['quantity']??0)+$amount],$row,$id);
        writeRow('purchase_order_items',['quantity_received'=>$line['quantity_ordered']],$line['id']);
    }
    writeRow('purchase_orders',['status'=>'received','received_at'=>date('Y-m-d H:i:s')],$id);
}
try {
    $user=$_SESSION['user_id']??null;
    if (!$user || !sqlRun("SELECT u.id FROM users u JOIN roles r ON r.id=u.role_id WHERE u.id=? AND u.status='active' AND r.code='admin'",[$user])->fetchColumn()) {
        problem('Administrator access required.',403);
    }
    $_SESSION['admin_token']??=bin2hex(random_bytes(32));
    $name=$_GET['section']??'dashboard';
    $method=$_SERVER['REQUEST_METHOD'];
    if ($name==='dashboard' && $method==='GET') {
        $counts=[];
        foreach (['orders'=>"orders WHERE status IN ('confirmed','processing','ready','shipped')",
          'appointments'=>"appointments WHERE status='requested'",'inventory'=>'inventory WHERE quantity-reserved_quantity<=reorder_level',
          'messages'=>"contact_messages WHERE status='new'",'reviews'=>'reviews WHERE approved=0','products'=>"products WHERE status='active'"] as $key=>$from) {
            $counts[$key]=sqlRun("SELECT COUNT(*) FROM $from")->fetchColumn();
        }
        reply(['counts'=>$counts,'rows'=>sqlRun('SELECT order_number,placed_at,status,grand_total FROM orders ORDER BY placed_at DESC LIMIT 6')->fetchAll()]);
    }
    if (in_array($name,['suppliers','purchases'],true) && getenv('OPTICA_PURCHASING')!=='1') {
        problem('Purchasing is disabled for this shop.',404);
    }
    $resource=resources()[$name]??null;
    if (!$resource) problem('Unknown section.',404);
    [$table,$create,$schema]=$resource;
    $options=choices($schema);
    if ($method==='GET') {
        $query=$resource[3]??"SELECT id,".implode(',',array_keys($schema))." FROM $table";
        $rows=sqlRun($query)->fetchAll();
        if ($name==='orders') {
            $lines=[];
            foreach(sqlRun('SELECT order_id,sku,quantity,product_name FROM order_items') as $line) {
                $lines[$line['order_id']][]=$line['quantity'].' × '.$line['product_name'].' ('.$line['sku'].')';
            }
            foreach($rows as &$row) $row['items']=implode(', ',$lines[$row['id']]??[]);
            unset($row);
        }
        reply(['rows'=>$rows,'fields'=>$schema,'options'=>$options,'create'=>$create,'token'=>$_SESSION['admin_token']]);
    }
    if ($method!=='POST' || !hash_equals($_SESSION['admin_token'],$_SERVER['HTTP_X_CSRF_TOKEN']??'')) problem('Reload before saving.',403);
    $input=json_decode(file_get_contents('php://input'),true);
    if (!is_array($input)) problem('Expected form data.');
    $id=isset($input['id'])?(string)$input['id']:null;
    if (!$id && !$create) problem('Choose an existing record.');
    $data=validateFields($schema,$input,$options);
    $pdo->beginTransaction();
    $old=$id?sqlRun("SELECT * FROM $table WHERE id=? FOR UPDATE",[$id])->fetch():null;
    if ($id && !$old) problem('Record no longer exists.',404);
    if ($id && isset($old['status']) && ($input['_status']??null)!==$old['status']) problem('Status changed. Refresh and retry.',409);
    switch ($name) {
        case 'orders': saveOrder($id,$old,$data); break;
        case 'customers': case 'employees': savePerson($id,$data,$input); break;
        case 'purchases': purchase($id,$old,$data); break;
        case 'inventory':
            if ($old && ($input['_quantity']??null)!=(string)$old['quantity']) problem('Stock changed. Refresh and retry.',409);
            stock($data,$old); break;
        default:
            if ($name==='configuration' && ($data['close_hour']>23 || $data['open_hour']>=$data['close_hour'] || $data['max_days']>365)) {
                problem('Use opening hours from 0 to 23, closing after opening, and 1–365 booking days.');
            }
            if ($name==='appointments') {
                $allowed=['requested'=>['confirmed','cancelled'],'confirmed'=>['completed','cancelled','no_show']];
                if ($old['status']!==$data['status'] && !in_array($data['status'],$allowed[$old['status']]??[])) problem('Confirm before completing. Closed visits cannot be reopened.');
            }
            if ($name==='promotions' && ($data['starts_at']>=$data['ends_at'] || $data['discount_value']<=0 || ($data['discount_type']==='percent' && $data['discount_value']>100))) problem('Check date order and discount. Percentages must be above 0 and at most 100.');
            if ($name==='coupons' && $data['usage_limit']!==null && $data['usage_limit']<($old['usage_count']??0)) problem('Limit cannot be below current usage.');
            if (!$id && in_array($name,['promotions','coupons'])) $data['id']=newId();
            writeRow($table,$data,$id);
    }
    $pdo->commit();
    reply(['success'=>true]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    if ($e instanceof DomainException) reply(['message'=>$e->getMessage()],$e->getCode());
    if ($e->getCode()==='23000') reply(['message'=>'Check for duplicate names, codes, email addresses or store/SKU combinations.'],409);
    error_log($e->getMessage());
    reply(['message'=>'Unable to complete this request. Check the database migrations.'],500);
}
