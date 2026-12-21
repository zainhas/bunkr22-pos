<?php
declare(strict_types=1);

const DB_HOST = '127.0.0.1';
const DB_NAME = 'bunkr22_pos';
const DB_USER = 'root';
const DB_PASS = '';

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $pdo = new PDO('mysql:host='.DB_HOST.';dbname='.DB_NAME.';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

function json_response(bool $ok, $state = null, string $error = ''): never {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok'=>$ok,'state'=>$state,'data'=>$state,'error'=>$error], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

function default_state_from_db(PDO $pdo): array {
    $state = [
        'settings'=>[
            'restaurantName'=>'Bunkr22','address'=>'','phone'=>'','taxId'=>'','currencySymbol'=>'Rs.',
            'taxRate'=>0,'enableTax'=>false,'serviceChargeRate'=>0,'enableService'=>false,
            'enableTip'=>true,'defaultDiscountType'=>'percent','cashierName'=>'Front Counter',
            'receiptFooter'=>'Thank you for your order — come again!','printerWidth'=>'80mm',
            'lowStockGlobalDays'=>2,'costingMethod'=>'Weighted Average','orderPrefix'=>'ORD','orderCounter'=>1001
        ],
        'ingredients'=>[], 'menu'=>[], 'suppliers'=>[], 'platforms'=>[], 'orders'=>[],
        'purchases'=>[], 'expenses'=>[], 'waste'=>[], 'stockMovements'=>[]
    ];

    foreach ($pdo->query("SELECT setting_key, setting_value FROM settings") as $r) {
        $k=(string)$r['setting_key']; $v=$r['setting_value'];
        $map=['restaurant_name'=>'restaurantName','address'=>'address','phone'=>'phone','tax_id'=>'taxId','currency'=>'currencySymbol',
              'tax_rate'=>'taxRate','default_service_charge'=>'serviceChargeRate','cashier_name'=>'cashierName',
              'receipt_footer'=>'receiptFooter','thermal_width'=>'printerWidth','low_stock_threshold'=>'lowStockGlobalDays',
              'costing_method'=>'costingMethod','order_number_format'=>'orderPrefix'];
        if(isset($map[$k])) $state['settings'][$map[$k]]=$v;
    }
    $state['settings']['taxRate']=(float)$state['settings']['taxRate'];
    $state['settings']['serviceChargeRate']=(float)$state['settings']['serviceChargeRate'];
    $state['settings']['lowStockGlobalDays']=(int)$state['settings']['lowStockGlobalDays'];

    $sup = $pdo->query("SELECT * FROM suppliers ORDER BY supplier_name")->fetchAll();
    foreach($sup as $r) $state['suppliers'][]=['id'=>(string)$r['id'],'name'=>$r['supplier_name'],'contact'=>$r['contact_person']??'','phone'=>$r['phone']??'','email'=>$r['email']??'','address'=>$r['address']??'','itemsSupplied'=>'','paymentTerms'=>$r['payment_terms']??'','notes'=>$r['notes']??''];
    $plat=$pdo->query("SELECT * FROM platforms WHERE is_active=1 ORDER BY id")->fetchAll();
    foreach($plat as $r) $state['platforms'][]=['id'=>(string)$r['id'],'name'=>$r['name'],'commissionPercent'=>(float)$r['commission_percent'],'fixedCommission'=>(float)$r['fixed_commission'],'taxOnCommission'=>(float)$r['commission_tax_percent'],'notes'=>$r['settlement_notes']??''];

    $inv=$pdo->query("SELECT i.*, c.name category, s.supplier_name FROM inventory_items i LEFT JOIN categories c ON c.id=i.category_id LEFT JOIN suppliers s ON s.id=i.supplier_id WHERE i.active=1 ORDER BY i.id")->fetchAll();
    foreach($inv as $r) $state['ingredients'][]=['id'=>(string)$r['id'],'name'=>$r['name'],'sku'=>$r['sku']??'','category'=>$r['category']??'','unit'=>$r['unit'],'currentStock'=>(float)$r['current_qty'],'minStock'=>(float)$r['minimum_stock'],'reorderLevel'=>(float)$r['reorder_level'],'avgCost'=>(float)$r['average_cost'],'lastCost'=>(float)$r['last_purchase_cost'],'supplier'=>$r['supplier_name']??'','expiryDate'=>$r['expiry_date']??'','batchNumber'=>$r['batch_number']??'','storageLocation'=>'Main Store','openingStock'=>(float)$r['opening_stock']];

    $menus=$pdo->query("SELECT m.*, c.name category FROM menu_items m LEFT JOIN categories c ON c.id=m.category_id ORDER BY m.id")->fetchAll();
    $recipeRows=$pdo->query("SELECT ri.menu_item_id, ri.inventory_item_id, ri.quantity, ri.unit FROM recipe_items ri ORDER BY ri.id")->fetchAll();
    $recipes=[]; foreach($recipeRows as $r) $recipes[(string)$r['menu_item_id']][]=['ingredientId'=>(string)$r['inventory_item_id'],'qty'=>(float)$r['quantity'],'unit'=>$r['unit']];
    foreach($menus as $r) $state['menu'][]=['id'=>(string)$r['id'],'name'=>$r['name'],'category'=>$r['category']??'Uncategorized','description'=>$r['description']??'','price'=>(float)$r['selling_price'],'available'=>(bool)$r['available'],'prepNotes'=>$r['preparation_notes']??'','recipe'=>$recipes[(string)$r['id']]??[]];

    $orders=$pdo->query("SELECT * FROM orders ORDER BY id DESC")->fetchAll();
    $orderItems=$pdo->query("SELECT * FROM order_items ORDER BY id")->fetchAll(); $oi=[]; foreach($orderItems as $r) $oi[(string)$r['order_id']][]=['menuItemId'=>(string)$r['menu_item_id'],'name'=>$r['item_name'],'price'=>(float)$r['unit_price'],'qty'=>(float)$r['quantity'],'notes'=>$r['customization_note']??''];
    foreach($orders as $r) $state['orders'][]=['id'=>(string)$r['id'],'orderNumber'=>$r['order_number'],'date'=>substr($r['order_date'],0,10),'time'=>substr($r['order_date'],11,5),'channel'=>$r['channel'],'customerName'=>$r['customer_name']??'','customerPhone'=>$r['customer_phone']??'','address'=>$r['delivery_address']??'','notes'=>$r['order_notes']??'','paymentMethod'=>$r['payment_method'],'items'=>$oi[(string)$r['id']]??[],'discountType'=>$r['discount_type'],'discountValue'=>(float)$r['discount_value'],'subtotal'=>(float)$r['subtotal'],'discountAmount'=>(float)$r['discount_amount'],'commission'=>(float)$r['commission_amount'],'taxAmount'=>(float)$r['tax_amount'],'serviceAmount'=>(float)$r['service_charge'],'deliveryCharge'=>(float)$r['delivery_charge'],'tip'=>(float)$r['tip_amount'],'total'=>(float)$r['grand_total'],'status'=>$r['status'],'inventoryDeducted'=>(bool)$r['inventory_deducted'],'cogs'=>(float)$r['cogs_amount'],'cashReceived'=>(float)$r['cash_received']];

    $pur=$pdo->query("SELECT * FROM purchases ORDER BY id DESC")->fetchAll(); foreach($pur as $r) $state['purchases'][]=['id'=>(string)$r['id'],'date'=>substr($r['purchase_date'],0,10),'invoiceNumber'=>$r['invoice_number']??'','supplierId'=>(string)($r['supplier_id']??''),'ingredientId'=>(string)$r['inventory_item_id'],'qty'=>(float)$r['quantity'],'unit'=>$r['unit'],'unitPrice'=>(float)$r['unit_price'],'total'=>(float)$r['total_price'],'expiryDate'=>$r['expiry_date']??'','batchNumber'=>$r['batch_number']??'','paymentStatus'=>$r['payment_status'],'notes'=>$r['notes']??''];
    $exp=$pdo->query("SELECT * FROM expenses ORDER BY id DESC")->fetchAll(); foreach($exp as $r) $state['expenses'][]=['id'=>(string)$r['id'],'date'=>substr($r['expense_date'],0,10),'category'=>'','description'=>$r['description']??'','amount'=>(float)$r['amount'],'paymentMethod'=>$r['payment_method']??'','vendor'=>$r['vendor']??'','notes'=>$r['notes']??'','receiptRef'=>$r['receipt_ref']??'','recurring'=>(bool)$r['recurring']];
    $w=$pdo->query("SELECT * FROM waste_entries ORDER BY id DESC")->fetchAll(); foreach($w as $r) $state['waste'][]=['id'=>(string)$r['id'],'date'=>substr($r['waste_date'],0,10),'ingredientId'=>(string)$r['inventory_item_id'],'qty'=>(float)$r['quantity'],'unit'=>$r['unit'],'reason'=>$r['reason'],'cost'=>(float)$r['cost'],'notes'=>$r['notes']??''];
    $mv=$pdo->query("SELECT * FROM stock_movements ORDER BY id DESC")->fetchAll(); foreach($mv as $r) $state['stockMovements'][]=['id'=>(string)$r['id'],'date'=>substr($r['movement_date'],0,10),'time'=>substr($r['movement_date'],11,5),'ingredientId'=>(string)$r['inventory_item_id'],'type'=>$r['movement_type'],'qtyChange'=>(float)$r['quantity'],'refId'=>$r['reference_id']??'','note'=>$r['notes']??''];
    return $state;
}

$action=$_GET['action']??'';
if($action!==''){
    try{
        $pdo=db();
        $pdo->query("SELECT 1 FROM app_state LIMIT 1");
        if($action==='health') json_response(true,['php'=>PHP_VERSION,'database'=>DB_NAME,'connected'=>true]);
        if($action==='state'){
            $r=$pdo->query("SELECT state_json FROM app_state WHERE state_key='main' LIMIT 1")->fetch();
            if($r){$state=json_decode($r['state_json'],true); if(!is_array($state)) throw new RuntimeException('Invalid saved state.'); json_response(true,$state);}
            $state=default_state_from_db($pdo);
            $j=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $st=$pdo->prepare("INSERT INTO app_state(state_key,state_json) VALUES('main',?) ON DUPLICATE KEY UPDATE state_json=VALUES(state_json)"); $st->execute([$j]);
            json_response(true,$state);
        }
        if($action==='save_state'){
            if($_SERVER['REQUEST_METHOD']!=='POST') throw new RuntimeException('POST required.');
            $body=json_decode(file_get_contents('php://input')?:'{}',true); $state=$body['state']??null;
            if(!is_array($state)) throw new RuntimeException('Missing state.');
            $j=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $st=$pdo->prepare("INSERT INTO app_state(state_key,state_json) VALUES('main',?) ON DUPLICATE KEY UPDATE state_json=VALUES(state_json)"); $st->execute([$j]);
            json_response(true,$state);
        }
        if($action==='reset_state'){
            $pdo->exec("DELETE FROM app_state WHERE state_key='main'"); json_response(true,null);
        }
        throw new RuntimeException('Unknown API action.');
    }catch(Throwable $e){ http_response_code(500); json_response(false,null,$e->getMessage()); }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Bunkr22 — Cloud Kitchen Operations</title>
<style>
:root{
  --bg:#14120f;
  --surface:#1c1914;
  --surface-2:#252017;
  --surface-3:#2e281d;
  --border:#3a3226;
  --border-soft:#2a2519;
  --text:#eee7d8;
  --text-dim:#a99d84;
  --text-faint:#7a7160;
  --ember:#e2662c;
  --ember-dim:#a94f26;
  --ember-glow:rgba(226,102,44,.18);
  --ok:#7fae5f;
  --ok-glow:rgba(127,174,95,.14);
  --warn:#d9a537;
  --warn-glow:rgba(217,165,55,.14);
  --bad:#c1503f;
  --bad-glow:rgba(193,80,63,.15);
  --serif:Georgia,'Iowan Old Style','Palatino Linotype',Palatino,ui-serif,serif;
  --sans:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;
  --mono:ui-monospace,'SF Mono',Consolas,'Liberation Mono',Menlo,monospace;
}
*{box-sizing:border-box;}
html,body{margin:0;padding:0;}
body{
  background:var(--bg);
  color:var(--text);
  font-family:var(--sans);
  font-size:14px;
  line-height:1.5;
  -webkit-font-smoothing:antialiased;
}
::selection{background:var(--ember-glow);color:var(--text);}
::-webkit-scrollbar{width:10px;height:10px;}
::-webkit-scrollbar-track{background:var(--surface);}
::-webkit-scrollbar-thumb{background:var(--surface-3);border-radius:6px;}
a{color:inherit;}
button{font-family:inherit;cursor:pointer;}
input,select,textarea{font-family:inherit;}

/* ---------- App shell ---------- */
#app{display:flex;min-height:100vh;}

.sidebar{
  width:220px;flex:0 0 220px;
  background:var(--surface);
  border-right:1px solid var(--border-soft);
  display:flex;flex-direction:column;
  position:sticky;top:0;height:100vh;overflow-y:auto;
}
.brand{
  padding:22px 20px 16px 20px;
  border-bottom:1px solid var(--border-soft);
}
.brand-mark{
  font-family:var(--serif);
  font-size:22px;letter-spacing:.2px;
  color:var(--text);
  display:flex;align-items:baseline;gap:8px;
}
.brand-mark .dot{color:var(--ember);font-size:22px;line-height:0;}
.brand-sub{font-size:11px;color:var(--text-faint);margin-top:3px;letter-spacing:.3px;}

.nav{padding:14px 10px;display:flex;flex-direction:column;gap:2px;flex:1;}
.nav-group-label{font-size:10.5px;color:var(--text-faint);padding:14px 10px 4px 10px;letter-spacing:.4px;}
.nav-item{
  display:flex;align-items:center;gap:10px;
  padding:9px 12px;border-radius:7px;
  color:var(--text-dim);text-decoration:none;
  font-size:13.5px;border:1px solid transparent;
  background:transparent;text-align:left;width:100%;
}
.nav-item svg{width:15px;height:15px;flex:0 0 15px;opacity:.85;}
.nav-item:hover{background:var(--surface-2);color:var(--text);}
.nav-item.active{background:var(--ember-glow);color:var(--ember);border-color:rgba(226,102,44,.25);}
.nav-item.active svg{opacity:1;}
.nav-badge{margin-left:auto;font-size:10.5px;background:var(--bad);color:#fff;border-radius:10px;padding:1px 6px;min-width:16px;text-align:center;}
.nav-badge.warn{background:var(--warn);color:#241d0a;}

.side-foot{padding:14px 18px;border-top:1px solid var(--border-soft);font-size:11px;color:var(--text-faint);}

.main{flex:1;min-width:0;display:flex;flex-direction:column;}
.topbar{
  display:flex;align-items:center;justify-content:space-between;
  padding:16px 26px;border-bottom:1px solid var(--border-soft);
  background:linear-gradient(180deg,var(--bg),rgba(20,18,15,.6));
  position:sticky;top:0;z-index:5;backdrop-filter:blur(6px);
}
.topbar-title{font-family:var(--serif);font-size:21px;}
.topbar-sub{font-size:12px;color:var(--text-faint);margin-top:2px;}
.topbar-right{display:flex;align-items:center;gap:14px;}
.clock{font-family:var(--mono);font-size:12.5px;color:var(--text-dim);text-align:right;}
.clock b{color:var(--text);}

.content{padding:24px 26px 60px 26px;flex:1;}

/* ---------- generic building blocks ---------- */
.grid{display:grid;gap:14px;}
.g4{grid-template-columns:repeat(4,1fr);}
.g3{grid-template-columns:repeat(3,1fr);}
.g2{grid-template-columns:repeat(2,1fr);}
@media(max-width:1200px){.g4{grid-template-columns:repeat(2,1fr);}.g3{grid-template-columns:repeat(2,1fr);}}
@media(max-width:760px){.g4,.g3,.g2{grid-template-columns:1fr;}}

.card{
  background:var(--surface);border:1px solid var(--border-soft);
  border-radius:10px;padding:16px 18px;
}
.stat-card{
  background:var(--surface);border:1px solid var(--border-soft);
  border-radius:10px;padding:15px 17px;position:relative;overflow:hidden;
}
.stat-card .label{font-size:11.5px;color:var(--text-faint);letter-spacing:.2px;}
.stat-card .value{font-family:var(--serif);font-size:26px;margin-top:6px;color:var(--text);}
.stat-card .value.small{font-size:20px;}
.stat-card .sub{font-size:11px;color:var(--text-dim);margin-top:4px;}
.stat-card.accent{border-color:rgba(226,102,44,.35);}
.stat-card.accent .value{color:var(--ember);}
.stat-card.bad .value{color:var(--bad);}
.stat-card.ok .value{color:var(--ok);}
.stat-card.warn .value{color:var(--warn);}

.section-title{font-family:var(--serif);font-size:18px;margin:26px 0 12px 0;display:flex;align-items:center;justify-content:space-between;}
.section-title .hint{font-size:11.5px;color:var(--text-faint);font-family:var(--sans);}

.panel{background:var(--surface);border:1px solid var(--border-soft);border-radius:10px;overflow:hidden;}
.panel-head{padding:14px 18px;border-bottom:1px solid var(--border-soft);display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;}
.panel-head h3{font-family:var(--serif);font-size:16px;margin:0;font-weight:400;}
.panel-body{padding:16px 18px;}

table{width:100%;border-collapse:collapse;font-size:13px;}
thead th{
  text-align:left;font-size:11px;color:var(--text-faint);
  font-weight:500;letter-spacing:.2px;padding:8px 10px;
  border-bottom:1px solid var(--border-soft);white-space:nowrap;
}
tbody td{padding:9px 10px;border-bottom:1px solid var(--border-soft);vertical-align:middle;}
tbody tr:last-child td{border-bottom:none;}
tbody tr:hover{background:var(--surface-2);}
.num{font-family:var(--mono);text-align:right;font-variant-numeric:tabular-nums;}
.tbl-wrap{overflow-x:auto;}

.btn{
  display:inline-flex;align-items:center;gap:6px;
  background:var(--surface-3);color:var(--text);
  border:1px solid var(--border);border-radius:7px;
  padding:8px 13px;font-size:12.5px;white-space:nowrap;
}
.btn:hover{background:#382f22;}
.btn.primary{background:var(--ember);border-color:var(--ember);color:#1c0f06;font-weight:600;}
.btn.primary:hover{background:#f0763a;}
.btn.ghost{background:transparent;border-color:var(--border);}
.btn.danger{border-color:rgba(193,80,63,.5);color:var(--bad);background:transparent;}
.btn.danger:hover{background:var(--bad-glow);}
.btn.sm{padding:5px 9px;font-size:11.5px;border-radius:6px;}
.btn:disabled{opacity:.4;cursor:not-allowed;}
.btn-row{display:flex;gap:8px;flex-wrap:wrap;}

.badge{display:inline-flex;align-items:center;gap:4px;padding:2px 9px;border-radius:20px;font-size:11px;border:1px solid transparent;white-space:nowrap;}
.badge.new{background:rgba(160,160,160,.15);color:#cfc9bb;border-color:rgba(160,160,160,.3);}
.badge.accepted{background:var(--ember-glow);color:var(--ember);border-color:rgba(226,102,44,.3);}
.badge.preparing{background:var(--warn-glow);color:var(--warn);border-color:rgba(217,165,55,.3);}
.badge.ready{background:rgba(90,140,200,.15);color:#7fb3e0;border-color:rgba(90,140,200,.3);}
.badge.outfordelivery{background:rgba(150,110,210,.15);color:#b79bea;border-color:rgba(150,110,210,.3);}
.badge.completed{background:var(--ok-glow);color:var(--ok);border-color:rgba(127,174,95,.3);}
.badge.cancelled{background:var(--bad-glow);color:var(--bad);border-color:rgba(193,80,63,.3);}
.badge.low{background:var(--warn-glow);color:var(--warn);border-color:rgba(217,165,55,.3);}
.badge.out{background:var(--bad-glow);color:var(--bad);border-color:rgba(193,80,63,.3);}
.badge.ok2{background:var(--ok-glow);color:var(--ok);border-color:rgba(127,174,95,.3);}

.pill-input{display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
input[type=text],input[type=number],input[type=date],input[type=time],input[type=tel],input[type=email],input[type=password],select,textarea{
  background:var(--surface-2);border:1px solid var(--border);color:var(--text);
  padding:8px 10px;border-radius:7px;font-size:13px;width:100%;
}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--ember-dim);box-shadow:0 0 0 3px var(--ember-glow);}
label{font-size:11.5px;color:var(--text-dim);display:block;margin-bottom:4px;letter-spacing:.1px;}
.field{margin-bottom:12px;}
.field-row{display:flex;gap:10px;}
.field-row>.field{flex:1;}
.checkbox-row{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--text-dim);}
.checkbox-row input{width:auto;}

.empty{padding:34px 20px;text-align:center;color:var(--text-faint);font-size:13px;}
.empty .big{font-family:var(--serif);font-size:16px;color:var(--text-dim);margin-bottom:6px;}

.tabs{display:flex;gap:4px;border-bottom:1px solid var(--border-soft);margin-bottom:16px;flex-wrap:wrap;}
.tab{padding:9px 14px;font-size:12.5px;color:var(--text-dim);border-bottom:2px solid transparent;background:transparent;}
.tab.active{color:var(--ember);border-color:var(--ember);}

/* modal */
.modal-backdrop{position:fixed;inset:0;background:rgba(10,9,7,.65);display:flex;align-items:flex-start;justify-content:center;z-index:100;padding:40px 16px;overflow-y:auto;}
.modal{background:var(--surface);border:1px solid var(--border);border-radius:12px;width:100%;max-width:640px;box-shadow:0 20px 60px rgba(0,0,0,.5);}
.modal.wide{max-width:920px;}
.modal-head{padding:16px 20px;border-bottom:1px solid var(--border-soft);display:flex;align-items:center;justify-content:space-between;}
.modal-head h3{font-family:var(--serif);font-weight:400;font-size:17px;margin:0;}
.modal-body{padding:18px 20px;max-height:70vh;overflow-y:auto;}
.modal-foot{padding:14px 20px;border-top:1px solid var(--border-soft);display:flex;justify-content:flex-end;gap:8px;}
.modal-close{background:none;border:none;color:var(--text-faint);font-size:18px;padding:2px 6px;}

.toast-wrap{position:fixed;bottom:20px;right:20px;z-index:200;display:flex;flex-direction:column;gap:8px;}
.toast{background:var(--surface-3);border:1px solid var(--border);border-left:3px solid var(--ember);padding:10px 16px;border-radius:8px;font-size:12.5px;box-shadow:0 8px 24px rgba(0,0,0,.4);animation:toastin .18s ease-out;}
@keyframes toastin{from{opacity:0;transform:translateY(6px);}to{opacity:1;transform:translateY(0);}}

/* ---------- POS ---------- */
.pos-wrap{display:grid;grid-template-columns:1.5fr 1fr;gap:18px;align-items:flex-start;}
@media(max-width:1050px){.pos-wrap{grid-template-columns:1fr;}}
.menu-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:10px;}
.menu-tile{
  background:var(--surface);border:1px solid var(--border-soft);border-radius:10px;
  padding:12px 12px 10px 12px;text-align:left;display:flex;flex-direction:column;gap:6px;min-height:88px;
}
.menu-tile:hover{border-color:var(--ember-dim);}
.menu-tile .mt-name{font-size:13px;color:var(--text);font-weight:500;line-height:1.3;}
.menu-tile .mt-cat{font-size:10.5px;color:var(--text-faint);}
.menu-tile .mt-price{font-family:var(--mono);font-size:13.5px;color:var(--ember);margin-top:auto;}
.menu-tile.unavailable{opacity:.4;}
.cat-filter{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;}
.cat-chip{padding:6px 12px;border-radius:20px;font-size:12px;border:1px solid var(--border);color:var(--text-dim);background:var(--surface);}
.cat-chip.active{background:var(--ember-glow);border-color:var(--ember-dim);color:var(--ember);}

.ticket{background:var(--surface);border:1px solid var(--border-soft);border-radius:10px;position:sticky;top:76px;}
.ticket-head{padding:14px 16px;border-bottom:1px dashed var(--border);}
.ticket-lines{max-height:320px;overflow-y:auto;padding:8px 16px;}
.ticket-line{display:flex;gap:8px;padding:9px 0;border-bottom:1px solid var(--border-soft);align-items:flex-start;}
.ticket-line:last-child{border-bottom:none;}
.tl-name{flex:1;font-size:12.5px;}
.tl-name .notes{display:block;font-size:11px;color:var(--text-faint);margin-top:2px;}
.qty-ctrl{display:flex;align-items:center;gap:6px;}
.qty-ctrl button{width:20px;height:20px;border-radius:5px;background:var(--surface-3);border:1px solid var(--border);color:var(--text);font-size:12px;line-height:1;padding:0;}
.qty-ctrl span{font-family:var(--mono);font-size:12.5px;width:16px;text-align:center;}
.tl-price{font-family:var(--mono);font-size:12.5px;width:60px;text-align:right;}
.tl-remove{color:var(--bad);font-size:15px;background:none;border:none;padding:0 2px;}
.ticket-totals{padding:12px 16px;border-top:1px dashed var(--border);font-size:12.5px;}
.tot-row{display:flex;justify-content:space-between;padding:3px 0;color:var(--text-dim);}
.tot-row.grand{color:var(--text);font-size:15px;font-family:var(--serif);border-top:1px solid var(--border-soft);margin-top:6px;padding-top:9px;}
.tot-row .num{font-family:var(--mono);}
.ticket-actions{padding:12px 16px 16px 16px;display:flex;flex-direction:column;gap:8px;}

/* ---------- Print ---------- */
#print-area{display:none;}
@media print{
  body.printing > *:not(#print-area){display:none !important;}
  body.printing{background:#fff;color:#000;}
  #print-area{display:block !important;background:#fff;color:#000;padding:0;font-family:var(--mono);}
  .print-doc{width:100%;max-width:340px;margin:0 auto;padding:10px;color:#000;}
  .print-doc h1,.print-doc h2,.print-doc h3{color:#000;}
  .print-doc hr{border:none;border-top:1px dashed #000;margin:8px 0;}
  .print-doc table{width:100%;border-collapse:collapse;font-size:11px;}
  .print-doc td,.print-doc th{padding:2px 0;border:none;}
}
.print-doc{font-family:var(--mono);}
.print-doc .center{text-align:center;}
.print-doc .right{text-align:right;}
.print-doc .bold{font-weight:700;}
.print-doc hr{border:none;border-top:1px dashed var(--border);margin:8px 0;}

.foot-note{font-size:11px;color:var(--text-faint);margin-top:8px;}
.mono{font-family:var(--mono);}
.dim{color:var(--text-dim);}
.faint{color:var(--text-faint);}
.right{text-align:right;}
.center{text-align:center;}
.recipe-row{display:grid;grid-template-columns:2fr 1fr 1fr auto;gap:8px;align-items:center;margin-bottom:8px;}
.small-btn-add{font-size:12px;color:var(--ember);background:none;border:1px dashed var(--ember-dim);border-radius:7px;padding:7px 10px;width:100%;text-align:center;}
</style>
</head>
<body>
<div id="app"></div>
<div id="print-area"></div>
<div class="toast-wrap" id="toastWrap"></div>

<script>
/* ====================================================================
   BUNKER 22 — Cloud Kitchen Management System
   Single-file app. State persisted in MySQL through index.php.
==================================================================== */

/* ---------------- constants ---------------- */
const CHANNELS = ["Direct","Phone","WhatsApp","Foodpanda"];
const PAYMENT_METHODS = ["Cash","Card","Bank Transfer","JazzCash/Easypaisa","Foodpanda/Platform","Other"];
const ORDER_STATUSES = ["New","Accepted","Preparing","Ready","Out for delivery","Completed","Cancelled"];
const UNITS = ["g","kg","ml","l","pcs","pack","bottle","dozen"];
const UNIT_FAMILY = {g:"mass",kg:"mass",ml:"vol",l:"vol",pcs:"count",dozen:"count",pack:"count",bottle:"count"};
const UNIT_TO_BASE = {g:1,kg:1000,ml:1,l:1000,pcs:1,dozen:12,pack:1,bottle:1};
const EXPENSE_CATEGORIES = ["Rent","Electricity","Gas","Internet","Salaries","Packaging","Delivery","Cleaning Supplies","Marketing","Advertising","Repairs","Maintenance","Equipment","Miscellaneous","Other"];
const WASTE_REASONS = ["Burnt/Spoiled during prep","Expired","Damaged","Overproduction","Spillage","Other"];
const MOVEMENT_TYPES = ["Purchase","Sale/Recipe Deduction","Order Cancellation Restock","Waste","Damage","Manual Adjustment","Stock Transfer","Opening Stock"];

/* ---------------- state ---------------- */
let state = null;
let saveTimer = null;
const view = { nav:"dashboard", posCart:[], posOrder:{}, plRange:"today", plCustom:{from:null,to:null}, ordersFilter:{}, invSort:"name", modal:null };

function uid(prefix){ return prefix+"_"+Date.now().toString(36)+Math.random().toString(36).slice(2,7); }
function todayISO(){ return new Date().toISOString().slice(0,10); }
function nowTimeStr(){ return new Date().toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'}); }
function fmtDate(d){ if(!d) return "—"; const dt=new Date(d+"T00:00:00"); return dt.toLocaleDateString(undefined,{day:'2-digit',month:'short',year:'numeric'}); }
function fmtMoney(n){
  n = Number(n)||0;
  const cur = (state && state.settings.currencySymbol) || "Rs.";
  const sign = n<0 ? "-" : "";
  return sign+cur+" "+Math.abs(n).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2});
}
function fmtNum(n,d){ n=Number(n)||0; return n.toLocaleString(undefined,{minimumFractionDigits:d==null?0:d,maximumFractionDigits:d==null?2:d}); }
function esc(s){ return (s==null?"":String(s)).replace(/[&<>"']/g,c=>({"&":"&amp;","<":"&lt;",">":"&gt;",'"':"&quot;","'":"&#39;"}[c])); }
function toast(msg){
  const wrap = document.getElementById('toastWrap');
  const el = document.createElement('div'); el.className='toast'; el.textContent=msg;
  wrap.appendChild(el);
  setTimeout(()=>{ el.style.transition='opacity .3s'; el.style.opacity='0'; setTimeout(()=>el.remove(),300); }, 2600);
}

/* ---------------- unit conversion ---------------- */
function convert(qty, fromUnit, toUnit){
  if(fromUnit===toUnit) return qty;
  if(UNIT_FAMILY[fromUnit]!==UNIT_FAMILY[toUnit]) return qty; // incompatible families: assume 1:1 (can't auto-convert e.g. pack sizes)
  return qty * UNIT_TO_BASE[fromUnit] / UNIT_TO_BASE[toUnit];
}

/* ---------------- server API (MySQL via index.php) ---------------- */
async function api(action, payload){
  try{
    const isGet = action === 'state' || action === 'health';
    const res = await fetch('index.php?action='+encodeURIComponent(action), {
      method:isGet?'GET':'POST',
      headers:{'Content-Type':'application/json'},
      body:isGet?undefined:JSON.stringify(payload||{})
    });
    const json = await res.json();
    if(!res.ok || json.error) throw new Error(json.error || 'Server request failed');
    if(json.state !== undefined) state=json.state;
    return json;
  }catch(e){ console.error(e); toast('⚠ '+e.message); return null; }
}
let serverSaveTimer=null;
function scheduleSave(){ clearTimeout(serverSaveTimer); serverSaveTimer=setTimeout(()=>persist(true),300); }
async function persist(showError=true){
  if(!state) return null;
  const result=await api('save_state',{state});
  if(!result && showError) toast('⚠ Could not save POS data');
  return result;
}
function mutate(fn){ fn(); scheduleSave(); render(); }
function migrateState(){
  if(!state) return;
  state.ingredients ||= []; state.menu ||= []; state.suppliers ||= []; state.platforms ||= [];
  state.orders ||= []; state.purchases ||= []; state.expenses ||= []; state.waste ||= []; state.stockMovements ||= [];
  state.settings ||= {};
  const s=state.settings;
  s.restaurantName ||= 'Bunkr22'; s.currencySymbol ||= 'Rs.'; s.orderPrefix ||= 'ORD';
  if(!Number.isFinite(Number(s.orderCounter))) s.orderCounter=1001;
}
async function loadState(){
  const result=await api('state');
  if(result && result.state){ state=result.state; migrateState(); return true; }
  return false;
}

async function refreshData(){
  const ok=await loadState();
  if(ok){
    view.posCart=[];
    view.posOrder={};
    render();
    toast("Data refreshed");
  }
}

async function startFresh(){
  if(!state) return;
  const confirmed=confirm("Start fresh? This will clear ALL orders, purchases, expenses, waste and stock movements, and reset all inventory quantities to 0. Your menu, recipes, suppliers and settings will be kept. This cannot be undone unless you have a backup.");
  if(!confirmed) return;
  state.orders=[];
  state.purchases=[];
  state.expenses=[];
  state.waste=[];
  state.stockMovements=[];
  state.ingredients.forEach(i=>{ i.currentStock=0; i.openingStock=0; });
  state.settings.orderCounter=1001;
  view.posCart=[];
  view.posOrder={};
  view.ordersFilter={};
  view.plRange="today";
  view.plCustom={from:null,to:null};
  view.invSort="name";
  await persist(false);
  render();
  toast("Bunkr22 is ready for a fresh start");
}

function resetCurrentPage(){
  if(view.nav==="pos"){
    view.posCart=[];
    view.posOrder={};
    view.posCatFilter="All";
  }else if(view.nav==="orders"){
    view.ordersFilter={};
  }else if(view.nav==="pl"){
    view.plRange="today";
    view.plCustom={from:null,to:null};
  }else if(view.nav==="reports"){
    view.reportRange="today";
  }else if(view.nav==="inventory"){
    view.invSort="name";
  }
  render();
  toast("Page reset");
}

/* ---------------- computed helpers ---------------- */
function getIngredient(id){ return state.ingredients.find(i=>i.id===id); }
function getMenuItem(id){ return state.menu.find(m=>m.id===id); }
function getPlatform(channel){ return state.platforms.find(p=>p.name===channel) || {commissionPercent:0,fixedCommission:0,taxOnCommission:0}; }

function menuItemFoodCost(item){
  let cost=0;
  (item.recipe||[]).forEach(line=>{
    const ing = getIngredient(line.ingredientId);
    if(!ing) return;
    const convQty = convert(line.qty, line.unit, ing.unit);
    cost += convQty * (ing.avgCost||0);
  });
  return cost;
}
function stockStatus(ing){
  if(ing.currentStock<=0) return "out";
  if(ing.currentStock<=ing.minStock) return "low";
  return "ok";
}
function expiringSoon(ing){
  if(!ing.expiryDate) return false;
  const days=(new Date(ing.expiryDate)-new Date(todayISO()))/86400000;
  return days<=2 && days>=0;
}
function logMovement(ingredientId, type, qtyChange, refId, note){
  state.stockMovements.unshift({id:uid('mv'), date:todayISO(), time:nowTimeStr(), ingredientId, type, qtyChange, refId:refId||"", note:note||""});
}
function nextOrderNumber(){
  const n = state.settings.orderPrefix + "-" + state.settings.orderCounter;
  state.settings.orderCounter++;
  return n;
}

/* deduct/restore inventory for an order */
function deductInventoryForOrder(order){
  order.items.forEach(oi=>{
    const menuItem = getMenuItem(oi.menuItemId);
    if(!menuItem) return;
    (menuItem.recipe||[]).forEach(line=>{
      const ing = getIngredient(line.ingredientId);
      if(!ing) return;
      const need = convert(line.qty*oi.qty, line.unit, ing.unit);
      ing.currentStock -= need;
      logMovement(ing.id, "Sale/Recipe Deduction", -need, order.orderNumber, menuItem.name+" x"+oi.qty);
    });
  });
  order.inventoryDeducted = true;
  order.cogs = computeOrderCOGS(order);
}
function restoreInventoryForOrder(order){
  order.items.forEach(oi=>{
    const menuItem = getMenuItem(oi.menuItemId);
    if(!menuItem) return;
    (menuItem.recipe||[]).forEach(line=>{
      const ing = getIngredient(line.ingredientId);
      if(!ing) return;
      const back = convert(line.qty*oi.qty, line.unit, ing.unit);
      ing.currentStock += back;
      logMovement(ing.id, "Order Cancellation Restock", back, order.orderNumber, menuItem.name+" x"+oi.qty);
    });
  });
  order.inventoryDeducted = false;
}
function computeOrderCOGS(order){
  let cogs=0;
  order.items.forEach(oi=>{
    const menuItem = getMenuItem(oi.menuItemId);
    if(!menuItem) return;
    cogs += menuItemFoodCost(menuItem)*oi.qty;
  });
  return cogs;
}

/* order financial calc (live, for POS ticket before saving) */
function calcOrderTotals(cart, opts){
  const subtotal = cart.reduce((s,l)=>s+l.price*l.qty,0);
  let discountAmount=0;
  if(opts.discountType==="percent") discountAmount = subtotal*(opts.discountValue||0)/100;
  else discountAmount = Number(opts.discountValue||0);
  discountAmount = Math.min(discountAmount, subtotal);
  const netSale = subtotal - discountAmount;
  const plat = getPlatform(opts.channel);
  let commission = netSale*(plat.commissionPercent||0)/100 + (plat.fixedCommission||0);
  if(plat.taxOnCommission) commission += commission*(plat.taxOnCommission/100);
  const taxAmount = opts.enableTax ? netSale*(opts.taxRate||0)/100 : 0;
  const serviceAmount = opts.enableService ? netSale*(opts.serviceRate||0)/100 : 0;
  const deliveryCharge = Number(opts.deliveryCharge||0);
  const tip = Number(opts.tip||0);
  const total = netSale + taxAmount + serviceAmount + deliveryCharge + tip;
  return {subtotal, discountAmount, netSale, commission, taxAmount, serviceAmount, deliveryCharge, tip, total};
}

/* ---------------- date range helpers ---------------- */
function inRange(dateStr, range, custom){
  const d = new Date(dateStr+"T00:00:00");
  const today = new Date(todayISO()+"T00:00:00");
  if(range==="today") return dateStr===todayISO();
  if(range==="yesterday"){ const y=new Date(today); y.setDate(y.getDate()-1); return dateStr===y.toISOString().slice(0,10); }
  if(range==="week"){ const w=new Date(today); w.setDate(w.getDate()-7); return d>=w && d<=today; }
  if(range==="month"){ const m=new Date(today); m.setMonth(m.getMonth()-1); return d>=m && d<=today; }
  if(range==="custom"){ if(!custom.from||!custom.to) return true; return dateStr>=custom.from && dateStr<=custom.to; }
  return true;
}

/* ==================================================================
   RENDER — root dispatcher
================================================================== */
function render(){
  const app = document.getElementById('app');
  app.innerHTML = `
    ${sidebarHTML()}
    <div class="main">
      ${topbarHTML()}
      <div class="content">${viewHTML()}</div>
    </div>
  `;
  bindGlobalEvents();
  if(view.modal) renderModal();
}

function svgIcon(name){
  const icons = {
    dashboard:'<path d="M3 3h8v8H3zM13 3h8v5h-8zM13 10h8v11h-8zM3 13h8v8H3z" fill="none" stroke="currentColor" stroke-width="1.6"/>',
    pos:'<rect x="3" y="4" width="18" height="13" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M8 20h8M12 17v3" stroke="currentColor" stroke-width="1.6"/>',
    kot:'<path d="M6 2h9l3 3v17H6z" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M9 9h6M9 12h6M9 15h4" stroke="currentColor" stroke-width="1.4"/>',
    menu:'<path d="M4 6h16M4 12h16M4 18h10" stroke="currentColor" stroke-width="1.6"/>',
    recipe:'<circle cx="12" cy="12" r="9" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M12 7v5l3 3" stroke="currentColor" stroke-width="1.6"/>',
    inventory:'<path d="M3 7l9-4 9 4-9 4-9-4z" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M3 7v10l9 4 9-4V7M12 11v10" stroke="currentColor" stroke-width="1.6"/>',
    purchase:'<circle cx="9" cy="20" r="1.4" fill="currentColor"/><circle cx="18" cy="20" r="1.4" fill="currentColor"/><path d="M2 3h3l2.5 12.5a2 2 0 0 0 2 1.5h8.6a2 2 0 0 0 2-1.6L22 8H6" fill="none" stroke="currentColor" stroke-width="1.6"/>',
    supplier:'<path d="M3 10l2-6h14l2 6M4 10h16v9H4z" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M9 14h6" stroke="currentColor" stroke-width="1.6"/>',
    expense:'<path d="M12 2v20M17 6.5c0-1.9-2.2-3-5-3s-5 1.4-5 3.3 2.2 2.8 5 3.2 5 1.3 5 3.2S14.8 16.5 12 16.5s-5-1-5-3" fill="none" stroke="currentColor" stroke-width="1.6"/>',
    pl:'<path d="M4 20V10M11 20V4M18 20v-7" stroke="currentColor" stroke-width="1.8"/>',
    reports:'<path d="M4 4h16v16H4z" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M8 16v-4M12 16V8M16 16v-6" stroke="currentColor" stroke-width="1.6"/>',
    orders:'<path d="M5 3h14v18l-7-4-7 4z" fill="none" stroke="currentColor" stroke-width="1.6"/>',
    waste:'<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13" fill="none" stroke="currentColor" stroke-width="1.6"/>',
    settings:'<circle cx="12" cy="12" r="3" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M19 12a7 7 0 0 0-.1-1.2l2-1.5-2-3.4-2.3.9a7 7 0 0 0-2-1.2L14 3h-4l-.4 2.5a7 7 0 0 0-2 1.2l-2.3-.9-2 3.4 2 1.5A7 7 0 0 0 5 12a7 7 0 0 0 .1 1.2l-2 1.6 2 3.4 2.3-1a7 7 0 0 0 2 1.2L10 21h4l.4-2.6a7 7 0 0 0 2-1.2l2.3 1 2-3.4-2-1.6c.1-.4.1-.8.1-1.2z" fill="none" stroke="currentColor" stroke-width="1.2"/>',
  };
  return icons[name]||"";
}

function sidebarHTML(){
  const lowCount = state.ingredients.filter(i=>stockStatus(i)==="low").length;
  const outCount = state.ingredients.filter(i=>stockStatus(i)==="out").length;
  const pendingCount = state.orders.filter(o=>!["Completed","Cancelled"].includes(o.status)).length;
  const items = [
    {k:"dashboard",label:"Dashboard",icon:"dashboard"},
    {k:"pos",label:"New Order / POS",icon:"pos"},
    {k:"orders",label:"Order History",icon:"orders",badge:pendingCount},
    {k:"menu",label:"Menu / Products",icon:"menu"},
    {k:"recipes",label:"Recipes & Food Cost",icon:"recipe"},
    {k:"inventory",label:"Inventory",icon:"inventory",badge:(outCount+lowCount)||0,badgeWarn:outCount===0},
    {k:"purchases",label:"Purchases",icon:"purchase"},
    {k:"suppliers",label:"Suppliers",icon:"supplier"},
    {k:"expenses",label:"Expenses",icon:"expense"},
    {k:"waste",label:"Waste Management",icon:"waste"},
    {k:"pl",label:"Profit & Loss",icon:"pl"},
    {k:"reports",label:"Sales Analytics",icon:"reports"},
    {k:"settings",label:"Settings",icon:"settings"},
  ];
  return `
  <div class="sidebar">
    <div class="brand">
      <div class="brand-mark">Bunker 22<span class="dot">•</span></div>
      <div class="brand-sub">Cloud Kitchen Operations</div>
    </div>
    <div class="nav">
      ${items.map(it=>`
        <button class="nav-item ${view.nav===it.k?'active':''}" data-nav="${it.k}">
          <svg viewBox="0 0 24 24">${svgIcon(it.icon)}</svg>
          <span>${it.label}</span>
          ${it.badge?`<span class="nav-badge ${it.badgeWarn?'warn':''}">${it.badge}</span>`:''}
        </button>
      `).join("")}
    </div>
    <div class="side-foot">${esc(state.settings.restaurantName)}<br>Local data · no cloud sync</div>
  </div>`;
}

function topbarHTML(){
  const titles = {
    dashboard:["Dashboard","Live snapshot of today's operation"],
    pos:["New Order","Build an order and send it to the kitchen"],
    orders:["Order History","Every order, searchable and reprintable"],
    menu:["Menu & Products","Items, pricing and availability"],
    recipes:["Recipes & Food Cost","What each dish costs to make"],
    inventory:["Inventory","Stock levels across all ingredients"],
    purchases:["Purchases","Stock-in and supplier spend"],
    suppliers:["Suppliers","Vendors and purchase history"],
    expenses:["Expenses","Operating costs outside COGS"],
    waste:["Waste Management","Ingredients lost, tracked separately from sales"],
    pl:["Profit & Loss","Revenue, cost and margin, by period"],
    reports:["Sales Analytics","Trends across channel, item and payment method"],
    settings:["Settings","Restaurant, tax and printing configuration"],
  };
  const t = titles[view.nav]||["",""];
  const now = new Date();
  return `
  <div class="topbar">
    <div><div class="topbar-title">${t[0]}</div><div class="topbar-sub">${t[1]}</div></div>
    <div class="topbar-right">
      <div class="clock"><b>${now.toLocaleDateString(undefined,{weekday:'short',day:'2-digit',month:'short'})}</b><br>${now.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'})}</div>
      <button class="btn ghost" id="refreshDataBtn" title="Reload saved data">↻ Refresh</button>
      <button class="btn danger" id="resetPageBtn" title="Clear this page's working inputs and filters">⟲ Reset</button>
      <button class="btn danger" id="startFreshBtn" title="Clear operational data and reset stock">Start Fresh</button>
      <button class="btn primary" data-nav="pos">+ New Order</button>
    </div>
  </div>`;
}

function viewHTML(){
  switch(view.nav){
    case "dashboard": return renderDashboard();
    case "pos": return renderPOS();
    case "orders": return renderOrders();
    case "menu": return renderMenu();
    case "recipes": return renderRecipes();
    case "inventory": return renderInventory();
    case "purchases": return renderPurchases();
    case "suppliers": return renderSuppliers();
    case "expenses": return renderExpenses();
    case "waste": return renderWaste();
    case "pl": return renderPL();
    case "reports": return renderReports();
    case "settings": return renderSettings();
    default: return "";
  }
}

/* ==================================================================
   DASHBOARD
================================================================== */
function renderDashboard(){
  const today = todayISO();
  const todaysOrders = state.orders.filter(o=>o.date===today && o.status!=="Cancelled");
  const totalSales = todaysOrders.reduce((s,o)=>s+o.total,0);
  const ordersCount = todaysOrders.length;
  const avgOrder = ordersCount? totalSales/ordersCount : 0;
  const totalDiscounts = todaysOrders.reduce((s,o)=>s+o.discountAmount,0);
  const totalCommission = todaysOrders.reduce((s,o)=>s+o.commission,0);
  const totalCOGS = todaysOrders.reduce((s,o)=>s+(o.cogs||0),0);
  const todaysExpenses = state.expenses.filter(e=>e.date===today).reduce((s,e)=>s+Number(e.amount),0);
  const grossProfit = totalSales - totalCOGS;
  const netProfit = grossProfit - totalCommission - todaysExpenses;
  const pendingOrders = state.orders.filter(o=>!["Completed","Cancelled"].includes(o.status));
  const lowStock = state.ingredients.filter(i=>stockStatus(i)==="low");
  const outStock = state.ingredients.filter(i=>stockStatus(i)==="out");
  const todaysPurchase = state.purchases.filter(p=>p.date===today).reduce((s,p)=>s+p.total,0);

  const byChannel = {}; CHANNELS.forEach(c=>byChannel[c]={sales:0,count:0});
  todaysOrders.forEach(o=>{ if(!byChannel[o.channel]) byChannel[o.channel]={sales:0,count:0}; byChannel[o.channel].sales+=o.total; byChannel[o.channel].count++; });
  const byPayment = {};
  todaysOrders.forEach(o=>{ byPayment[o.paymentMethod]=(byPayment[o.paymentMethod]||0)+o.total; });
  const itemSales = {};
  todaysOrders.forEach(o=>o.items.forEach(it=>{ itemSales[it.name]=(itemSales[it.name]||0)+it.qty; }));
  const bestSelling = Object.entries(itemSales).sort((a,b)=>b[1]-a[1]).slice(0,6);

  return `
  <div class="grid g4">
    <div class="stat-card accent"><div class="label">Today's Sales</div><div class="value">${fmtMoney(totalSales)}</div><div class="sub">${ordersCount} order${ordersCount===1?'':'s'}</div></div>
    <div class="stat-card"><div class="label">Average Order Value</div><div class="value">${fmtMoney(avgOrder)}</div><div class="sub">across today</div></div>
    <div class="stat-card"><div class="label">Discounts Given</div><div class="value small">${fmtMoney(totalDiscounts)}</div><div class="sub">off gross sales</div></div>
    <div class="stat-card"><div class="label">Platform Commission</div><div class="value small">${fmtMoney(totalCommission)}</div><div class="sub">delivery apps</div></div>

    <div class="stat-card"><div class="label">COGS (Today)</div><div class="value small">${fmtMoney(totalCOGS)}</div><div class="sub">ingredients consumed</div></div>
    <div class="stat-card"><div class="label">Operating Expenses</div><div class="value small">${fmtMoney(todaysExpenses)}</div><div class="sub">today</div></div>
    <div class="stat-card ok"><div class="label">Gross Profit</div><div class="value small">${fmtMoney(grossProfit)}</div><div class="sub">sales − COGS</div></div>
    <div class="stat-card ${netProfit<0?'bad':'ok'}"><div class="label">Net Profit</div><div class="value small">${fmtMoney(netProfit)}</div><div class="sub">after commission & expenses</div></div>

    <div class="stat-card ${pendingOrders.length?'warn':''}"><div class="label">Pending Orders</div><div class="value small">${pendingOrders.length}</div><div class="sub">not yet completed</div></div>
    <div class="stat-card ${lowStock.length?'warn':''}"><div class="label">Low Stock Items</div><div class="value small">${lowStock.length}</div><div class="sub">below minimum</div></div>
    <div class="stat-card ${outStock.length?'bad':''}"><div class="label">Out of Stock</div><div class="value small">${outStock.length}</div><div class="sub">reorder now</div></div>
    <div class="stat-card"><div class="label">Today's Purchases</div><div class="value small">${fmtMoney(todaysPurchase)}</div><div class="sub">stock-in value</div></div>
  </div>

  <div class="grid g3" style="margin-top:16px;">
    <div class="panel">
      <div class="panel-head"><h3>Sales by Channel</h3></div>
      <div class="panel-body">
        ${CHANNELS.map(c=>{
          const d=byChannel[c]||{sales:0,count:0};
          const pct = totalSales? Math.round(d.sales/totalSales*100):0;
          return `<div style="margin-bottom:10px;">
            <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:4px;"><span>${c}</span><span class="mono dim">${fmtMoney(d.sales)} · ${d.count}</span></div>
            <div style="height:6px;background:var(--surface-2);border-radius:4px;overflow:hidden;"><div style="height:100%;width:${pct}%;background:var(--ember);"></div></div>
          </div>`;
        }).join("")}
      </div>
    </div>
    <div class="panel">
      <div class="panel-head"><h3>Sales by Payment Method</h3></div>
      <div class="panel-body">
        ${Object.keys(byPayment).length? Object.entries(byPayment).map(([m,v])=>{
          const pct = totalSales? Math.round(v/totalSales*100):0;
          return `<div style="margin-bottom:10px;">
            <div style="display:flex;justify-content:space-between;font-size:12.5px;margin-bottom:4px;"><span>${m}</span><span class="mono dim">${fmtMoney(v)}</span></div>
            <div style="height:6px;background:var(--surface-2);border-radius:4px;overflow:hidden;"><div style="height:100%;width:${pct}%;background:var(--ok);"></div></div>
          </div>`;
        }).join("") : `<div class="empty">No sales yet today.</div>`}
      </div>
    </div>
    <div class="panel">
      <div class="panel-head"><h3>Best Sellers Today</h3></div>
      <div class="panel-body">
        ${bestSelling.length? `<table><tbody>${bestSelling.map(([n,q])=>`<tr><td>${esc(n)}</td><td class="num">${q}</td></tr>`).join("")}</tbody></table>` : `<div class="empty">No items sold yet today.</div>`}
      </div>
    </div>
  </div>

  <div class="grid g2" style="margin-top:16px;">
    <div class="panel">
      <div class="panel-head"><h3>Pending Orders</h3><span class="faint" style="font-size:11.5px;">${pendingOrders.length} active</span></div>
      <div class="tbl-wrap"><table>
        <thead><tr><th>Order</th><th>Channel</th><th>Status</th><th class="num">Total</th><th></th></tr></thead>
        <tbody>
        ${pendingOrders.length? pendingOrders.slice(0,8).map(o=>`
          <tr><td class="mono">${o.orderNumber}</td><td>${o.channel}</td><td>${statusBadge(o.status)}</td><td class="num">${fmtMoney(o.total)}</td>
          <td><button class="btn sm ghost" data-open-order="${o.id}">Open</button></td></tr>
        `).join("") : `<tr><td colspan="5" class="empty">Nothing pending — kitchen's caught up.</td></tr>`}
        </tbody></table></div>
    </div>
    <div class="panel">
      <div class="panel-head"><h3>Low / Out of Stock</h3></div>
      <div class="tbl-wrap"><table>
        <thead><tr><th>Ingredient</th><th class="num">Stock</th><th>Status</th></tr></thead>
        <tbody>
        ${[...outStock,...lowStock].length? [...outStock,...lowStock].slice(0,8).map(i=>`
          <tr><td>${esc(i.name)}</td><td class="num">${fmtNum(i.currentStock,2)} ${i.unit}</td><td>${stockBadge(i)}</td></tr>
        `).join("") : `<tr><td colspan="3" class="empty">All ingredients healthy.</td></tr>`}
        </tbody></table></div>
    </div>
  </div>
  `;
}
function statusBadge(s){ return `<span class="badge ${s.toLowerCase().replace(/ /g,'')}">${s}</span>`; }
function stockBadge(i){
  const s = stockStatus(i);
  if(s==="out") return `<span class="badge out">OUT OF STOCK</span>`;
  if(s==="low") return `<span class="badge low">LOW STOCK</span>`;
  return `<span class="badge ok2">OK</span>`;
}

/* ==================================================================
   POS
================================================================== */
function renderPOS(){
  const cart = view.posCart;
  const o = view.posOrder;
  const categories = ["All", ...new Set(state.menu.map(m=>m.category))];
  const activeCat = view.posCatFilter || "All";
  const items = state.menu.filter(m=> activeCat==="All" || m.category===activeCat);

  const opts = {
    channel:o.channel||"Direct", discountType:o.discountType||"percent", discountValue:o.discountValue||0,
    deliveryCharge:o.deliveryCharge||0, tip:o.tip||0,
    enableTax:state.settings.enableTax, taxRate:state.settings.taxRate,
    enableService:state.settings.enableService, serviceRate:state.settings.serviceChargeRate,
  };
  const totals = calcOrderTotals(cart, opts);

  return `
  <div class="pos-wrap">
    <div>
      <div class="cat-filter">
        ${categories.map(c=>`<button class="cat-chip ${c===activeCat?'active':''}" data-cat="${esc(c)}">${esc(c)}</button>`).join("")}
      </div>
      <div class="menu-grid">
        ${items.map(m=>{
          const stockOk = canFulfil(m,1);
          return `<button class="menu-tile ${!m.available?'unavailable':''}" data-add-item="${m.id}" ${!m.available?'disabled':''} title="${!stockOk?'Low stock on one or more ingredients':''}">
            <div class="mt-name">${esc(m.name)}</div>
            <div class="mt-cat">${esc(m.category)}${!stockOk?' · ⚠ low stock':''}</div>
            <div class="mt-price">${fmtMoney(m.price)}</div>
          </button>`;
        }).join("")}
        ${!items.length?`<div class="empty" style="grid-column:1/-1;">No items in this category.</div>`:''}
      </div>
    </div>

    <div class="ticket">
      <div class="ticket-head">
        <div class="field"><label>Order Channel</label>
          <select id="posChannel">${CHANNELS.map(c=>`<option value="${c}" ${opts.channel===c?'selected':''}>${c}</option>`).join("")}</select>
        </div>
        <div class="field-row">
          <div class="field"><label>Customer Name</label><input type="text" id="posCustName" value="${esc(o.customerName||'')}" placeholder="Optional"></div>
          <div class="field"><label>Phone</label><input type="tel" id="posCustPhone" value="${esc(o.customerPhone||'')}" placeholder="Optional"></div>
        </div>
        <div class="field"><label>Delivery Address</label><input type="text" id="posAddress" value="${esc(o.address||'')}" placeholder="Optional"></div>
        <div class="field"><label>Order Notes</label><input type="text" id="posNotes" value="${esc(o.notes||'')}" placeholder="e.g. ring the bell twice"></div>
      </div>

      <div class="ticket-lines">
        ${cart.length? cart.map((l,idx)=>`
          <div class="ticket-line">
            <div class="tl-name">${esc(l.name)}<span class="notes">${esc(l.notes||'')}</span>
              <input type="text" placeholder="add item note…" data-line-note="${idx}" value="${esc(l.notes||'')}" style="margin-top:5px;font-size:11.5px;padding:5px 7px;">
            </div>
            <div class="qty-ctrl">
              <button data-qty-dec="${idx}">–</button><span>${l.qty}</span><button data-qty-inc="${idx}">+</button>
            </div>
            <div class="tl-price">${fmtMoney(l.price*l.qty)}</div>
            <button class="tl-remove" data-remove-line="${idx}">✕</button>
          </div>
        `).join("") : `<div class="empty">Tap menu items to add them to the order.</div>`}
      </div>

      <div class="ticket-totals">
        <div class="field-row">
          <div class="field"><label>Discount</label>
            <div class="pill-input">
              <select id="posDiscType" style="width:70px;"><option value="percent" ${opts.discountType==='percent'?'selected':''}>%</option><option value="fixed" ${opts.discountType==='fixed'?'selected':''}>${state.settings.currencySymbol}</option></select>
              <input type="number" id="posDiscVal" value="${opts.discountValue}" min="0" style="width:80px;">
            </div>
          </div>
          <div class="field"><label>Delivery Charge</label><input type="number" id="posDelivery" value="${opts.deliveryCharge}" min="0"></div>
        </div>
        <div class="field-row">
          <div class="field"><label>Tip</label><input type="number" id="posTip" value="${opts.tip}" min="0"></div>
          <div class="field"><label>Payment Method</label>
            <select id="posPayment">${PAYMENT_METHODS.map(p=>`<option value="${p}" ${o.paymentMethod===p?'selected':''}>${p}</option>`).join("")}</select>
          </div>
        </div>
        <hr style="border:none;border-top:1px dashed var(--border);margin:8px 0;">
        <div class="tot-row"><span>Subtotal</span><span class="num">${fmtMoney(totals.subtotal)}</span></div>
        <div class="tot-row"><span>Discount</span><span class="num">− ${fmtMoney(totals.discountAmount)}</span></div>
        ${totals.commission>0?`<div class="tot-row"><span>Platform Commission (${opts.channel})</span><span class="num faint">${fmtMoney(totals.commission)}</span></div>`:''}
        ${opts.enableTax?`<div class="tot-row"><span>Tax (${opts.taxRate}%)</span><span class="num">+ ${fmtMoney(totals.taxAmount)}</span></div>`:''}
        ${opts.enableService?`<div class="tot-row"><span>Service Charge</span><span class="num">+ ${fmtMoney(totals.serviceAmount)}</span></div>`:''}
        <div class="tot-row"><span>Delivery</span><span class="num">+ ${fmtMoney(totals.deliveryCharge)}</span></div>
        <div class="tot-row"><span>Tip</span><span class="num">+ ${fmtMoney(totals.tip)}</span></div>
        <div class="tot-row grand"><span>Total Due</span><span class="num">${fmtMoney(totals.total)}</span></div>
        ${(o.paymentMethod==='Cash')?`
          <div class="field" style="margin-top:8px;"><label>Cash Received</label><input type="number" id="posCashReceived" value="${o.cashReceived||''}" min="0"></div>
          <div class="tot-row"><span>Change Due</span><span class="num">${fmtMoney(Math.max(0,(Number(o.cashReceived||0)-totals.total)))}</span></div>
        `:''}
      </div>

      <div class="ticket-actions">
        <button class="btn primary" id="placeOrderBtn" ${!cart.length?'disabled':''}>Place Order → Send to Kitchen</button>
        <button class="btn ghost" id="clearCartBtn" ${!cart.length?'disabled':''}>Clear Order</button>
      </div>
    </div>
  </div>`;
}
function canFulfil(menuItem, qty){
  return (menuItem.recipe||[]).every(line=>{
    const ing = getIngredient(line.ingredientId);
    if(!ing) return false;
    const need = convert(line.qty*qty, line.unit, ing.unit);
    return ing.currentStock >= need;
  });
}

/* ==================================================================
   ORDER HISTORY
================================================================== */
function renderOrders(){
  const f = view.ordersFilter;
  let list = [...state.orders].sort((a,b)=> (b.date+b.time).localeCompare(a.date+a.time));
  if(f.q) list = list.filter(o=> (o.orderNumber+" "+ (o.customerName||"") + " " + (o.customerPhone||"")).toLowerCase().includes(f.q.toLowerCase()));
  if(f.channel) list = list.filter(o=>o.channel===f.channel);
  if(f.payment) list = list.filter(o=>o.paymentMethod===f.payment);
  if(f.status) list = list.filter(o=>o.status===f.status);
  if(f.from) list = list.filter(o=>o.date>=f.from);
  if(f.to) list = list.filter(o=>o.date<=f.to);

  return `
  <div class="panel">
    <div class="panel-head">
      <h3>All Orders</h3>
      <div class="btn-row">
        <input type="text" id="ordSearch" placeholder="Search order #, customer, phone…" value="${esc(f.q||'')}" style="width:220px;">
        <select id="ordChannel"><option value="">All channels</option>${CHANNELS.map(c=>`<option ${f.channel===c?'selected':''}>${c}</option>`).join("")}</select>
        <select id="ordPayment"><option value="">All payments</option>${PAYMENT_METHODS.map(c=>`<option ${f.payment===c?'selected':''}>${c}</option>`).join("")}</select>
        <select id="ordStatus"><option value="">All statuses</option>${ORDER_STATUSES.map(c=>`<option ${f.status===c?'selected':''}>${c}</option>`).join("")}</select>
        <input type="date" id="ordFrom" value="${f.from||''}"><input type="date" id="ordTo" value="${f.to||''}">
      </div>
    </div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Order</th><th>Date/Time</th><th>Customer</th><th>Channel</th><th>Payment</th><th class="num">Net Total</th><th class="num">COGS</th><th class="num">Profit</th><th>Status</th><th></th></tr></thead>
      <tbody>
      ${list.length? list.map(o=>{
        const profit = o.total - (o.cogs||0) - o.commission;
        return `<tr>
          <td class="mono">${o.orderNumber}</td>
          <td>${fmtDate(o.date)} ${o.time}</td>
          <td>${esc(o.customerName||'—')}</td>
          <td>${o.channel}</td>
          <td>${o.paymentMethod}</td>
          <td class="num">${fmtMoney(o.total)}</td>
          <td class="num dim">${fmtMoney(o.cogs||0)}</td>
          <td class="num ${profit<0?'':''}" style="color:${profit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(profit)}</td>
          <td>${statusBadge(o.status)}</td>
          <td><button class="btn sm ghost" data-open-order="${o.id}">Open</button></td>
        </tr>`;
      }).join("") : `<tr><td colspan="10" class="empty">No orders match these filters.</td></tr>`}
      </tbody></table></div>
  </div>`;
}

/* Order detail modal content */
function orderDetailHTML(order){
  const profit = order.total - (order.cogs||0) - order.commission;
  return `
  <div class="field-row">
    <div class="field"><label>Status</label>
      <select id="ordStatusSelect">${ORDER_STATUSES.map(s=>`<option value="${s}" ${order.status===s?'selected':''}>${s}</option>`).join("")}</select>
    </div>
    <div class="field"><label>Order #</label><div class="mono" style="padding-top:8px;">${order.orderNumber}</div></div>
  </div>
  <div class="grid g3" style="margin-bottom:14px;">
    <div class="card"><div class="faint" style="font-size:11px;">Customer</div><div>${esc(order.customerName||'—')}</div><div class="dim" style="font-size:12px;">${esc(order.customerPhone||'')}</div></div>
    <div class="card"><div class="faint" style="font-size:11px;">Channel / Payment</div><div>${order.channel}</div><div class="dim" style="font-size:12px;">${order.paymentMethod}</div></div>
    <div class="card"><div class="faint" style="font-size:11px;">Placed</div><div>${fmtDate(order.date)}</div><div class="dim" style="font-size:12px;">${order.time}</div></div>
  </div>
  <table style="margin-bottom:10px;"><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Price</th><th class="num">Total</th></tr></thead>
  <tbody>${order.items.map(i=>`<tr><td>${esc(i.name)}${i.notes?`<div class="faint" style="font-size:11px;">${esc(i.notes)}</div>`:''}</td><td class="num">${i.qty}</td><td class="num">${fmtMoney(i.price)}</td><td class="num">${fmtMoney(i.price*i.qty)}</td></tr>`).join("")}</tbody></table>
  <div class="tot-row"><span>Subtotal</span><span class="num">${fmtMoney(order.subtotal)}</span></div>
  <div class="tot-row"><span>Discount</span><span class="num">− ${fmtMoney(order.discountAmount)}</span></div>
  <div class="tot-row"><span>Tax</span><span class="num">+ ${fmtMoney(order.taxAmount)}</span></div>
  <div class="tot-row"><span>Service Charge</span><span class="num">+ ${fmtMoney(order.serviceAmount)}</span></div>
  <div class="tot-row"><span>Delivery</span><span class="num">+ ${fmtMoney(order.deliveryCharge)}</span></div>
  <div class="tot-row"><span>Tip</span><span class="num">+ ${fmtMoney(order.tip)}</span></div>
  <div class="tot-row grand"><span>Customer Total</span><span class="num">${fmtMoney(order.total)}</span></div>
  <hr style="border:none;border-top:1px solid var(--border-soft);margin:10px 0;">
  <div class="tot-row"><span>Platform Commission</span><span class="num">${fmtMoney(order.commission)}</span></div>
  <div class="tot-row"><span>Food Cost (COGS)</span><span class="num">${fmtMoney(order.cogs||0)}</span></div>
  <div class="tot-row grand"><span>Order Profit</span><span class="num" style="color:${profit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(profit)}</span></div>
  ${order.notes?`<div class="foot-note">Notes: ${esc(order.notes)}</div>`:''}
  <div class="btn-row" style="margin-top:16px;">
    <button class="btn ghost" data-print-kot="${order.id}">Print KOT</button>
    <button class="btn ghost" data-print-receipt="${order.id}">Print Receipt</button>
    <button class="btn ghost" data-print-packing="${order.id}">Print Packing Slip</button>
    ${order.status!=="Cancelled"?`<button class="btn danger" data-cancel-order="${order.id}">Cancel & Restock</button>`:''}
  </div>`;
}

/* ==================================================================
   MENU
================================================================== */
function renderMenu(){
  const categories = [...new Set(state.menu.map(m=>m.category))];
  return `
  <div class="panel-head" style="background:transparent;border:none;padding:0 0 12px 0;">
    <div></div>
    <button class="btn primary" id="addMenuItemBtn">+ Add Menu Item</button>
  </div>
  <div class="grid g3">
    ${state.menu.map(m=>{
      const cost = menuItemFoodCost(m);
      const profit = m.price-cost;
      const margin = m.price? (profit/m.price*100):0;
      return `<div class="card">
        <div style="display:flex;justify-content:space-between;align-items:flex-start;">
          <div>
            <div style="font-family:var(--serif);font-size:16px;">${esc(m.name)}</div>
            <div class="faint" style="font-size:11.5px;">${esc(m.category)}</div>
          </div>
          <span class="badge ${m.available?'ok2':'out'}">${m.available?'Available':'Unavailable'}</span>
        </div>
        <div class="dim" style="font-size:12.5px;margin:8px 0;">${esc(m.description||'')}</div>
        <div class="grid g3" style="gap:8px;">
          <div><div class="faint" style="font-size:10.5px;">Price</div><div class="mono">${fmtMoney(m.price)}</div></div>
          <div><div class="faint" style="font-size:10.5px;">Food Cost</div><div class="mono">${fmtMoney(cost)}</div></div>
          <div><div class="faint" style="font-size:10.5px;">Margin</div><div class="mono" style="color:${margin<50?'var(--warn)':'var(--ok)'}">${fmtNum(margin,1)}%</div></div>
        </div>
        <div class="btn-row" style="margin-top:12px;">
          <button class="btn sm ghost" data-edit-menu="${m.id}">Edit</button>
          <button class="btn sm ${m.available?'danger':'ghost'}" data-toggle-avail="${m.id}">${m.available?'Mark Unavailable':'Mark Available'}</button>
          <button class="btn sm danger" data-delete-menu="${m.id}">Delete</button>
        </div>
      </div>`;
    }).join("")}
  </div>`;
}

function menuFormHTML(item){
  const recipe = item.recipe||[];
  return `
  <div class="field-row">
    <div class="field"><label>Item Name</label><input type="text" id="mfName" value="${esc(item.name||'')}"></div>
    <div class="field"><label>Category</label><input type="text" id="mfCategory" value="${esc(item.category||'')}" list="catList"><datalist id="catList">${[...new Set(state.menu.map(m=>m.category))].map(c=>`<option value="${esc(c)}">`).join("")}</datalist></div>
  </div>
  <div class="field"><label>Description</label><input type="text" id="mfDesc" value="${esc(item.description||'')}"></div>
  <div class="field-row">
    <div class="field"><label>Selling Price</label><input type="number" id="mfPrice" value="${item.price||0}" min="0"></div>
    <div class="field"><label>Availability</label><select id="mfAvail"><option value="1" ${item.available!==false?'selected':''}>Available</option><option value="0" ${item.available===false?'selected':''}>Unavailable</option></select></div>
  </div>
  <div class="field"><label>Preparation Notes</label><input type="text" id="mfPrep" value="${esc(item.prepNotes||'')}"></div>

  <label style="margin-top:6px;">Recipe (ingredients consumed per 1 item sold)</label>
  <div id="recipeRows">
    ${recipe.map((r,idx)=>recipeRowHTML(r,idx)).join("")}
  </div>
  <button type="button" class="small-btn-add" id="addRecipeLineBtn">+ Add Ingredient Line</button>
  <div class="foot-note" id="mfCostPreview"></div>
  `;
}
function recipeRowHTML(r,idx){
  return `<div class="recipe-row" data-recipe-idx="${idx}">
    <select class="rIng">${state.ingredients.map(i=>`<option value="${i.id}" ${r.ingredientId===i.id?'selected':''}>${esc(i.name)}</option>`).join("")}</select>
    <input type="number" class="rQty" value="${r.qty||0}" min="0" placeholder="Qty">
    <select class="rUnit">${UNITS.map(u=>`<option value="${u}" ${r.unit===u?'selected':''}>${u}</option>`).join("")}</select>
    <button type="button" class="btn sm danger" data-remove-recipe-line="${idx}">✕</button>
  </div>`;
}

/* ==================================================================
   RECIPES / FOOD COST VIEW
================================================================== */
function renderRecipes(){
  return `
  <div class="panel">
    <div class="panel-head"><h3>Food Cost Breakdown</h3><div class="btn-row"><span class="faint" style="font-size:11.5px;">Costs recalculate automatically from current ingredient prices</span><button class="btn primary" id="addRecipeBtn">+ Add Recipe</button></div></div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Menu Item</th><th>Recipe</th><th class="num">Price</th><th class="num">Food Cost</th><th class="num">Food Cost %</th><th class="num">Gross Profit</th><th class="num">Margin</th><th></th></tr></thead>
      <tbody>
      ${state.menu.map(m=>{
        const cost = menuItemFoodCost(m);
        const pct = m.price? cost/m.price*100 : 0;
        const profit = m.price-cost;
        const margin = m.price? profit/m.price*100 : 0;
        return `<tr>
          <td><b>${esc(m.name)}</b></td>
          <td class="dim" style="font-size:11.5px;">${(m.recipe||[]).map(r=>{const ing=getIngredient(r.ingredientId);return `${r.qty}${r.unit} ${ing?esc(ing.name):'?'}`;}).join(", ")}</td>
          <td class="num">${fmtMoney(m.price)}</td>
          <td class="num">${fmtMoney(cost)}</td>
          <td class="num" style="color:${pct>40?'var(--warn)':'var(--text-dim)'}">${fmtNum(pct,1)}%</td>
          <td class="num">${fmtMoney(profit)}</td>
          <td class="num" style="color:${margin<50?'var(--warn)':'var(--ok)'}">${fmtNum(margin,1)}%</td>
          <td><div class="btn-row">
            <button class="btn sm ghost" data-edit-recipe="${m.id}">${(m.recipe||[]).length?'Edit Recipe':'Add Recipe'}</button>
            <button class="btn sm danger" data-delete-recipe="${m.id}">Delete</button>
          </div></td>
        </tr>`;
      }).join("")}
      </tbody></table></div>
  </div>`;
}

/* ==================================================================
   INVENTORY
================================================================== */
function renderInventory(){
  let list = [...state.ingredients];
  const sortKey = view.invSort;
  if(sortKey==="low") list.sort((a,b)=>(a.currentStock-a.minStock)-(b.currentStock-b.minStock));
  else if(sortKey==="value") list.sort((a,b)=>(b.currentStock*b.avgCost)-(a.currentStock*a.avgCost));
  else if(sortKey==="category") list.sort((a,b)=>a.category.localeCompare(b.category));
  else list.sort((a,b)=>a.name.localeCompare(b.name));
  const totalValue = state.ingredients.reduce((s,i)=>s+i.currentStock*i.avgCost,0);

  return `
  <div class="grid g4" style="margin-bottom:16px;">
    <div class="stat-card"><div class="label">Total Ingredients</div><div class="value small">${state.ingredients.length}</div></div>
    <div class="stat-card accent"><div class="label">Inventory Value</div><div class="value small">${fmtMoney(totalValue)}</div></div>
    <div class="stat-card warn"><div class="label">Low Stock</div><div class="value small">${state.ingredients.filter(i=>stockStatus(i)==='low').length}</div></div>
    <div class="stat-card bad"><div class="label">Out of Stock</div><div class="value small">${state.ingredients.filter(i=>stockStatus(i)==='out').length}</div></div>
  </div>
  <div class="panel">
    <div class="panel-head">
      <h3>Inventory</h3>
      <div class="btn-row">
        <select id="invSortSelect">
          <option value="name" ${sortKey==='name'?'selected':''}>Sort: Name</option>
          <option value="low" ${sortKey==='low'?'selected':''}>Sort: Lowest stock first</option>
          <option value="value" ${sortKey==='value'?'selected':''}>Sort: Highest value</option>
          <option value="category" ${sortKey==='category'?'selected':''}>Sort: Category</option>
        </select>
        <button class="btn ghost" id="exportInvCsv">Export CSV</button>
        <button class="btn primary" id="addIngredientBtn">+ Add Ingredient</button>
      </div>
    </div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Ingredient</th><th>Category</th><th class="num">Stock</th><th class="num">Min</th><th class="num">Avg Cost</th><th class="num">Value</th><th>Supplier</th><th>Expiry</th><th>Status</th><th></th></tr></thead>
      <tbody>
      ${list.map(i=>`
        <tr>
          <td>${esc(i.name)}<div class="faint" style="font-size:10.5px;">${esc(i.sku)}</div></td>
          <td>${esc(i.category)}</td>
          <td class="num">${fmtNum(i.currentStock,2)} ${i.unit}</td>
          <td class="num dim">${fmtNum(i.minStock,2)}</td>
          <td class="num">${fmtMoney(i.avgCost)}</td>
          <td class="num">${fmtMoney(i.currentStock*i.avgCost)}</td>
          <td class="dim">${esc(i.supplier||'—')}</td>
          <td class="${expiringSoon(i)?'':''}" style="color:${expiringSoon(i)?'var(--warn)':''}">${i.expiryDate?fmtDate(i.expiryDate):'—'}${expiringSoon(i)?' ⚠':''}</td>
          <td>${stockBadge(i)}</td>
          <td><div class="btn-row"><button class="btn sm ghost" data-edit-ing="${i.id}">Edit</button><button class="btn sm ghost" data-adjust-ing="${i.id}">Adjust</button></div></td>
        </tr>
      `).join("")}
      </tbody></table></div>
  </div>

  <div class="section-title">Stock Movement Ledger <span class="hint">Full audit trail of every inventory change</span></div>
  <div class="panel">
    <div class="tbl-wrap"><table>
      <thead><tr><th>Date</th><th>Ingredient</th><th>Type</th><th class="num">Change</th><th>Reference</th><th>Note</th></tr></thead>
      <tbody>
      ${state.stockMovements.length? state.stockMovements.slice(0,60).map(mv=>{
        const ing = getIngredient(mv.ingredientId);
        return `<tr><td>${fmtDate(mv.date)} ${mv.time||''}</td><td>${ing?esc(ing.name):'—'}</td><td>${mv.type}</td>
          <td class="num" style="color:${mv.qtyChange<0?'var(--bad)':'var(--ok)'}">${mv.qtyChange>0?'+':''}${fmtNum(mv.qtyChange,2)} ${ing?ing.unit:''}</td>
          <td class="mono">${esc(mv.refId||'')}</td><td class="dim">${esc(mv.note||'')}</td></tr>`;
      }).join("") : `<tr><td colspan="6" class="empty">No stock movements recorded yet.</td></tr>`}
      </tbody></table></div>
  </div>`;
}

/* ==================================================================
   PURCHASES
================================================================== */
function renderPurchases(){
  const list = [...state.purchases].sort((a,b)=>b.date.localeCompare(a.date));
  const today = todayISO();
  const todayTotal = state.purchases.filter(p=>p.date===today).reduce((s,p)=>s+p.total,0);
  return `
  <div class="grid g3" style="margin-bottom:16px;">
    <div class="stat-card accent"><div class="label">Today's Purchases</div><div class="value small">${fmtMoney(todayTotal)}</div></div>
    <div class="stat-card"><div class="label">Total Purchase Entries</div><div class="value small">${state.purchases.length}</div></div>
    <div class="stat-card"><div class="label">All-Time Purchase Value</div><div class="value small">${fmtMoney(state.purchases.reduce((s,p)=>s+p.total,0))}</div></div>
  </div>
  <div class="panel">
    <div class="panel-head"><h3>Purchase Entries</h3>
      <div class="btn-row"><button class="btn ghost" id="exportPurchCsv">Export CSV</button><button class="btn primary" id="addPurchaseBtn">+ Record Purchase</button></div>
    </div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Date</th><th>Invoice</th><th>Supplier</th><th>Item</th><th class="num">Qty</th><th class="num">Unit Price</th><th class="num">Total</th><th>Payment</th><th>Expiry</th></tr></thead>
      <tbody>
      ${list.length? list.map(p=>{
        const ing = getIngredient(p.ingredientId);
        return `<tr><td>${fmtDate(p.date)}</td><td class="mono">${esc(p.invoiceNumber||'—')}</td><td>${esc(supplierName(p.supplierId))}</td>
          <td>${ing?esc(ing.name):'—'}</td><td class="num">${fmtNum(p.qty,2)} ${p.unit}</td><td class="num">${fmtMoney(p.pricePerUnit)}</td>
          <td class="num">${fmtMoney(p.total)}</td><td>${p.paymentStatus}</td><td>${p.expiryDate?fmtDate(p.expiryDate):'—'}</td></tr>`;
      }).join("") : `<tr><td colspan="9" class="empty">No purchases recorded yet.</td></tr>`}
      </tbody></table></div>
  </div>`;
}
function supplierName(id){ const s=state.suppliers.find(s=>s.id===id); return s? s.name : "—"; }

function purchaseFormHTML(){
  return `
  <div class="field-row">
    <div class="field"><label>Purchase Date</label><input type="date" id="pfDate" value="${todayISO()}"></div>
    <div class="field"><label>Invoice # (optional)</label><input type="text" id="pfInvoice"></div>
  </div>
  <div class="field"><label>Supplier</label>
    <select id="pfSupplier"><option value="">— Select —</option>${state.suppliers.map(s=>`<option value="${s.id}">${esc(s.name)}</option>`).join("")}</select>
  </div>
  <div class="field"><label>Ingredient</label>
    <select id="pfIngredient">${state.ingredients.map(i=>`<option value="${i.id}">${esc(i.name)} (stock unit: ${i.unit})</option>`).join("")}</select>
  </div>
  <div class="field-row">
    <div class="field"><label>Quantity</label><input type="number" id="pfQty" min="0" value="0"></div>
    <div class="field"><label>Unit</label><select id="pfUnit">${UNITS.map(u=>`<option value="${u}">${u}</option>`).join("")}</select></div>
  </div>
  <div class="field-row">
    <div class="field"><label>Price per Unit</label><input type="number" id="pfPrice" min="0" value="0"></div>
    <div class="field"><label>Total Purchase Price</label><input type="number" id="pfTotal" readonly></div>
  </div>
  <div class="field-row">
    <div class="field"><label>Expiry Date (optional)</label><input type="date" id="pfExpiry"></div>
    <div class="field"><label>Payment Status</label><select id="pfPayStatus"><option>Paid</option><option>Unpaid</option><option>Partial</option></select></div>
  </div>
  <div class="field"><label>Notes</label><input type="text" id="pfNotes"></div>
  <div class="foot-note">Inventory increases automatically, and average cost is recalculated using the weighted-average method as soon as this purchase is saved.</div>
  `;
}

/* ==================================================================
   SUPPLIERS
================================================================== */
function renderSuppliers(){
  return `
  <div class="panel-head" style="background:transparent;border:none;padding:0 0 12px 0;"><div></div><button class="btn primary" id="addSupplierBtn">+ Add Supplier</button></div>
  <div class="grid g3">
  ${state.suppliers.map(s=>{
    const purchases = state.purchases.filter(p=>p.supplierId===s.id);
    const total = purchases.reduce((sum,p)=>sum+p.total,0);
    return `<div class="card">
      <div style="font-family:var(--serif);font-size:16px;">${esc(s.name)}</div>
      <div class="dim" style="font-size:12.5px;margin-top:4px;">${esc(s.contact||'')} ${s.phone?'· '+esc(s.phone):''}</div>
      <div class="faint" style="font-size:11.5px;margin-top:6px;">${esc(s.address||'')}</div>
      <div class="faint" style="font-size:11.5px;margin-top:4px;">Supplies: ${esc(s.itemsSupplied||'—')}</div>
      <div class="faint" style="font-size:11.5px;">Terms: ${esc(s.paymentTerms||'—')}</div>
      <div style="margin-top:10px;font-size:12.5px;">Purchase history: <b class="mono">${fmtMoney(total)}</b> across ${purchases.length} orders</div>
      <div class="btn-row" style="margin-top:10px;">
        <button class="btn sm ghost" data-edit-supplier="${s.id}">Edit</button>
        <button class="btn sm danger" data-delete-supplier="${s.id}">Delete</button>
      </div>
    </div>`;
  }).join("") || `<div class="empty">No suppliers yet.</div>`}
  </div>`;
}
function supplierFormHTML(s){
  return `
  <div class="field-row"><div class="field"><label>Supplier Name</label><input type="text" id="sfName" value="${esc(s.name||'')}"></div>
  <div class="field"><label>Contact Person</label><input type="text" id="sfContact" value="${esc(s.contact||'')}"></div></div>
  <div class="field-row"><div class="field"><label>Phone</label><input type="tel" id="sfPhone" value="${esc(s.phone||'')}"></div>
  <div class="field"><label>Email</label><input type="email" id="sfEmail" value="${esc(s.email||'')}"></div></div>
  <div class="field"><label>Address</label><input type="text" id="sfAddress" value="${esc(s.address||'')}"></div>
  <div class="field"><label>Items Supplied</label><input type="text" id="sfItems" value="${esc(s.itemsSupplied||'')}"></div>
  <div class="field"><label>Payment Terms</label><input type="text" id="sfTerms" value="${esc(s.paymentTerms||'')}"></div>
  <div class="field"><label>Notes</label><textarea id="sfNotes" rows="2">${esc(s.notes||'')}</textarea></div>`;
}

/* ==================================================================
   EXPENSES
================================================================== */
function renderExpenses(){
  const list = [...state.expenses].sort((a,b)=>b.date.localeCompare(a.date));
  const today=todayISO();
  const todayTotal = state.expenses.filter(e=>e.date===today).reduce((s,e)=>s+Number(e.amount),0);
  const monthTotal = state.expenses.filter(e=>inRange(e.date,"month",{})).reduce((s,e)=>s+Number(e.amount),0);
  return `
  <div class="grid g3" style="margin-bottom:16px;">
    <div class="stat-card accent"><div class="label">Today's Expenses</div><div class="value small">${fmtMoney(todayTotal)}</div></div>
    <div class="stat-card"><div class="label">Last 30 Days</div><div class="value small">${fmtMoney(monthTotal)}</div></div>
    <div class="stat-card"><div class="label">Total Entries</div><div class="value small">${state.expenses.length}</div></div>
  </div>
  <div class="panel">
    <div class="panel-head"><h3>Expenses</h3><div class="btn-row"><button class="btn ghost" id="exportExpCsv">Export CSV</button><button class="btn primary" id="addExpenseBtn">+ Add Expense</button></div></div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Date</th><th>Category</th><th>Description</th><th class="num">Amount</th><th>Payment</th><th>Vendor</th><th>Recurring</th><th></th></tr></thead>
      <tbody>
      ${list.length? list.map(e=>`<tr>
        <td>${fmtDate(e.date)}</td><td>${esc(e.category)}</td><td class="dim">${esc(e.description||'')}</td>
        <td class="num">${fmtMoney(e.amount)}</td><td>${e.paymentMethod}</td><td>${esc(e.supplier||'—')}</td><td>${e.recurring?'Yes':'—'}</td>
        <td><button class="btn sm danger" data-delete-expense="${e.id}">Delete</button></td>
      </tr>`).join("") : `<tr><td colspan="8" class="empty">No expenses recorded yet.</td></tr>`}
      </tbody></table></div>
  </div>`;
}
function expenseFormHTML(){
  return `
  <div class="field-row">
    <div class="field"><label>Date</label><input type="date" id="efDate" value="${todayISO()}"></div>
    <div class="field"><label>Category</label><select id="efCategory">${EXPENSE_CATEGORIES.map(c=>`<option>${c}</option>`).join("")}</select></div>
  </div>
  <div class="field"><label>Description</label><input type="text" id="efDesc"></div>
  <div class="field-row">
    <div class="field"><label>Amount</label><input type="number" id="efAmount" min="0" value="0"></div>
    <div class="field"><label>Payment Method</label><select id="efPayment">${PAYMENT_METHODS.map(p=>`<option>${p}</option>`).join("")}</select></div>
  </div>
  <div class="field-row">
    <div class="field"><label>Supplier / Vendor</label><input type="text" id="efSupplier"></div>
    <div class="field"><label>Receipt / Reference #</label><input type="text" id="efRef"></div>
  </div>
  <div class="checkbox-row" style="margin-bottom:10px;"><input type="checkbox" id="efRecurring"> <label style="margin:0;">Recurring expense</label></div>
  <div class="field"><label>Notes</label><textarea id="efNotes" rows="2"></textarea></div>`;
}

/* ==================================================================
   WASTE
================================================================== */
function renderWaste(){
  const list = [...state.waste].sort((a,b)=>b.date.localeCompare(a.date));
  const totalCost = state.waste.reduce((s,w)=>s+w.cost,0);
  return `
  <div class="grid g3" style="margin-bottom:16px;">
    <div class="stat-card bad"><div class="label">Total Waste Cost</div><div class="value small">${fmtMoney(totalCost)}</div></div>
    <div class="stat-card"><div class="label">Waste Entries</div><div class="value small">${state.waste.length}</div></div>
    <div class="stat-card"><div class="label">This Month</div><div class="value small">${fmtMoney(state.waste.filter(w=>inRange(w.date,'month',{})).reduce((s,w)=>s+w.cost,0))}</div></div>
  </div>
  <div class="panel">
    <div class="panel-head"><h3>Waste Log</h3><button class="btn primary" id="addWasteBtn">+ Log Waste</button></div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Date</th><th>Ingredient</th><th class="num">Qty</th><th>Reason</th><th class="num">Cost</th><th>Notes</th></tr></thead>
      <tbody>
      ${list.length? list.map(w=>{const ing=getIngredient(w.ingredientId); return `<tr><td>${fmtDate(w.date)}</td><td>${ing?esc(ing.name):'—'}</td><td class="num">${fmtNum(w.qty,2)} ${w.unit}</td><td>${esc(w.reason)}</td><td class="num">${fmtMoney(w.cost)}</td><td class="dim">${esc(w.notes||'')}</td></tr>`;}).join("") : `<tr><td colspan="6" class="empty">No waste logged yet — good.</td></tr>`}
      </tbody></table></div>
  </div>`;
}
function wasteFormHTML(){
  return `
  <div class="field-row">
    <div class="field"><label>Date</label><input type="date" id="wfDate" value="${todayISO()}"></div>
    <div class="field"><label>Ingredient</label><select id="wfIngredient">${state.ingredients.map(i=>`<option value="${i.id}">${esc(i.name)}</option>`).join("")}</select></div>
  </div>
  <div class="field-row">
    <div class="field"><label>Quantity</label><input type="number" id="wfQty" min="0" value="0"></div>
    <div class="field"><label>Unit</label><select id="wfUnit">${UNITS.map(u=>`<option>${u}</option>`).join("")}</select></div>
  </div>
  <div class="field"><label>Reason</label><select id="wfReason">${WASTE_REASONS.map(r=>`<option>${r}</option>`).join("")}</select></div>
  <div class="field"><label>Notes</label><input type="text" id="wfNotes"></div>
  <div class="foot-note">This will deduct the ingredient from inventory immediately and record the cost separately from sales.</div>`;
}

/* ==================================================================
   PROFIT & LOSS
================================================================== */
function renderPL(){
  const range = view.plRange;
  const custom = view.plCustom;
  const orders = state.orders.filter(o=>o.status!=="Cancelled" && inRange(o.date,range,custom));
  const expenses = state.expenses.filter(e=>inRange(e.date,range,custom));
  const grossSales = orders.reduce((s,o)=>s+o.subtotal,0);
  const discounts = orders.reduce((s,o)=>s+o.discountAmount,0);
  const netSales = grossSales-discounts;
  const cogs = orders.reduce((s,o)=>s+(o.cogs||0),0);
  const grossProfit = netSales-cogs;
  const commission = orders.reduce((s,o)=>s+o.commission,0);
  const opex = expenses.reduce((s,e)=>s+Number(e.amount),0);
  const netProfit = grossProfit-commission-opex;
  const grossMargin = netSales? grossProfit/netSales*100:0;
  const netMargin = netSales? netProfit/netSales*100:0;

  return `
  <div class="tabs">
    ${[["today","Today"],["yesterday","Yesterday"],["week","This Week"],["month","This Month"],["custom","Custom Range"]].map(([k,l])=>`<button class="tab ${range===k?'active':''}" data-pl-range="${k}">${l}</button>`).join("")}
  </div>
  ${range==="custom"?`<div class="field-row" style="max-width:400px;margin-bottom:16px;">
    <div class="field"><label>From</label><input type="date" id="plFrom" value="${custom.from||''}"></div>
    <div class="field"><label>To</label><input type="date" id="plTo" value="${custom.to||''}"></div>
  </div>`:''}

  <div class="panel">
    <div class="panel-head"><h3>Profit &amp; Loss Statement</h3><button class="btn ghost" id="printPL">Print Report</button></div>
    <div class="panel-body">
      <table>
        <tbody>
          <tr><td>Gross Sales</td><td class="num">${fmtMoney(grossSales)}</td></tr>
          <tr><td class="dim">− Discounts</td><td class="num dim">− ${fmtMoney(discounts)}</td></tr>
          <tr style="border-top:1px solid var(--border-soft);"><td><b>Net Sales</b></td><td class="num"><b>${fmtMoney(netSales)}</b></td></tr>
          <tr><td class="dim">− Food Cost (COGS)</td><td class="num dim">− ${fmtMoney(cogs)}</td></tr>
          <tr style="border-top:1px solid var(--border-soft);"><td><b>Gross Profit</b></td><td class="num"><b>${fmtMoney(grossProfit)}</b></td></tr>
          <tr><td class="dim">− Platform Commissions</td><td class="num dim">− ${fmtMoney(commission)}</td></tr>
          <tr><td class="dim">− Operating Expenses</td><td class="num dim">− ${fmtMoney(opex)}</td></tr>
          <tr style="border-top:1px solid var(--border);"><td style="font-family:var(--serif);font-size:16px;">Net Profit</td><td class="num" style="font-family:var(--serif);font-size:16px;color:${netProfit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(netProfit)}</td></tr>
        </tbody>
      </table>
      <div class="grid g2" style="margin-top:16px;">
        <div class="card"><div class="faint" style="font-size:11px;">Gross Margin</div><div class="mono" style="font-size:18px;">${fmtNum(grossMargin,1)}%</div></div>
        <div class="card"><div class="faint" style="font-size:11px;">Net Margin</div><div class="mono" style="font-size:18px;">${fmtNum(netMargin,1)}%</div></div>
      </div>
    </div>
  </div>
  <div class="foot-note" style="margin-top:10px;">Purchases increase inventory value and are not expensed directly — only ingredients actually consumed through confirmed orders are counted as COGS here, matching standard restaurant accounting.</div>
  `;
}

/* ==================================================================
   REPORTS / SALES ANALYTICS
================================================================== */
function renderReports(){
  const range = view.repRange||"month";
  const orders = state.orders.filter(o=>o.status!=="Cancelled" && inRange(o.date,range,{}));
  const byDay = {};
  orders.forEach(o=>{ byDay[o.date]=(byDay[o.date]||0)+o.total; });
  const days = Object.keys(byDay).sort();
  const maxDay = Math.max(1,...Object.values(byDay));

  const byItem = {};
  orders.forEach(o=>o.items.forEach(it=>{ if(!byItem[it.name]) byItem[it.name]={qty:0,rev:0}; byItem[it.name].qty+=it.qty; byItem[it.name].rev+=it.price*it.qty; }));
  const itemRows = Object.entries(byItem).sort((a,b)=>b[1].rev-a[1].rev);

  const byCat = {};
  orders.forEach(o=>o.items.forEach(it=>{ const mi=getMenuItem(it.menuItemId); const cat = mi?mi.category:"Other"; byCat[cat]=(byCat[cat]||0)+it.price*it.qty; }));

  const byChannel = {}; orders.forEach(o=>{ byChannel[o.channel]=(byChannel[o.channel]||0)+o.total; });
  const byPay = {}; orders.forEach(o=>{ byPay[o.paymentMethod]=(byPay[o.paymentMethod]||0)+o.total; });

  const totalSales = orders.reduce((s,o)=>s+o.total,0);
  const totalDisc = orders.reduce((s,o)=>s+o.discountAmount,0);
  const totalComm = orders.reduce((s,o)=>s+o.commission,0);
  const totalCogs = orders.reduce((s,o)=>s+(o.cogs||0),0);
  const grossProfit = totalSales-totalCogs;

  return `
  <div class="tabs">
    ${[["today","Today"],["week","This Week"],["month","This Month"]].map(([k,l])=>`<button class="tab ${range===k?'active':''}" data-rep-range="${k}">${l}</button>`).join("")}
  </div>
  <div class="grid g4" style="margin-bottom:16px;">
    <div class="stat-card accent"><div class="label">Sales</div><div class="value small">${fmtMoney(totalSales)}</div></div>
    <div class="stat-card"><div class="label">Orders</div><div class="value small">${orders.length}</div></div>
    <div class="stat-card"><div class="label">Discounts / Commission</div><div class="value small">${fmtMoney(totalDisc+totalComm)}</div></div>
    <div class="stat-card ok"><div class="label">Gross Profit</div><div class="value small">${fmtMoney(grossProfit)}</div></div>
  </div>

  <div class="panel" style="margin-bottom:16px;">
    <div class="panel-head"><h3>Sales by Day</h3></div>
    <div class="panel-body">
      ${days.length? `<div style="display:flex;align-items:flex-end;gap:6px;height:140px;">
        ${days.map(d=>`<div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:4px;">
          <div style="width:100%;background:var(--ember);border-radius:3px 3px 0 0;height:${Math.max(3,byDay[d]/maxDay*110)}px;" title="${fmtMoney(byDay[d])}"></div>
          <div class="faint" style="font-size:9.5px;writing-mode:vertical-rl;transform:rotate(180deg);height:34px;">${fmtDate(d).slice(0,6)}</div>
        </div>`).join("")}
      </div>` : `<div class="empty">No sales in this period.</div>`}
    </div>
  </div>

  <div class="grid g3">
    <div class="panel"><div class="panel-head"><h3>By Menu Item</h3></div><div class="tbl-wrap"><table>
      <thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Revenue</th></tr></thead>
      <tbody>${itemRows.length?itemRows.map(([n,d])=>`<tr><td>${esc(n)}</td><td class="num">${d.qty}</td><td class="num">${fmtMoney(d.rev)}</td></tr>`).join(""):`<tr><td colspan="3" class="empty">No data.</td></tr>`}</tbody>
    </table></div></div>
    <div class="panel"><div class="panel-head"><h3>By Category</h3></div><div class="tbl-wrap"><table>
      <tbody>${Object.entries(byCat).length?Object.entries(byCat).sort((a,b)=>b[1]-a[1]).map(([c,v])=>`<tr><td>${esc(c)}</td><td class="num">${fmtMoney(v)}</td></tr>`).join(""):`<tr><td class="empty">No data.</td></tr>`}</tbody>
    </table></div></div>
    <div class="panel"><div class="panel-head"><h3>By Channel / Payment</h3></div><div class="panel-body" style="font-size:12.5px;">
      <div class="dim" style="margin-bottom:4px;">Channel</div>
      ${Object.entries(byChannel).map(([c,v])=>`<div class="tot-row"><span>${c}</span><span class="num">${fmtMoney(v)}</span></div>`).join("")||'<div class="empty">No data.</div>'}
      <div class="dim" style="margin:10px 0 4px 0;">Payment Method</div>
      ${Object.entries(byPay).map(([c,v])=>`<div class="tot-row"><span>${c}</span><span class="num">${fmtMoney(v)}</span></div>`).join("")||'<div class="empty">No data.</div>'}
    </div></div>
  </div>`;
}

/* ==================================================================
   SETTINGS
================================================================== */
function renderSettings(){
  const s = state.settings;
  return `
  <div class="grid g2">
    <div class="panel"><div class="panel-head"><h3>Restaurant Details</h3></div><div class="panel-body">
      <div class="field"><label>Restaurant Name</label><input type="text" id="stName" value="${esc(s.restaurantName)}"></div>
      <div class="field"><label>Address</label><input type="text" id="stAddress" value="${esc(s.address)}"></div>
      <div class="field-row"><div class="field"><label>Phone</label><input type="text" id="stPhone" value="${esc(s.phone)}"></div>
      <div class="field"><label>Tax ID</label><input type="text" id="stTaxId" value="${esc(s.taxId||'')}"></div></div>
      <div class="field-row"><div class="field"><label>Currency Symbol</label><input type="text" id="stCurrency" value="${esc(s.currencySymbol)}"></div>
      <div class="field"><label>Order Number Prefix</label><input type="text" id="stPrefix" value="${esc(s.orderPrefix)}"></div></div>
    </div></div>

    <div class="panel"><div class="panel-head"><h3>Charges</h3></div><div class="panel-body">
      <div class="checkbox-row" style="margin-bottom:8px;"><input type="checkbox" id="stEnableTax" ${s.enableTax?'checked':''}><label style="margin:0;">Enable Tax</label></div>
      <div class="field"><label>Tax Rate %</label><input type="number" id="stTaxRate" value="${s.taxRate}" min="0"></div>
      <div class="checkbox-row" style="margin:8px 0;"><input type="checkbox" id="stEnableService" ${s.enableService?'checked':''}><label style="margin:0;">Enable Service Charge</label></div>
      <div class="field"><label>Default Service Charge %</label><input type="number" id="stServiceRate" value="${s.serviceChargeRate}" min="0"></div>
      <div class="field"><label>Cashier Name</label><input type="text" id="stCashier" value="${esc(s.cashierName||'')}"></div>
    </div></div>

    <div class="panel"><div class="panel-head"><h3>Printing</h3></div><div class="panel-body">
      <div class="field"><label>Thermal Printer Width</label><select id="stPrinterWidth"><option value="58mm" ${s.printerWidth==='58mm'?'selected':''}>58mm</option><option value="80mm" ${s.printerWidth==='80mm'?'selected':''}>80mm</option></select></div>
      <div class="field"><label>Receipt Footer Message</label><textarea id="stFooter" rows="2">${esc(s.receiptFooter||'')}</textarea></div>
    </div></div>

    <div class="panel"><div class="panel-head"><h3>Inventory</h3></div><div class="panel-body">
      <div class="field"><label>Costing Method</label><select id="stCosting" disabled><option>Weighted Average</option></select></div>
      <div class="field"><label>Low-Stock Expiry Alert (days before)</label><input type="number" id="stExpiryDays" value="${s.lowStockGlobalDays}" min="0"></div>
    </div></div>
  </div>
  <div class="btn-row" style="margin-top:16px;"><button class="btn primary" id="saveSettingsBtn">Save Settings</button></div>

  <div class="section-title">Delivery Platforms &amp; Commission</div>
  <div class="panel"><div class="tbl-wrap"><table>
    <thead><tr><th>Platform</th><th class="num">Commission %</th><th class="num">Fixed Commission</th><th class="num">Tax on Commission %</th><th>Notes</th><th></th></tr></thead>
    <tbody>
    ${state.platforms.map(p=>`<tr>
      <td>${esc(p.name)}</td>
      <td class="num"><input type="number" data-plat-field="commissionPercent" data-plat-id="${p.id}" value="${p.commissionPercent}" style="width:80px;text-align:right;" min="0"></td>
      <td class="num"><input type="number" data-plat-field="fixedCommission" data-plat-id="${p.id}" value="${p.fixedCommission}" style="width:90px;text-align:right;" min="0"></td>
      <td class="num"><input type="number" data-plat-field="taxOnCommission" data-plat-id="${p.id}" value="${p.taxOnCommission}" style="width:90px;text-align:right;" min="0"></td>
      <td><input type="text" data-plat-field="notes" data-plat-id="${p.id}" value="${esc(p.notes||'')}"></td>
      <td><button class="btn sm ghost" data-save-plat="${p.id}">Save</button></td>
    </tr>`).join("")}
    </tbody></table></div></div>

  <div class="section-title">Data &amp; Backup</div>
  <div class="panel"><div class="panel-body">
    <div class="btn-row">
      <button class="btn ghost" id="exportBackupBtn">Export Full Backup (JSON)</button>
      <label class="btn ghost" style="position:relative;overflow:hidden;">Import Backup<input type="file" id="importBackupInput" accept=".json" style="position:absolute;inset:0;opacity:0;cursor:pointer;"></label>
      <button class="btn ghost" id="exportSalesCsvBtn">Export Sales CSV</button>
      <button class="btn ghost" id="exportInvCsvBtn2">Export Inventory CSV</button>
      <button class="btn ghost" id="exportPurchCsvBtn2">Export Purchases CSV</button>
      <button class="btn ghost" id="exportExpCsvBtn2">Export Expenses CSV</button>
    </div>
    <div class="foot-note">All data is stored locally to your account and persists across sessions. Export a backup periodically to keep an offline copy.</div>
  </div></div>
  `;
}

/* ==================================================================
   MODAL SYSTEM
================================================================== */
function openModal(cfg){
  document.querySelectorAll('.modal-backdrop').forEach(el=>el.remove());
  view.modal = cfg;
  render();
}
function closeModal(){
  view.modal = null;
  document.querySelectorAll('.modal-backdrop').forEach(el=>el.remove());
}
function renderModal(){
  const cfg = view.modal;
  const wrap = document.createElement('div');
  wrap.className='modal-backdrop';
  wrap.id='modalBackdrop';
  wrap.innerHTML = `
    <div class="modal ${cfg.wide?'wide':''}">
      <div class="modal-head"><h3>${cfg.title}</h3><button class="modal-close" id="modalCloseBtn">✕</button></div>
      <div class="modal-body">${cfg.body}</div>
      <div class="modal-foot">${cfg.foot}</div>
    </div>`;
  document.body.appendChild(wrap);
  const closeBtn = wrap.querySelector('#modalCloseBtn');
  if(closeBtn) closeBtn.addEventListener('click', e=>{ e.preventDefault(); e.stopPropagation(); closeModal(); });
  wrap.addEventListener('click', e=>{ if(e.target===wrap) closeModal(); });
  wrap.querySelectorAll('[data-modal-close]').forEach(btn=>btn.addEventListener('click', e=>{ e.preventDefault(); e.stopPropagation(); closeModal(); }));
  if(cfg.onMount) cfg.onMount(wrap);
}

/* ==================================================================
   PRINTING
================================================================== */
function printDoc(html){
  document.getElementById('print-area').innerHTML = `<div class="print-doc">${html}</div>`;
  document.body.classList.add('printing');
  setTimeout(()=>{ window.print(); setTimeout(()=>document.body.classList.remove('printing'), 300); }, 50);
}
function kotHTML(order){
  return `
  <div class="center bold" style="font-size:14px;">KITCHEN ORDER TICKET</div>
  <div class="center" style="font-size:11px;">${esc(state.settings.restaurantName)}</div>
  <hr>
  <table><tr><td>Order #</td><td class="right bold">${order.orderNumber}</td></tr>
  <tr><td>Date</td><td class="right">${fmtDate(order.date)}</td></tr>
  <tr><td>Time</td><td class="right">${order.time}</td></tr>
  <tr><td>Channel</td><td class="right">${order.channel}</td></tr></table>
  <hr>
  ${order.items.map(it=>`<div style="margin-bottom:6px;"><b>${it.qty} × ${esc(it.name)}</b>${it.notes?`<div style="padding-left:10px;">- ${esc(it.notes)}</div>`:''}</div>`).join("")}
  ${order.notes?`<hr><div>Kitchen notes: ${esc(order.notes)}</div>`:''}
  <hr>
  <div class="center" style="font-size:10px;">Printed ${new Date().toLocaleString()}</div>
  `;
}
function receiptHTML(order){
  return `
  <div class="center bold" style="font-size:14px;">${esc(state.settings.restaurantName)}</div>
  <div class="center" style="font-size:10px;">${esc(state.settings.address||'')}</div>
  <div class="center" style="font-size:10px;">${esc(state.settings.phone||'')}</div>
  <hr>
  <table>
  <tr><td>Order #</td><td class="right">${order.orderNumber}</td></tr>
  <tr><td>Date/Time</td><td class="right">${fmtDate(order.date)} ${order.time}</td></tr>
  <tr><td>Channel</td><td class="right">${order.channel}</td></tr>
  ${order.customerName?`<tr><td>Customer</td><td class="right">${esc(order.customerName)}</td></tr>`:''}
  ${order.customerPhone?`<tr><td>Phone</td><td class="right">${esc(order.customerPhone)}</td></tr>`:''}
  ${order.address?`<tr><td colspan="2">Address: ${esc(order.address)}</td></tr>`:''}
  </table>
  <hr>
  <table>
  ${order.items.map(it=>`<tr><td>${it.qty}× ${esc(it.name)}</td><td class="right">${fmtMoney(it.price*it.qty)}</td></tr>`).join("")}
  </table>
  <hr>
  <table>
  <tr><td>Subtotal</td><td class="right">${fmtMoney(order.subtotal)}</td></tr>
  <tr><td>Discount</td><td class="right">-${fmtMoney(order.discountAmount)}</td></tr>
  ${order.taxAmount?`<tr><td>Tax</td><td class="right">${fmtMoney(order.taxAmount)}</td></tr>`:''}
  ${order.serviceAmount?`<tr><td>Service</td><td class="right">${fmtMoney(order.serviceAmount)}</td></tr>`:''}
  ${order.deliveryCharge?`<tr><td>Delivery</td><td class="right">${fmtMoney(order.deliveryCharge)}</td></tr>`:''}
  ${order.tip?`<tr><td>Tip</td><td class="right">${fmtMoney(order.tip)}</td></tr>`:''}
  <tr><td class="bold">TOTAL</td><td class="right bold">${fmtMoney(order.total)}</td></tr>
  <tr><td>Payment</td><td class="right">${order.paymentMethod}</td></tr>
  </table>
  <hr>
  <div class="center" style="font-size:11px;">${esc(state.settings.receiptFooter||'')}</div>
  `;
}
function packingSlipHTML(order){
  return `
  <div class="center bold" style="font-size:14px;">PACKING / DELIVERY SLIP</div>
  <hr>
  <table>
  <tr><td>Order #</td><td class="right">${order.orderNumber}</td></tr>
  <tr><td>Platform</td><td class="right">${order.channel}</td></tr>
  <tr><td>Customer</td><td class="right">${esc(order.customerName||'—')}</td></tr>
  <tr><td>Phone</td><td class="right">${esc(order.customerPhone||'—')}</td></tr>
  <tr><td colspan="2">Address: ${esc(order.address||'—')}</td></tr>
  </table>
  <hr>
  <table>${order.items.map(it=>`<tr><td>${it.qty}× ${esc(it.name)}</td></tr>${it.notes?`<tr><td style="padding-left:10px;">- ${esc(it.notes)}</td></tr>`:''}`).join("")}</table>
  <hr>
  <table><tr><td>Payment Status</td><td class="right">${order.paymentMethod}</td></tr><tr><td class="bold">Total Due</td><td class="right bold">${fmtMoney(order.total)}</td></tr></table>
  `;
}
function plPrintHTML(){
  const range=view.plRange, custom=view.plCustom;
  const orders = state.orders.filter(o=>o.status!=="Cancelled" && inRange(o.date,range,custom));
  const expenses = state.expenses.filter(e=>inRange(e.date,range,custom));
  const grossSales = orders.reduce((s,o)=>s+o.subtotal,0);
  const discounts = orders.reduce((s,o)=>s+o.discountAmount,0);
  const netSales = grossSales-discounts;
  const cogs = orders.reduce((s,o)=>s+(o.cogs||0),0);
  const grossProfit = netSales-cogs;
  const commission = orders.reduce((s,o)=>s+o.commission,0);
  const opex = expenses.reduce((s,e)=>s+Number(e.amount),0);
  const netProfit = grossProfit-commission-opex;
  return `
  <div class="center bold" style="font-size:14px;">${esc(state.settings.restaurantName)}</div>
  <div class="center">Profit &amp; Loss Report — ${range}</div>
  <hr>
  <table>
  <tr><td>Gross Sales</td><td class="right">${fmtMoney(grossSales)}</td></tr>
  <tr><td>Discounts</td><td class="right">-${fmtMoney(discounts)}</td></tr>
  <tr><td class="bold">Net Sales</td><td class="right bold">${fmtMoney(netSales)}</td></tr>
  <tr><td>COGS</td><td class="right">-${fmtMoney(cogs)}</td></tr>
  <tr><td class="bold">Gross Profit</td><td class="right bold">${fmtMoney(grossProfit)}</td></tr>
  <tr><td>Commissions</td><td class="right">-${fmtMoney(commission)}</td></tr>
  <tr><td>Expenses</td><td class="right">-${fmtMoney(opex)}</td></tr>
  <tr><td class="bold">NET PROFIT</td><td class="right bold">${fmtMoney(netProfit)}</td></tr>
  </table>`;
}

/* ==================================================================
   CSV / BACKUP
================================================================== */
function downloadFile(filename, content, type){
  const blob = new Blob([content], {type:type||'text/plain'});
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob); a.download = filename;
  document.body.appendChild(a); a.click(); a.remove();
}
function toCSV(rows){
  return rows.map(r=>r.map(c=>{
    const s = c==null?"":String(c);
    return /[",\n]/.test(s) ? '"'+s.replace(/"/g,'""')+'"' : s;
  }).join(",")).join("\n");
}
function exportInventoryCSV(){
  const rows = [["Name","SKU","Category","Unit","Current Stock","Min Stock","Avg Cost","Value","Supplier","Expiry"]];
  state.ingredients.forEach(i=>rows.push([i.name,i.sku,i.category,i.unit,i.currentStock,i.minStock,i.avgCost,(i.currentStock*i.avgCost).toFixed(2),i.supplier,i.expiryDate]));
  downloadFile("inventory.csv", toCSV(rows), "text/csv");
}
function exportSalesCSV(){
  const rows = [["Order#","Date","Time","Channel","Customer","Payment","Subtotal","Discount","Commission","COGS","Total","Status"]];
  state.orders.forEach(o=>rows.push([o.orderNumber,o.date,o.time,o.channel,o.customerName,o.paymentMethod,o.subtotal,o.discountAmount,o.commission,o.cogs,o.total,o.status]));
  downloadFile("sales.csv", toCSV(rows), "text/csv");
}
function exportPurchasesCSV(){
  const rows = [["Date","Invoice","Supplier","Ingredient","Qty","Unit","Price/Unit","Total","Payment Status"]];
  state.purchases.forEach(p=>rows.push([p.date,p.invoiceNumber,supplierName(p.supplierId),(getIngredient(p.ingredientId)||{}).name,p.qty,p.unit,p.pricePerUnit,p.total,p.paymentStatus]));
  downloadFile("purchases.csv", toCSV(rows), "text/csv");
}
function exportExpensesCSV(){
  const rows = [["Date","Category","Description","Amount","Payment","Vendor"]];
  state.expenses.forEach(e=>rows.push([e.date,e.category,e.description,e.amount,e.paymentMethod,e.supplier]));
  downloadFile("expenses.csv", toCSV(rows), "text/csv");
}
function exportBackup(){ downloadFile("cloud-kitchen-backup-"+todayISO()+".json", JSON.stringify(state,null,2), "application/json"); }

/* ==================================================================
   EVENT BINDING
================================================================== */
function bindGlobalEvents(){
  const app = document.getElementById('app');

  app.querySelectorAll('[data-nav]').forEach(el=>el.onclick = ()=>{ view.nav = el.getAttribute('data-nav'); render(); });

  const refreshBtn=document.getElementById('refreshDataBtn');
  if(refreshBtn) refreshBtn.onclick=refreshData;
  const resetBtn=document.getElementById('resetPageBtn');
  if(resetBtn) resetBtn.onclick=resetCurrentPage;
  const freshBtn=document.getElementById('startFreshBtn');
  if(freshBtn) freshBtn.onclick=startFresh;

  /* ---- Dashboard / generic order open ---- */
  app.querySelectorAll('[data-open-order]').forEach(el=>el.onclick=()=>openOrderModal(el.getAttribute('data-open-order')));

  if(view.nav==="pos") bindPOSEvents(app);
  if(view.nav==="orders") bindOrdersEvents(app);
  if(view.nav==="menu") bindMenuEvents(app);
  if(view.nav==="recipes") bindRecipesEvents(app);
  if(view.nav==="inventory") bindInventoryEvents(app);
  if(view.nav==="purchases") bindPurchasesEvents(app);
  if(view.nav==="suppliers") bindSuppliersEvents(app);
  if(view.nav==="expenses") bindExpensesEvents(app);
  if(view.nav==="waste") bindWasteEvents(app);
  if(view.nav==="pl") bindPLEvents(app);
  if(view.nav==="reports") bindReportsEvents(app);
  if(view.nav==="settings") bindSettingsEvents(app);
}

/* ---- POS ---- */
function bindPOSEvents(app){
  app.querySelectorAll('[data-cat]').forEach(el=>el.onclick=()=>{ view.posCatFilter = el.getAttribute('data-cat'); render(); });
  app.querySelectorAll('[data-add-item]').forEach(el=>el.onclick=()=>{
    const m = getMenuItem(el.getAttribute('data-add-item'));
    if(!m || !m.available) return;
    const existing = view.posCart.find(l=>l.menuItemId===m.id && !l.notes);
    if(existing) existing.qty++;
    else view.posCart.push({menuItemId:m.id, name:m.name, price:m.price, qty:1, notes:""});
    render();
  });
  app.querySelectorAll('[data-qty-inc]').forEach(el=>el.onclick=()=>{ view.posCart[+el.getAttribute('data-qty-inc')].qty++; render(); });
  app.querySelectorAll('[data-qty-dec]').forEach(el=>el.onclick=()=>{
    const idx=+el.getAttribute('data-qty-dec'); view.posCart[idx].qty--; if(view.posCart[idx].qty<=0) view.posCart.splice(idx,1); render();
  });
  app.querySelectorAll('[data-remove-line]').forEach(el=>el.onclick=()=>{ view.posCart.splice(+el.getAttribute('data-remove-line'),1); render(); });
  app.querySelectorAll('[data-line-note]').forEach(el=>el.onchange=()=>{ view.posCart[+el.getAttribute('data-line-note')].notes = el.value; });

  const bind=(id,key,transform)=>{ const el=document.getElementById(id); if(el) el.onchange=()=>{ view.posOrder[key] = transform?transform(el.value):el.value; render(); }; };
  bind('posChannel','channel'); bind('posCustName','customerName'); bind('posCustPhone','customerPhone');
  bind('posAddress','address'); bind('posNotes','notes'); bind('posDiscType','discountType');
  bind('posDiscVal','discountValue',Number); bind('posDelivery','deliveryCharge',Number);
  bind('posTip','tip',Number); bind('posPayment','paymentMethod'); bind('posCashReceived','cashReceived',Number);

  const clearBtn = document.getElementById('clearCartBtn');
  if(clearBtn) clearBtn.onclick = ()=>{ view.posCart=[]; view.posOrder={}; render(); };

  const placeBtn = document.getElementById('placeOrderBtn');
  if(placeBtn) placeBtn.onclick = ()=>placeOrder();
}
function placeOrder(){
  const cart = view.posCart;
  if(!cart.length) return;
  const o = view.posOrder;
  const opts = {
    channel:o.channel||"Direct", discountType:o.discountType||"percent", discountValue:o.discountValue||0,
    deliveryCharge:o.deliveryCharge||0, tip:o.tip||0,
    enableTax:state.settings.enableTax, taxRate:state.settings.taxRate,
    enableService:state.settings.enableService, serviceRate:state.settings.serviceChargeRate,
  };
  const totals = calcOrderTotals(cart, opts);
  const order = {
    id:uid('ord'), orderNumber:nextOrderNumber(), date:todayISO(), time:nowTimeStr(),
    channel:opts.channel, customerName:o.customerName||"", customerPhone:o.customerPhone||"",
    address:o.address||"", notes:o.notes||"", paymentMethod:o.paymentMethod||"Cash",
    items: cart.map(l=>({menuItemId:l.menuItemId, name:l.name, price:l.price, qty:l.qty, notes:l.notes||""})),
    discountType:opts.discountType, discountValue:opts.discountValue,
    subtotal:totals.subtotal, discountAmount:totals.discountAmount, commission:totals.commission,
    taxAmount:totals.taxAmount, serviceAmount:totals.serviceAmount, deliveryCharge:totals.deliveryCharge,
    tip:totals.tip, total:totals.total, status:"Accepted", inventoryDeducted:false, cogs:0,
    cashReceived:o.cashReceived||0
  };
  mutate(()=>{
    deductInventoryForOrder(order);
    state.orders.unshift(order);
    view.posCart = []; view.posOrder = {};
  });
  toast("Order "+order.orderNumber+" sent to kitchen");
  openOrderModal(order.id);
}

/* ---- Order modal / history ---- */
function openOrderModal(id){
  const order = state.orders.find(o=>o.id===id);
  if(!order) return;
  openModal({
    title:"Order "+order.orderNumber, wide:true,
    body:orderDetailHTML(order),
    foot:`<button class="btn ghost" id="modalCancelClose">Close</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#modalCancelClose').onclick=closeModal;
      wrap.querySelector('#ordStatusSelect').onchange=(e)=>{
        mutate(()=>{
          const newStatus = e.target.value;
          const wasDeducted = order.inventoryDeducted;
          if(newStatus==="Cancelled" && wasDeducted) restoreInventoryForOrder(order);
          if(newStatus!=="Cancelled" && !wasDeducted && order.status==="Cancelled") deductInventoryForOrder(order);
          order.status = newStatus;
        });
        openOrderModal(id);
      };
      const printKot = wrap.querySelector('[data-print-kot]'); if(printKot) printKot.onclick=()=>printDoc(kotHTML(order));
      const printR = wrap.querySelector('[data-print-receipt]'); if(printR) printR.onclick=()=>printDoc(receiptHTML(order));
      const printP = wrap.querySelector('[data-print-packing]'); if(printP) printP.onclick=()=>printDoc(packingSlipHTML(order));
      const cancelBtn = wrap.querySelector('[data-cancel-order]');
      if(cancelBtn) cancelBtn.onclick=()=>{
        if(!confirm("Cancel this order and restock ingredients?")) return;
        mutate(()=>{ if(order.inventoryDeducted) restoreInventoryForOrder(order); order.status="Cancelled"; });
        closeModal(); toast("Order cancelled and inventory restored");
      };
    }
  });
}
function bindOrdersEvents(app){
  const bind=(id,key)=>{ const el=document.getElementById(id); if(el) el.oninput=()=>{ view.ordersFilter[key]=el.value; render(); }; };
  bind('ordSearch','q'); bind('ordChannel','channel'); bind('ordPayment','payment'); bind('ordStatus','status');
  bind('ordFrom','from'); bind('ordTo','to');
}

/* ---- Menu ---- */
function bindMenuEvents(app){
  const addBtn = document.getElementById('addMenuItemBtn');
  if(addBtn) addBtn.onclick = ()=>openMenuModal({available:true, recipe:[]});
  app.querySelectorAll('[data-edit-menu]').forEach(el=>el.onclick=()=>openMenuModal(getMenuItem(el.getAttribute('data-edit-menu'))));
  app.querySelectorAll('[data-toggle-avail]').forEach(el=>el.onclick=()=>{
    const m = getMenuItem(el.getAttribute('data-toggle-avail'));
    mutate(()=>{ m.available = !m.available; });
  });
  app.querySelectorAll('[data-delete-menu]').forEach(el=>el.onclick=()=>{
    if(!confirm("Delete this menu item?")) return;
    const id = el.getAttribute('data-delete-menu');
    mutate(()=>{ state.menu = state.menu.filter(m=>m.id!==id); });
  });
}
function openMenuModal(item){
  const isNew = !item.id;
  const draft = JSON.parse(JSON.stringify(item));
  if(!draft.recipe) draft.recipe=[];
  openModal({
    title:isNew?"Add Menu Item":"Edit Menu Item", wide:true,
    body:menuFormHTML(draft),
    foot:`<button class="btn ghost" id="mCancel">Cancel</button><button class="btn primary" id="mSave">Save Item</button>`,
    onMount:(wrap)=>{
      function refreshCostPreview(){
        let cost=0;
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          const ingId = row.querySelector('.rIng').value, qty=Number(row.querySelector('.rQty').value)||0, unit=row.querySelector('.rUnit').value;
          const ing = getIngredient(ingId);
          if(ing) cost += convert(qty,unit,ing.unit)*ing.avgCost;
        });
        const price = Number(wrap.querySelector('#mfPrice').value)||0;
        const preview = wrap.querySelector('#mfCostPreview');
        if(preview) preview.textContent = `Food cost: ${fmtMoney(cost)} · Gross profit: ${fmtMoney(price-cost)} · Margin: ${price?((price-cost)/price*100).toFixed(1):0}%`;
      }
      function syncDomToDraft(){
        const rows = [];
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          rows.push({ingredientId:row.querySelector('.rIng').value, qty:Number(row.querySelector('.rQty').value)||0, unit:row.querySelector('.rUnit').value});
        });
        draft.recipe = rows;
      }
      function bindRecipeRowEvents(){
        wrap.querySelectorAll('[data-remove-recipe-line]').forEach(btn=>btn.onclick=()=>{
          syncDomToDraft();
          const idx=+btn.getAttribute('data-remove-recipe-line'); draft.recipe.splice(idx,1); rebuildRows();
        });
        wrap.querySelectorAll('.rIng,.rQty,.rUnit').forEach(inp=>inp.addEventListener('input',refreshCostPreview));
      }
      function rebuildRows(){
        wrap.querySelector('#recipeRows').innerHTML = draft.recipe.map((r,idx)=>recipeRowHTML(r,idx)).join("");
        bindRecipeRowEvents(); refreshCostPreview();
      }
      wrap.querySelector('#addRecipeLineBtn').onclick=()=>{
        syncDomToDraft();
        draft.recipe.push({ingredientId:state.ingredients[0].id, qty:0, unit:state.ingredients[0].unit});
        rebuildRows();
      };
      wrap.querySelector('#mfPrice').addEventListener('input', refreshCostPreview);
      bindRecipeRowEvents(); refreshCostPreview();
      wrap.querySelector('#mCancel').onclick = closeModal;
      wrap.querySelector('#mSave').onclick = ()=>{
        const name = wrap.querySelector('#mfName').value.trim();
        if(!name){ toast("Item name is required"); return; }
        const recipe = [];
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          recipe.push({ingredientId:row.querySelector('.rIng').value, qty:Number(row.querySelector('.rQty').value)||0, unit:row.querySelector('.rUnit').value});
        });
        const payload = {
          name, category:wrap.querySelector('#mfCategory').value.trim()||"Uncategorized",
          description:wrap.querySelector('#mfDesc').value, price:Number(wrap.querySelector('#mfPrice').value)||0,
          available: wrap.querySelector('#mfAvail').value==="1", prepNotes:wrap.querySelector('#mfPrep').value, recipe
        };
        mutate(()=>{
          if(isNew){ payload.id=uid('menu'); state.menu.push(payload); }
          else Object.assign(getMenuItem(item.id), payload);
        });
        closeModal(); toast("Menu item saved");
      };
    }
  });
}

/* ---- Recipes ---- */
function bindRecipesEvents(app){
  const addBtn = document.getElementById('addRecipeBtn');
  if(addBtn) addBtn.onclick = ()=>openNewRecipeFromScratch();

  app.querySelectorAll('[data-edit-recipe]').forEach(el=>{
    el.onclick=()=>openMenuModal(getMenuItem(el.getAttribute('data-edit-recipe')));
  });

  app.querySelectorAll('[data-delete-recipe]').forEach(el=>{
    el.onclick=()=>{
      const id = el.getAttribute('data-delete-recipe');
      const recipe = getMenuItem(id);
      if(!recipe) return;

      const usedInOrders = state.orders.some(o=>
        o.items && o.items.some(item=>item.menuItemId===id)
      );

      const warning = usedInOrders
        ? `Delete recipe "${recipe.name}"? This recipe has been used in existing orders. Existing order records will remain, but the recipe will no longer be available for future orders or food-cost calculations.`
        : `Delete recipe "${recipe.name}"? This cannot be undone.`;

      if(!confirm(warning)) return;

      mutate(()=>{
        state.menu = state.menu.filter(m=>m.id!==id);
      });
      toast(`Recipe "${recipe.name}" deleted`);
    };
  });
}

function openNewRecipeFromScratch(){
  const draft = {
    id:"",
    name:"",
    category:"Burgers",
    description:"",
    price:0,
    available:true,
    prepNotes:"",
    recipe:[]
  };
  openModal({
    title:"Add New Recipe From Scratch",
    wide:true,
    body:menuFormHTML(draft),
    foot:`<button class="btn ghost" id="newRecipeCancel">Cancel</button>
          <button class="btn primary" id="newRecipeSave">Create Recipe</button>`,
    onMount:(wrap)=>{
      function refreshCostPreview(){
        let cost=0;
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          const ingId=row.querySelector('.rIng').value;
          const q=Number(row.querySelector('.rQty').value)||0;
          const unit=row.querySelector('.rUnit').value;
          const ing=getIngredient(ingId);
          if(ing) cost += convert(q,unit,ing.unit)*ing.avgCost;
        });
        const price=Number(wrap.querySelector('#mfPrice').value)||0;
        const preview=wrap.querySelector('#mfCostPreview');
        if(preview){
          const profit=price-cost, margin=price?profit/price*100:0;
          preview.textContent=`Food cost: ${fmtMoney(cost)} · Gross profit: ${fmtMoney(profit)} · Margin: ${margin.toFixed(1)}%`;
        }
      }

      function syncRows(){
        draft.recipe=[];
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          const ingId=row.querySelector('.rIng').value;
          const q=Number(row.querySelector('.rQty').value)||0;
          const unit=row.querySelector('.rUnit').value;
          if(ingId && q>0) draft.recipe.push({ingredientId:ingId,qty:q,unit});
        });
      }

      function bindRows(){
        wrap.querySelectorAll('[data-remove-recipe-line]').forEach(btn=>btn.onclick=()=>{
          syncRows();
          const idx=Number(btn.getAttribute('data-remove-recipe-line'));
          draft.recipe.splice(idx,1);
          rebuild();
        });
        wrap.querySelectorAll('.rIng,.rQty,.rUnit').forEach(el=>{
          el.addEventListener('input',refreshCostPreview);
          el.addEventListener('change',refreshCostPreview);
        });
      }

      function rebuild(){
        wrap.querySelector('#recipeRows').innerHTML=draft.recipe.map((r,i)=>recipeRowHTML(r,i)).join("");
        bindRows();
        refreshCostPreview();
      }

      const addLine=wrap.querySelector('#addRecipeLineBtn');
      if(addLine) addLine.onclick=()=>{
        syncRows();
        const first=state.ingredients[0];
        if(!first){ toast("Add at least one ingredient in Inventory first."); return; }
        draft.recipe.push({ingredientId:first.id,qty:0,unit:first.unit});
        rebuild();
      };

      wrap.querySelector('#mfPrice').addEventListener('input',refreshCostPreview);
      bindRows();
      refreshCostPreview();

      wrap.querySelector('#newRecipeCancel').onclick=closeModal;
      wrap.querySelector('#newRecipeSave').onclick=()=>{
        const name=wrap.querySelector('#mfName').value.trim();
        const category=wrap.querySelector('#mfCategory').value.trim()||"Uncategorized";
        const price=Number(wrap.querySelector('#mfPrice').value)||0;
        if(!name){ toast("Recipe/Menu item name is required"); return; }
        if(price<0){ toast("Selling price cannot be negative"); return; }

        syncRows();
        if(!draft.recipe.length){
          toast("Add at least one ingredient line to the recipe.");
          return;
        }

        const payload={
          id:uid('menu'),
          name,
          category,
          description:wrap.querySelector('#mfDesc').value,
          price,
          available:wrap.querySelector('#mfAvail').value==="1",
          prepNotes:wrap.querySelector('#mfPrep').value,
          recipe:JSON.parse(JSON.stringify(draft.recipe))
        };

        mutate(()=>state.menu.push(payload));
        closeModal();
        toast(`New recipe "${name}" created. Existing recipes were not changed.`);
      };
    }
  });
}

/* ---- Inventory ---- */
function bindInventoryEvents(app){
  const addBtn = document.getElementById('addIngredientBtn');
  if(addBtn) addBtn.onclick = ()=>openIngredientModal({});
  app.querySelectorAll('[data-edit-ing]').forEach(el=>el.onclick=()=>openIngredientModal(getIngredient(el.getAttribute('data-edit-ing'))));
  app.querySelectorAll('[data-adjust-ing]').forEach(el=>el.onclick=()=>openAdjustModal(getIngredient(el.getAttribute('data-adjust-ing'))));
  const sortSel = document.getElementById('invSortSelect'); if(sortSel) sortSel.onchange=()=>{ view.invSort=sortSel.value; render(); };
  const exportBtn = document.getElementById('exportInvCsv'); if(exportBtn) exportBtn.onclick=exportInventoryCSV;
}
function openIngredientModal(ing){
  const isNew = !ing.id;
  const draft = Object.assign({name:"",sku:"",category:"",unit:"g",currentStock:0,minStock:0,reorderLevel:0,avgCost:0,supplier:"",expiryDate:"",batchNumber:"",storageLocation:""}, ing);
  openModal({
    title:isNew?"Add Ingredient":"Edit Ingredient",
    body:`
    <div class="field-row"><div class="field"><label>Ingredient Name</label><input type="text" id="ifName" value="${esc(draft.name)}"></div>
    <div class="field"><label>SKU / Code</label><input type="text" id="ifSku" value="${esc(draft.sku)}"></div></div>
    <div class="field-row"><div class="field"><label>Category</label><input type="text" id="ifCategory" value="${esc(draft.category)}"></div>
    <div class="field"><label>Unit of Measure</label><select id="ifUnit">${UNITS.map(u=>`<option value="${u}" ${draft.unit===u?'selected':''}>${u}</option>`).join("")}</select></div></div>
    <div class="field-row"><div class="field"><label>Opening / Current Stock</label><input type="number" id="ifStock" value="${draft.currentStock}" ${!isNew?'readonly':''}></div>
    <div class="field"><label>Minimum Stock Level</label><input type="number" id="ifMin" value="${draft.minStock}"></div></div>
    <div class="field-row"><div class="field"><label>Reorder Level</label><input type="number" id="ifReorder" value="${draft.reorderLevel}"></div>
    <div class="field"><label>Average Cost / Unit</label><input type="number" id="ifCost" value="${draft.avgCost}" ${!isNew?'readonly':''}></div></div>
    <div class="field-row"><div class="field"><label>Supplier</label><input type="text" id="ifSupplier" value="${esc(draft.supplier)}"></div>
    <div class="field"><label>Storage Location</label><input type="text" id="ifStorage" value="${esc(draft.storageLocation)}"></div></div>
    <div class="field-row"><div class="field"><label>Expiry Date</label><input type="date" id="ifExpiry" value="${draft.expiryDate}"></div>
    <div class="field"><label>Batch Number</label><input type="text" id="ifBatch" value="${esc(draft.batchNumber)}"></div></div>
    ${!isNew?'<div class="foot-note">Stock and cost update automatically through purchases, sales and adjustments — use "Adjust" from the inventory list to change stock directly.</div>':''}
    `,
    foot:`<button class="btn ghost" id="iCancel">Cancel</button><button class="btn primary" id="iSave">Save Ingredient</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#iCancel').onclick=closeModal;
      wrap.querySelector('#iSave').onclick=()=>{
        const name = wrap.querySelector('#ifName').value.trim();
        if(!name){ toast("Name is required"); return; }
        const payload = {
          name, sku:wrap.querySelector('#ifSku').value, category:wrap.querySelector('#ifCategory').value,
          unit:wrap.querySelector('#ifUnit').value, minStock:Number(wrap.querySelector('#ifMin').value)||0,
          reorderLevel:Number(wrap.querySelector('#ifReorder').value)||0, supplier:wrap.querySelector('#ifSupplier').value,
          storageLocation:wrap.querySelector('#ifStorage').value, expiryDate:wrap.querySelector('#ifExpiry').value,
          batchNumber:wrap.querySelector('#ifBatch').value,
        };
        mutate(()=>{
          if(isNew){
            payload.id=uid('ing'); payload.currentStock=Number(wrap.querySelector('#ifStock').value)||0;
            payload.avgCost=Number(wrap.querySelector('#ifCost').value)||0; payload.lastCost=payload.avgCost; payload.openingStock=payload.currentStock;
            state.ingredients.push(payload);
            logMovement(payload.id,"Opening Stock",payload.currentStock,"","Initial stock");
          } else Object.assign(getIngredient(ing.id), payload);
        });
        closeModal(); toast("Ingredient saved");
      };
    }
  });
}
function openAdjustModal(ing){
  openModal({
    title:"Adjust Stock — "+ing.name,
    body:`
    <div class="card" style="margin-bottom:14px;"><div class="faint" style="font-size:11px;">Current Stock</div><div class="mono" style="font-size:18px;">${fmtNum(ing.currentStock,2)} ${ing.unit}</div></div>
    <div class="field"><label>New Stock Quantity</label><input type="number" id="ajNew" value="${ing.currentStock}"></div>
    <div class="field"><label>Reason</label><input type="text" id="ajReason" placeholder="e.g. physical count correction"></div>
    `,
    foot:`<button class="btn ghost" id="ajCancel">Cancel</button><button class="btn primary" id="ajSave">Apply Adjustment</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#ajCancel').onclick=closeModal;
      wrap.querySelector('#ajSave').onclick=()=>{
        const newVal = Number(wrap.querySelector('#ajNew').value);
        const diff = newVal - ing.currentStock;
        mutate(()=>{
          ing.currentStock = newVal;
          logMovement(ing.id,"Manual Adjustment",diff,"",wrap.querySelector('#ajReason').value||"Manual adjustment");
        });
        closeModal(); toast("Stock adjusted");
      };
    }
  });
}

/* ---- Purchases ---- */
function bindPurchasesEvents(app){
  const addBtn = document.getElementById('addPurchaseBtn'); if(addBtn) addBtn.onclick=openPurchaseModal;
  const exportBtn = document.getElementById('exportPurchCsv'); if(exportBtn) exportBtn.onclick=exportPurchasesCSV;
}
function openPurchaseModal(){
  openModal({
    title:"Record Purchase",
    body:purchaseFormHTML(),
    foot:`<button class="btn ghost" id="pCancel">Cancel</button><button class="btn primary" id="pSave">Save Purchase</button>`,
    onMount:(wrap)=>{
      function updateTotal(){
        const qty=Number(wrap.querySelector('#pfQty').value)||0, price=Number(wrap.querySelector('#pfPrice').value)||0;
        wrap.querySelector('#pfTotal').value = (qty*price).toFixed(2);
      }
      wrap.querySelector('#pfQty').addEventListener('input',updateTotal);
      wrap.querySelector('#pfPrice').addEventListener('input',updateTotal);
      wrap.querySelector('#pCancel').onclick=closeModal;
      wrap.querySelector('#pSave').onclick=()=>{
        const ingredientId = wrap.querySelector('#pfIngredient').value;
        const qty = Number(wrap.querySelector('#pfQty').value)||0;
        const unit = wrap.querySelector('#pfUnit').value;
        const pricePerUnit = Number(wrap.querySelector('#pfPrice').value)||0;
        if(qty<=0){ toast("Enter a quantity greater than zero"); return; }
        const ing = getIngredient(ingredientId);
        const purchase = {
          id:uid('pur'), date:wrap.querySelector('#pfDate').value||todayISO(), invoiceNumber:wrap.querySelector('#pfInvoice').value,
          supplierId:wrap.querySelector('#pfSupplier').value, ingredientId, qty, unit, pricePerUnit, total:qty*pricePerUnit,
          expiryDate:wrap.querySelector('#pfExpiry').value, paymentStatus:wrap.querySelector('#pfPayStatus').value, notes:wrap.querySelector('#pfNotes').value
        };
        mutate(()=>{
          const factor = UNIT_FAMILY[unit]===UNIT_FAMILY[ing.unit] ? UNIT_TO_BASE[unit]/UNIT_TO_BASE[ing.unit] : 1;
          const convQty = qty*factor;
          const pricePerIngUnit = factor? pricePerUnit/factor : pricePerUnit;
          const existingValue = ing.currentStock*ing.avgCost;
          const newStock = ing.currentStock+convQty;
          ing.avgCost = newStock>0 ? (existingValue+convQty*pricePerIngUnit)/newStock : pricePerIngUnit;
          ing.lastCost = pricePerIngUnit;
          ing.currentStock = newStock;
          if(purchase.expiryDate) ing.expiryDate = purchase.expiryDate;
          if(purchase.supplierId) ing.supplier = supplierName(purchase.supplierId);
          state.purchases.unshift(purchase);
          logMovement(ing.id,"Purchase",convQty,purchase.invoiceNumber||purchase.id,"Purchased "+qty+" "+unit);
        });
        closeModal(); toast("Purchase recorded — inventory updated");
      };
    }
  });
}

/* ---- Suppliers ---- */
function bindSuppliersEvents(app){
  const addBtn = document.getElementById('addSupplierBtn'); if(addBtn) addBtn.onclick=()=>openSupplierModal({});
  app.querySelectorAll('[data-edit-supplier]').forEach(el=>el.onclick=()=>openSupplierModal(state.suppliers.find(s=>s.id===el.getAttribute('data-edit-supplier'))));
  app.querySelectorAll('[data-delete-supplier]').forEach(el=>el.onclick=()=>{
    if(!confirm("Delete this supplier?")) return;
    const id=el.getAttribute('data-delete-supplier');
    mutate(()=>{ state.suppliers = state.suppliers.filter(s=>s.id!==id); });
  });
}
function openSupplierModal(s){
  const isNew = !s.id;
  openModal({
    title:isNew?"Add Supplier":"Edit Supplier",
    body:supplierFormHTML(s),
    foot:`<button class="btn ghost" id="sCancel">Cancel</button><button class="btn primary" id="sSave">Save Supplier</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#sCancel').onclick=closeModal;
      wrap.querySelector('#sSave').onclick=()=>{
        const name = wrap.querySelector('#sfName').value.trim();
        if(!name){ toast("Supplier name is required"); return; }
        const payload = {
          name, contact:wrap.querySelector('#sfContact').value, phone:wrap.querySelector('#sfPhone').value,
          email:wrap.querySelector('#sfEmail').value, address:wrap.querySelector('#sfAddress').value,
          itemsSupplied:wrap.querySelector('#sfItems').value, paymentTerms:wrap.querySelector('#sfTerms').value, notes:wrap.querySelector('#sfNotes').value
        };
        mutate(()=>{ if(isNew){ payload.id=uid('sup'); state.suppliers.push(payload); } else Object.assign(s,payload); });
        closeModal(); toast("Supplier saved");
      };
    }
  });
}

/* ---- Expenses ---- */
function bindExpensesEvents(app){
  const addBtn = document.getElementById('addExpenseBtn'); if(addBtn) addBtn.onclick=openExpenseModal;
  const exportBtn = document.getElementById('exportExpCsv'); if(exportBtn) exportBtn.onclick=exportExpensesCSV;
  app.querySelectorAll('[data-delete-expense]').forEach(el=>el.onclick=()=>{
    if(!confirm("Delete this expense?")) return;
    const id=el.getAttribute('data-delete-expense');
    mutate(()=>{ state.expenses = state.expenses.filter(e=>e.id!==id); });
  });
}
function openExpenseModal(){
  openModal({
    title:"Add Expense", body:expenseFormHTML(),
    foot:`<button class="btn ghost" id="eCancel">Cancel</button><button class="btn primary" id="eSave">Save Expense</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#eCancel').onclick=closeModal;
      wrap.querySelector('#eSave').onclick=()=>{
        const amount = Number(wrap.querySelector('#efAmount').value)||0;
        if(amount<=0){ toast("Enter an amount greater than zero"); return; }
        const exp = {
          id:uid('exp'), date:wrap.querySelector('#efDate').value||todayISO(), category:wrap.querySelector('#efCategory').value,
          description:wrap.querySelector('#efDesc').value, amount, paymentMethod:wrap.querySelector('#efPayment').value,
          supplier:wrap.querySelector('#efSupplier').value, notes:wrap.querySelector('#efNotes').value,
          receiptRef:wrap.querySelector('#efRef').value, recurring:wrap.querySelector('#efRecurring').checked
        };
        mutate(()=>{ state.expenses.unshift(exp); });
        closeModal(); toast("Expense recorded");
      };
    }
  });
}

/* ---- Waste ---- */
function bindWasteEvents(app){
  const addBtn = document.getElementById('addWasteBtn'); if(addBtn) addBtn.onclick=openWasteModal;
}
function openWasteModal(){
  openModal({
    title:"Log Waste", body:wasteFormHTML(),
    foot:`<button class="btn ghost" id="wCancel">Cancel</button><button class="btn primary" id="wSave">Save & Deduct Stock</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#wCancel').onclick=closeModal;
      wrap.querySelector('#wSave').onclick=()=>{
        const ingredientId = wrap.querySelector('#wfIngredient').value;
        const qty = Number(wrap.querySelector('#wfQty').value)||0;
        const unit = wrap.querySelector('#wfUnit').value;
        if(qty<=0){ toast("Enter a quantity greater than zero"); return; }
        const ing = getIngredient(ingredientId);
        mutate(()=>{
          const convQty = convert(qty,unit,ing.unit);
          ing.currentStock -= convQty;
          const cost = convQty*ing.avgCost;
          state.waste.unshift({id:uid('wst'), date:wrap.querySelector('#wfDate').value||todayISO(), ingredientId, qty, unit, reason:wrap.querySelector('#wfReason').value, cost, notes:wrap.querySelector('#wfNotes').value});
          logMovement(ing.id,"Waste",-convQty,"",wrap.querySelector('#wfReason').value);
        });
        closeModal(); toast("Waste logged and inventory updated");
      };
    }
  });
}

/* ---- P&L / Reports ---- */
function bindPLEvents(app){
  app.querySelectorAll('[data-pl-range]').forEach(el=>el.onclick=()=>{ view.plRange=el.getAttribute('data-pl-range'); render(); });
  const from = document.getElementById('plFrom'), to=document.getElementById('plTo');
  if(from) from.onchange=()=>{ view.plCustom.from=from.value; render(); };
  if(to) to.onchange=()=>{ view.plCustom.to=to.value; render(); };
  const printBtn = document.getElementById('printPL'); if(printBtn) printBtn.onclick=()=>printDoc(plPrintHTML());
}
function bindReportsEvents(app){
  app.querySelectorAll('[data-rep-range]').forEach(el=>el.onclick=()=>{ view.repRange=el.getAttribute('data-rep-range'); render(); });
}

/* ---- Settings ---- */
function bindSettingsEvents(app){
  const saveBtn = document.getElementById('saveSettingsBtn');
  if(saveBtn) saveBtn.onclick=()=>{
    mutate(()=>{
      const s = state.settings;
      s.restaurantName = document.getElementById('stName').value;
      s.address = document.getElementById('stAddress').value;
      s.phone = document.getElementById('stPhone').value;
      s.taxId = document.getElementById('stTaxId').value;
      s.currencySymbol = document.getElementById('stCurrency').value||"Rs.";
      s.orderPrefix = document.getElementById('stPrefix').value||"ORD";
      s.enableTax = document.getElementById('stEnableTax').checked;
      s.taxRate = Number(document.getElementById('stTaxRate').value)||0;
      s.enableService = document.getElementById('stEnableService').checked;
      s.serviceChargeRate = Number(document.getElementById('stServiceRate').value)||0;
      s.cashierName = document.getElementById('stCashier').value;
      s.printerWidth = document.getElementById('stPrinterWidth').value;
      s.receiptFooter = document.getElementById('stFooter').value;
      s.lowStockGlobalDays = Number(document.getElementById('stExpiryDays').value)||2;
    });
    toast("Settings saved");
  };
  app.querySelectorAll('[data-save-plat]').forEach(btn=>btn.onclick=()=>{
    const id = btn.getAttribute('data-save-plat');
    const plat = state.platforms.find(p=>p.id===id);
    mutate(()=>{
      app.querySelectorAll(`[data-plat-id="${id}"]`).forEach(inp=>{
        const field = inp.getAttribute('data-plat-field');
        plat[field] = (field==="notes") ? inp.value : Number(inp.value)||0;
      });
    });
    toast("Platform settings saved");
  });
  const exp1=document.getElementById('exportBackupBtn'); if(exp1) exp1.onclick=exportBackup;
  const exp2=document.getElementById('exportSalesCsvBtn'); if(exp2) exp2.onclick=exportSalesCSV;
  const exp3=document.getElementById('exportInvCsvBtn2'); if(exp3) exp3.onclick=exportInventoryCSV;
  const exp4=document.getElementById('exportPurchCsvBtn2'); if(exp4) exp4.onclick=exportPurchasesCSV;
  const exp5=document.getElementById('exportExpCsvBtn2'); if(exp5) exp5.onclick=exportExpensesCSV;
  const imp = document.getElementById('importBackupInput');
  if(imp) imp.onchange=(e)=>{
    const file = e.target.files[0]; if(!file) return;
    const reader = new FileReader();
    reader.onload = ()=>{
      try{
        const parsed = JSON.parse(reader.result);
        if(!parsed.ingredients || !parsed.menu){ toast("This file doesn't look like a valid backup"); return; }
        state = parsed; migrateState(); scheduleSave(); render(); toast("Backup imported successfully");
      }catch(err){ toast("Could not read this file"); }
    };
    reader.readAsText(file);
  };
}

/* ==================================================================
   BOOT
================================================================== */
(async function boot(){
  document.getElementById('app').innerHTML = `<div style="padding:60px;text-align:center;color:#a99d84;font-family:Georgia,serif;">Loading Bunkr22 POS…</div>`;
  try{
    const ok=await loadState();
    if(!ok || !state) throw new Error('Could not load POS state from MySQL.');
    render();
  }catch(e){
    console.error(e);
    document.getElementById('app').innerHTML = `<div style="padding:60px;text-align:center;color:#c1503f;font-family:Georgia,serif;">Could not start Bunkr22 POS: ${esc(String(e.message||e))}</div>`;
  }
})();
</script>
</body>
</html>