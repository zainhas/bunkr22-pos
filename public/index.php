<?php
declare(strict_types=1);

// XAMPP defaults are retained for local testing. Railway can supply DB_*,
// MYSQL* or DATABASE_URL variables without changing this file.
$databaseUrl = trim((string)(getenv('DATABASE_URL') ?: ''));
$dbUrl = $databaseUrl !== '' ? (parse_url($databaseUrl) ?: []) : [];
$urlDatabase = trim(ltrim((string)($dbUrl['path'] ?? ''), '/'));
$configuredDatabase = trim((string)(getenv('DB_NAME') ?: getenv('MYSQLDATABASE') ?: $urlDatabase));
// Always fall back to the original XAMPP database if no non-empty name is configured.
if ($configuredDatabase === '') $configuredDatabase = 'bunkr22_pos';
define('DB_HOST', (string)(getenv('DB_HOST') ?: getenv('MYSQLHOST') ?: ($dbUrl['host'] ?? '127.0.0.1')));
define('DB_PORT', (string)(getenv('DB_PORT') ?: getenv('MYSQLPORT') ?: ($dbUrl['port'] ?? '3306')));
define('DB_NAME', $configuredDatabase);
define('DB_USER', (string)(getenv('DB_USER') ?: getenv('MYSQLUSER') ?: (isset($dbUrl['user']) ? rawurldecode($dbUrl['user']) : 'root')));
define('DB_PASS', (string)(getenv('DB_PASS') ?: getenv('MYSQLPASSWORD') ?: (isset($dbUrl['pass']) ? rawurldecode($dbUrl['pass']) : '')));

// Temporary password gate until Clerk is added. Only active when both
// BASIC_AUTH_USER and BASIC_AUTH_PASSWORD are set; locally it does nothing.
(function (): void {
    $user = (string)(getenv('BASIC_AUTH_USER') ?: '');
    $pass = (string)(getenv('BASIC_AUTH_PASSWORD') ?: '');
    if ($user === '' || $pass === '') return;
    $givenUser = (string)($_SERVER['PHP_AUTH_USER'] ?? '');
    $givenPass = (string)($_SERVER['PHP_AUTH_PW'] ?? '');
    if (hash_equals($user, $givenUser) && hash_equals($pass, $givenPass)) return;
    header('WWW-Authenticate: Basic realm="Bunkr22 POS", charset="UTF-8"');
    http_response_code(401);
    echo 'Authentication required.';
    exit;
})();

function db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $pdo = new PDO('mysql:host='.DB_HOST.';port='.DB_PORT.';dbname='.DB_NAME.';charset=utf8mb4', DB_USER, DB_PASS, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ]);
    return $pdo;
}

// Create the tables on first run against an empty database (e.g. a new
// Railway MySQL). Does nothing when app_state already exists.
function ensure_schema(PDO $pdo): void {
    try { $pdo->query("SELECT 1 FROM app_state LIMIT 1"); return; }
    catch (PDOException $e) { if ((string)$e->getCode() !== '42S02') throw $e; }
    $file = __DIR__.'/../db/schema.sql';
    if (!is_file($file)) throw new RuntimeException('Database tables are missing and db/schema.sql was not found.');
    $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents($file));
    foreach (explode(';', (string)$sql) as $statement) {
        if (trim($statement) !== '') $pdo->exec($statement);
    }
}

function json_response(bool $ok, $state = null, string $error = ''): never {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(['ok'=>$ok,'state'=>$state,'data'=>$state,'error'=>$error], JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    exit;
}

// Writes must come from the app's own page. A form or script on another site
// can make the browser send a POST (with the saved Basic Auth login attached),
// but it cannot send Content-Type: application/json without a CORS preflight,
// which this app never approves. Browsers that send Sec-Fetch-Site also say
// directly whether the request came from this site.
function require_same_origin_json_post(): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') throw new RuntimeException('POST required.');
    $type = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
    $site = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
    if ($type !== 'application/json' || ($site !== '' && $site !== 'same-origin')) {
        http_response_code(403);
        json_response(false, null, 'Request blocked: writes are accepted only from the POS page itself.');
    }
}

function default_state_from_db(PDO $pdo): array {
    $state = [
        'settings'=>[
            'restaurantName'=>'Bunkr22','brandLogo'=>'','address'=>'','phone'=>'','taxId'=>'','currencySymbol'=>'Rs.',
            'taxRate'=>0,'enableTax'=>false,'serviceChargeRate'=>0,'enableService'=>false,
            'enableTip'=>true,'defaultDiscountType'=>'percent','cashierName'=>'Front Counter',
            'receiptFooter'=>'Thank you for your order — come again!','printerWidth'=>'80mm','receiptLogo'=>'','receiptLayout'=>'classic','receiptShowLogo'=>true,'receiptShowAddress'=>true,'receiptShowPhone'=>true,'receiptShowOrderMeta'=>true,'receiptShowPayment'=>true,'receiptShowFooter'=>true,
            'lowStockGlobalDays'=>2,'costingMethod'=>'Weighted Average','orderPrefix'=>'ORD','orderCounter'=>1001,'globalModifierGroups'=>[]
        ],
        'ingredients'=>[], 'menu'=>[], 'suppliers'=>[], 'platforms'=>[], 'orders'=>[],
        'purchases'=>[], 'expenses'=>[], 'waste'=>[], 'stockMovements'=>[]
    ];

    foreach ($pdo->query("SELECT setting_key, setting_value FROM settings") as $r) {
        $k=(string)$r['setting_key']; $v=$r['setting_value'];
        $map=['restaurant_name'=>'restaurantName','brand_logo'=>'brandLogo','address'=>'address','phone'=>'phone','tax_id'=>'taxId','currency'=>'currencySymbol',
              'tax_rate'=>'taxRate','default_service_charge'=>'serviceChargeRate','cashier_name'=>'cashierName',
              'receipt_footer'=>'receiptFooter','thermal_width'=>'printerWidth','receipt_logo'=>'receiptLogo','receipt_layout'=>'receiptLayout','receipt_show_logo'=>'receiptShowLogo','receipt_show_address'=>'receiptShowAddress','receipt_show_phone'=>'receiptShowPhone','receipt_show_order_meta'=>'receiptShowOrderMeta','receipt_show_payment'=>'receiptShowPayment','receipt_show_footer'=>'receiptShowFooter','low_stock_threshold'=>'lowStockGlobalDays',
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
        ensure_schema($pdo);
        if($action==='health') json_response(true,['php'=>PHP_VERSION,'database'=>DB_NAME,'connected'=>true]);
        if($action==='state'){
            $r=$pdo->query("SELECT state_json FROM app_state WHERE state_key='main' LIMIT 1")->fetch();
            if($r){$state=json_decode($r['state_json'],true); if(!is_array($state)) throw new RuntimeException('Invalid saved state.'); json_response(true,$state);}
            $state=default_state_from_db($pdo);
            $j=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            $st=$pdo->prepare("INSERT INTO app_state(state_key,state_json) VALUES('main',?) ON DUPLICATE KEY UPDATE state_json=VALUES(state_json)");
            $st->execute([$j]);
            json_response(true,$state);
        }
        if($action==='save_state'){
            require_same_origin_json_post();
            $body=json_decode(file_get_contents('php://input')?:'{}',true); $state=$body['state']??null;
            if(!is_array($state)) throw new RuntimeException('Missing state.');
            $j=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
            // Save atomically, then read the row back to confirm the complete JSON persisted.
            $pdo->beginTransaction();
            $st=$pdo->prepare("INSERT INTO app_state(state_key,state_json) VALUES('main',?) ON DUPLICATE KEY UPDATE state_json=VALUES(state_json)");
            $st->execute([$j]);
            $check=$pdo->prepare("SELECT state_json FROM app_state WHERE state_key='main' LIMIT 1");
            $check->execute();
            $stored=$check->fetchColumn();
            if(!is_string($stored) || !hash_equals(hash('sha256',$j),hash('sha256',$stored))){
                throw new RuntimeException('The database did not store the complete POS data. Check that app_state.state_json is LONGTEXT.');
            }
            $pdo->commit();
            json_response(true,$state);
        }
        if($action==='reset_state'){
            require_same_origin_json_post();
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
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<title>Bunkr22 — Cloud Kitchen Operations</title>
<style>
:root{
  --bg:#0b0b0d;
  --surface:#141417;
  --surface-2:#1b1b20;
  --surface-3:#24242b;
  --border:#34343d;
  --border-soft:#25252c;
  --text:#f7f3ea;
  --text-dim:#b9b3a7;
  --text-faint:#77736c;
  --ember:#ff6a2a;
  --ember-dim:#c94e1d;
  --ember-glow:rgba(255,106,42,.16);
  --ok:#63e681;
  --ok-glow:rgba(99,230,129,.14);
  --warn:#f2c14e;
  --warn-glow:rgba(242,193,78,.14);
  --bad:#ff4d5f;
  --bad-glow:rgba(255,77,95,.14);
  --accent:#d8ff4f;
  --accent-glow:rgba(216,255,79,.13);
  --serif:Georgia,'Iowan Old Style','Palatino Linotype',Palatino,ui-serif,serif;
  --sans:-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;
  --mono:ui-monospace,'SF Mono',Consolas,'Liberation Mono',Menlo,monospace;
}
*{box-sizing:border-box;}
html,body{margin:0;padding:0;}
body{
  background:
    radial-gradient(circle at 82% -10%,rgba(255,106,42,.12),transparent 28%),
    radial-gradient(circle at 12% 20%,rgba(216,255,79,.045),transparent 24%),
    var(--bg);
  color:var(--text);
  font-family:var(--sans);
  font-size:14px;
  line-height:1.5;
  -webkit-font-smoothing:antialiased;
}
::selection{background:var(--ember);color:#160b05;}
::-webkit-scrollbar{width:10px;height:10px;}
::-webkit-scrollbar-track{background:#0d0d10;}
::-webkit-scrollbar-thumb{background:#35353d;border-radius:6px;}
a{color:inherit;}
button{font-family:inherit;cursor:pointer;}
input,select,textarea{font-family:inherit;}

/* ---------- App shell ---------- */
#app{display:flex;min-height:100vh;}
.sidebar{
  width:236px;flex:0 0 236px;
  background:linear-gradient(180deg,#151519 0%,#101013 100%);
  border-right:1px solid #292930;
  display:flex;flex-direction:column;
  position:sticky;top:0;height:100vh;overflow-y:auto;
  box-shadow:12px 0 40px rgba(0,0,0,.16);
}
.brand{
  padding:24px 20px 18px;
  border-bottom:1px solid var(--border-soft);
  position:relative;
}
.brand:after{
  content:"";position:absolute;left:20px;right:20px;bottom:-1px;height:2px;
  background:linear-gradient(90deg,var(--ember),var(--accent),transparent);
  opacity:.8;
}
.brand-mark{
  font-family:var(--sans);
  font-size:25px;line-height:1;font-weight:900;letter-spacing:-1.2px;
  color:var(--text);display:flex;align-items:baseline;gap:5px;
  text-transform:uppercase;
}
.brand-mark .dot{color:var(--ember);font-size:24px;line-height:0;text-shadow:0 0 16px rgba(255,106,42,.55);}
.brand-sub{font-size:9.5px;color:#8e8980;margin-top:7px;letter-spacing:1.6px;text-transform:uppercase;font-weight:700;}
.shift-status{display:flex;align-items:center;gap:8px;margin-top:14px;font-size:11px;color:var(--text-dim);font-weight:700;letter-spacing:.4px;text-transform:uppercase;}
.shift-status .shift-dot{width:9px;height:9px;border-radius:50%;background:var(--bad);box-shadow:0 0 0 3px var(--bad-glow),0 0 14px rgba(255,77,95,.35);flex:0 0 9px;}
.shift-status.on .shift-dot{background:var(--ok);box-shadow:0 0 0 3px var(--ok-glow),0 0 14px rgba(99,230,129,.4);}
.shift-actions{display:flex;gap:7px;margin-top:9px;}
.shift-actions .btn{flex:1;justify-content:center;padding:7px 7px;font-size:10px;font-weight:800;letter-spacing:.35px;text-transform:uppercase;}
.shift-actions .btn.shift-start{color:var(--ok);border-color:rgba(99,230,129,.35);background:rgba(99,230,129,.04);}
.shift-actions .btn.shift-end{color:var(--bad);border-color:rgba(255,77,95,.35);background:rgba(255,77,95,.04);}
.nav{padding:14px 10px;display:flex;flex-direction:column;gap:3px;flex:1;}
.nav-group-label{font-size:10px;color:var(--text-faint);padding:14px 10px 4px;letter-spacing:1px;text-transform:uppercase;}
.nav-item{
  display:flex;align-items:center;gap:11px;padding:10px 12px;border-radius:9px;
  color:var(--text-dim);text-decoration:none;font-size:13px;font-weight:600;
  border:1px solid transparent;background:transparent;text-align:left;width:100%;transition:.16s ease;
}
.nav-item svg{width:15px;height:15px;flex:0 0 15px;opacity:.75;}
.nav-item:hover{background:#1d1d22;color:var(--text);transform:translateX(2px);}
.nav-item.active{background:linear-gradient(90deg,rgba(255,106,42,.16),rgba(216,255,79,.045));color:#ff8b58;border-color:rgba(255,106,42,.24);box-shadow:inset 3px 0 0 var(--ember),0 6px 20px rgba(0,0,0,.12);}
.nav-item.active svg{opacity:1;filter:drop-shadow(0 0 5px rgba(255,106,42,.25));}
.nav-badge{margin-left:auto;font-size:10px;background:var(--bad);color:#fff;border-radius:999px;padding:2px 7px;min-width:18px;text-align:center;font-weight:800;}
.nav-badge.warn{background:var(--warn);color:#251b05;}
.side-foot{padding:15px 18px;border-top:1px solid var(--border-soft);font-size:10px;color:#68645e;letter-spacing:.3px;}

.main{flex:1;min-width:0;display:flex;flex-direction:column;}
.topbar{
  display:flex;align-items:center;justify-content:space-between;
  padding:17px 28px;border-bottom:1px solid var(--border-soft);
  background:rgba(11,11,13,.78);position:sticky;top:0;z-index:5;backdrop-filter:blur(14px);
}
.topbar-title{font-family:var(--sans);font-size:22px;font-weight:850;letter-spacing:-.6px;}
.topbar-sub{font-size:11px;color:#77736c;margin-top:3px;letter-spacing:.2px;}
.topbar-right{display:flex;align-items:center;gap:14px;}
.clock{font-family:var(--mono);font-size:12px;color:var(--text-dim);text-align:right;}
.clock b{color:var(--text);}
 .content{padding:26px 28px 64px;flex:1;}
/* Device view controls: Auto follows the screen, while Desktop/Mobile can be selected manually. */
.device-view-switch{display:flex;align-items:center;gap:3px;padding:3px;border:1px solid var(--border);border-radius:9px;background:#17171b;}
.device-view-switch button{border:0;background:transparent;color:var(--text-dim);padding:6px 9px;border-radius:6px;font-size:10px;font-weight:800;}
.device-view-switch button.active{background:var(--ember-glow);color:#ff9568;}
.topbar-right{gap:9px;}
.bluetooth-status{padding:10px 12px;border:1px solid var(--border);border-radius:9px;background:#101014;color:var(--text-dim);font-size:12px;}
.bluetooth-status strong{color:var(--text);}
@media(max-width:760px){
 body.device-mobile #app{display:block;min-width:0;width:100%;}
 body.device-mobile .sidebar{position:relative;top:auto;width:100%;height:auto;max-height:none;overflow:visible;border-right:0;border-bottom:1px solid var(--border);}
 body.device-mobile .brand{padding:12px 15px;display:flex;align-items:center;justify-content:space-between;gap:12px;}
 body.device-mobile .brand-sub{display:none;}
 body.device-mobile .shift-status{margin:0 0 0 auto;}
 body.device-mobile .shift-actions{margin:0;}
 body.device-mobile .nav{padding:8px;display:flex;flex-direction:row;overflow-x:auto;gap:5px;}
 body.device-mobile .nav-group-label{display:none;}
 body.device-mobile .nav-item{width:auto;flex:0 0 auto;padding:9px 11px;}
 body.device-mobile .nav-item:hover{transform:none;}
 body.device-mobile .side-foot{display:none;}
 body.device-mobile .topbar{position:relative;padding:12px 14px;align-items:flex-start;gap:10px;flex-wrap:wrap;}
 body.device-mobile .topbar-title{font-size:18px;}
 body.device-mobile .topbar-right{width:100%;justify-content:space-between;gap:6px;flex-wrap:wrap;}
 body.device-mobile .clock{text-align:left;font-size:10px;}
 body.device-mobile .content{padding:14px 12px 40px;}
 body.device-mobile .pos-wrap{grid-template-columns:1fr;}
 body.device-mobile .ticket{position:relative;top:auto;}
 body.device-mobile .menu-grid{grid-template-columns:repeat(2,minmax(0,1fr));}
 body.device-mobile .panel-body{padding:12px;}
 body.device-mobile .panel-head{padding:11px 12px;}
 body.device-mobile .modal-backdrop{padding:12px 8px;}
 body.device-mobile .modal-body{padding:14px;max-height:76vh;}
 body.device-mobile .field-row{flex-wrap:wrap;}
 body.device-mobile .field-row>.field{min-width:100%;}
 body.device-mobile .device-view-switch button{padding:6px 7px;}
}
@media(max-width:760px){body.device-desktop{min-width:1050px;overflow-x:auto;}body.device-desktop #app{min-width:1050px;}}


/* ---------- generic building blocks ---------- */
.grid{display:grid;gap:14px;}
.g4{grid-template-columns:repeat(4,1fr);}.g3{grid-template-columns:repeat(3,1fr);}.g2{grid-template-columns:repeat(2,1fr);}
@media(max-width:1200px){.g4{grid-template-columns:repeat(2,1fr);}.g3{grid-template-columns:repeat(2,1fr);}}
@media(max-width:760px){.g4,.g3,.g2{grid-template-columns:1fr;}}
.card,.stat-card,.panel,.menu-tile,.ticket{
  background:linear-gradient(145deg,rgba(23,23,27,.96),rgba(17,17,20,.96));
  border:1px solid var(--border-soft);box-shadow:0 10px 30px rgba(0,0,0,.12);
}
.card{border-radius:13px;padding:17px 19px;}
.stat-card{border-radius:13px;padding:16px 18px;position:relative;overflow:hidden;}
.stat-card:before{content:"";position:absolute;top:0;left:0;right:0;height:2px;background:linear-gradient(90deg,var(--ember),transparent);opacity:.7;}
.stat-card .label{font-size:10.5px;color:#817c73;letter-spacing:.8px;text-transform:uppercase;font-weight:700;}
.stat-card .value{font-family:var(--sans);font-size:28px;font-weight:850;letter-spacing:-1px;margin-top:7px;color:var(--text);}
.stat-card .value.small{font-size:21px;}
.stat-card .sub{font-size:10.5px;color:var(--text-dim);margin-top:4px;}
.stat-card.accent{border-color:rgba(255,106,42,.32);}
.stat-card.accent .value{color:var(--ember);}
.stat-card.bad .value{color:var(--bad);}.stat-card.ok .value{color:var(--ok);}.stat-card.warn .value{color:var(--warn);}
.section-title{font-family:var(--sans);font-size:18px;font-weight:800;letter-spacing:-.4px;margin:28px 0 12px;display:flex;align-items:center;justify-content:space-between;}
.section-title .hint{font-size:10.5px;color:var(--text-faint);font-family:var(--sans);font-weight:500;letter-spacing:.2px;}
.panel{border-radius:13px;overflow:hidden;}
.panel-head{padding:14px 18px;border-bottom:1px solid var(--border-soft);display:flex;align-items:center;justify-content:space-between;gap:16px;flex-wrap:wrap;background:rgba(255,255,255,.012);}
.panel-head h3{font-family:var(--sans);font-size:14px;margin:0;font-weight:800;letter-spacing:-.1px;}
.inventory-toolbar{display:grid;grid-template-columns:minmax(150px,1fr) minmax(520px,2fr);align-items:center;gap:18px;width:100%;}
.inventory-toolbar-title{display:flex;align-items:center;min-height:82px;}
.inventory-toolbar-title h3{font-size:16px;}
.inventory-toolbar-controls{display:grid;grid-template-columns:minmax(220px,1fr) minmax(220px,1fr);gap:10px;align-items:center;}
.inventory-toolbar-controls .inv-search-wrap{width:100%;max-width:none;flex:none;}
.inventory-toolbar-controls #invSortSelect{width:100%;margin:0;}
.inventory-toolbar-actions{grid-column:1 / -1;display:flex;justify-content:flex-start;gap:10px;align-items:center;}
.inventory-toolbar-actions .btn{min-width:118px;}
@media(max-width:900px){.inventory-toolbar{grid-template-columns:1fr;gap:12px;}.inventory-toolbar-title{min-height:0;}.inventory-toolbar-controls{grid-template-columns:1fr 1fr;}.inventory-toolbar-actions{grid-column:1;}}
@media(max-width:560px){.inventory-toolbar-controls{grid-template-columns:1fr;}.inventory-toolbar-actions{flex-wrap:wrap;}.inventory-toolbar-actions .btn{flex:1;}}
.panel-body{padding:17px 18px;}
table{width:100%;border-collapse:collapse;font-size:12.5px;}
thead th{text-align:left;font-size:10px;color:#77736c;font-weight:700;letter-spacing:.8px;text-transform:uppercase;padding:9px 10px;border-bottom:1px solid var(--border-soft);white-space:nowrap;}
tbody td{padding:10px;border-bottom:1px solid var(--border-soft);vertical-align:middle;}
tbody tr:last-child td{border-bottom:none;}tbody tr:hover{background:rgba(255,255,255,.025);}
.num{font-family:var(--mono);text-align:right;font-variant-numeric:tabular-nums;}
.tbl-wrap{overflow-x:auto;}
.btn{display:inline-flex;align-items:center;gap:6px;background:#222229;color:var(--text);border:1px solid #393941;border-radius:8px;padding:8px 13px;font-size:12px;font-weight:650;white-space:nowrap;transition:.15s ease;}
.btn:hover{background:#2b2b33;border-color:#4a4a54;transform:translateY(-1px);}
.btn.primary{background:linear-gradient(135deg,var(--ember),#ff854f);border-color:var(--ember);color:#180a04;font-weight:850;box-shadow:0 6px 18px rgba(255,106,42,.18);}
.btn.primary:hover{background:linear-gradient(135deg,#ff7b3e,#ff9967);}
.btn.ghost{background:transparent;border-color:#373740;}.btn.danger{border-color:rgba(255,77,95,.5);color:var(--bad);background:transparent;}.btn.danger:hover{background:var(--bad-glow);}
.btn.sm{padding:5px 9px;font-size:11px;border-radius:7px;}.btn:disabled{opacity:.4;cursor:not-allowed;transform:none;}.btn-row{display:flex;gap:8px;flex-wrap:wrap;}
.badge{display:inline-flex;align-items:center;gap:4px;padding:3px 9px;border-radius:999px;font-size:10px;font-weight:750;letter-spacing:.25px;border:1px solid transparent;white-space:nowrap;}
.badge.new{background:rgba(160,160,160,.12);color:#d0cbc2;border-color:rgba(160,160,160,.25);}.badge.accepted{background:var(--ember-glow);color:#ff9568;border-color:rgba(255,106,42,.28);}.badge.preparing{background:var(--warn-glow);color:var(--warn);border-color:rgba(242,193,78,.28);}.badge.ready{background:rgba(90,160,230,.12);color:#8cc6f0;border-color:rgba(90,160,230,.25);}.badge.outfordelivery{background:rgba(160,120,230,.12);color:#c1a7f1;border-color:rgba(160,120,230,.25);}.badge.completed{background:var(--ok-glow);color:var(--ok);border-color:rgba(99,230,129,.25);}.badge.cancelled{background:var(--bad-glow);color:var(--bad);border-color:rgba(255,77,95,.25);}.badge.low{background:var(--warn-glow);color:var(--warn);border-color:rgba(242,193,78,.25);}.badge.out{background:var(--bad-glow);color:var(--bad);border-color:rgba(255,77,95,.25);}.badge.ok2{background:var(--ok-glow);color:var(--ok);border-color:rgba(99,230,129,.25);}
.pill-input{display:flex;gap:8px;flex-wrap:wrap;align-items:center;}
input:not([type=checkbox]):not([type=radio]):not([type=file]),select,textarea{background:#1b1b21;border:1px solid #36363f;color:var(--text);padding:9px 10px;border-radius:8px;font-size:13px;width:100%;box-sizing:border-box;}
input::placeholder,textarea::placeholder{color:#77737a;opacity:1;}
input[readonly]{background:#15151a;color:#aaa6ae;cursor:not-allowed;}
input:focus,select:focus,textarea:focus{outline:none;border-color:var(--ember);box-shadow:0 0 0 3px var(--ember-glow);}
label{font-size:10.5px;color:#8c877e;display:block;margin-bottom:5px;letter-spacing:.5px;text-transform:uppercase;font-weight:650;}.field{margin-bottom:12px;}.field-row{display:flex;gap:10px;}.field-row>.field{flex:1;}.checkbox-row{display:flex;align-items:center;gap:8px;font-size:13px;color:var(--text-dim);}.checkbox-row input{width:auto;}
.empty{padding:36px 20px;text-align:center;color:var(--text-faint);font-size:13px;}.empty .big{font-family:var(--sans);font-size:16px;font-weight:750;color:var(--text-dim);margin-bottom:6px;}
.tabs{display:flex;gap:4px;border-bottom:1px solid var(--border-soft);margin-bottom:16px;flex-wrap:wrap;}.tab{padding:9px 14px;font-size:11.5px;font-weight:650;color:var(--text-dim);border-bottom:2px solid transparent;background:transparent;}.tab.active{color:var(--ember);border-color:var(--ember);}
.modal-backdrop{position:fixed;inset:0;background:rgba(3,3,4,.74);display:flex;align-items:flex-start;justify-content:center;z-index:100;padding:40px 16px;overflow-y:auto;backdrop-filter:blur(5px);}
.modal{background:#16161a;border:1px solid #3b3b43;border-radius:14px;width:100%;max-width:640px;box-shadow:0 24px 80px rgba(0,0,0,.65);}.modal.wide{max-width:920px;}.modal-head{padding:16px 20px;border-bottom:1px solid var(--border-soft);display:flex;align-items:center;justify-content:space-between;}.modal-head h3{font-family:var(--sans);font-weight:800;font-size:16px;margin:0;}.modal-body{padding:18px 20px;max-height:70vh;overflow-y:auto;}.modal-foot{padding:14px 20px;border-top:1px solid var(--border-soft);display:flex;justify-content:flex-end;gap:8px;}.modal-close{background:none;border:none;color:var(--text-faint);font-size:18px;padding:2px 6px;}
.toast-wrap{position:fixed;bottom:20px;right:20px;z-index:200;display:flex;flex-direction:column;gap:8px;}.toast{background:#202027;border:1px solid #41414a;border-left:3px solid var(--ember);padding:10px 16px;border-radius:9px;font-size:12px;box-shadow:0 10px 30px rgba(0,0,0,.5);animation:toastin .18s ease-out;}
@keyframes toastin{from{opacity:0;transform:translateY(6px);}to{opacity:1;transform:translateY(0);}}

/* ---------- POS ---------- */
.pos-wrap{display:grid;grid-template-columns:1.5fr 1fr;gap:18px;align-items:flex-start;}@media(max-width:1050px){.pos-wrap{grid-template-columns:1fr;}}
.menu-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:11px;}
.menu-tile{border-radius:12px;padding:13px 13px 11px;text-align:left;display:flex;flex-direction:column;gap:6px;min-height:92px;transition:.16s ease;}
.menu-tile:hover{border-color:rgba(255,106,42,.55);transform:translateY(-2px);box-shadow:0 12px 26px rgba(0,0,0,.2),0 0 0 1px rgba(255,106,42,.08);}
.menu-tile .mt-name{font-size:13px;color:var(--text);font-weight:700;line-height:1.3;}.menu-tile .mt-cat{font-size:10px;color:#77736c;text-transform:uppercase;letter-spacing:.6px;}.menu-tile .mt-price{font-family:var(--mono);font-size:13px;color:var(--accent);margin-top:auto;font-weight:800;}.menu-tile.unavailable{opacity:.4;}
.cat-filter{display:flex;gap:6px;flex-wrap:wrap;margin-bottom:14px;}.cat-chip{padding:6px 12px;border-radius:999px;font-size:11px;font-weight:650;border:1px solid #383840;color:var(--text-dim);background:#17171b;}.cat-chip.active{background:var(--accent-glow);border-color:rgba(216,255,79,.35);color:var(--accent);}
.ticket{border-radius:13px;position:sticky;top:76px;}.ticket-head{padding:14px 16px;border-bottom:1px dashed #3a3a42;}.ticket-lines{max-height:320px;overflow-y:auto;padding:8px 16px;}.ticket-line{display:flex;gap:8px;padding:9px 0;border-bottom:1px solid var(--border-soft);align-items:flex-start;}.ticket-line:last-child{border-bottom:none;}.tl-name{flex:1;font-size:12.5px;}.tl-name .notes{display:block;font-size:10.5px;color:var(--text-faint);margin-top:2px;}.qty-ctrl{display:flex;align-items:center;gap:6px;}.qty-ctrl button{width:20px;height:20px;border-radius:5px;background:#292930;border:1px solid #404049;color:var(--text);font-size:12px;line-height:1;padding:0;}.qty-ctrl span{font-family:var(--mono);font-size:12.5px;width:16px;text-align:center;}.tl-price{font-family:var(--mono);font-size:12.5px;width:60px;text-align:right;}.tl-remove{color:var(--bad);font-size:15px;background:none;border:none;padding:0 2px;}.ticket-totals{padding:12px 16px;border-top:1px dashed #3a3a42;font-size:12px;}.tot-row{display:flex;justify-content:space-between;padding:3px 0;color:var(--text-dim);}.tot-row.grand{color:var(--text);font-size:15px;font-family:var(--sans);font-weight:800;border-top:1px solid var(--border-soft);margin-top:6px;padding-top:9px;}.tot-row .num{font-family:var(--mono);}.ticket-actions{padding:12px 16px 16px;display:flex;flex-direction:column;gap:8px;}

/* ---------- Print ---------- */
#print-area{display:none;}
@media print{
  @page{margin:0;size:auto;}
  html,body{margin:0 !important;padding:0 !important;width:100% !important;background:#fff !important;}
  body.printing > *:not(#print-area){display:none !important;}
  html,body,body.printing{overflow:visible !important;height:auto !important;min-height:0 !important;}
  body.printing{background:#fff;color:#000;}
  #print-area{
    display:block !important;
    width:100% !important;
    max-width:none !important;
    margin:0 !important;
    padding:0 !important;
    background:#fff;
    color:#000;
    font-family:var(--mono);
    overflow:visible !important;
  }
  .print-doc{
    width:100%;
    max-width:100%;
    margin:0 !important;
    padding:4px 5px !important;
    box-sizing:border-box !important;
    color:#000;
    overflow:hidden !important;
    overflow-wrap:anywhere;
    word-break:break-word;
  }
  .print-doc h1,.print-doc h2,.print-doc h3{color:#000;}
  /* Header/footer keep the original receipt sizing; only the main receipt
     content was reduced to fit the 57.5/58mm printer's printable area. */
  .print-doc .receipt-header{font-size:10px !important;line-height:1.25 !important;}
  .print-doc .receipt-footer{font-size:11px !important;line-height:1.25 !important;}
  .print-doc .receipt-header img{max-width:70% !important;max-height:70px !important;width:auto !important;height:auto !important;object-fit:contain;}
  .print-doc hr{border:none;border-top:1px dashed #000;margin:6px 0;}
  .print-doc table{
    width:100% !important;
    max-width:100% !important;
    border-collapse:collapse;
    table-layout:fixed;
    font-size:10px;
  }
  .print-doc td,.print-doc th{
    padding:2px 0;
    border:none;
    vertical-align:top;
    overflow-wrap:anywhere;
    word-break:break-word;
  }
  .print-doc td.right,.print-doc th.right{
    width:27%;
    text-align:right;
    white-space:nowrap;
    overflow-wrap:normal;
    word-break:normal;
  }
  .print-doc td:first-child:not(.right),.print-doc th:first-child:not(.right){width:73%;}
  .print-doc img{max-width:100% !important;height:auto !important;}
}
.print-doc{font-family:var(--mono);}.print-doc .center{text-align:center;}.print-doc .right{text-align:right;}.print-doc .bold{font-weight:700;}.print-doc hr{border:none;border-top:1px dashed var(--border);margin:8px 0;}.receipt-preview-shell{display:flex;justify-content:center;align-items:flex-start;background:#0d0d10;border:1px solid var(--border-soft);border-radius:12px;padding:22px;overflow:auto;}.receipt-preview-paper{background:#fff;color:#111;box-shadow:0 16px 45px rgba(0,0,0,.45);padding:12px 10px;min-height:220px;box-sizing:border-box;}.receipt-preview-paper .print-doc{font-family:var(--mono);color:#111;width:100%;max-width:none;margin:0;padding:0;font-size:11px;line-height:1.35;}.receipt-preview-paper .print-doc table{width:100%;border-collapse:collapse;font-size:11px;}.receipt-preview-paper .print-doc td,.receipt-preview-paper .print-doc th{padding:2px 0;border:none;color:#111;}.receipt-preview-paper .print-doc hr{border:none;border-top:1px dashed #555;margin:8px 0;}.receipt-preview-paper .print-doc .center{text-align:center;}.receipt-preview-paper .print-doc .right{text-align:right;}.receipt-preview-paper .print-doc .bold{font-weight:700;}.receipt-preview-meta{display:flex;justify-content:space-between;gap:10px;align-items:center;margin-bottom:12px;font-size:11px;color:var(--text-dim);} .sales-report-preview-paper{background:#fff;color:#111;box-shadow:0 16px 45px rgba(0,0,0,.45);padding:28px;box-sizing:border-box;width:820px;max-width:100%;}.sales-report-preview-paper .print-doc{max-width:none;width:100%;font-family:var(--sans);color:#111;}
.foot-note{font-size:11px;color:var(--text-faint);margin-top:8px;}.mono{font-family:var(--mono);}.dim{color:var(--text-dim);}.faint{color:var(--text-faint);}.right{text-align:right;}.center{text-align:center;}.recipe-row{display:grid;grid-template-columns:minmax(220px,2fr) minmax(90px,1fr) 82px auto;gap:8px;align-items:start;margin-bottom:8px;}
.recipe-ingredient-picker{position:relative;min-width:0;}
.recipe-ingredient-picker input[type="search"]{width:100%;margin:0;}
.recipe-ingredient-results{position:absolute;top:calc(100% + 4px);left:0;right:0;z-index:1100;max-height:190px;overflow:auto;background:#1b1b21;border:1px solid #36363f;border-radius:9px;padding:4px;box-shadow:0 12px 30px rgba(0,0,0,.45);}
.recipe-ingredient-results[hidden]{display:none;}
.inv-search-wrap{position:relative;width:250px;flex:0 1 250px;}
.inv-search-wrap input{padding-left:32px;margin:0;}
.inv-search-icon{position:absolute;left:11px;top:50%;transform:translateY(-50%);color:var(--text-faint);font-size:18px;line-height:1;pointer-events:none;}
@media(max-width:760px){.inv-search-wrap{width:100%;flex-basis:100%;}.panel-head .btn-row{width:100%;}}.small-btn-add{font-size:11px;color:var(--ember);background:none;border:1px dashed var(--ember-dim);border-radius:8px;padding:7px 10px;width:100%;text-align:center;}

.modifier-pos-options{display:flex;gap:8px;flex-wrap:wrap;}
.modifier-pos-choice{display:flex;align-items:center;gap:8px;width:auto!important;min-width:120px;padding:10px 13px;border:1px solid var(--border);border-radius:9px;background:#1b1b21;color:var(--text);cursor:pointer;font-size:13px;font-weight:700;}
.modifier-pos-choice:hover{border-color:var(--ember);}
.modifier-pos-choice.selected{border-color:var(--ember);background:var(--ember-glow);color:var(--text);box-shadow:0 0 0 2px rgba(255,106,42,.12);}
.modifier-pos-check{display:none;font-size:14px;color:var(--ember);}
.modifier-pos-choice.selected .modifier-pos-check{display:inline;}
.brand-logo{display:block;width:auto;max-width:190px;height:72px;max-height:72px;object-fit:contain;object-position:left center;border-radius:6px;}
.brand-mark:has(.brand-logo){min-height:76px;display:flex;align-items:center;}
@media(max-width:760px){.brand-logo{max-width:160px;height:62px;max-height:62px;}}

.menu-tools{display:flex;gap:12px;align-items:center;flex-wrap:wrap;padding-top:4px;}
.menu-search-wrap{position:relative;flex:1 1 280px;min-width:220px;}
.menu-search-wrap input{width:100%;height:42px;padding:0 14px 0 38px;border:1px solid var(--border);border-radius:10px;background:#17171b;color:var(--text);outline:none;}
.menu-search-wrap input:focus{border-color:var(--ember);box-shadow:0 0 0 3px var(--ember-glow);}
.menu-search-icon{position:absolute;left:13px;top:8px;font-size:22px;color:var(--text-faint);pointer-events:none;}
.menu-category-filter{margin:0;flex:2 1 420px;}
.category-manager{margin-top:14px;padding:12px;border:1px solid var(--border);border-radius:11px;background:var(--panel-2);}
.category-manager-title{display:flex;align-items:center;justify-content:space-between;margin-bottom:9px;}
.category-manager-list{display:flex;gap:7px;flex-wrap:wrap;align-items:center;}
.category-manager-item{display:flex;align-items:center;gap:7px;padding:5px 6px 5px 11px;border:1px solid var(--border);border-radius:9px;background:#19191e;}
.category-manager-actions{display:flex;gap:4px;}
.menu-result-head{display:flex;gap:9px;align-items:center;margin:4px 0 10px;font-size:12px;color:var(--text-dim);}
.purchase-ingredient-picker,.production-ingredient-picker{position:relative;}
.production-ingredient-picker{min-width:0;flex:1;}
.production-ingredient-picker input[type="search"]{width:100%;min-width:0;}
.production-ingredient-results{position:absolute;top:calc(100% + 4px);left:0;right:0;z-index:1000;max-height:190px;overflow-y:auto;background:#1b1b21;border:1px solid #36363f;border-radius:9px;padding:4px;box-shadow:0 12px 30px rgba(0,0,0,.45);}
.production-ingredient-results[hidden]{display:none;}
.purchase-ingredient-picker #pfIngredientSearch{margin:0;width:100%;position:relative;z-index:2;}
.purchase-ingredient-results{
  position:relative;z-index:20;margin-top:6px;max-height:180px;overflow-y:auto;
  background:#1b1b21;border:1px solid #36363f;border-radius:9px;padding:4px;
  box-shadow:0 12px 30px rgba(0,0,0,.35);
}
.purchase-ingredient-result{
  display:flex;align-items:center;justify-content:space-between;gap:12px;width:100%;
  padding:9px 11px;margin:0;border:0;border-radius:6px;background:transparent;
  color:var(--text);text-align:left;font-size:13px;cursor:pointer;
}
.purchase-ingredient-result:hover,.purchase-ingredient-result.is-highlighted{background:rgba(255,106,42,.15);color:#fff;}
.purchase-ingredient-result.is-selected{background:rgba(216,255,79,.10);outline:1px solid rgba(216,255,79,.24);}
.purchase-ingredient-result .pir-name{font-weight:700;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;}
.purchase-ingredient-result .pir-unit{font-size:10px;color:var(--text-faint);white-space:nowrap;}
.purchase-ingredient-results.is-empty{padding:12px;color:var(--text-faint);font-size:12px;text-align:center;}


.owner-order-badge{display:inline-flex;align-items:center;padding:3px 8px;border-radius:999px;background:var(--accent-glow);color:var(--accent);border:1px solid rgba(216,255,79,.28);font-size:10px;font-weight:800;}

.crm-toolbar{display:grid;grid-template-columns:minmax(220px,1fr) 190px auto;gap:10px;align-items:end;width:100%;}
.crm-profile-head{display:flex;align-items:center;gap:13px;}
.crm-avatar{width:46px;height:46px;border-radius:13px;background:var(--ember-glow);border:1px solid rgba(255,106,42,.3);display:grid;place-items:center;color:#ff9568;font-size:18px;font-weight:900;}
.crm-kpi{font-size:11px;color:var(--text-faint);text-transform:uppercase;letter-spacing:.6px;}
.crm-kpi-value{font-size:21px;font-weight:850;margin-top:4px;}
.crm-segment{display:inline-flex;padding:3px 8px;border-radius:99px;font-size:10px;font-weight:800;background:#24242b;color:var(--text-dim);border:1px solid var(--border);}
.crm-segment.vip{color:var(--accent);border-color:rgba(216,255,79,.3);background:var(--accent-glow);}
.crm-segment.new{color:#8cc6f0;border-color:rgba(90,160,230,.3);background:rgba(90,160,230,.1);}
.crm-segment.inactive{color:var(--warn);border-color:rgba(242,193,78,.3);background:var(--warn-glow);}
@media(max-width:760px){.crm-toolbar{grid-template-columns:1fr;}}

/* ---------- Dedicated touch-first mobile layout ---------- */
body.device-mobile{font-size:16px;line-height:1.5;}
body.device-mobile #app{display:flex;flex-direction:column;width:100%;min-width:0;min-height:100vh;}
body.device-mobile .sidebar{position:relative;top:auto;width:100%;height:auto;max-height:none;flex:0 0 auto;overflow:visible;border-right:0;border-bottom:1px solid var(--border);box-shadow:0 8px 24px rgba(0,0,0,.18);}
body.device-mobile .brand{padding:12px 14px;display:flex;align-items:center;justify-content:space-between;gap:10px;flex-wrap:wrap;}
body.device-mobile .brand-mark{font-size:23px;}
body.device-mobile .brand-sub{display:none;}
body.device-mobile .shift-status{margin:0 0 0 auto;font-size:11px;}
body.device-mobile .shift-actions{margin:0;gap:5px;}
body.device-mobile .shift-actions .btn{min-height:40px;padding:8px 10px;font-size:11px;}
body.device-mobile .nav{padding:8px 10px;display:flex;flex-direction:row;flex:0 0 auto;gap:7px;overflow-x:auto;overflow-y:hidden;white-space:nowrap;scrollbar-width:thin;-webkit-overflow-scrolling:touch;}
body.device-mobile .nav-group-label{display:none;}
body.device-mobile .nav-item{width:auto;min-width:max-content;flex:0 0 auto;padding:11px 13px;font-size:13px;border-radius:9px;}
body.device-mobile .nav-item svg{width:17px;height:17px;flex-basis:17px;}
body.device-mobile .nav-item:hover{transform:none;}
body.device-mobile .side-foot{display:none;}
body.device-mobile .main{width:100%;min-width:0;}
body.device-mobile .topbar{position:relative;top:auto;padding:13px 14px;align-items:flex-start;gap:12px;flex-wrap:wrap;}
body.device-mobile .topbar-title{font-size:20px;line-height:1.2;}
body.device-mobile .topbar-sub{font-size:12px;}
body.device-mobile .topbar-right{width:100%;display:flex;align-items:center;justify-content:flex-start;gap:8px;flex-wrap:wrap;}
body.device-mobile .clock{text-align:left;font-size:11px;min-width:100%;}
body.device-mobile .device-view-switch{max-width:100%;}
body.device-mobile .device-view-switch button{padding:9px 12px;font-size:11px;}
body.device-mobile .topbar-right>.btn{min-height:42px;padding:10px 12px;font-size:12px;}
body.device-mobile .content{width:100%;min-width:0;padding:16px 12px 44px;}
body.device-mobile .grid{gap:10px;}
body.device-mobile .g4,body.device-mobile .g3{grid-template-columns:repeat(2,minmax(0,1fr));}
body.device-mobile .g2{grid-template-columns:1fr;}
body.device-mobile .card,body.device-mobile .stat-card{padding:14px;border-radius:12px;min-width:0;}
body.device-mobile .stat-card .label{font-size:11px;line-height:1.35;}
body.device-mobile .stat-card .value{font-size:clamp(20px,5vw,27px);overflow-wrap:anywhere;}
body.device-mobile .stat-card .value.small{font-size:19px;}
body.device-mobile .stat-card .sub{font-size:11px;}
body.device-mobile .section-title{font-size:18px;margin:22px 0 11px;gap:8px;flex-wrap:wrap;}
body.device-mobile .panel{border-radius:12px;min-width:0;}
body.device-mobile .panel-head{padding:13px 12px;align-items:flex-start;gap:10px;}
body.device-mobile .panel-head h3{font-size:15px;}
body.device-mobile .panel-body{padding:13px 12px;}
body.device-mobile .tbl-wrap{display:block;width:100%;max-width:100%;overflow-x:auto;overscroll-behavior-x:contain;-webkit-overflow-scrolling:touch;}
body.device-mobile table:not(.print-doc *){width:max-content;min-width:100%;font-size:13px;}
body.device-mobile thead th{font-size:11px;padding:11px 10px;}
body.device-mobile tbody td{font-size:13px;padding:11px 10px;}
body.device-mobile .btn{min-height:40px;padding:9px 12px;font-size:13px;}
body.device-mobile .btn.sm{min-height:36px;padding:7px 10px;font-size:12px;}
body.device-mobile .btn-row{gap:8px;}
body.device-mobile input:not([type=checkbox]):not([type=radio]):not([type=file]),body.device-mobile select,body.device-mobile textarea{min-height:44px;font-size:16px;padding:10px 11px;}
body.device-mobile label{font-size:11px;margin-bottom:6px;}
body.device-mobile .field{min-width:0;margin-bottom:14px;}
body.device-mobile .field-row{display:flex;flex-direction:column;gap:0;}
body.device-mobile .field-row>.field{width:100%;min-width:0;}
body.device-mobile .tabs{overflow-x:auto;flex-wrap:nowrap;white-space:nowrap;-webkit-overflow-scrolling:touch;}
body.device-mobile .tab{flex:0 0 auto;padding:11px 13px;font-size:13px;}
body.device-mobile .pos-wrap{grid-template-columns:minmax(0,1fr);gap:13px;}
body.device-mobile .menu-grid{grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;}
body.device-mobile .menu-tile{min-height:112px;padding:13px;}
body.device-mobile .menu-tile .mt-name{font-size:14px;}
body.device-mobile .menu-tile .mt-price{font-size:14px;}
body.device-mobile .ticket{position:relative;top:auto;}
body.device-mobile .ticket-lines{max-height:42vh;}
body.device-mobile .qty-ctrl button{width:34px;height:34px;font-size:17px;}
body.device-mobile .qty-ctrl span{font-size:14px;width:22px;}
body.device-mobile .modal-backdrop{padding:8px;align-items:flex-end;}
body.device-mobile .modal,body.device-mobile .modal.wide{width:100%;max-width:none;max-height:94dvh;border-radius:15px 15px 8px 8px;}
body.device-mobile .modal-head{padding:14px 15px;}
body.device-mobile .modal-head h3{font-size:17px;}
body.device-mobile .modal-body{padding:15px;max-height:calc(94dvh - 125px);}
body.device-mobile .modal-foot{padding:12px 15px;flex-wrap:wrap;}
body.device-mobile .modal-foot .btn{flex:1 1 auto;justify-content:center;}
body.device-mobile .toast-wrap{left:12px;right:12px;bottom:12px;}
body.device-mobile .toast{font-size:13px;}
@media(max-width:760px){
 body.device-mobile .content{padding-left:10px;padding-right:10px;}
 body.device-mobile .g4,body.device-mobile .g3{grid-template-columns:repeat(2,minmax(0,1fr));}
 body.device-mobile .inventory-toolbar{grid-template-columns:minmax(0,1fr);gap:10px;}
 body.device-mobile .inventory-toolbar-title{min-height:0;}
 body.device-mobile .inventory-toolbar-controls{grid-template-columns:minmax(0,1fr);}
 body.device-mobile .inventory-toolbar-actions{grid-column:1;flex-wrap:wrap;}
 body.device-mobile .inventory-toolbar-actions .btn{flex:1 1 130px;}
 body.device-mobile .recipe-row{grid-template-columns:minmax(0,1fr);gap:6px;}
 body.device-mobile .receipt-preview-shell{padding:10px;}
}
@media(max-width:380px){
 body.device-mobile .g4,body.device-mobile .g3{grid-template-columns:minmax(0,1fr);}
 body.device-mobile .menu-grid{grid-template-columns:repeat(2,minmax(0,1fr));}
 body.device-mobile .brand{gap:7px;}
 body.device-mobile .shift-status{font-size:10px;}
}


/* ---------- Mobile rebuild layer: layout hardening ---------- */
  /* FIX: was applied to ALL devices; overflow on html/body breaks position:sticky (sidebar) and clips printing on desktop. Mobile only. */
  body.device-mobile { width:100%; max-width:100%; overflow-x:hidden; }
  body.device-mobile #app,
  body.device-mobile .main,
  body.device-mobile .content { width:100%; max-width:100%; min-width:0; }
  body.device-mobile #app { display:flex; flex-direction:column; }
  body.device-mobile .sidebar {
    width:100%; min-width:0; max-width:100%; height:auto; max-height:none;
    position:relative; overflow-x:hidden; overflow-y:visible; flex:0 0 auto;
  }
  body.device-mobile .brand {
    display:grid; grid-template-columns:minmax(0,1fr) auto;
    grid-template-areas:"logo shift" "actions actions";
    align-items:center; gap:9px 12px; padding:12px;
  }
  body.device-mobile .brand-mark { grid-area:logo; min-width:0; }
  body.device-mobile .shift-status { grid-area:shift; margin:0; white-space:nowrap; }
  body.device-mobile .shift-actions { grid-area:actions; display:grid; grid-template-columns:1fr 1fr; width:100%; }
  body.device-mobile .shift-actions .btn { min-height:42px; }
  body.device-mobile .nav {
    display:flex; flex-flow:row nowrap; align-items:stretch;
    width:100%; min-width:0; padding:8px 10px;
    overflow-x:auto; overflow-y:hidden; overscroll-behavior-x:contain;
    -webkit-overflow-scrolling:touch; scrollbar-width:thin;
  }
  body.device-mobile .nav-item { min-height:44px; flex:0 0 auto; max-width:none; }
  body.device-mobile .nav-item span:not(.nav-badge) { white-space:nowrap; }
  body.device-mobile .main { min-width:0; }
  body.device-mobile .topbar {
    position:relative; display:flex; flex-direction:column; align-items:stretch;
    gap:10px; padding:13px 12px; min-width:0;
  }
  body.device-mobile .topbar > div:first-child { min-width:0; }
  body.device-mobile .topbar-title { font-size:20px; overflow-wrap:anywhere; }
  body.device-mobile .topbar-sub { font-size:12px; line-height:1.4; }
  body.device-mobile .topbar-right {
    display:grid; grid-template-columns:repeat(2,minmax(0,1fr));
    align-items:stretch; justify-content:stretch; gap:7px; width:100%; min-width:0;
  }
  body.device-mobile .topbar-right .clock { grid-column:1 / -1; min-width:0; }
  body.device-mobile .topbar-right .device-view-switch { grid-column:1 / -1; width:max-content; max-width:100%; }
  body.device-mobile .topbar-right > .btn { width:100%; min-width:0; min-height:42px; justify-content:center; }
  body.device-mobile .content { padding:13px 10px calc(28px + env(safe-area-inset-bottom)); }
  body.device-mobile .content > *,
  body.device-mobile .grid > *,
  body.device-mobile .panel,
  body.device-mobile .card,
  body.device-mobile .stat-card { min-width:0; max-width:100%; }
  body.device-mobile .g4,
  body.device-mobile .g3 { grid-template-columns:repeat(2,minmax(0,1fr)); }
  body.device-mobile .g2 { grid-template-columns:minmax(0,1fr); }
  body.device-mobile .section-title { align-items:flex-start; }
  body.device-mobile .section-title .hint { max-width:100%; }
  body.device-mobile .panel-head { align-items:flex-start; }
  body.device-mobile .panel-head > * { min-width:0; max-width:100%; }
  body.device-mobile .panel-head .btn-row { display:flex; flex-wrap:wrap; width:100%; }
  body.device-mobile .btn-row > .btn { flex:1 1 auto; justify-content:center; }
  body.device-mobile .tbl-wrap {
    display:block; width:100%; max-width:100%; overflow-x:auto;
    overflow-y:hidden; overscroll-behavior-x:contain;
    -webkit-overflow-scrolling:touch;
  }
  body.device-mobile .tbl-wrap table { width:max-content; min-width:100%; }
  /* Some settings/report tables are not wrapped in .tbl-wrap; keep those scrollable too. */
  body.device-mobile table { display:block; width:100%; max-width:100%; overflow-x:auto; }
  body.device-mobile table thead,
  body.device-mobile table tbody { width:max-content; min-width:100%; }
  body.device-mobile .field-row { display:flex; flex-direction:column; gap:0; }
  body.device-mobile .field-row > .field { width:100%; min-width:0; }
  body.device-mobile .recipe-row { grid-template-columns:minmax(0,1fr); }
  body.device-mobile .modal-backdrop {
    align-items:flex-end; justify-content:center;
    padding: max(8px, env(safe-area-inset-top)) 8px max(8px, env(safe-area-inset-bottom));
  }
  body.device-mobile .modal,
  body.device-mobile .modal.wide {
    width:100%; max-width:none; max-height:94dvh;
    display:flex; flex-direction:column; overflow:hidden;
  }
  body.device-mobile .modal-head,
  body.device-mobile .modal-foot { flex:0 0 auto; }
  body.device-mobile .modal-body {
    flex:1 1 auto; min-height:0; max-height:none;
    overflow-y:auto; overscroll-behavior:contain;
    -webkit-overflow-scrolling:touch;
  }
  body.device-mobile .modal-foot { padding-bottom:max(12px, env(safe-area-inset-bottom)); }
  body.device-mobile .toast-wrap {
    left:10px; right:10px; bottom:max(10px, env(safe-area-inset-bottom));
  }
  body.device-mobile .receipt-preview-shell { max-width:100%; }
  body.device-mobile img, body.device-mobile canvas, body.device-mobile svg { max-width:100%; }
  body.device-mobile pre, body.device-mobile code { overflow-wrap:anywhere; }
@media (max-width: 420px) {
  body.device-mobile .content { padding-left:8px; padding-right:8px; }
  body.device-mobile .g4,
  body.device-mobile .g3 { grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px; }
  body.device-mobile .stat-card { padding:11px; }
  body.device-mobile .stat-card .value { font-size:clamp(18px,5.4vw,24px); letter-spacing:-.5px; }
  body.device-mobile .menu-grid { grid-template-columns:repeat(2,minmax(0,1fr)); gap:7px; }
  body.device-mobile .menu-tile { min-width:0; padding:10px; }
  body.device-mobile .topbar-right { gap:6px; }
  body.device-mobile .device-view-switch button { padding:8px 9px; }
}
@media (max-width: 350px) {
  body.device-mobile .g4,
  body.device-mobile .g3 { grid-template-columns:minmax(0,1fr); }
  body.device-mobile .brand-mark { font-size:20px; }
  body.device-mobile .topbar-title { font-size:18px; }
}

/* ---------- Searchable pickers and list search boxes ---------- */
.select-search{position:relative;min-width:0;}
input.select-search-input{margin:0;}
.select-search-results{
  margin-top:6px;max-height:240px;overflow-y:auto;overscroll-behavior:contain;
  background:#1b1b21;border:1px solid #36363f;border-radius:9px;padding:4px;box-shadow:0 12px 30px rgba(0,0,0,.35);
}
.select-search-results[hidden]{display:none;}
.select-search-option{
  display:flex;align-items:center;justify-content:space-between;gap:12px;width:100%;
  padding:9px 11px;margin:0;border:0;border-radius:6px;background:transparent;color:var(--text);
  text-align:left;font-size:13px;cursor:pointer;
}
.select-search-option > span{min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-weight:700;}
.select-search-option > small{flex:0 0 auto;font-size:11px;color:var(--text-faint);white-space:nowrap;}
.select-search-option:hover,.select-search-option.is-highlighted{background:rgba(255,106,42,.15);color:#fff;}
.select-search-option.is-selected{outline:1px solid rgba(216,255,79,.3);}
.select-search-empty{padding:12px;text-align:center;color:var(--text-faint);font-size:12px;}
input.list-search{width:260px !important;max-width:100%;margin:0;}
[data-list-item][hidden],[data-list-follow][hidden]{display:none !important;}
.list-search-empty{padding:18px;text-align:center;}
body.device-mobile .select-search-option{min-height:44px;font-size:15px;}
body.device-mobile .select-search-results{max-height:min(300px,45vh);}

/* ==========================================================================
   Mobile app layer. Applies only in the mobile layout (body.device-mobile),
   so the desktop layout is unchanged. Comes last so it overrides the older
   mobile rules above. Uses fixed positioning rather than sticky: body has
   overflow-x:hidden, which stops sticky elements from sticking.
   ========================================================================== */
.mobile-menu-btn,.mobile-shift-pill,.mobile-drawer-close,.mobile-tabbar,.mobile-drawer-backdrop,
.pos-mobile-bar,.ticket-mobile-head,.mt-count{display:none;}

body.device-mobile{
  --m-topbar-h:calc(56px + env(safe-area-inset-top));
  --m-tabbar-h:calc(60px + env(safe-area-inset-bottom));
}
body.device-mobile button,body.device-mobile input,body.device-mobile select,body.device-mobile textarea,
body.device-mobile summary,body.device-mobile label,body.device-mobile a{touch-action:manipulation;-webkit-tap-highlight-color:transparent;}
body.device-mobile #app{display:block;min-height:100vh;min-height:100dvh;}
body.device-mobile .main{padding-top:var(--m-topbar-h);padding-bottom:var(--m-tabbar-h);}
body.device-mobile .content{padding:14px 10px 24px;}

/* Top app bar: menu button, page title, shift pill, Options and Reset. */
body.device-mobile .topbar{
  position:fixed;top:0;left:0;right:0;z-index:40;
  display:flex;flex-direction:row;flex-wrap:nowrap;align-items:center;gap:8px;
  height:var(--m-topbar-h);min-height:0;padding:env(safe-area-inset-top) 10px 0;
  background:rgba(11,11,13,.94);border-bottom:1px solid var(--border-soft);
}
body.device-mobile .mobile-menu-btn{
  display:inline-flex;align-items:center;justify-content:center;flex:0 0 44px;width:44px;height:44px;
  border:1px solid var(--border);border-radius:10px;background:#17171b;color:var(--text);padding:0;
}
body.device-mobile .mobile-menu-btn svg{width:22px;height:22px;}
body.device-mobile .topbar-heading{flex:1 1 auto;min-width:0;}
body.device-mobile .topbar-title{font-size:18px;line-height:1.2;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
body.device-mobile .topbar-sub{display:none;}
body.device-mobile .mobile-shift-pill{
  display:inline-flex;align-items:center;gap:6px;flex:0 0 auto;height:32px;padding:0 10px;cursor:pointer;
  border:1px solid var(--border);border-radius:999px;background:#17171b;
  font-size:11px;font-weight:800;letter-spacing:.4px;text-transform:uppercase;color:var(--text-dim);
}
body.device-mobile .mobile-shift-pill .shift-dot{width:8px;height:8px;border-radius:50%;background:var(--bad);box-shadow:0 0 0 3px var(--bad-glow);}
body.device-mobile .mobile-shift-pill.on .shift-dot{background:var(--ok);box-shadow:0 0 0 3px var(--ok-glow);}
body.device-mobile .topbar-right{display:flex;flex:0 0 auto;width:auto;gap:6px;grid-template-columns:none;}
body.device-mobile .topbar-right .clock,
body.device-mobile .topbar-right .device-view-switch,
body.device-mobile .topbar-right > [data-nav]{display:none;}
body.device-mobile .topbar-right > .btn{width:44px;min-width:44px;height:44px;min-height:44px;padding:0;justify-content:center;font-size:0;}
body.device-mobile #openOptionsBtn::before{content:"⚙";font-size:19px;}
body.device-mobile #resetPageBtn::before{content:"⟲";font-size:19px;}

/* Bottom tab bar. */
body.device-mobile .mobile-tabbar{
  display:grid;grid-template-columns:repeat(5,minmax(0,1fr));
  position:fixed;left:0;right:0;bottom:0;z-index:40;height:var(--m-tabbar-h);
  padding:0 4px env(safe-area-inset-bottom);
  background:rgba(16,16,19,.97);border-top:1px solid var(--border);
}
body.device-mobile .mobile-tab{
  position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:3px;
  min-width:0;padding:6px 2px;border:0;border-radius:10px;background:transparent;
  color:var(--text-dim);font-size:11px;font-weight:700;
}
body.device-mobile .mobile-tab svg{width:22px;height:22px;flex:0 0 22px;}
body.device-mobile .mobile-tab > span:not(.mobile-tab-badge){max-width:100%;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}
body.device-mobile .mobile-tab.active{color:#ff8b58;background:var(--ember-glow);}
body.device-mobile .mobile-tab-badge{
  position:absolute;top:5px;left:calc(50% + 6px);min-width:17px;padding:0 5px;border-radius:999px;
  background:var(--warn);color:#251b05;font-size:10px;font-weight:800;line-height:17px;text-align:center;
}

/* Slide-in menu (the desktop sidebar). */
body.device-mobile .sidebar{
  position:fixed;top:0;left:0;bottom:0;z-index:60;
  width:min(86vw,340px);min-width:0;max-width:none;height:100%;max-height:none;
  display:flex;flex-direction:column;overflow-x:hidden;overflow-y:auto;overscroll-behavior:contain;
  border-right:1px solid #292930;border-bottom:0;box-shadow:16px 0 50px rgba(0,0,0,.55);
  padding-bottom:env(safe-area-inset-bottom);
  transform:translateX(-105%);visibility:hidden;
  transition:transform .22s ease,visibility 0s linear .22s;
}
body.device-mobile.mobile-menu-open .sidebar{transform:none;visibility:visible;transition:transform .22s ease;}
body.device-mobile.mobile-menu-open{overflow:hidden;}
body.device-mobile .mobile-drawer-backdrop{
  display:block;position:fixed;inset:0;z-index:55;background:rgba(0,0,0,.6);
  opacity:0;pointer-events:none;transition:opacity .2s ease;
}
body.device-mobile.mobile-menu-open .mobile-drawer-backdrop{opacity:1;pointer-events:auto;}
body.device-mobile .brand{
  display:grid;grid-template-columns:minmax(0,1fr) auto;
  grid-template-areas:"logo close" "shift shift" "actions actions";
  align-items:center;gap:12px;padding:max(14px,env(safe-area-inset-top)) 14px 14px;
}
body.device-mobile .brand-mark{grid-area:logo;min-width:0;}
body.device-mobile .brand-sub{display:none;}
body.device-mobile .mobile-drawer-close{
  grid-area:close;display:inline-flex;align-items:center;justify-content:center;width:44px;height:44px;padding:0;
  border:1px solid var(--border);border-radius:10px;background:#17171b;color:var(--text);font-size:18px;
}
body.device-mobile .shift-status{grid-area:shift;margin:0;font-size:12px;}
body.device-mobile .shift-actions{grid-area:actions;display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:0;width:100%;}
body.device-mobile .shift-actions .btn{min-height:44px;font-size:12px;}
body.device-mobile .nav{
  display:flex;flex-flow:column nowrap;align-items:stretch;gap:2px;flex:1 0 auto;
  width:100%;padding:8px 10px 16px;overflow:visible;white-space:normal;
}
body.device-mobile .nav-item{width:100%;min-width:0;min-height:48px;padding:10px 12px;font-size:15px;border-radius:10px;}
body.device-mobile .nav-item svg{width:18px;height:18px;flex:0 0 18px;}
body.device-mobile .nav-item span:not(.nav-badge){white-space:normal;}

/* Tables become cards: one card per row, each value with its column name. */
body.device-mobile .m-cards-wrap{overflow:visible;padding:10px;}
body.device-mobile table.m-cards{display:block;width:100%;min-width:0;max-width:100%;overflow:visible;font-size:14px;}
body.device-mobile table.m-cards > thead{display:none;}
body.device-mobile table.m-cards > tbody{display:block;width:100%;min-width:0;}
body.device-mobile table.m-cards tr{
  display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px 12px;
  margin:0 0 10px;padding:12px;border:1px solid var(--border);border-radius:12px;background:var(--surface-2);
}
body.device-mobile table.m-cards tr:last-child{margin-bottom:0;}
body.device-mobile table.m-cards td,body.device-mobile table.m-cards th{
  display:block;min-width:0;padding:0;border:0;text-align:left;font-size:14px;line-height:1.4;
  white-space:normal;overflow-wrap:anywhere;
}
body.device-mobile table.m-cards td[data-label]:not([data-label=""])::before{
  content:attr(data-label);display:block;margin-bottom:2px;
  font-size:10.5px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;color:var(--text-faint);
}
body.device-mobile table.m-cards td:first-child{grid-column:1 / -1;font-size:15px;font-weight:800;}
body.device-mobile table.m-cards td.m-wide,body.device-mobile table.m-cards td.m-full{grid-column:1 / -1;}
body.device-mobile table.m-cards td.m-wide .btn-row{justify-content:stretch !important;flex-wrap:wrap !important;}
body.device-mobile table.m-cards td.m-wide .btn{min-height:44px;flex:1 1 0;justify-content:center;}
body.device-mobile table.m-cards td.m-wide > div{min-width:0 !important;}
body.device-mobile table.m-cards td input,body.device-mobile table.m-cards td select{width:auto;flex:1 1 120px;}
body.device-mobile table.m-cards tr.m-plain{display:block;padding:0;border:0;background:none;}
body.device-mobile table.m-cards tr.m-plain > td{padding:4px 2px;}
/* Tables without a header row (two-column summaries, receipts) stay tables. */
body.device-mobile table:not(.m-cards){display:table;width:100%;max-width:100%;overflow:visible;}
body.device-mobile table:not(.m-cards) > thead,body.device-mobile table:not(.m-cards) > tbody{width:auto;min-width:0;}

/* POS: one pane at a time (menu or order ticket), with a cart bar. */
body.device-mobile .pos-wrap{display:block;}
body.device-mobile .pos-wrap.pane-menu > .ticket{display:none;}
body.device-mobile .pos-wrap.pane-cart > div:first-child{display:none;}
body.device-mobile .pos-wrap.pane-menu{padding-bottom:84px;}
body.device-mobile .cat-filter{flex-wrap:nowrap;overflow-x:auto;padding-bottom:4px;margin-bottom:12px;-webkit-overflow-scrolling:touch;}
body.device-mobile .cat-chip{flex:0 0 auto;padding:8px 14px;font-size:13px;}
body.device-mobile .menu-tile{position:relative;min-height:104px;}
body.device-mobile .menu-tile .mt-name{padding-right:26px;}
body.device-mobile .mt-count{
  display:flex;align-items:center;justify-content:center;position:absolute;top:8px;right:8px;
  min-width:24px;height:24px;padding:0 6px;border-radius:999px;background:var(--ember);color:#160b05;font-size:12px;font-weight:900;
}
body.device-mobile .pos-mobile-bar{
  display:flex;align-items:center;justify-content:space-between;gap:10px;
  position:fixed;left:8px;right:8px;bottom:calc(var(--m-tabbar-h) + 8px);z-index:35;
  padding:9px 9px 9px 14px;border:1px solid rgba(255,106,42,.45);border-radius:14px;
  background:#1f1f25;box-shadow:0 10px 30px rgba(0,0,0,.5);
}
body.device-mobile .pos-wrap.pane-cart > .pos-mobile-bar{display:none;}
body.device-mobile .pmb-info{display:flex;flex-direction:column;min-width:0;line-height:1.25;}
body.device-mobile .pmb-info span{font-family:var(--mono);font-weight:800;color:var(--accent);}
body.device-mobile .pos-mobile-bar .btn{flex:0 0 auto;min-height:46px;}
body.device-mobile .ticket{display:flex;flex-direction:column;position:static;top:auto;margin-bottom:92px;}
body.device-mobile .ticket-mobile-head{display:flex;align-items:center;gap:12px;order:0;padding:12px;border-bottom:1px dashed #3a3a42;}
body.device-mobile .ticket-mobile-head .btn{flex:0 0 auto;min-height:44px;}
body.device-mobile .ticket-lines{order:1;max-height:none;overflow:visible;padding:6px 12px;}
body.device-mobile .ticket-head{order:2;}
body.device-mobile .ticket-totals{order:3;}
body.device-mobile .ticket-actions{
  order:4;position:fixed;left:0;right:0;bottom:var(--m-tabbar-h);z-index:35;
  display:grid;grid-template-columns:minmax(0,1fr) auto;gap:8px;margin:0;
  padding:10px;background:#16161a;border-top:1px solid var(--border);box-shadow:0 -10px 24px rgba(0,0,0,.4);
}
body.device-mobile .ticket-actions .btn{min-height:48px;justify-content:center;width:auto;margin:0;}
body.device-mobile .ticket-line{flex-wrap:wrap;align-items:center;row-gap:8px;}
body.device-mobile .ticket-line .tl-name{flex:1 1 100%;}
body.device-mobile .ticket-line .qty-ctrl button{width:40px;height:40px;}
body.device-mobile .ticket-line .tl-name{font-size:14px;}
body.device-mobile .ticket-line .tl-price{margin-left:auto;width:auto;font-size:14px;}
body.device-mobile .ticket-line .qty-ctrl span{width:26px;font-size:15px;}
body.device-mobile .ticket-line .tl-remove{min-width:40px;min-height:40px;}

body.device-mobile .grid > .card.m-span,body.device-mobile .grid > .panel{grid-column:1 / -1;}
/* Search boxes with an icon: keep the room the icon needs. The general mobile
   input rule above (input:not(...):not(...):not(...)) is more specific and
   resets the padding, so these need !important. */
body.device-mobile .inv-search-wrap input{padding-left:34px !important;}
body.device-mobile .menu-search-wrap input{padding-left:40px !important;height:auto;}
body.device-mobile .menu-search-icon{top:50%;transform:translateY(-50%);}

/* Filter rows in panel headers: two controls per line, search on its own. */
body.device-mobile .panel-head .btn-row > select,
body.device-mobile .panel-head .btn-row > input{flex:1 1 calc(50% - 8px);min-width:0;width:auto !important;}
body.device-mobile .panel-head .btn-row > input[type=text],
body.device-mobile .panel-head .btn-row > input[type=search]{flex-basis:100%;}

/* Comfortable touch sizes: buttons and tabs 44px, small buttons and chips 40px. */
body.device-mobile .btn{min-height:44px;}
body.device-mobile .btn.sm{min-height:40px;}
body.device-mobile .tab{min-height:44px;}
body.device-mobile .cat-chip{min-height:40px;}

/* Expand/collapse rows ("Payment history", "Change order date") get a full
   touch-sized row; some have inline padding, hence !important. */
body.device-mobile summary{padding-top:13px !important;padding-bottom:13px !important;cursor:pointer;}

/* Receipts (print and on-screen preview) keep their own cell sizing: the older
   mobile rule "body.device-mobile tbody td" would otherwise enlarge and pad the
   receipt columns and cut off the right-hand values. */
body.device-mobile .print-doc td,body.device-mobile .print-doc th{padding:2px 0;font-size:inherit;border:none;}

/* Toasts sit below the top bar so they never cover the tab bar or cart bar. */
body.device-mobile .toast-wrap{top:calc(var(--m-topbar-h) + 8px);bottom:auto;left:10px;right:10px;}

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
function getChannels(){ return [...new Set([...CHANNELS, ...(state?.platforms||[]).map(p=>String(p.name||"").trim()).filter(Boolean)])]; }
const PAYMENT_METHODS = ["Cash","Card","Bank Transfer","JazzCash/Easypaisa","Credit","Foodpanda/Platform","Owner / No Charge","Other"];
const OWNER_NAMES = ["Mustafa","Ayaan"];
const ORDER_STATUSES = ["Accepted","Cancelled"];
const UNITS = ["g","kg","ml","l","pcs","pack","bottle","dozen"];
const UNIT_FAMILY = {g:"mass",kg:"mass",ml:"vol",l:"vol",pcs:"count",dozen:"count",pack:"count",bottle:"count"};
const UNIT_TO_BASE = {g:1,kg:1000,ml:1,l:1000,pcs:1,dozen:12,pack:1,bottle:1};
const EXPENSE_CATEGORIES = ["Rent","Electricity","Gas","Internet","Salaries","Packaging","Delivery","Cleaning Supplies","Marketing","Advertising","Repairs","Maintenance","Equipment","Miscellaneous","Other"];
const WASTE_REASONS = ["Burnt/Spoiled during prep","Expired","Damaged","Overproduction","Spillage","Other"];
const MOVEMENT_TYPES = ["Purchase","Sale/Recipe Deduction","Order Cancellation Restock","Waste","Damage","Manual Adjustment","Stock Transfer","Opening Stock","Production Consumption","Production Output"];

/* ---------------- state ---------------- */
let state = null;
let saveTimer = null;
const view = { listSearch:{}, nav:"dashboard", dashboardRange:"today", dashboardCustom:{from:null,to:null}, posCart:[], posOrder:{}, posCatFilter:"All", posSearch:"", menuSearch:"", menuCatFilter:"All", plRange:"today", plCustom:{from:null,to:null}, ordersFilter:{}, ownerFilter:"All", invSort:"name", modal:null };

function uid(prefix){ return prefix+"_"+Date.now().toString(36)+Math.random().toString(36).slice(2,7); }
function todayISO(){ return localISODate(new Date()); }
function localTimeInputValue(){ const d=new Date(); return String(d.getHours()).padStart(2,'0')+':'+String(d.getMinutes()).padStart(2,'0'); }
function nowTimeStr(){ return new Date().toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'}); }
// Read a stored order time: "19:30", "19:30:45", "07:30 PM", "7:05 p.m.",
// "12:15 am". Returns {hour,minute,second} on a 24-hour clock, or null.
function parseClockTime(raw){
  const m=String(raw||'').trim().match(/^(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(?:([ap])\.?\s*m\.?)?$/i);
  if(!m) return null;
  let hour=Number(m[1]);
  if(m[4]){ hour=hour%12; if(m[4].toLowerCase()==='p') hour+=12; }
  return {hour, minute:Number(m[2]), second:Number(m[3]||0)};
}
// Convert stored date + locale-formatted time (including 12-hour AM/PM)
// into a sortable numeric timestamp. Never sort display-time strings alphabetically.
function orderDateTimeValue(record){
  const date=String(record?.date||'');
  const raw=String(record?.time||'').trim();
  const t=parseClockTime(raw);
  if(!/^\d{4}-\d{2}-\d{2}$/.test(date) || !t) return Date.parse(date+' '+raw)||0;
  const [year,month,day]=date.split('-').map(Number);
  return Date.UTC(year,month-1,day,t.hour,t.minute,t.second);
}
// Extract numeric sequence from order numbers such as ORD-1039.
function orderSequenceValue(order){
  const match = String(order?.orderNumber || "").match(/(\d+)\s*$/);
  return match ? Number(match[1]) : 0;
}
// Assign after-midnight orders to the previous restaurant business date.
// A backdated order (entered later with "Change order date") belongs to the
// date that was chosen: its stored time is when it was typed in, not when it
// was served, so it must not move it to the previous day.
function businessDateForRecord(record){
 const date=String(record?.date||''), raw=String(record?.time||'00:00').trim(), start=String(state?.settings?.businessDayStart||'17:00');
 if(!/^\d{4}-\d{2}-\d{2}$/.test(date)) return date;
 if(record?.entryType==='Backdated') return date;
 const t=parseClockTime(raw);
 if(!t) return date;
 const time=String(t.hour).padStart(2,'0')+':'+String(t.minute).padStart(2,'0');
 if(time<start){const d=new Date(date+'T12:00:00');d.setDate(d.getDate()-1);return localISODate(d);}
 return date;
}
function currentBusinessDate(){const d=new Date();if(localTimeInputValue()<String(state?.settings?.businessDayStart||'17:00'))d.setDate(d.getDate()-1);return localISODate(d);}
// Calendar helpers use the browser's local timezone.
function localISODate(date=new Date()){
  const y=date.getFullYear(), m=String(date.getMonth()+1).padStart(2,"0"), d=String(date.getDate()).padStart(2,"0");
  return `${y}-${m}-${d}`;
}
function orderWeekStartISO(){
  const d=new Date(); d.setHours(0,0,0,0);
  const day=(d.getDay()+6)%7; // Monday = 0
  d.setDate(d.getDate()-day);
  return localISODate(d);
}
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
// Always call the PHP file currently open in the browser. This also works
// when the file is temporarily named index(5).php during testing.
const API_ENDPOINT = window.location.pathname;
async function api(action, payload){
  try{
    const isGet = action === 'state' || action === 'health';
    const res = await fetch(API_ENDPOINT+'?action='+encodeURIComponent(action), {
      method:isGet?'GET':'POST',
      cache:'no-store',
      headers:{'Content-Type':'application/json','Cache-Control':'no-cache'},
      body:isGet?undefined:JSON.stringify(payload||{})
    });
    const json = await res.json();
    if(!res.ok || json.error) throw new Error(json.error || 'Server request failed');
    // Callers decide whether to use json.state. A save response must never
    // replace the in-memory state: changes made while it was in flight would be lost.
    return json;
  }catch(e){ console.error(e); toast('⚠ '+e.message); return null; }
}
// Saving. Every change bumps changeVersion; a successful save records the
// version it sent in savedVersion. Saves run one at a time, in order, and each
// sends the newest state, so an older save can never land after a newer one.
let serverSaveTimer=null;
let saveChain=Promise.resolve();
let changeVersion=0, savedVersion=0;
function hasUnsavedChanges(){ return changeVersion>savedVersion; }
function scheduleSave(){ changeVersion++; clearTimeout(serverSaveTimer); serverSaveTimer=setTimeout(()=>{ serverSaveTimer=null; persist(true); },300); }
function persist(showError=true){
  if(serverSaveTimer){ clearTimeout(serverSaveTimer); serverSaveTimer=null; }
  changeVersion++; // callers that save directly have changed state too
  const run=saveChain.then(async()=>{
    if(!state) return null;
    const version=changeVersion;
    const result=await api('save_state',{state});
    if(result && result.ok===true) savedVersion=Math.max(savedVersion,version);
    else if(showError) toast('⚠ Could not save POS data');
    return result;
  });
  saveChain=run.catch(()=>null);
  return run;
}
// Send any change still waiting for its save timer (or whose save failed), and
// wait for saves already on their way, so a reload from MySQL never overwrites
// newer local changes.
async function flushSaves(){
  if(serverSaveTimer || hasUnsavedChanges()) persist(false);
  await saveChain;
  return !hasUnsavedChanges();
}
function mutate(fn){ fn(); scheduleSave(); render(); }
function rebuildInventoryCostsFromPurchases(){
  if(!state || !Array.isArray(state.ingredients) || !Array.isArray(state.purchases)) return;
  state.ingredients.forEach(ing=>{
    const purchases=state.purchases.filter(p=>String(p.ingredientId)===String(ing.id));
    let purchaseQty=0, purchaseValue=0;
    purchases.forEach(p=>{
      const rawPrice=Number(p.pricePerUnit ?? p.unitPrice ?? 0);
      const qty=Number(p.qty)||0;
      if(qty<=0 || !Number.isFinite(rawPrice) || rawPrice<=0) return;
      const sameFamily=UNIT_FAMILY[p.unit]===UNIT_FAMILY[ing.unit];
      if(!sameFamily) return;
      const factor=UNIT_TO_BASE[p.unit]/UNIT_TO_BASE[ing.unit];
      const q=qty*factor;
      const unitCost=rawPrice/factor;
      purchaseQty+=q;
      purchaseValue+=q*unitCost;
    });
    // Only rebuild automatically when purchase history provides a real cost.
    // An explicitly entered inventory cost remains untouched.
    if(purchaseQty>0 && (!Number.isFinite(Number(ing.avgCost)) || Number(ing.avgCost)<=0)){
      ing.avgCost=purchaseValue/purchaseQty;
      ing.lastCost=ing.avgCost;
    }
  });
}

function migrateState(){
  if(!state) return;
  state.ingredients ||= []; state.menu ||= []; state.deals ||= []; state.menuCategories ||= []; state.suppliers ||= []; state.platforms ||= [];
  // Keep a dedicated editable category list so categories can exist before any product uses them.
  state.menu.forEach(m=>{
    const c=String(m.category||"Uncategorized").trim()||"Uncategorized";
    m.category=c;
    if(!state.menuCategories.includes(c)) state.menuCategories.push(c);
    if(!Number.isFinite(Number(m.foodpandaPrice)) || Number(m.foodpandaPrice)<=0) m.foodpandaPrice=Number(m.price)||0;
  });
  if(!state.menuCategories.length) state.menuCategories=["Uncategorized"];
  if(!state.menuCategories.includes("DEALS")) state.menuCategories.push("DEALS");
  state.customers ||= []; state.orders ||= []; state.platformSettlements ||= []; state.credits ||= []; state.purchases ||= []; state.expenses ||= []; state.moneyMovements ||= []; state.waste ||= []; state.stockMovements ||= []; state.productionRecipes ||= []; state.productionLogs ||= []; state.shifts ||= []; state.ownerPayments ||= [];
  // Owner orders are identified on each order; old orders remain normal sales.
  state.orders.forEach(o=>{ if(o.ownerName==null) o.ownerName=""; if(o.ownerCost==null) o.ownerCost=Number(o.cogs)||0; if(o.status!=="Cancelled") o.status="Accepted"; });
  syncCustomersFromOrders();
  rebuildInventoryCostsFromPurchases();
  state.settings ||= {};
  const s=state.settings;
  s.restaurantName ||= 'Bunkr22'; s.brandLogo ||= ''; s.currencySymbol ||= 'Rs.'; s.orderPrefix ||= 'ORD';
  if(typeof s.shiftOn!=="boolean") s.shiftOn=false;
  s.shiftStart ||= ""; s.shiftEnd ||= "";
  s.businessDayStart ||= "17:00"; s.businessDayEnd ||= "06:00";
  if(typeof s.autoPrintReceipt!=="boolean") s.autoPrintReceipt=true;
  if(!Number.isFinite(Number(s.orderCounter))) s.orderCounter=1001;

  // Global Order Customization: one shared set of choices can be used by every
  // product that has customization enabled. Existing per-product modifiers are
  // migrated into the global list so the current setup is not lost.
  if(!Array.isArray(s.globalModifierGroups)) s.globalModifierGroups=[];
  let legacyGroups=[];
  state.menu.forEach(m=>{
    if(!Array.isArray(m.modifierGroups)) m.modifierGroups=[];
    m.modifierGroups.forEach(g=>{
      if(!Array.isArray(g.options)) g.options=[];
      if(typeof g.required!=="boolean") g.required=false;
      if(typeof g.multi!=="boolean") g.multi=false;
    });
    if(typeof m.customizationEnabled!=="boolean") m.customizationEnabled=m.modifierGroups.length>0;
    if(typeof m.enableSpices!=="boolean") m.enableSpices=true;
    if(typeof m.enableAddons!=="boolean") m.enableAddons=false;
    if(!legacyGroups.length && m.modifierGroups.length) legacyGroups=JSON.parse(JSON.stringify(m.modifierGroups));
  });
  if(!s.globalModifierGroups.length && legacyGroups.length) s.globalModifierGroups=legacyGroups;
}
async function loadState(){
  if(!(await flushSaves())){
    // A change could not be saved. Keep it on screen instead of replacing it
    // with the older copy from MySQL; the next change retries the save.
    toast('⚠ Recent changes are not saved yet, so this screen was not reloaded. Check the connection.');
    return false;
  }
  const versionBeforeLoad=changeVersion;
  const result=await api('state');
  if(!result || !result.state) return false;
  // Something changed while the copy was downloading: keep the newer local
  // state (its save is already scheduled) rather than the older download.
  if(changeVersion!==versionBeforeLoad) return true;
  state=result.state; migrateState(); return true;
}

async function refreshData(){
  const ok=await loadState();
  if(ok){
    view.posCart=[]; view.posPane="menu";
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
  state.productionLogs=[];
  state.ingredients.forEach(i=>{ i.currentStock=0; i.openingStock=0; });
  state.settings.orderCounter=1001;
  view.posCart=[]; view.posPane="menu";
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
  // List search boxes on this page (keys start with the page name).
  Object.keys(view.listSearch||{}).forEach(k=>{ if(k===view.nav||k.startsWith(view.nav+'-')) delete view.listSearch[k]; });
  if(view.nav==="pos"){
    view.posCart=[]; view.posPane="menu";
    view.posOrder={};
    view.posCatFilter="All";
    view.posSearch="";
  }else if(view.nav==="dashboard") {
    view.dashboardRange="today";
    view.dashboardCustom={from:null,to:null};
  }else if(view.nav==="orders"){
    view.ordersFilter={};
  }else if(view.nav==="crm"){
    view.crmSearch=""; view.crmSegment="All";
  }else if(view.nav==="ownerOrders"){
    view.ownerFilter="All";
  }else if(view.nav==="moneyFlow" || view.nav==="cashFlow" || view.nav==="bankFlow"){
    view.moneyRange="today"; view.moneyCustom={from:null,to:null};
  }else if(view.nav==="pl"){
    view.plRange="today";
    view.plCustom={from:null,to:null};
  }else if(view.nav==="reports"){
    view.repRange="today"; view.repCustom={from:null,to:null};
  }else if(view.nav==="inventory"){
    view.invSort="name";
  }else if(view.nav==="menu"){
    view.menuSearch="";
    view.menuCatFilter="All";
  }
  render();
  toast("Page reset");
}

/* ---------------- computed helpers ---------------- */
function getIngredient(id){ return state.ingredients.find(i=>i.id===id); }
function getMenuItem(id){ return state.menu.find(m=>m.id===id); }
function getPlatform(channel){
  const wanted=String(channel||"").trim().toLowerCase();
  return (state.platforms||[]).find(p=>String(p.name||"").trim().toLowerCase()===wanted) || {commissionPercent:0,fixedCommission:0,taxOnCommission:0};
}
function calculatePlatformCommission(netSale, channel){
  const plat=getPlatform(channel);
  const base=Math.max(0,Number(netSale)||0);
  const commission=base*(Number(plat.commissionPercent)||0)/100+(Number(plat.fixedCommission)||0);
  const tax=commission*(Number(plat.taxOnCommission)||0)/100;
  return Math.max(0,commission+tax);
}

// Channel-specific selling price. Direct/other channels use the normal menu price.
// Foodpanda can have its own price so platform commission is calculated on the Panda price.
function getMenuItemPrice(item, channel){
  if(!item) return 0;
  const ch=String(channel||"Direct").trim().toLowerCase();
  if(ch==="foodpanda") {
    const panda=Number(item.foodpandaPrice);
    if(Number.isFinite(panda) && panda>0) return panda;
  }
  return Number(item.price)||0;
}

function getModifierGroupsForItem(item){
  if(!item || item.customizationEnabled!==true) return [];
  const valid = g => g && Array.isArray(g.options) && g.options.some(o => String(typeof o==='string' ? o : (o?.name||'')).trim());
  const allowsType = g => {
    const type = g.type || 'spices'; // legacy sections remain available as spices
    if(type === 'addons') return item.enableAddons === true;
    return item.enableSpices !== false;
  };
  // Shared sections are not tied to specific product IDs. Each product's
  // independent Spices/Add-ons checkboxes determine which section types appear.
  const globalGroups = (state.settings?.globalModifierGroups||[]).filter(g =>
    valid(g) && allowsType(g)
  );
  if(Array.isArray(state.settings?.globalModifierGroups) && state.settings.globalModifierGroups.length) return globalGroups;
  return (Array.isArray(item.modifierGroups)?item.modifierGroups:[]).filter(g=>valid(g)&&allowsType(g));
}

function menuItemRecipeCost(item){
  let cost=0;
  (item?.recipe||[]).forEach(line=>{
    const ing = getIngredient(line.ingredientId);
    if(!ing) return;
    const convQty = convert(line.qty, line.unit, ing.unit);
    cost += convQty * (Number(ing.avgCost)||0);
  });
  return cost;
}
// If the owner entered a product cost manually, use it for profit/COGS.
// Recipe lines are still used separately to deduct ingredients from stock.
function menuItemFoodCost(item){
  if(item && item.costPrice!==undefined && item.costPrice!==null && item.costPrice!=='' && Number.isFinite(Number(item.costPrice))) return Math.max(0,Number(item.costPrice));
  return menuItemRecipeCost(item);
}
function channelProfit(item, channel){
  const price=getMenuItemPrice(item,channel);
  const cost=menuItemFoodCost(item);
  const isPanda=String(channel||'').toLowerCase()==='foodpanda';
  const commission=isPanda?calculatePlatformCommission(price,channel):0;
  return {price,cost,commission,profit:price-cost-commission};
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
function statusBadge(s){ return `<span class="badge ${String(s||'').toLowerCase().replace(/ /g,'')}">${esc(s||'')}</span>`; }
function stockBadge(i){
  const status=stockStatus(i);
  const label=status==='out'?'Out of Stock':status==='low'?'Low Stock':'In Stock';
  return `<span class="badge ${status}">${label}</span>`;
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
    if(oi.dealId){ applyDealInventory(oi,order,-1); return; }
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
    if(oi.dealId){ applyDealInventory(oi,order,1); return; }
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
    if(oi.dealId){ cogs += (Number.isFinite(Number(oi.dealCostSnapshot))?Number(oi.dealCostSnapshot):dealLineCost(getDeal(oi.dealId)))*Number(oi.qty||0); return; }
    const menuItem = getMenuItem(oi.menuItemId);
    if(!menuItem) return;
    cogs += (menuItemFoodCost(menuItem)+(oi.modifiers||[]).reduce((sum,x)=>sum+(Number(x.cost)||0)*(Number(x.qty)||1),0))*oi.qty;
  });
  return cogs;
}
function computeCartCOGS(cart){
  let cogs=0;
  (cart||[]).forEach(line=>{
    if(line.dealId){ cogs += (Number.isFinite(Number(line.dealCostSnapshot))?Number(line.dealCostSnapshot):dealLineCost(getDeal(line.dealId)))*Number(line.qty||0); return; }
    const menuItem=getMenuItem(line.menuItemId);
    if(menuItem) cogs += (menuItemFoodCost(menuItem)+(line.modifiers||[]).reduce((sum,x)=>sum+(Number(x.cost)||0)*(Number(x.qty)||1),0))*Number(line.qty||0);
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
  // Apply the selected channel's configured platform fee before profit is calculated.
  // Foodpanda's percentage is calculated on discounted net item sales.
  const commission = calculatePlatformCommission(netSale,opts.channel);
  const taxAmount = opts.enableTax ? netSale*(opts.taxRate||0)/100 : 0;
  const serviceAmount = opts.enableService ? netSale*(opts.serviceRate||0)/100 : 0;
  const deliveryCharge = Number(opts.deliveryCharge||0);
  const tip = Number(opts.tip||0);
  const total = netSale + taxAmount + serviceAmount + deliveryCharge + tip;
  return {subtotal, discountAmount, netSale, commission, taxAmount, serviceAmount, deliveryCharge, tip, total};
}

/* ---------------- date range helpers ---------------- */
function inRange(dateStr, range, custom){
  const d=String(dateStr||'');
  const today=todayISO();
  if(!/^\d{4}-\d{2}-\d{2}$/.test(d)) return false;
  if(range==="today") return d===today;
  if(range==="yesterday"){
    const y=new Date(today+"T12:00:00"); y.setDate(y.getDate()-1);
    return d===localISODate(y);
  }
  if(range==="week"){
    const t=new Date(today+"T12:00:00");
    const monday=new Date(t); monday.setDate(t.getDate()-((t.getDay()+6)%7));
    return d>=localISODate(monday) && d<=today;
  }
  if(range==="month") return d>=today.slice(0,7)+"-01" && d<=today;
  if(range==="custom") return (!custom?.from || d>=custom.from) && (!custom?.to || d<=custom.to);
  return true;
}
// Order reports follow the restaurant's configured business-day boundary (for example 5 PM to 6 AM).
function inOrderRange(order, range, custom){
  const d=businessDateForRecord(order), today=currentBusinessDate();
  if(!/^\d{4}-\d{2}-\d{2}$/.test(d)) return false;
  if(range==="today") return d===today;
  if(range==="yesterday"){const y=new Date(today+"T12:00:00");y.setDate(y.getDate()-1);return d===localISODate(y);}
  if(range==="week"){const t=new Date(today+"T12:00:00");t.setDate(t.getDate()-((t.getDay()+6)%7));return d>=localISODate(t)&&d<=today;}
  if(range==="month") return d>=today.slice(0,7)+"-01"&&d<=today;
  if(range==="custom") return (!custom?.from||d>=custom.from)&&(!custom?.to||d<=custom.to);
  return true;
}
function inBusinessDateRange(dateStr,range,custom){
  const d=String(dateStr||''),today=currentBusinessDate();
  if(!/^\d{4}-\d{2}-\d{2}$/.test(d)) return false;
  if(range==="today") return d===today;
  if(range==="yesterday"){const y=new Date(today+"T12:00:00");y.setDate(y.getDate()-1);return d===localISODate(y);}
  if(range==="week"){const t=new Date(today+"T12:00:00");t.setDate(t.getDate()-((t.getDay()+6)%7));return d>=localISODate(t)&&d<=today;}
  if(range==="month") return d>=today.slice(0,7)+"-01"&&d<=today;
  if(range==="custom") return (!custom?.from||d>=custom.from)&&(!custom?.to||d<=custom.to);
  return true;
}
function financialPeriodOrders(range, custom){
  return (state.orders||[]).filter(o=>o.status!=="Cancelled" && !o.ownerName && o.orderType!=="PR" && inOrderRange(o,range,custom));
}
function financialPeriodExtras(range, custom){
  const expenses=(state.expenses||[]).filter(e=>inBusinessDateRange(e.date,range,custom));
  const waste=(state.waste||[]).filter(w=>inBusinessDateRange(w.date,range,custom));
  const preparedCancellations=(state.orders||[]).filter(o=>o.status==="Cancelled" && o.cancellationType==="prepared" && !o.ownerName && inOrderRange(o,range,custom));
  return {expenses,waste,preparedCancellations,
    expenseTotal:expenses.reduce((s,e)=>s+Number(e.amount||0),0),
    wasteTotal:waste.reduce((s,w)=>s+Number(w.cost||0),0),
    cancellationLoss:preparedCancellations.reduce((s,o)=>s+Math.max(0,Number(o.cancellationCost ?? o.cogs ?? 0)),0)};
}
function calculateProfitSummary(orders, extras){
  const grossSales=orders.reduce((s,o)=>s+Number(o.subtotal||0),0);
  const discounts=orders.reduce((s,o)=>s+Number(o.discountAmount||0),0);
  const netSales=Math.max(0,grossSales-discounts);
  const cogs=orders.reduce((s,o)=>s+Number(o.cogs||0),0);
  const commission=orders.reduce((s,o)=>s+Number(o.commission||0),0);
  const grossProfit=netSales-cogs;
  const netProfit=grossProfit-commission-(extras.expenseTotal||0)-(extras.wasteTotal||0)-(extras.cancellationLoss||0);
  return {grossSales,discounts,netSales,cogs,commission,grossProfit,expenses:extras.expenseTotal||0,waste:extras.wasteTotal||0,cancellationLoss:extras.cancellationLoss||0,netProfit};
}

/* ==================================================================
   RENDER — root dispatcher
================================================================== */
function getDeviceView(){
  try{return localStorage.getItem('bunkr22DeviceView')||'auto';}catch(e){return 'auto';}
}
function setDeviceView(mode){
  const valid=['auto','desktop','mobile']; if(!valid.includes(mode)) mode='auto';
  try{localStorage.setItem('bunkr22DeviceView',mode);}catch(e){}
  applyDeviceView();
}
function applyDeviceView(){
  const mode=getDeviceView();
  const mobile=mode==='mobile'||(mode==='auto'&&window.matchMedia&&window.matchMedia('(max-width: 760px), (pointer: coarse) and (max-height: 500px)').matches);
  document.body.classList.toggle('device-mobile',mobile);
  document.body.classList.toggle('device-desktop',mode==='desktop');
  // The slide-in menu only exists in the mobile layout.
  if(!mobile) view.mobileMenuOpen=false;
  document.body.classList.toggle('mobile-menu-open',mobile&&!!view.mobileMenuOpen);
}
let bunkrBluetoothDevice=null;
function openOptionsModal(){
  const mode=getDeviceView();
  const supported=!!(navigator.bluetooth&&navigator.bluetooth.requestDevice);
  const deviceName=bunkrBluetoothDevice?(bunkrBluetoothDevice.name||'Bluetooth printer'):'No BLE device connected';
  openModal({title:'Options · Device & Printer',body:`
    <div class="field"><label>POS Display View</label>
      <div class="device-view-switch" style="width:max-content;max-width:100%;">
        <button type="button" data-device-mode="auto" class="${mode==='auto'?'active':''}">Auto</button>
        <button type="button" data-device-mode="desktop" class="${mode==='desktop'?'active':''}">Desktop</button>
        <button type="button" data-device-mode="mobile" class="${mode==='mobile'?'active':''}">Mobile</button>
      </div>
      <div class="foot-note">Auto detects the current screen size. Desktop keeps the full POS layout; Mobile rearranges navigation, products and order panels for touch screens.</div>
    </div>
    <div class="divider" style="height:1px;background:var(--border);margin:18px 0;"></div>
    <h3 style="margin:0 0 8px;">Bluetooth Printer</h3>
    <div class="bluetooth-status" id="bluetoothPrinterStatus"><strong>Status:</strong> ${esc(deviceName)}</div>
    <div class="btn-row" style="margin-top:12px;">
      <button class="btn primary" type="button" id="connectBluetoothPrinterBtn" ${supported?'':'disabled'}>Connect Bluetooth Device</button>
      <button class="btn danger" type="button" id="disconnectBluetoothPrinterBtn" ${bunkrBluetoothDevice?'':'disabled'}>Disconnect</button>
    </div>
    <div class="foot-note" style="margin-top:10px;">${supported?'Bluetooth device selection is available in this browser when opened on a supported HTTPS page or localhost.':'This browser does not provide Web Bluetooth. Use Windows Bluetooth settings to pair the printer.'}</div>
    <div class="foot-note">Important: Many portable thermal printers use Classic Bluetooth (SPP). A normal web page cannot directly print to those devices through Web Bluetooth. Pair the printer in Windows and select it as the system/default printer; the existing receipt and KOT printing flow remains unchanged. BLE connection here is for compatible Bluetooth Low Energy devices only.</div>
  `,foot:'<button class="btn" data-modal-close>Close</button>',onMount:(wrap)=>{
    wrap.querySelectorAll('[data-device-mode]').forEach(btn=>btn.onclick=()=>{
      setDeviceView(btn.getAttribute('data-device-mode'));
      wrap.querySelectorAll('[data-device-mode]').forEach(b=>b.classList.toggle('active',b===btn));
    });
    const connect=wrap.querySelector('#connectBluetoothPrinterBtn');
    if(connect) connect.onclick=async()=>{
      if(!navigator.bluetooth||!navigator.bluetooth.requestDevice){toast('Web Bluetooth is not supported in this browser');return;}
      try{
        const device=await navigator.bluetooth.requestDevice({acceptAllDevices:true,optionalServices:['battery_service']});
        bunkrBluetoothDevice=device;
        device.addEventListener('gattserverdisconnected',()=>{const st=document.getElementById('bluetoothPrinterStatus');if(st)st.innerHTML='<strong>Status:</strong> Device disconnected';});
        if(device.gatt) await device.gatt.connect();
        const st=wrap.querySelector('#bluetoothPrinterStatus'); if(st)st.innerHTML='<strong>Connected:</strong> '+esc(device.name||'Bluetooth device');
        const dis=wrap.querySelector('#disconnectBluetoothPrinterBtn');if(dis)dis.disabled=false;
        toast('Bluetooth device connected');
      }catch(err){toast('Bluetooth connection: '+(err&&err.message?err.message:'cancelled'));}
    };
    const disconnect=wrap.querySelector('#disconnectBluetoothPrinterBtn');
    if(disconnect) disconnect.onclick=()=>{try{if(bunkrBluetoothDevice&&bunkrBluetoothDevice.gatt&&bunkrBluetoothDevice.gatt.connected)bunkrBluetoothDevice.gatt.disconnect();}catch(e){} bunkrBluetoothDevice=null;const st=wrap.querySelector('#bluetoothPrinterStatus');if(st)st.innerHTML='<strong>Status:</strong> No BLE device connected';disconnect.disabled=true;};
  }});
}

let lastRenderedScreen=null;
// Mobile layout helpers, run after every render. Each table row becomes a card
// and every cell shows its column name; content cards with controls are marked
// to take the full width. The markers are added here so the page templates stay
// unchanged; CSS uses them only when the mobile layout is active. Receipt/print
// tables have no <thead> and are left alone.
function prepareMobileLayout(root){
  if(!root) return;
  root.querySelectorAll('table').forEach(table=>{
    if(table.closest('.print-doc, .receipt-preview-shell, #print-area')) return;
    const headRow=table.tHead && table.tHead.rows[table.tHead.rows.length-1];
    if(!headRow) return;
    const labels=[];
    [...headRow.cells].forEach(th=>{ const text=th.textContent.trim(); for(let i=0;i<(th.colSpan||1);i++) labels.push(text); });
    table.classList.add('m-cards');
    if(table.parentElement && table.parentElement.classList.contains('tbl-wrap')) table.parentElement.classList.add('m-cards-wrap');
    [...table.tBodies].forEach(tbody=>[...tbody.rows].forEach(tr=>{
      let col=0;
      [...tr.cells].forEach(cell=>{
        const span=cell.colSpan||1;
        if(span>1){ cell.classList.add('m-full'); cell.removeAttribute('data-label'); }
        else cell.setAttribute('data-label',labels[col]||'');
        // Cells holding buttons or form controls get the full card width.
        if(cell.querySelector('input,select,textarea,button,details,.btn-row')) cell.classList.add('m-wide');
        col+=span;
      });
      // A row that is a single full-width cell (empty message, payment history)
      // is shown without its own card frame.
      if(tr.cells.length===1 && tr.cells[0].classList.contains('m-full')) tr.classList.add('m-plain');
    }));
  });
  // Content cards with buttons, forms or tables (menu items, recipes, deals)
  // take the full width; small figure cards stay two per row.
  root.querySelectorAll('.grid > .card').forEach(card=>{
    if(card.querySelector('button,input,select,textarea,table,.btn-row')) card.classList.add('m-span');
  });
}
// Searchable picker for a <select> with many options (ingredients, menu items,
// suppliers). The <select> stays in the form, hidden, and always holds a valid
// choice, so the code that reads it is unchanged; choosing an option fires its
// "change" event. Typing filters the options by name (every word must match). Leaving
// the box keeps the chosen option: an exact name is selected, anything else
// goes back to the current choice, and an empty box clears it only when the
// select has an empty option (e.g. "— Select —").
function makeSelectSearchable(select, opts={}){
  if(!select || select.dataset.searchable) return;
  select.dataset.searchable='1';
  const norm=s=>String(s||'').toLowerCase().replace(/\s+/g,' ').trim();
  const box=document.createElement('div');
  box.className='select-search';
  const input=document.createElement('input');
  input.type='search'; input.className='select-search-input'; input.autocomplete='off'; input.spellcheck=false;
  input.placeholder=opts.placeholder||'Type to search…';
  const label=select.closest('.field')?.querySelector('label');
  input.setAttribute('aria-label',label?label.textContent.trim():input.placeholder);
  input.setAttribute('role','combobox'); input.setAttribute('aria-autocomplete','list'); input.setAttribute('aria-expanded','false');
  const list=document.createElement('div');
  list.className='select-search-results'; list.hidden=true; list.setAttribute('role','listbox');
  list.id='ss_'+Math.random().toString(36).slice(2,10); input.setAttribute('aria-controls',list.id);
  select.parentNode.insertBefore(box,select);
  box.appendChild(input); box.appendChild(list); box.appendChild(select);
  select.hidden=true; select.tabIndex=-1;
  // data-detail is shown in grey beside the name; data-keywords are extra search words (not shown).
  const options=()=>[...select.options].filter(o=>o.value!=='').map(o=>({value:o.value,label:o.textContent.trim(),detail:o.dataset.detail||'',keywords:o.dataset.keywords||''}));
  const hasEmpty=()=>[...select.options].some(o=>o.value==='');
  const labelFor=v=>{ const o=[...select.options].find(o=>o.value===v); return o&&o.value!==''?o.textContent.trim():''; };
  let shown=[], highlighted=0;
  const matches=()=>{
    const q=norm(input.value), all=options();
    if(!q || q===norm(labelFor(select.value))) return all;
    const words=q.split(' ');
    return all.filter(o=>{ const hay=norm(o.label+' '+o.keywords); return words.every(w=>hay.includes(w)); });
  };
  const close=()=>{ list.hidden=true; input.setAttribute('aria-expanded','false'); };
  const renderList=()=>{
    shown=matches();
    if(!shown.length){ list.innerHTML='<div class="select-search-empty">No matches</div>'; }
    else{
      highlighted=Math.max(0,Math.min(highlighted,shown.length-1));
      list.innerHTML=shown.map((o,i)=>`<button type="button" class="select-search-option${i===highlighted?' is-highlighted':''}${o.value===select.value?' is-selected':''}" role="option" aria-selected="${o.value===select.value}" data-index="${i}"><span>${esc(o.label)}</span>${o.detail?`<small>${esc(o.detail)}</small>`:''}</button>`).join('');
    }
    list.hidden=false; input.setAttribute('aria-expanded','true');
    const h=list.querySelector('.is-highlighted'); if(h) h.scrollIntoView({block:'nearest'});
  };
  const fireChange=()=>select.dispatchEvent(new Event('change',{bubbles:true}));
  const choose=o=>{ if(!o) return; const changed=select.value!==o.value; select.value=o.value; input.value=o.label; close(); if(changed) fireChange(); };
  const commitOrRevert=()=>{
    const q=norm(input.value);
    if(!q && hasEmpty()){ input.value=''; if(select.value!==''){ select.value=''; fireChange(); } return; }
    const exact=options().find(o=>norm(o.label)===q);
    if(exact){ choose(exact); return; }
    input.value=labelFor(select.value);
  };
  input.value=labelFor(select.value);
  input.addEventListener('focus',()=>{ highlighted=Math.max(0,options().findIndex(o=>o.value===select.value)); renderList(); input.select(); });
  input.addEventListener('input',()=>{ highlighted=0; renderList(); });
  input.addEventListener('keydown',e=>{
    if(e.key==='ArrowDown'){ e.preventDefault(); if(list.hidden){ renderList(); return; } highlighted=Math.min(shown.length-1,highlighted+1); renderList(); }
    else if(e.key==='ArrowUp'){ e.preventDefault(); if(list.hidden){ renderList(); return; } highlighted=Math.max(0,highlighted-1); renderList(); }
    else if(e.key==='Enter'){ e.preventDefault(); if(!list.hidden && shown.length) choose(shown[highlighted]); }
    // Escape closes the list and keeps the current choice. preventDefault also
    // stops the browser's own "clear the search box" action on Escape.
    else if(e.key==='Escape'){ e.preventDefault(); if(!list.hidden){ e.stopPropagation(); close(); } input.value=labelFor(select.value); }
  });
  // Clicking or tapping the box again reopens the list.
  input.addEventListener('click',()=>{ if(list.hidden) renderList(); });
  // Keep focus in the box while an option is tapped or clicked.
  list.addEventListener('mousedown',e=>e.preventDefault());
  list.addEventListener('click',e=>{ const b=e.target.closest('[data-index]'); if(b) choose(shown[Number(b.dataset.index)]); });
  input.addEventListener('blur',()=>{ close(); commitOrRevert(); });
  // For code that sets select.value directly afterwards.
  select._searchRefresh=()=>{ input.value=labelFor(select.value); };
}

// Search box for a long list on a page. It hides the rows/cards that do not
// match, without re-rendering, so typing never loses focus. Mark the list with
// data-list-scope="key", each row/card with data-list-item, and a row that
// belongs to the one before it (e.g. payment history) with data-list-follow.
// Buttons and form controls are not searched.
function listSearchHTML(key, placeholder){
  const value=(view.listSearch&&view.listSearch[key])||'';
  return `<input type="search" class="list-search" data-list-search="${esc(key)}" value="${esc(value)}" placeholder="${esc(placeholder)}" aria-label="${esc(placeholder)}" autocomplete="off" spellcheck="false">`;
}
function listItemText(el){
  let text='';
  const walk=n=>{
    if(n.nodeType===3){ text+=' '+n.nodeValue; return; }
    if(n.nodeType!==1 || n.matches('button,select,option,input,textarea,script,style')) return;
    n.childNodes.forEach(walk);
  };
  walk(el);
  return text.toLowerCase().replace(/\s+/g,' ');
}
function applyListSearch(root, key){
  const q=String((view.listSearch&&view.listSearch[key])||'').toLowerCase().replace(/\s+/g,' ').trim();
  const words=q?q.split(' '):[];
  root.querySelectorAll(`[data-list-scope="${CSS.escape(key)}"]`).forEach(scope=>{
    let total=0, shown=0, lastVisible=true;
    scope.querySelectorAll('[data-list-item],[data-list-follow]').forEach(el=>{
      if(el.hasAttribute('data-list-follow')){ el.hidden=!lastVisible; return; }
      total++;
      const ok=!words.length || (txt=>words.every(w=>txt.includes(w)))(listItemText(el));
      el.hidden=!ok; lastVisible=ok; if(ok) shown++;
    });
    let note=scope.nextElementSibling && scope.nextElementSibling.classList.contains('list-search-empty') ? scope.nextElementSibling : null;
    if(total && !shown){
      if(!note){ note=document.createElement('div'); note.className='list-search-empty empty'; scope.insertAdjacentElement('afterend',note); }
      note.textContent=`No matches for “${q}”.`;
    }else if(note) note.remove();
  });
}
function bindListSearches(root){
  view.listSearch ||= {};
  root.querySelectorAll('[data-list-search]').forEach(input=>{
    const key=input.getAttribute('data-list-search');
    input.oninput=()=>{ view.listSearch[key]=input.value; applyListSearch(root,key); };
    applyListSearch(root,key);
  });
}
const MOBILE_TABS=[
  {k:"dashboard",label:"Home",icon:"dashboard"},
  {k:"pos",label:"New Order",icon:"pos"},
  {k:"orders",label:"Orders",icon:"orders"},
  {k:"inventory",label:"Inventory",icon:"inventory"},
];
function mobileTabbarHTML(){
  const lowOrOut=state.ingredients.filter(i=>stockStatus(i)!=="ok").length;
  const inTabs=MOBILE_TABS.some(t=>t.k===view.nav);
  return `<nav class="mobile-tabbar" aria-label="Main">
    ${MOBILE_TABS.map(t=>`<button type="button" class="mobile-tab ${view.nav===t.k?'active':''}" data-nav="${t.k}" ${view.nav===t.k?'aria-current="page"':''}>
      <svg viewBox="0 0 24 24">${svgIcon(t.icon)}</svg><span>${t.label}</span>${t.k==='inventory'&&lowOrOut?`<span class="mobile-tab-badge">${lowOrOut}</span>`:''}
    </button>`).join('')}
    <button type="button" class="mobile-tab ${!inTabs||view.mobileMenuOpen?'active':''}" data-mobile-menu aria-label="More pages and settings">
      <svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg><span>More</span>
    </button>
  </nav>`;
}
function setMobileMenu(open){
  view.mobileMenuOpen=!!open;
  document.body.classList.toggle('mobile-menu-open',view.mobileMenuOpen&&document.body.classList.contains('device-mobile'));
  const drawer=document.querySelector('#app .sidebar');
  if(drawer && view.mobileMenuOpen) drawer.scrollTop=0;
  const more=document.querySelector('#app .mobile-tab[data-mobile-menu]');
  if(more) more.classList.toggle('active',view.mobileMenuOpen||!MOBILE_TABS.some(t=>t.k===view.nav));
}
function render(){
  applyDeviceView();
  const app = document.getElementById('app');
  if(!app || !state) return;
  const oldSidebar = app.querySelector('.sidebar');
  const sidebarScrollTop = oldSidebar ? oldSidebar.scrollTop : 0;
  const oldNav = app.querySelector('.nav');
  const navScrollLeft = oldNav ? oldNav.scrollLeft : 0;
  const pageScrollTop = window.scrollY || document.documentElement.scrollTop || 0;
  try{
    const html = `
      ${sidebarHTML()}
      <div class="main">
        ${topbarHTML()}
        <div class="content">${viewHTML()}</div>
      </div>
      ${mobileTabbarHTML()}
      <div class="mobile-drawer-backdrop" data-mobile-menu-close></div>
    `;
    app.innerHTML = html;
    prepareMobileLayout(app);
    bindListSearches(app);
    const newSidebar = app.querySelector('.sidebar');
    if(newSidebar) newSidebar.scrollTop = sidebarScrollTop;
    const newNav = app.querySelector('.nav');
    if(newNav) newNav.scrollLeft = navScrollLeft;
    // In the mobile layout a new page (or POS pane) starts at the top, like an app screen.
    const screenKey = view.nav+'|'+(view.nav==='pos'?(view.posPane||'menu'):'');
    const isMobileLayout = document.body.classList.contains('device-mobile');
    window.scrollTo(0, isMobileLayout && lastRenderedScreen!==null && screenKey!==lastRenderedScreen ? 0 : pageScrollTop);
    lastRenderedScreen = screenKey;
    bindGlobalEvents();
    if(view.modal) renderModal();
  }catch(err){
    console.error('Bunkr22 render error:',err);
    app.innerHTML = `<div style="padding:40px;font-family:Arial,sans-serif;color:#fff;background:#0b0b0d;min-height:100vh;"><h2 style="color:#ff6a2a;margin-top:0;">Bunkr22 could not open this page</h2><div style="color:#bbb;margin-bottom:12px;">The page renderer hit an error. Use the Dashboard button to recover.</div><pre style="white-space:pre-wrap;color:#ff9b7a;background:#17171b;padding:14px;border-radius:8px;">${esc(err && (err.stack||err.message) || String(err))}</pre><button class="btn primary" onclick="view.nav='dashboard'; render();">← Back to Dashboard</button></div>`;
  }
}

function svgIcon(name){
  const icons = {
    dashboard:'<path d="M3 3h8v8H3zM13 3h8v5h-8zM13 10h8v11h-8zM3 13h8v8H3z" fill="none" stroke="currentColor" stroke-width="1.6"/>',
    customers:'<circle cx="9" cy="8" r="3.2" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M3 20c.4-3.2 2.4-5 6-5s5.6 1.8 6 5M16 5.2a3.1 3.1 0 0 1 0 5.8M17 15c2.3.4 3.6 2 4 5" fill="none" stroke="currentColor" stroke-width="1.6"/>',
    pos:'<rect x="3" y="4" width="18" height="13" rx="1.5" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M8 20h8M12 17v3" stroke="currentColor" stroke-width="1.6"/>',
    kot:'<path d="M6 2h9l3 3v17H6z" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M9 9h6M9 12h6M9 15h4" stroke="currentColor" stroke-width="1.4"/>',
    menu:'<path d="M4 6h16M4 12h16M4 18h10" stroke="currentColor" stroke-width="1.6"/>',
    production:'<path d="M5 3h14v5H5zM3 10h18v11H3z" fill="none" stroke="currentColor" stroke-width="1.6"/><path d="M8 14h8M8 17h5" stroke="currentColor" stroke-width="1.4"/>' ,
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
  const sBrandLogo = state.settings?.brandLogo || "";
  const lowCount = state.ingredients.filter(i=>stockStatus(i)==="low").length;
  const outCount = state.ingredients.filter(i=>stockStatus(i)==="out").length;
  const pendingCount = state.orders.filter(o=>o.status==="Accepted").length;
  const items = [
    {k:"dashboard",label:"Dashboard",icon:"dashboard"},
    {k:"pos",label:"New Order / POS",icon:"pos"},
    {k:"orders",label:"Order History",icon:"orders",badge:pendingCount},
    {k:"crm",label:"Customer CRM",icon:"customers"},
    {k:"ownerOrders",label:"Owner Orders",icon:"orders"},
    {k:"settlements",label:"Foodpanda Settlement",icon:"pl"},
    {k:"moneyFlow",label:"Money Flow",icon:"pl"},
    {k:"credits",label:"Credit Accounts",icon:"orders",badge:(state.credits||[]).filter(c=>Number(c.balance)>0).length},
    {k:"menu",label:"Menu / Products",icon:"menu"},
    {k:"deals",label:"Deals Management",icon:"menu"},
    {k:"recipes",label:"Recipes & Food Cost",icon:"recipe"},
    {k:"production",label:"Production",icon:"production"},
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
      <div class="brand-mark">${sBrandLogo ? `<img class="brand-logo" src="${esc(sBrandLogo)}" alt="Brand logo">` : `Bunker 22<span class="dot">•</span>`}</div>
      <div class="brand-sub">Cloud Kitchen Operations</div>
      <button type="button" class="mobile-drawer-close" data-mobile-menu-close aria-label="Close menu">✕</button>
      <div class="shift-status ${state.settings.shiftOn?'on':''}" title="${state.settings.shiftOn?'Shift is on':'Shift is off'}">
        <span class="shift-dot"></span><span>${state.settings.shiftOn?'Shift On':'Shift Off'}</span>
      </div>
      <div class="shift-actions">
        <button class="btn ghost shift-start" id="shiftStartBtn">Shift Start</button>
        <button class="btn ghost shift-end" id="shiftEndBtn">Shift End</button>
      </div>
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
    crm:["Customer CRM","Customer profiles, loyalty, order history and spending insights"],
    ownerOrders:["Owner Orders","Free owner orders and their actual food cost"],
    settlements:["Foodpanda Settlement","Record only Foodpanda payouts received"],
    moneyFlow:["Money Flow","Track cash and bank receipts, spending, transfers and balances together"],
    credits:["Credit Accounts","Track unpaid customer balances and payment history"],
    menu:["Menu & Products","Items, pricing and availability"],
    deals:["Deals Management","Build combo deals and calculate their food cost and profit"],
    recipes:["Recipes & Food Cost","What each dish costs to make"],
    production:["Production","Make sauce, marinades and other batches from inventory"],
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
    <button type="button" class="mobile-menu-btn" data-mobile-menu aria-label="Open menu"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/></svg></button>
    <div class="topbar-heading"><div class="topbar-title">${t[0]}</div><div class="topbar-sub">${t[1]}</div></div>
    <span class="mobile-shift-pill ${state.settings.shiftOn?'on':''}" data-mobile-menu title="${state.settings.shiftOn?'Shift is on':'Shift is off'}"><span class="shift-dot"></span>${state.settings.shiftOn?'On':'Off'}</span>
    <div class="topbar-right">
      <div class="clock"><b>${now.toLocaleDateString(undefined,{weekday:'short',day:'2-digit',month:'short'})}</b><br>${now.toLocaleTimeString([], {hour:'2-digit',minute:'2-digit'})}</div>
      <div class="device-view-switch" aria-label="Display view">
        <button type="button" data-device-mode="desktop" class="${getDeviceView()==='desktop'?'active':''}">Desktop</button>
        <button type="button" data-device-mode="mobile" class="${getDeviceView()==='mobile'?'active':''}">Mobile</button>
        <button type="button" data-device-mode="auto" class="${getDeviceView()==='auto'?'active':''}">Auto</button>
      </div>
      <button class="btn" id="openOptionsBtn" type="button" aria-label="Options">⚙ Options</button>
      <button class="btn danger" id="resetPageBtn" title="Clear this page's working inputs and filters" aria-label="Reset this page">⟲ Reset</button>
      <button class="btn primary" data-nav="pos">+ New Order</button>
    </div>
  </div>`;
}

function viewHTML(){
  switch(view.nav){
    case "dashboard": return renderDashboard();
    case "pos": return renderPOS();
    case "orders": return renderOrders();
    case "crm": return renderCRM();
    case "ownerOrders": return renderOwnerOrders();
    case "settlements": return renderPlatformSettlements();
    case "moneyFlow":
    case "cashFlow":
    case "bankFlow": return renderMoneyFlow("Combined");
    case "credits": return renderCredits();
    case "menu": return renderMenu();
    case "deals": return renderDeals();
    case "recipes": return renderRecipes();
    case "production": return renderProduction();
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

function creditAccountKey(c){return String(c.name||'').trim().toLowerCase()+'|'+String(c.phone||'').trim();}
function creditAccounts(){
 const map=new Map();
 (state.credits||[]).forEach(c=>{
  const key=creditAccountKey(c); if(!map.has(key))map.set(key,{key,name:String(c.name||'Unknown'),phone:String(c.phone||''),records:[],total:0,paid:0,balance:0});
  const a=map.get(key);a.records.push(c);a.total+=Number(c.amount)||0;a.paid+=Number(c.paid)||0;a.balance+=Number(c.balance)||0;
 });
 return [...map.values()].sort((a,b)=>a.name.localeCompare(b.name));
}
function renderCredits(){
 state.credits||=[];const accounts=creditAccounts();const rows=[...state.credits].sort((a,b)=>(b.createdDate||'').localeCompare(a.createdDate||''));
 const selected=view.creditAccountFilter||'';const account=accounts.find(a=>a.key===selected);const shown=account?rows.filter(c=>creditAccountKey(c)===selected):rows;
 const due=accounts.reduce((a,c)=>a+c.balance,0),paid=accounts.reduce((a,c)=>a+c.paid,0);
 return `<div class="grid g3" style="margin-bottom:16px"><div class="stat-card accent"><div class="label">Total Outstanding</div><div class="value">${fmtMoney(due)}</div></div><div class="stat-card ok"><div class="label">Total Payments Collected</div><div class="value">${fmtMoney(paid)}</div></div><div class="stat-card"><div class="label">Separate Customer Accounts</div><div class="value">${accounts.length}</div></div></div>
 <div class="panel" style="margin-bottom:18px"><div class="panel-head"><h3>Customer Accounts</h3><span class="foot-note">Each person has an independent running account.</span><div class="btn-row">${listSearchHTML('credits-accounts','Search name or phone…')}</div></div><div class="tbl-wrap" data-list-scope="credits-accounts"><table><thead><tr><th>Account / Person</th><th class="num">Total Credit</th><th class="num">Payments</th><th class="num">Remaining Balance</th><th>Transactions</th><th></th></tr></thead><tbody>
 ${accounts.map(a=>`<tr data-list-item style="${selected===a.key?'background:rgba(255,106,42,.08)':''}"><td><b>${esc(a.name)}</b><div class="foot-note">${esc(a.phone||'')}</div></td><td class="num">${fmtMoney(a.total)}</td><td class="num">${fmtMoney(a.paid)}</td><td class="num"><b>${fmtMoney(a.balance)}</b></td><td class="num">${a.records.length}</td><td><div class="btn-row" style="justify-content:flex-end;gap:6px;flex-wrap:nowrap;"><button class="btn sm ${selected===a.key?'primary':'ghost'}" data-credit-account="${esc(a.key)}">${selected===a.key?'Opened':'Open Account'}</button><button class="btn sm danger" type="button" data-delete-credit-account="${esc(a.key)}" title="Delete this customer account and its credit history">Delete</button></div></td></tr>`).join('')||'<tr><td colspan="6" class="empty">No customer accounts yet.</td></tr>'}
 </tbody></table></div></div>
 <div class="panel" style="margin-bottom:18px"><div class="panel-head"><h3>Add Credit Record</h3><span class="foot-note">POS orders paid by Credit are added automatically.</span></div><div class="panel-body"><div class="form-grid">
 <div class="field"><label>Customer / Account</label><input id="creditName" placeholder="Customer or company"></div><div class="field"><label>Phone</label><input id="creditPhone" placeholder="Optional"></div>
 <div class="field"><label>Amount (Rs.)</label><input id="creditAmount" type="number" min="0.01" step="0.01"></div><div class="field"><label>Date</label><input id="creditDate" type="date" value="${todayISO()}"></div>
 <div class="field" style="grid-column:1/-1"><label>Reference / Notes</label><input id="creditNote" placeholder="Invoice or details"></div></div><button class="btn primary" id="addCreditBtn">+ Save Credit</button></div></div>
 <div class="panel"><div class="panel-head"><h3>${account?esc(account.name)+' — Account Ledger':'All Credit Transactions'}</h3><div class="btn-row">${listSearchHTML('credits-tx','Search name, phone, reference…')}${account?'<button class="btn sm ghost" id="clearCreditAccount">Show All Accounts</button>':''}</div></div>${account?`<div class="panel-body"><div class="field-row" style="align-items:end;max-width:820px;margin:0;"><div class="field" style="margin:0;"><label>Receive payment for this account (balance ${fmtMoney(account.balance)})</label><input type="number" id="creditAccountPaymentAmount" min="0.01" max="${account.balance}" step="0.01" placeholder="Enter payment amount"></div><div class="field" style="margin:0;"><label>Received into</label><select id="creditAccountPaymentAccount"><option>Cash</option><option>Bank</option></select></div><button class="btn primary" id="receiveCreditAccountPayment" type="button">Receive Account Payment</button></div><div class="foot-note">Payment is automatically applied to the oldest unpaid credit entries first.</div></div>`:''}<div class="tbl-wrap" data-list-scope="credits-tx"><table><thead><tr><th>Date</th><th>Customer</th><th>Reference</th><th class="num">Credit</th><th class="num">Paid</th><th class="num">Balance</th><th>Receive Payment</th></tr></thead><tbody>
 ${shown.map(c=>`<tr data-list-item><td>${fmtDate(c.createdDate)} ${esc(c.createdTime||'')}</td><td><b>${esc(c.name||'')}</b><div class="foot-note">${esc(c.phone||c.orderNumber||'')}</div></td><td>${esc(c.reference||'')}</td><td class="num">${fmtMoney(c.amount)}</td><td class="num">${fmtMoney(c.paid)}</td><td class="num"><b>${fmtMoney(c.balance)}</b></td><td>${Number(c.balance)>0?`<div style="display:flex;gap:5px;min-width:260px;flex-wrap:wrap"><input type="number" min="0.01" max="${Number(c.balance)}" step="0.01" placeholder="Amount" data-credit-amount="${esc(c.id)}"><select data-credit-account-choice="${esc(c.id)}" style="width:86px"><option>Cash</option><option>Bank</option></select><button class="btn sm primary" data-credit-pay="${esc(c.id)}">Receive</button></div>`:'<span class="badge ok2">Cleared</span>'}</td></tr>
 ${c.payments?.length?`<tr data-list-follow><td colspan="7"><details><summary>Payment history (${c.payments.length})</summary>${c.payments.map(p=>`<div class="foot-note" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">${fmtDate(p.date)} · ${fmtMoney(p.amount)} · <select data-credit-payment-account="${esc(c.id)}|${esc(p.id)}"><option value="" ${!p.receivingAccount?'selected':''}>Unassigned</option><option value="Cash" ${p.receivingAccount==='Cash'?'selected':''}>Cash</option><option value="Bank" ${p.receivingAccount==='Bank'?'selected':''}>Bank</option></select></div>`).join('')}</details></td></tr>`:''}`).join('')||'<tr><td colspan="7" class="empty">No credit transactions for this account.</td></tr>'}
 </tbody></table></div></div>`;
}
function bindCreditEvents(app){
 const add=document.getElementById('addCreditBtn');if(add)add.onclick=()=>{const name=String(document.getElementById('creditName')?.value||'').trim(),amount=Number(document.getElementById('creditAmount')?.value||0);if(!name||amount<=0){toast('Enter a customer name and valid amount.');return;}mutate(()=>{state.credits||=[];state.credits.unshift({id:uid('credit'),name,phone:document.getElementById('creditPhone')?.value||'',reference:document.getElementById('creditNote')?.value||'',createdDate:document.getElementById('creditDate')?.value||todayISO(),amount,paid:0,balance:amount,payments:[]});view.creditAccountFilter=creditAccountKey(state.credits[0]);});toast('Credit saved');};
 app.querySelectorAll('[data-credit-account]').forEach(btn=>btn.onclick=()=>{view.creditAccountFilter=btn.dataset.creditAccount;render();});
 app.querySelectorAll('[data-delete-credit-account]').forEach(btn=>btn.onclick=()=>{
   const key=btn.dataset.deleteCreditAccount;
   const account=creditAccounts().find(a=>a.key===key);
   if(!account)return;
   // Payments already received into Cash/Bank are real money: keep them in
   // Money Flow (as manual receipts) so balances do not change retroactively.
   const received=account.records.flatMap(c=>(c.payments||[]).filter(p=>Number(p.amount)>0&&['Cash','Bank'].includes(p.receivingAccount)));
   const receivedTotal=received.reduce((sum,p)=>sum+Number(p.amount||0),0);
   const message=`Permanently delete the credit account for ${account.name}${account.phone?' ('+account.phone+')':''}?\n\nThis will delete ${account.records.length} credit record(s), including payment history, and remove the account's outstanding balance of ${fmtMoney(account.balance)} from the Credit section. This cannot be undone.\n\n${received.length?`Payments already received (${fmtMoney(receivedTotal)}) stay in Money Flow, so Cash and Bank balances do not change.\n\n`:''}The original POS orders will NOT be deleted.`;
   if(!confirm(message))return;
   mutate(()=>{
     state.moneyMovements||=[];
     received.forEach(p=>state.moneyMovements.unshift({id:uid('money'),date:p.date,amount:Number(p.amount),account:p.receivingAccount,toAccount:'',description:`Credit collection — ${account.name} (credit account deleted)`,type:'receipt',direction:'in'}));
     state.credits=(state.credits||[]).filter(c=>creditAccountKey(c)!==key);
     if(view.creditAccountFilter===key)view.creditAccountFilter='';
   });
   toast('Credit account and its ledger history deleted');
 });
 const accountPay=document.getElementById('receiveCreditAccountPayment');if(accountPay)accountPay.onclick=()=>{const key=view.creditAccountFilter,amount=Number(document.getElementById('creditAccountPaymentAmount')?.value||0),account=creditAccounts().find(a=>a.key===key);if(!account||amount<=0||amount>account.balance+0.0001){toast('Enter a valid payment not greater than this account balance.');return;}mutate(()=>{let remaining=amount;const entries=[...account.records].filter(c=>Number(c.balance)>0).sort((a,b)=>(a.createdDate||'').localeCompare(b.createdDate||'')||(a.createdTime||'').localeCompare(b.createdTime||''));entries.forEach(c=>{if(remaining<=0)return;const applied=Math.min(Number(c.balance)||0,remaining);c.paid=Number(c.paid||0)+applied;c.balance=Math.max(0,Number(c.amount||0)-c.paid);c.payments||=[];c.payments.unshift({id:uid('cpay'),date:todayISO(),amount:applied,accountPayment:true,receivingAccount:document.getElementById('creditAccountPaymentAccount')?.value||'Cash'});remaining-=applied;});});toast('Account payment recorded');};
 app.querySelectorAll('[data-credit-payment-account]').forEach(sel=>sel.onchange=()=>{
   const [creditId,paymentId]=sel.dataset.creditPaymentAccount.split('|');
   const credit=(state.credits||[]).find(x=>String(x.id)===creditId);
   const payment=(credit?.payments||[]).find(x=>String(x.id)===paymentId);
   if(!payment)return;
   mutate(()=>{payment.receivingAccount=sel.value;});
   toast('Credit collection account updated');
 });
 const clear=document.getElementById('clearCreditAccount');if(clear)clear.onclick=()=>{view.creditAccountFilter='';render();};
 app.querySelectorAll('[data-credit-pay]').forEach(btn=>btn.onclick=()=>{const id=btn.dataset.creditPay,c=(state.credits||[]).find(x=>String(x.id)===String(id)),amount=Number(app.querySelector(`[data-credit-amount="${CSS.escape(id)}"]`)?.value||0);if(!c||amount<=0||amount>Number(c.balance||0)){toast('Enter a valid payment not greater than the balance.');return;}mutate(()=>{c.paid=Number(c.paid||0)+amount;c.balance=Math.max(0,Number(c.amount||0)-c.paid);c.payments||=[];c.payments.unshift({id:uid('cpay'),date:todayISO(),amount,receivingAccount:app.querySelector('[data-credit-account-choice="'+CSS.escape(id)+'"]')?.value||'Cash'});});toast('Payment recorded');});
}
/* ==================================================================
   DELIVERY PLATFORM SETTLEMENTS
================================================================== */
function platformOrderExpected(o){return Math.max(0,Number(o.total||0)-Number(o.commission||0));}
function platformOrderSettled(id){
 let paid=0;for(const r of state.platformSettlements||[]){if((r.orderIds||[]).map(String).includes(String(id)))return Infinity;paid+=Number(r.allocations?.[String(id)]||0);}return paid;
}
function platformSettlementStats(platformName, from, to){
 const orders=state.orders.filter(o=>o.channel===platformName && o.status!=="Cancelled" && !o.ownerName && o.date>=from && o.date<=to).map(o=>{const expected=platformOrderExpected(o),settled=platformOrderSettled(o.id);return {...o,remaining:Math.max(0,expected-(Number.isFinite(settled)?settled:expected))};}).filter(o=>o.remaining>0.005);
 const expected=orders.reduce((sum,o)=>sum+o.remaining,0);
 const gross=orders.reduce((sum,o)=>{const full=platformOrderExpected(o);return sum+(full>0?Number(o.total||0)*(o.remaining/full):0);},0);
 const commission=orders.reduce((sum,o)=>{const full=platformOrderExpected(o);return sum+(full>0?Number(o.commission||0)*(o.remaining/full):0);},0);
 return {orders,gross,commission,expected};
}
function renderPlatformSettlements(){
  state.platformSettlements ||= [];
  const today=todayISO();
  const draft=view.settlementDraft ||= {platform:"Foodpanda",from:today,to:today,payoutDate:today,amount:"",reference:"",notes:"",receivingAccount:"Bank"};
  const platformNames=["Foodpanda"]; draft.platform="Foodpanda";
  const stats=platformSettlementStats(draft.platform,draft.from||today,draft.to||today);
  const received=Number(draft.amount)||0;
  const outstandingByPlatform=platformNames.map(name=>{
    const pending=platformSettlementStats(name,'0000-01-01','9999-12-31');
    return {name,count:pending.orders.length,gross:pending.gross,commission:pending.commission,expected:pending.expected};
  });
  const history=[...(state.platformSettlements||[])].filter(x=>String(x.platform||'').toLowerCase()==='foodpanda').sort((a,b)=>(b.payoutDate||'').localeCompare(a.payoutDate||''));
  return `<div class="stats-grid">
    <div class="stat-card accent"><div class="label">Unsettled platform sales</div><div class="value">${fmtMoney(outstandingByPlatform.reduce((a,x)=>a+x.expected,0))}</div><div class="sub">Expected payout after recorded commission</div></div>
    <div class="stat-card"><div class="label">Recorded payouts</div><div class="value">${fmtMoney(history.reduce((a,x)=>a+Number(x.amountReceived||0),0))}</div><div class="sub">All platform settlement records</div></div>
    <div class="stat-card"><div class="label">Settlement records</div><div class="value">${history.length}</div><div class="sub">Payouts received and logged</div></div>
  </div>
  <div class="panel" style="margin-bottom:18px;"><div class="panel-head"><div><h3 style="margin:0;">Record platform payment</h3><div class="foot-note">Record payments received from Foodpanda. Partial payouts reduce the unsettled balance; any unpaid remainder stays open.</div></div></div>
    <div class="panel-body">
      <div class="form-grid">
        <div class="field"><label>Platform</label><select id="settlePlatform">${platformNames.map(n=>`<option value="${esc(n)}" ${draft.platform===n?'selected':''}>${esc(n)}</option>`).join('')}${!platformNames.length?'<option value="Foodpanda">Foodpanda</option>':''}</select></div>
        <div class="field"><label>Sales period from</label><input type="date" id="settleFrom" value="${esc(draft.from||today)}"></div>
        <div class="field"><label>Sales period to</label><input type="date" id="settleTo" value="${esc(draft.to||today)}"></div>
        <div class="field"><label>Payment received date</label><input type="date" id="settlePayoutDate" value="${esc(draft.payoutDate||today)}"></div>
        <div class="field"><label>Actual amount received (Rs.)</label><input type="number" id="settleAmount" min="0" step="0.01" value="${esc(draft.amount)}" placeholder="Enter bank payout"></div>
        <div class="field"><label>Money received into</label><select id="settleReceivingAccount"><option value="Bank" ${(draft.receivingAccount||'Bank')==='Bank'?'selected':''}>Bank</option><option value="Cash" ${draft.receivingAccount==='Cash'?'selected':''}>Cash</option></select></div>
         <div class="field"><label>Transaction / Settlement reference</label><input type="text" id="settleReference" value="${esc(draft.reference||'')}" placeholder="Bank reference / payout ID"></div>
      </div>
      <div class="card" style="margin:12px 0;padding:14px;background:var(--surface-2);">
        <div style="font-weight:800;margin-bottom:8px;">Unsettled orders in selected period</div>
        <div class="stats-grid" style="margin:0;">
          <div><div class="foot-note">Orders</div><b>${stats.orders.length}</b></div>
          <div><div class="foot-note">Gross sales</div><b>${fmtMoney(stats.gross)}</b></div>
          <div><div class="foot-note">Platform commission</div><b>${fmtMoney(stats.commission)}</b></div>
          <div><div class="foot-note">Expected payout</div><b>${fmtMoney(stats.expected)}</b></div>
          <div><div class="foot-note">Difference (received − expected)</div><b style="color:${received-stats.expected>=0?'var(--ok)':'var(--warn)'}">${fmtMoney(received-stats.expected)}</b></div>
        </div>
        <div class="foot-note" style="margin-top:8px;">Expected payout is the remaining amount after commission and previous payouts. The received amount is applied oldest order first; any remaining balance stays unsettled.</div>
      </div>
      <div class="field"><label>Notes / adjustments explanation</label><textarea id="settleNotes" rows="2" placeholder="Optional notes, deductions or adjustments">${esc(draft.notes||'')}</textarea></div>
      <div class="btn-row" style="margin-top:12px;"><button class="btn primary" id="savePlatformSettlementBtn" ${stats.orders.length?'':'disabled'}>Save payout record</button></div>
      ${!stats.orders.length?'<div class="foot-note" style="margin-top:8px;">No unsettled orders for this platform and date range. Change the period or platform.</div>':''}
    </div>
  </div>
  <div class="panel" style="margin-bottom:18px;"><div class="panel-head"><h3 style="margin:0;">Unsettled balance by platform</h3></div><div class="tbl-wrap"><table><thead><tr><th>Platform</th><th class="num">Orders</th><th class="num">Gross sales</th><th class="num">Commission</th><th class="num">Expected payout pending</th></tr></thead><tbody>${outstandingByPlatform.map(x=>`<tr><td><b>${esc(x.name)}</b></td><td class="num">${x.count}</td><td class="num">${fmtMoney(x.gross)}</td><td class="num">${fmtMoney(x.commission)}</td><td class="num"><b>${fmtMoney(x.expected)}</b></td></tr>`).join('')||'<tr><td colspan="5" class="empty">No delivery platforms or platform orders yet.</td></tr>'}</tbody></table></div></div>
  <div class="panel"><div class="panel-head"><h3 style="margin:0;">Payout history</h3></div><div class="tbl-wrap"><table><thead><tr><th>Payment date</th><th>Platform</th><th>Sales period</th><th class="num">Gross</th><th class="num">Commission</th><th class="num">Expected</th><th class="num">Received</th><th class="num">Difference</th><th>Received into</th><th>Reference / Notes</th><th>Action</th></tr></thead><tbody>${history.map(x=>`<tr><td>${fmtDate(x.payoutDate)}</td><td><b>${esc(x.platform)}</b></td><td>${fmtDate(x.from)} – ${fmtDate(x.to)}</td><td class="num">${fmtMoney(x.gross)}</td><td class="num">${fmtMoney(x.commission)}</td><td class="num">${fmtMoney(x.expected)}</td><td class="num"><b>${fmtMoney(x.amountReceived)}</b></td><td class="num">${fmtMoney(Number(x.amountReceived||0)-Number(x.expected||0))}</td><td><select data-settlement-account="${esc(x.id)}"><option value="" ${!x.receivingAccount?'selected':''}>Unassigned</option><option value="Cash" ${x.receivingAccount==='Cash'?'selected':''}>Cash</option><option value="Bank" ${x.receivingAccount==='Bank'?'selected':''}>Bank</option></select></td><td>${esc(x.reference||'')}${x.notes?`<div class="foot-note">${esc(x.notes)}</div>`:''}</td><td><button class="btn sm danger" data-delete-settlement="${esc(x.id)}">Delete</button></td></tr>`).join('')||'<tr><td colspan="11" class="empty">No platform payouts recorded yet.</td></tr>'}</tbody></table></div></div>`;
}
function bindPlatformSettlementEvents(app){
  const syncDraft=()=>{
    const d=view.settlementDraft||{};
    d.platform=document.getElementById('settlePlatform')?.value||d.platform;
    d.from=document.getElementById('settleFrom')?.value||d.from;
    d.to=document.getElementById('settleTo')?.value||d.to;
    d.payoutDate=document.getElementById('settlePayoutDate')?.value||d.payoutDate;
    d.amount=document.getElementById('settleAmount')?.value??d.amount;
    d.reference=document.getElementById('settleReference')?.value??d.reference;
    d.receivingAccount=document.getElementById('settleReceivingAccount')?.value||d.receivingAccount||'Bank';
    d.notes=document.getElementById('settleNotes')?.value??d.notes;
    view.settlementDraft=d;
  };
  ['settlePlatform','settleFrom','settleTo'].forEach(id=>{const el=document.getElementById(id);if(el)el.onchange=()=>{syncDraft();render();};});
  ['settlePayoutDate','settleAmount','settleReference','settleNotes','settleReceivingAccount'].forEach(id=>{const el=document.getElementById(id);if(el)el.oninput=syncDraft;});
  const save=document.getElementById('savePlatformSettlementBtn');
  if(save)save.onclick=()=>{
    syncDraft(); const d=view.settlementDraft; const stats=platformSettlementStats(d.platform,d.from,d.to);
    if(!stats.orders.length){toast('There are no unsettled orders in this period');return;}
    const amount=Number(d.amount);
    if(!Number.isFinite(amount)||amount<=0){toast('Enter the actual amount received');return;}
    if(!confirm(`Save ${d.platform} payout of ${fmtMoney(amount)} for ${d.from} to ${d.to}? ${stats.orders.length} orders will be marked as included in this settlement.`))return;
    const allocations={};let remainingPayment=Math.min(amount,stats.expected);
    const ordered=[...stats.orders].sort((a,b)=>(a.date||'').localeCompare(b.date||'')||String(a.id).localeCompare(String(b.id)));
    ordered.forEach(o=>{if(remainingPayment<=0)return;const applied=Math.min(Number(o.remaining)||0,remainingPayment);if(applied>0){allocations[String(o.id)]=applied;remainingPayment-=applied;}});
    mutate(()=>{state.platformSettlements||=[];state.platformSettlements.unshift({id:uid('settle'),platform:d.platform,from:d.from,to:d.to,payoutDate:d.payoutDate||todayISO(),gross:stats.gross,commission:stats.commission,expected:stats.expected,amountReceived:amount,receivingAccount:d.receivingAccount||'Bank',allocations,orderIds:[],reference:String(d.reference||''),notes:String(d.notes||''),createdAt:new Date().toISOString()});view.settlementDraft={platform:d.platform,from:d.from,to:d.to,payoutDate:todayISO(),amount:'',reference:'',notes:'',receivingAccount:d.receivingAccount||'Bank'};});
    toast('Platform payout recorded');
  };
  app.querySelectorAll('[data-settlement-account]').forEach(sel=>sel.onchange=()=>{
    const rec=(state.platformSettlements||[]).find(x=>String(x.id)===String(sel.dataset.settlementAccount));
    if(!rec)return;
    mutate(()=>{rec.receivingAccount=sel.value;});
    toast('Settlement account updated');
  });
  app.querySelectorAll('[data-delete-settlement]').forEach(btn=>btn.onclick=()=>{
    const id=btn.getAttribute('data-delete-settlement');const rec=(state.platformSettlements||[]).find(x=>x.id===id);if(!rec)return;
    if(!confirm(`Delete this ${rec.platform} payout record? Its orders will become unsettled again.`))return;
    mutate(()=>{state.platformSettlements=state.platformSettlements.filter(x=>x.id!==id);});toast('Settlement record deleted');
  });
}


/* ==================================================================
   MONEY FLOW — cash and bank are tracked as actual account movements.
================================================================== */
function moneyAccountForMethod(method){
  const m=String(method||'').toLowerCase();
  if(m==='cash') return 'Cash';
  if(['card','bank transfer','jazzcash/easypaisa'].includes(m)) return 'Bank';
  return '';
}
function moneyFlowBounds(){
  const today=currentBusinessDate(), range=view.moneyRange||'today', custom=view.moneyCustom||{};
  let from=today,to=today;
  if(range==='month'){const d=new Date(today+'T00:00:00');from=localISODate(new Date(d.getFullYear(),d.getMonth(),1));to=today;}
  if(range==='custom'){from=custom.from||today;to=custom.to||today;}
  return {from,to,today,range};
}
function moneyFlowEvents(){
  const events=[];
  const add=(date,account,direction,amount,label,source='')=>{
    amount=Number(amount)||0;
    if(!date||!['Cash','Bank'].includes(account)||amount<=0) return;
    events.push({date,account,direction,amount,label,source});
  };
  (state.orders||[]).forEach(o=>{
    if(o.status==='Cancelled'||o.ownerName||o.orderType==='PR'||String(o.channel||'').toLowerCase()==='foodpanda') return;
    const method=String(o.paymentMethod||'Cash');
    if(['Credit','Foodpanda/Platform','Owner / No Charge'].includes(method)) return;
    const account=o.moneyAccount||moneyAccountForMethod(method);
    // The order total is the amount due; cash tender/change is not extra revenue.
    add(businessDateForRecord(o),account,'in',Number(o.total)||0,'Sale '+(o.orderNumber||''),'sale');
  });
  (state.platformSettlements||[]).forEach(r=>add(r.payoutDate,r.receivingAccount||'','in',r.amountReceived,'Foodpanda settlement','settlement'));
  (state.credits||[]).forEach(c=>(c.payments||[]).forEach(p=>add(p.date,p.receivingAccount||'','in',p.amount,'Customer credit collection','credit')));
  (state.ownerPayments||[]).forEach(p=>add(p.date,p.receivingAccount||'','in',p.amount,'Owner account payment','owner-payment'));
  (state.purchases||[]).forEach(p=>{
    const paid=Number(p.paidAmount);
    if(paid>0) add(p.paymentDate||p.date,p.paymentAccount||'','out',paid,'Purchase '+(p.invoiceNumber||''),'purchase');
  });
  (state.expenses||[]).forEach(e=>{
    const paid=Number(e.paidAmount??e.amount)||0;
    const account=e.paymentAccount||moneyAccountForMethod(e.paymentMethod);
    add(e.paymentDate||e.date,account,'out',paid,'Expense '+(e.category||e.description||''),'expense');
  });
  (state.moneyMovements||[]).forEach(m=>{
    if(m.type==='transfer'){
      add(m.date,m.account,'out',m.amount,'Transfer to '+m.toAccount,'transfer');
      add(m.date,m.toAccount,'in',m.amount,'Transfer from '+m.account,'transfer');
    }else add(m.date,m.account,m.direction, m.amount,m.description||m.type,'manual');
  });
  return events.sort((a,b)=>String(a.date).localeCompare(String(b.date)));
}
function moneyFlowTotals(account,from,to){
  const settings=state.settings||{};
  const opening=Number(account==='Cash'?settings.moneyFlowOpeningCash:settings.moneyFlowOpeningBank)||0;
  const openingDate=settings.moneyFlowOpeningDate||todayISO();
  const events=moneyFlowEvents().filter(e=>e.account===account&&e.date>=openingDate);
  const before=events.filter(e=>e.date<from);
  const period=events.filter(e=>e.date>=from&&e.date<=to);
  const balanceBefore=opening+before.reduce((sum,e)=>sum+(e.direction==='in'?e.amount:-e.amount),0);
  const received=period.filter(e=>e.direction==='in').reduce((sum,e)=>sum+e.amount,0);
  const spent=period.filter(e=>e.direction==='out').reduce((sum,e)=>sum+e.amount,0);
  const closing=balanceBefore+received-spent;
  return {opening:balanceBefore,received,spent,closing,events:period};
}
function moneyFlowNetSales(from,to){
  return (state.orders||[]).filter(o=>o.status!=='Cancelled'&&!o.ownerName&&o.orderType!=='PR'&&businessDateForRecord(o)>=from&&businessDateForRecord(o)<=to)
    .reduce((sum,o)=>sum+Math.max(0,Number(o.subtotal||0)-Number(o.discountAmount||0)-Number(o.commission||0)),0);
}
function renderMoneyFlow(account){
  const b=moneyFlowBounds(), cash=moneyFlowTotals('Cash',b.from,b.to), bank=moneyFlowTotals('Bank',b.from,b.to);
  const combined=cash.closing+bank.closing;
  const settings=state.settings||{};
  const events=moneyFlowEvents().filter(e=>e.date>=b.from&&e.date<=b.to).sort((a,z)=>z.date.localeCompare(a.date));
  const creditDue=(state.credits||[]).reduce((sum,c)=>sum+Number(c.balance||0),0);
  const foodpandaDue=platformSettlementStats('Foodpanda','0000-01-01','9999-12-31').expected;
  const supplierDue=(state.purchases||[]).reduce((sum,p)=>sum+Math.max(0,Number(p.total||0)-(p.paidAmount!=null?Number(p.paidAmount||0):(p.paymentStatus==='Paid'?Number(p.total||0):0))),0)
    +(state.expenses||[]).reduce((sum,e)=>sum+Math.max(0,Number(e.amount||0)-(Number(e.paidAmount??e.amount)||0)),0);
  const netSales=moneyFlowNetSales(b.from,b.to);
  const allTimeOrders=(state.orders||[]).filter(o=>o.status!=='Cancelled'&&!o.ownerName&&o.orderType!=='PR');
  const accumulatedNetProfit=allTimeOrders.reduce((sum,o)=>sum+Number(o.subtotal||0)-Number(o.discountAmount||0)-Number(o.cogs||0)-Number(o.commission||0),0);
  const allPurchasesPaid=(state.purchases||[]).reduce((sum,p)=>sum+(p.paidAmount!=null?Number(p.paidAmount||0):(p.paymentStatus==='Paid'?Number(p.total||0):0)),0);
  const allExpensesPaid=(state.expenses||[]).reduce((sum,e)=>sum+(Number(e.paidAmount??e.amount)||0),0);
  const profitRemainingAfterSpending=accumulatedNetProfit-allPurchasesPaid-allExpensesPaid;
  const unassigned=(state.purchases||[]).filter(p=>!p.paymentAccount&&((Number(p.paidAmount)>0)||(p.paidAmount==null&&p.paymentStatus==='Paid'))).reduce((sum,p)=>sum+(p.paidAmount!=null?Number(p.paidAmount||0):Number(p.total||0)),0)
    +(state.platformSettlements||[]).filter(r=>Number(r.amountReceived)>0&&!r.receivingAccount).reduce((sum,r)=>sum+Number(r.amountReceived||0),0)
    +(state.credits||[]).reduce((sum,c)=>sum+(c.payments||[]).filter(p=>Number(p.amount)>0&&!p.receivingAccount).reduce((x,p)=>x+Number(p.amount||0),0),0)
    +(state.expenses||[]).filter(e=>Number(e.paidAmount??e.amount)>0&&!(e.paymentAccount||moneyAccountForMethod(e.paymentMethod))).reduce((sum,e)=>sum+(Number(e.paidAmount??e.amount)||0),0)
    // Same order rules as moneyFlowEvents(): only sales it would count, but cannot place in Cash or Bank.
    +(state.orders||[]).filter(o=>o.status!=='Cancelled'&&!o.ownerName&&o.orderType!=='PR'&&String(o.channel||'').toLowerCase()!=='foodpanda'&&!['Credit','Foodpanda/Platform','Owner / No Charge'].includes(String(o.paymentMethod||'Cash'))&&!['Cash','Bank'].includes(o.moneyAccount||moneyAccountForMethod(o.paymentMethod))).reduce((sum,o)=>sum+Number(o.total||0),0)
    // Only owner payments with no Cash/Bank account; assigned ones are already in the balances.
    +(state.ownerPayments||[]).filter(p=>Number(p.amount)>0&&!['Cash','Bank'].includes(p.receivingAccount)).reduce((sum,p)=>sum+Number(p.amount||0),0);
  return `
  <div class="panel" style="margin-bottom:16px;">
    <div class="panel-head"><div><h3>Daily / Monthly Money Flow</h3><div class="foot-note">Actual receipts and payments, separate from profit.</div></div>
      <div class="tabs" style="margin:0;">${[['today','Daily'],['month','Monthly'],['custom','Custom Range']].map(([k,l])=>`<button class="tab ${b.range===k?'active':''}" data-money-range="${k}">${l}</button>`).join('')}</div>
    </div>
    ${b.range==='custom'?`<div class="panel-body"><div class="field-row" style="max-width:440px;margin:0;"><div class="field"><label>From</label><input type="date" id="moneyFrom" value="${esc(b.from)}"></div><div class="field"><label>To</label><input type="date" id="moneyTo" value="${esc(b.to)}"></div></div></div>`:''}
  </div>
  <div class="grid g2">
    <div class="stat-card accent"><div class="label">Cash · Closing balance</div><div class="value">${fmtMoney(cash.closing)}</div><div class="sub">Money received: ${fmtMoney(cash.received)} · Money spent: ${fmtMoney(cash.spent)} · Opening cash: ${fmtMoney(cash.opening)}</div></div>
    <div class="stat-card accent"><div class="label">Bank · Closing balance</div><div class="value">${fmtMoney(bank.closing)}</div><div class="sub">Money received: ${fmtMoney(bank.received)} · Money spent: ${fmtMoney(bank.spent)} · Opening bank: ${fmtMoney(bank.opening)}</div></div>
  </div>
  <div class="grid g3" style="margin-top:14px;">
    <div class="stat-card ok"><div class="label">Combined Available Money</div><div class="value">${fmtMoney(combined)}</div><div class="sub">Cash + Bank closing balances</div></div>
    <div class="stat-card"><div class="label">Net Sales After Discount &amp; Commission</div><div class="value small">${fmtMoney(netSales)}</div><div class="sub">For selected period</div></div>
    <div class="stat-card ${profitRemainingAfterSpending<0?'bad':'ok'}"><div class="label">Profit Remaining After Spending</div><div class="value small">${fmtMoney(profitRemainingAfterSpending)}</div><div class="sub">All-time net profit − purchases paid − other expenses paid; separate from cash balance</div></div>
  </div>
  <div class="grid g4" style="margin-top:14px;">
    <div class="card"><div class="faint">Customer credit outstanding</div><b>${fmtMoney(creditDue)}</b></div>
    <div class="card"><div class="faint">Foodpanda outstanding</div><b>${fmtMoney(foodpandaDue)}</b></div>
    <div class="card"><div class="faint">Supplier bills unpaid / unallocated</div><b>${fmtMoney(supplierDue)}</b></div>
    <div class="card"><div class="faint">Historical payments without account</div><b>${fmtMoney(unassigned)}</b><div class="foot-note">Not deducted from Cash or Bank until allocated.</div></div>
  </div>
  <div class="panel" style="margin-top:16px;">
    <div class="panel-head"><h3>Cash &amp; Bank opening balances</h3><span class="foot-note">Opening balances are the real amount you had on the chosen start date.</span></div>
    <div class="panel-body">
      <div class="field-row" style="align-items:end;">
        <div class="field"><label>Opening date</label><input type="date" id="moneyOpeningDate" value="${esc(settings.moneyFlowOpeningDate||todayISO())}"></div>
        <div class="field"><label>Opening cash</label><input type="number" min="0" step="0.01" id="moneyOpeningCash" value="${Number(settings.moneyFlowOpeningCash)||0}"></div>
        <div class="field"><label>Opening bank</label><input type="number" min="0" step="0.01" id="moneyOpeningBank" value="${Number(settings.moneyFlowOpeningBank)||0}"></div>
        <div class="field" style="flex:0 0 auto;"><button class="btn primary" id="saveMoneyOpening">Save opening balances</button></div>
      </div>
    </div>
  </div>
  <div class="panel" style="margin-top:16px;">
    <div class="panel-head"><h3>Record money movement</h3><span class="foot-note">Transfers move money between accounts; they are not sales or expenses.</span></div>
    <div class="panel-body">
      <div class="field-row">
        <div class="field"><label>Date</label><input type="date" id="moneyMoveDate" value="${todayISO()}"></div>
        <div class="field"><label>Type</label><select id="moneyMoveType"><option value="withdrawal">Owner withdrawal / money out</option><option value="investment">Owner investment / money in</option><option value="transfer">Cash ↔ Bank transfer</option><option value="receipt">Other money received</option><option value="payment">Other money spent</option></select></div>
        <div class="field"><label>Amount</label><input type="number" min="0.01" step="0.01" id="moneyMoveAmount" placeholder="0.00"></div>
      </div>
      <div class="field-row">
        <div class="field"><label>From / receiving account</label><select id="moneyMoveAccount"><option>Cash</option><option>Bank</option></select></div>
        <div class="field"><label>Transfer to (only for transfer)</label><select id="moneyMoveTo"><option>Bank</option><option>Cash</option></select></div>
        <div class="field"><label>Details</label><input type="text" id="moneyMoveDescription" placeholder="Optional note / reference"></div>
      </div>
      <button class="btn primary" id="saveMoneyMovement">Save movement</button>
    </div>
  </div>
  <div class="panel" style="margin-top:16px;">
    <div class="panel-head"><h3>Cash &amp; Bank movements · ${fmtDate(b.from)} – ${fmtDate(b.to)}</h3></div>
    <div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Account</th><th>Description</th><th>Direction</th><th class="num">Amount</th></tr></thead><tbody>
    ${events.length?events.map(e=>`<tr><td>${fmtDate(e.date)}</td><td><span class="badge">${esc(e.account)}</span></td><td>${esc(e.label)}</td><td>${e.direction==='in'?'<span class="badge ok2">Received</span>':'<span class="badge out">Spent</span>'}</td><td class="num">${e.direction==='in'?'+':'−'}${fmtMoney(e.amount)}</td></tr>`).join(''):'<tr><td colspan="5" class="empty">No money movements for this period.</td></tr>'}
    </tbody></table></div>
  </div>`;
}
function bindMoneyFlowEvents(app){
  app.querySelectorAll('[data-money-range]').forEach(el=>el.onclick=()=>{view.moneyRange=el.dataset.moneyRange;if(view.moneyRange==='custom'&&(!view.moneyCustom?.from||!view.moneyCustom?.to)){const d=currentBusinessDate();view.moneyCustom={from:d,to:d};}render();});
  const from=document.getElementById('moneyFrom'),to=document.getElementById('moneyTo');
  if(from)from.onchange=()=>{view.moneyCustom.from=from.value;if(view.moneyCustom.to<from.value)view.moneyCustom.to=from.value;render();};
  if(to)to.onchange=()=>{view.moneyCustom.to=to.value;if(view.moneyCustom.from>to.value)view.moneyCustom.from=to.value;render();};
  const saveOpening=document.getElementById('saveMoneyOpening');
  if(saveOpening)saveOpening.onclick=()=>{
    const date=document.getElementById('moneyOpeningDate').value||todayISO(),cash=Number(document.getElementById('moneyOpeningCash').value),bank=Number(document.getElementById('moneyOpeningBank').value);
    if(cash<0||bank<0||!Number.isFinite(cash)||!Number.isFinite(bank)){toast('Enter valid non-negative opening balances.');return;}
    mutate(()=>{state.settings.moneyFlowOpeningDate=date;state.settings.moneyFlowOpeningCash=cash;state.settings.moneyFlowOpeningBank=bank;});
    toast('Opening balances saved');
  };
  const saveMove=document.getElementById('saveMoneyMovement');
  if(saveMove)saveMove.onclick=()=>{
    const date=document.getElementById('moneyMoveDate').value||todayISO(),type=document.getElementById('moneyMoveType').value,amount=Number(document.getElementById('moneyMoveAmount').value),account=document.getElementById('moneyMoveAccount').value,toAccount=document.getElementById('moneyMoveTo').value,description=document.getElementById('moneyMoveDescription').value.trim();
    if(!Number.isFinite(amount)||amount<=0){toast('Enter a valid amount.');return;}
    if(type==='transfer'&&account===toAccount){toast('Choose two different accounts for a transfer.');return;}
    const movement={id:uid('money'),date,amount,account,toAccount,description,type,direction:type==='investment'||type==='receipt'?'in':'out'};
    mutate(()=>{state.moneyMovements||=[];state.moneyMovements.unshift(movement);});
    toast('Money movement saved');
  };
}

/* ==================================================================
   DASHBOARD
================================================================== */
function renderDashboard(){
  const today = currentBusinessDate();
  const range = view.dashboardRange || "today";
  const custom = view.dashboardCustom || {from:null,to:null};
  let rangeFrom=today, rangeTo=today;
  if(range==="month"){
    const d=new Date(today+"T12:00:00");
    rangeFrom=localISODate(new Date(d.getFullYear(),d.getMonth(),1,12,0,0));
    rangeTo=today;
  }else if(range==="custom"){
    rangeFrom=custom.from||today;
    rangeTo=custom.to||today;
  }
  const inDashboardRange = dateStr => dateStr>=rangeFrom && dateStr<=rangeTo;
  const periodLabel = range==="today" ? `Business Day · ${fmtDate(today)}` : range==="month" ? "This Month" : `Custom: ${fmtDate(rangeFrom)} – ${fmtDate(rangeTo)}`;

  const dashboardOrders = state.orders.filter(o=>inDashboardRange(businessDateForRecord(o)) && o.status!=="Cancelled" && !o.ownerName);
  // Revenue is item sales after discounts; tax, delivery and tips are not treated as food revenue.
  const totalDeliveryCharges = dashboardOrders.reduce((s,o)=>s+Number(o.deliveryCharge||0),0);
  const totalSales = dashboardOrders.reduce((s,o)=>s+Math.max(0,Number(o.subtotal||0)-Number(o.discountAmount||0)),0);
  const ordersCount = dashboardOrders.length;
  const avgOrder = ordersCount? totalSales/ordersCount : 0;
  const totalDiscounts = dashboardOrders.reduce((s,o)=>s+Number(o.discountAmount||0),0);
  const totalCommission = dashboardOrders.reduce((s,o)=>s+Number(o.commission||0),0);
  const netSalesAfterCommission = dashboardOrders.reduce((s,o)=>s+Number(o.subtotal||0)-Number(o.discountAmount||0)-Number(o.commission||0),0);
  const totalCOGS = dashboardOrders.reduce((s,o)=>s+Number(o.cogs||0),0);
  const periodExpenses = state.expenses.filter(e=>inDashboardRange(e.date)).reduce((s,e)=>s+Number(e.amount||0),0);
  const periodWaste = (state.waste||[]).filter(w=>inDashboardRange(w.date)).reduce((s,w)=>s+Number(w.cost||0),0);
  const periodCancellationLoss = state.orders.filter(o=>o.status==='Cancelled' && o.cancellationType==='prepared' && !o.ownerName && inDashboardRange(businessDateForRecord(o))).reduce((s,o)=>s+Math.max(0,Number(o.cancellationCost??o.cogs??0)),0);
  const grossProfit = totalSales - totalCOGS;
  const netProfit = grossProfit - totalCommission - periodExpenses - periodWaste - periodCancellationLoss;
  const pendingOrders = state.orders.filter(o=>o.status==='Accepted');
  const lowStock = state.ingredients.filter(i=>stockStatus(i)==="low");
  const outStock = state.ingredients.filter(i=>stockStatus(i)==="out");
  const periodPurchase = state.purchases.filter(p=>inDashboardRange(p.date)).reduce((s,p)=>s+Number(p.total||0),0)+periodExpenses;

  const byChannel = {}; getChannels().forEach(c=>byChannel[c]={sales:0,count:0});
  dashboardOrders.forEach(o=>{ const sale=Math.max(0,Number(o.subtotal||0)-Number(o.discountAmount||0)); if(!byChannel[o.channel]) byChannel[o.channel]={sales:0,count:0}; byChannel[o.channel].sales+=sale; byChannel[o.channel].count++; });
  const byPayment = {};
  dashboardOrders.forEach(o=>{ byPayment[o.paymentMethod]=(byPayment[o.paymentMethod]||0)+Math.max(0,Number(o.subtotal||0)-Number(o.discountAmount||0)); });
  const itemSales = {};
  dashboardOrders.forEach(o=>o.items.forEach(it=>{ itemSales[it.name]=(itemSales[it.name]||0)+Number(it.qty||0); }));
  const bestSelling = Object.entries(itemSales).sort((a,b)=>b[1]-a[1]).slice(0,6);
  const dailySales={};
  dashboardOrders.forEach(o=>{const day=businessDateForRecord(o);dailySales[day]=(dailySales[day]||0)+Math.max(0,Number(o.subtotal||0)-Number(o.discountAmount||0));});

  return `
  <div class="panel" style="margin-bottom:16px;">
    <div class="panel-head">
      <div><h3>Dashboard Period</h3><div class="foot-note">Sales are grouped by your configured restaurant business day.</div></div>
      <div class="tabs" style="margin:0;">
        ${[["today","Business Day"],["month","This Month"],["custom","Date Range"]].map(([k,l])=>`<button class="tab ${range===k?'active':''}" data-dashboard-range="${k}">${l}</button>`).join("")}
      </div>
    </div>
    ${range==="custom"?`<div class="panel-body" style="padding-top:0;"><div class="field-row" style="max-width:440px;margin:0;">
      <div class="field"><label>From</label><input type="date" id="dashboardFrom" value="${custom.from||today}"></div>
      <div class="field"><label>To</label><input type="date" id="dashboardTo" value="${custom.to||today}"></div>
    </div></div>`:''}
  </div>

  <div class="grid g4">
    <div class="stat-card accent"><div class="label">Sales · ${periodLabel}</div><div class="value">${fmtMoney(totalSales)}</div><div class="sub">Excludes separately tracked delivery charges</div></div>
    <div class="stat-card"><div class="label">Total Orders · ${periodLabel}</div><div class="value">${ordersCount}</div><div class="sub">Accepted customer orders in this operational day / period</div></div>
    <div class="stat-card"><div class="label">Average Order Value</div><div class="value">${fmtMoney(avgOrder)}</div><div class="sub">${periodLabel.toLowerCase()}</div></div>
    <div class="stat-card"><div class="label">Discounts Given</div><div class="value small">${fmtMoney(totalDiscounts)}</div><div class="sub">off gross sales</div></div>
    <div class="stat-card"><div class="label">Platform Commission</div><div class="value small">${fmtMoney(totalCommission)}</div><div class="sub">delivery apps</div></div>
    <div class="stat-card accent"><div class="label">Net Sales After Discount &amp; Commission</div><div class="value small">${fmtMoney(netSalesAfterCommission)}</div><div class="sub">Sales less discounts and platform fees</div></div>
    <div class="stat-card warn"><div class="label">Delivery Charges</div><div class="value small">${fmtMoney(totalDeliveryCharges)}</div><div class="sub">separate · excluded from sales</div></div>

    <div class="stat-card"><div class="label">COGS · ${periodLabel}</div><div class="value small">${fmtMoney(totalCOGS)}</div><div class="sub">ingredients consumed</div></div>
    <div class="stat-card"><div class="label">Expenses Recorded</div><div class="value small">${fmtMoney(periodExpenses)}</div><div class="sub">${periodLabel.toLowerCase()}</div></div>
    <div class="stat-card ok"><div class="label">Gross Profit</div><div class="value small">${fmtMoney(grossProfit)}</div><div class="sub">sales − COGS</div></div>
    <div class="stat-card ${netProfit<0?'bad':'ok'}"><div class="label">Net Profit</div><div class="value small">${fmtMoney(netProfit)}</div><div class="sub">after commission, expenses, waste and prepared cancellations</div></div>

    <div class="stat-card ${pendingOrders.length?'warn':''}"><div class="label">Accepted Orders</div><div class="value small">${pendingOrders.length}</div><div class="sub">saved and accepted by the kitchen</div></div>
    <div class="stat-card ${lowStock.length?'warn':''}"><div class="label">Low Stock Items</div><div class="value small">${lowStock.length}</div><div class="sub">below minimum</div></div>
    <div class="stat-card ${outStock.length?'bad':''}"><div class="label">Out of Stock</div><div class="value small">${outStock.length}</div><div class="sub">reorder now</div></div>
    <div class="stat-card"><div class="label">Purchases + Expenses · ${periodLabel}</div><div class="value small">${fmtMoney(periodPurchase)}</div><div class="sub">stock purchases plus recorded expenses</div></div>
  </div>

  <div class="grid g3" style="margin-top:16px;">
    <div class="panel">
      <div class="panel-head"><h3>Sales by Channel</h3></div>
      <div class="panel-body">
        ${getChannels().map(c=>{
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
        }).join("") : `<div class="empty">No sales in this period.</div>`}
      </div>
    </div>
    <div class="panel">
      <div class="panel-head"><h3>Best Sellers · ${periodLabel}</h3></div>
      <div class="panel-body">
        ${bestSelling.length? `<table><tbody>${bestSelling.map(([n,q])=>`<tr><td>${esc(n)}</td><td class="num">${q}</td></tr>`).join("")}</tbody></table>` : `<div class="empty">No items sold in this period.</div>`}
      </div>
    </div>
  </div>

  <div class="panel" style="margin-top:16px;">
    <div class="panel-head"><h3>Sales By Business Day</h3><span class="foot-note">Each row follows your configured opening time.</span></div>
    <div class="tbl-wrap"><table><thead><tr><th>Business Date</th><th class="num">Orders</th><th class="num">Sales</th></tr></thead><tbody>
    ${Object.keys(dailySales).sort((a,b)=>b.localeCompare(a)).map(day=>`<tr><td>${fmtDate(day)}</td><td class="num">${dashboardOrders.filter(o=>businessDateForRecord(o)===day).length}</td><td class="num"><b>${fmtMoney(dailySales[day])}</b></td></tr>`).join('')||'<tr><td colspan="3" class="empty">No sales in this period.</td></tr>'}
    </tbody></table></div>
  </div>

  <div class="grid g2" style="margin-top:16px;">
    <div class="panel">
      <div class="panel-head"><h3>Accepted Orders</h3><span class="faint" style="font-size:11.5px;">${pendingOrders.length} accepted</span></div>
      <div class="tbl-wrap"><table>
        <thead><tr><th>Order</th><th>Channel</th><th>Status</th><th class="num">Total</th><th></th></tr></thead>
        <tbody>
        ${pendingOrders.length? pendingOrders.slice(0,8).map(o=>`
          <tr><td class="mono">${o.orderNumber}</td><td>${o.channel}</td><td>${statusBadge(o.status)}</td><td class="num">${fmtMoney(o.total)}</td>
          <td><div class="btn-row" style="justify-content:flex-end;gap:6px;"><button class="btn sm ghost" data-open-order="${o.id}">Open</button><button class="btn sm danger" data-delete-order="${o.id}" title="Delete this order permanently">Delete</button></div></td></tr>
        `).join("") : `<tr><td colspan="5" class="empty">No accepted orders right now.</td></tr>`}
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
  </div>`;
}

// Check whether a menu item has enough ingredient stock to be sold.
function canFulfil(menuItem, qty){
  return (menuItem.recipe||[]).every(line=>{
    const ing = getIngredient(line.ingredientId);
    if(!ing) return false;
    const need = convert(line.qty*qty, line.unit, ing.unit);
    return ing.currentStock >= need;
  });
}


/* ==================================================================
   CUSTOMER CRM — customer master records linked to POS order history
================================================================== */
function crmPhoneKey(phone){ return String(phone||'').replace(/\D/g,''); }
function crmNameKey(name){ return String(name||'').trim().toLowerCase().replace(/\s+/g,' '); }
function crmCustomerKey(name,phone){
  const p=crmPhoneKey(phone);
  return p ? 'phone:'+p : (crmNameKey(name) ? 'name:'+crmNameKey(name) : '');
}
// How a customer appears in the POS suggestions. The phone tells apart
// customers who share a name.
function crmPickerLabel(c){ const n=String(c?.name||'').trim(), ph=String(c?.phone||'').trim(); return ph?n+' · '+ph:n; }
function crmIsCustomerOrder(o){
  return !!o && !String(o.ownerName||'').trim() && o.orderType!=='PR' &&
    (!!String(o.customerName||'').trim() || !!crmPhoneKey(o.customerPhone));
}
// Customer lookup indexes. Built once per sync so matching stays fast as the
// order history grows (the old version compared every order with every customer).
function crmIndexAdd(idx,c){
  idx.byId.set(String(c.id),c);
  const p=crmPhoneKey(c.phone), n=crmNameKey(c.name);
  if(p){ if(!idx.byPhone.has(p)) idx.byPhone.set(p,c); }
  else if(n && !idx.byNameNoPhone.has(n)) idx.byNameNoPhone.set(n,c);
}
function crmBuildIndex(){
  const idx={byId:new Map(),byPhone:new Map(),byNameNoPhone:new Map()};
  (state.customers||[]).forEach(c=>crmIndexAdd(idx,c));
  return idx;
}
// Matching rules:
//  1. An order already linked to a customer (chosen at the POS) keeps that link.
//  2. An order with a phone number matches only the customer with that phone.
//  3. An order without a phone matches only a name-only customer with the same
//     name.
// Name-only and phone customers are never merged automatically, so different
// people who share a name (e.g. "Ali") stay separate. To merge, pick the
// customer at the POS or add the phone in the CRM.
function crmUpsertFromOrder(order,idx){
  if(!crmIsCustomerOrder(order)) return null;
  state.customers ||= [];
  idx ||= crmBuildIndex();
  const phoneKey=crmPhoneKey(order.customerPhone), nameKey=crmNameKey(order.customerName);
  if(!phoneKey && !nameKey) return null;
  let c=order.customerId ? idx.byId.get(String(order.customerId)) : null;
  if(!c) c=phoneKey ? idx.byPhone.get(phoneKey) : idx.byNameNoPhone.get(nameKey);
  if(!c){
    c={id:uid('cust'),name:String(order.customerName||'').trim()||'Customer',phone:String(order.customerPhone||'').trim(),
      address:String(order.address||'').trim(),notes:'',createdAt:order.enteredAt||new Date().toISOString(),source:'POS'};
    state.customers.push(c);
    crmIndexAdd(idx,c);
  }else{
    if(!c.name || c.name==='Customer') c.name=String(order.customerName||'').trim()||c.name;
    if(!c.phone && String(order.customerPhone||'').trim()){
      const oldNameKey=crmNameKey(c.name);
      c.phone=String(order.customerPhone).trim();
      if(idx.byNameNoPhone.get(oldNameKey)===c) idx.byNameNoPhone.delete(oldNameKey);
      if(phoneKey && !idx.byPhone.has(phoneKey)) idx.byPhone.set(phoneKey,c);
    }
    if(!c.address && order.address) c.address=String(order.address).trim();
  }
  order.customerId=c.id;
  return c;
}
function syncCustomersFromOrders(){
  if(!state) return;
  state.customers ||= [];
  state.settings ||= {};
  const idx=crmBuildIndex();
  // One-time repair for data saved by the first CRM version, which attached
  // orders without a phone to any same-named customer who had one.
  if(state.settings.crmMatchVersion!==2){
    (state.orders||[]).forEach(o=>{
      if(!o.customerId || crmPhoneKey(o.customerPhone)) return;
      const linked=idx.byId.get(String(o.customerId));
      if(linked && crmPhoneKey(linked.phone)) o.customerId='';
    });
    state.settings.crmMatchVersion=2;
  }
  (state.orders||[]).slice().reverse().forEach(o=>crmUpsertFromOrder(o,idx));
}
// Group customer orders once, so each customer's stats are a lookup, not a scan.
function crmOrderIndex(){
  const byCustomerId=new Map(), byKey=new Map(), position=new Map(), when=new Map();
  (state.orders||[]).forEach((o,i)=>{
    if(!crmIsCustomerOrder(o)) return;
    position.set(o,i); when.set(o,orderDateTimeValue(o));
    if(o.customerId){ const k=String(o.customerId); if(!byCustomerId.has(k)) byCustomerId.set(k,[]); byCustomerId.get(k).push(o); }
    const key=crmCustomerKey(o.customerName,o.customerPhone);
    if(key){ if(!byKey.has(key)) byKey.set(key,[]); byKey.get(key).push(o); }
  });
  return {byCustomerId,byKey,position,when};
}
function crmCustomerStats(customer,index){
  index ||= crmOrderIndex();
  const seen=new Set(), orders=[];
  const add=o=>{ if(!seen.has(o)){ seen.add(o); orders.push(o); } };
  if(customer.id) (index.byCustomerId.get(String(customer.id))||[]).forEach(add);
  (index.byKey.get(crmCustomerKey(customer.name,customer.phone))||[]).forEach(add);
  orders.sort((a,b)=>(index.when.get(b)-index.when.get(a)) || (index.position.get(a)-index.position.get(b)));
  const valid=orders.filter(o=>o.status!=='Cancelled');
  const spend=valid.reduce((sum,o)=>sum+(Number(o.total)||0),0);
  const first=valid.length?valid[valid.length-1]:null;
  const last=valid[0]||null;
  const itemCounts={};
  valid.forEach(o=>(o.items||[]).forEach(i=>{
    const name=String(i.name||'Item');
    itemCounts[name]=(itemCounts[name]||0)+(Number(i.qty)||0);
  }));
  const topItems=Object.entries(itemCounts).map(([name,qty])=>({name,qty})).sort((a,b)=>b.qty-a.qty).slice(0,5);
  const days=last?Math.floor((Date.now()-orderDateTimeValue(last))/86400000):99999;
  let segment='New';
  if(valid.length>=10 || spend>=25000) segment='VIP';
  else if(days>60 && valid.length) segment='Inactive';
  else if(valid.length>=2) segment='Regular';
  return {orders,valid,spend,first,last,days,average:valid.length?spend/valid.length:0,topItems,segment};
}
function crmAllCustomers(){
  syncCustomersFromOrders();
  const index=crmOrderIndex();
  return (state.customers||[]).map(c=>({customer:c,...crmCustomerStats(c,index)}))
    .sort((a,b)=>orderDateTimeValue(b.last||{})-orderDateTimeValue(a.last||{}));
}
function renderCRM(){
  const all=crmAllCustomers();
  const q=String(view.crmSearch||'').trim().toLowerCase();
  const seg=view.crmSegment||'All';
  const rows=all.filter(x=>{
    const hay=[x.customer.name,x.customer.phone,x.customer.address,x.customer.notes].join(' ').toLowerCase();
    return (!q||hay.includes(q)) && (seg==='All'||x.segment===seg);
  });
  const active=all.filter(x=>x.valid.length && x.days<=60).length;
  const returning=all.filter(x=>x.valid.length>=2).length;
  const totalSpend=all.reduce((n,x)=>n+x.spend,0);
  const returningSpend=all.filter(x=>x.valid.length>=2).reduce((n,x)=>n+x.spend,0);
  const acquisitionMonths=[];
  for(let offset=5;offset>=0;offset--){
    const d=new Date();d.setDate(1);d.setMonth(d.getMonth()-offset);
    const key=d.getFullYear()+'-'+String(d.getMonth()+1).padStart(2,'0');
    acquisitionMonths.push({key,label:d.toLocaleDateString(undefined,{month:'short',year:'2-digit'}),count:all.filter(x=>x.first&&String(x.first.date||'').slice(0,7)===key).length});
  }
  const maxAcq=Math.max(1,...acquisitionMonths.map(x=>x.count));
  const top=all.slice().sort((a,b)=>b.spend-a.spend).slice(0,5);
  return `
  <div class="grid g4">
    <div class="stat-card accent"><div class="label">Total Customers</div><div class="value">${all.length}</div><div class="sub">Unique phone numbers / customer names</div></div>
    <div class="stat-card ok"><div class="label">Returning Customers</div><div class="value">${all.length?fmtNum(returning/all.length*100,1)+'%':'0%'}</div><div class="sub">${returning} customers with 2+ non-cancelled orders</div></div>
    <div class="stat-card"><div class="label">Customer Revenue</div><div class="value small">${fmtMoney(totalSpend)}</div><div class="sub">Excludes cancelled and owner / PR orders</div></div>
    <div class="stat-card"><div class="label">Active in Last 60 Days</div><div class="value">${active}</div><div class="sub">Customers with a recent order</div></div>
  </div>
  <div class="grid g2" style="margin-top:16px;">
    <div class="panel"><div class="panel-head"><h3>Top Customers</h3><span class="foot-note">By non-cancelled order spend</span></div>
      <div class="tbl-wrap"><table><thead><tr><th>Customer</th><th class="num">Orders</th><th class="num">Spent</th></tr></thead><tbody>
      ${top.length?top.map(x=>`<tr><td><button class="btn sm ghost" data-crm-open="${esc(x.customer.id)}">${esc(x.customer.name)}</button></td><td class="num">${x.valid.length}</td><td class="num">${fmtMoney(x.spend)}</td></tr>`).join(''):`<tr><td colspan="3" class="empty">No customer records yet.</td></tr>`}
      </tbody></table></div>
    </div>
    <div class="panel"><div class="panel-head"><h3>Customer Segments</h3><span class="foot-note">Automatically calculated</span></div><div class="panel-body">
      <div class="grid g2">${['VIP','Regular','New','Inactive'].map(k=>`<div class="card"><div class="crm-kpi">${k} customers</div><div class="crm-kpi-value">${all.filter(x=>x.segment===k).length}</div></div>`).join('')}</div>
      <div class="card" style="margin-top:10px;"><div class="crm-kpi">Revenue from Returning Customers</div><div class="crm-kpi-value">${fmtMoney(returningSpend)}</div></div>
      <div class="foot-note">VIP: 10+ orders or Rs. 25,000+ spend · Regular: 2+ orders · Inactive: last order over 60 days ago · New: remaining customers.</div>
    </div></div>
  </div>
  <div class="panel" style="margin-top:18px;"><div class="panel-head"><h3>New Customer Acquisition</h3><span class="foot-note">First non-cancelled order · last 6 months</span></div><div class="panel-body">
    ${acquisitionMonths.map(m=>`<div style="display:grid;grid-template-columns:64px 1fr 34px;gap:10px;align-items:center;margin:9px 0;"><span class="dim">${m.label}</span><div style="height:9px;background:#25252c;border-radius:99px;overflow:hidden;"><div style="height:100%;width:${m.count/maxAcq*100}%;background:linear-gradient(90deg,var(--ember),var(--accent));border-radius:99px;"></div></div><b class="num">${m.count}</b></div>`).join('')}
  </div></div>
  <div class="panel" style="margin-top:18px;">
    <div class="panel-head"><h3>Customer Directory <span class="faint" style="font-weight:500;">(${rows.length})</span></h3>
      <div class="crm-toolbar"><input id="crmSearch" type="search" placeholder="Search name, phone, address or notes…" value="${esc(view.crmSearch||'')}">
        <select id="crmSegment"><option value="All">All segments</option>${['VIP','Regular','New','Inactive'].map(k=>`<option value="${k}" ${seg===k?'selected':''}>${k}</option>`).join('')}</select>
        <button class="btn primary" id="crmAddCustomer">＋ Add Customer</button></div>
    </div>
    <div class="tbl-wrap"><table><thead><tr><th>Customer</th><th>Phone</th><th>Segment</th><th class="num">Orders</th><th class="num">Total Spent</th><th class="num">Avg. Order</th><th>Last Order</th><th></th></tr></thead>
    <tbody>${rows.length?rows.map(x=>`<tr>
      <td><b>${esc(x.customer.name||'Customer')}</b><div class="faint" style="font-size:10px;">${esc(x.customer.address||'')}</div></td>
      <td class="mono">${esc(x.customer.phone||'—')}</td><td><span class="crm-segment ${x.segment.toLowerCase()}">${x.segment}</span></td>
      <td class="num">${x.valid.length}</td><td class="num">${fmtMoney(x.spend)}</td><td class="num">${fmtMoney(x.average)}</td>
      <td>${x.last?fmtDate(x.last.date):'—'}</td><td><div class="btn-row"><button class="btn sm ghost" data-crm-open="${esc(x.customer.id)}">Profile</button><button class="btn sm" data-crm-edit="${esc(x.customer.id)}">Edit</button></div></td>
    </tr>`).join(''):`<tr><td colspan="8" class="empty"><div class="big">No customers found</div>Place orders with a customer name or phone number, or add a customer manually.</td></tr>`}</tbody></table></div>
  </div>`;
}
function openCRMCustomerModal(customer=null){
  const c=customer||{name:'',phone:'',address:'',notes:''};
  openModal({title:customer?'Edit Customer':'Add Customer',body:`
    <div class="field"><label>Customer Name *</label><input id="crmName" value="${esc(c.name||'')}" placeholder="Full name"></div>
    <div class="field-row"><div class="field"><label>Phone Number</label><input id="crmPhone" value="${esc(c.phone||'')}" placeholder="03xx xxxxxxx"></div><div class="field"><label>Address</label><input id="crmAddress" value="${esc(c.address||'')}" placeholder="Delivery address"></div></div>
    <div class="field"><label>Internal Notes</label><textarea id="crmNotes" rows="3" placeholder="Preferences and service notes…">${esc(c.notes||'')}</textarea></div>
    <div class="foot-note">Orders are matched by normalized phone number. If no phone is available, customer name is used as a fallback.</div>
  `,foot:`<button class="btn ghost" data-modal-close>Cancel</button><button class="btn primary" id="crmSaveCustomer">Save Customer</button>`,onMount:wrap=>{
    wrap.querySelector('#crmSaveCustomer').onclick=()=>{
      const name=wrap.querySelector('#crmName').value.trim(),phone=wrap.querySelector('#crmPhone').value.trim();
      const address=wrap.querySelector('#crmAddress').value.trim(),notes=wrap.querySelector('#crmNotes').value.trim();
      if(!name){toast('Enter a customer name.');return;}
      const key=crmCustomerKey(name,phone);
      const newPhone=crmPhoneKey(phone),newName=crmNameKey(name);
      const duplicate=(state.customers||[]).find(x=>String(x.id)!==String(c.id||'') &&
        ((newPhone && crmPhoneKey(x.phone)===newPhone) ||
         (newName && crmNameKey(x.name)===newName && (!crmPhoneKey(x.phone)||!newPhone))));
      if(duplicate){toast('A customer with this phone number or name already exists. Edit that record instead.');return;}
      if(customer) Object.assign(customer,{name,phone,address,notes});
      else {state.customers||=[];state.customers.push({id:uid('cust'),name,phone,address,notes,createdAt:new Date().toISOString(),source:'Manual'});}
      closeModal();scheduleSave();render();toast('Customer record saved.');
    };
  }});
}
function openCRMProfile(id){
  const c=(state.customers||[]).find(x=>String(x.id)===String(id)); if(!c)return;
  const x=crmCustomerStats(c),orders=x.orders;
  openModal({title:'Customer Profile · '+(c.name||'Customer'),wide:true,body:`
    <div class="card" style="margin-bottom:14px;"><div class="crm-profile-head"><div class="crm-avatar">${esc((c.name||'C').trim().charAt(0).toUpperCase())}</div><div><div style="font-size:18px;font-weight:850;">${esc(c.name||'Customer')}</div><div class="dim">${esc(c.phone||'No phone')} · ${esc(c.address||'No address')}</div><span class="crm-segment ${x.segment.toLowerCase()}">${x.segment}</span></div></div>${c.notes?`<div class="foot-note" style="margin-top:10px;">${esc(c.notes)}</div>`:''}</div>
    <div class="grid g4" style="margin-bottom:16px;">
      <div class="card"><div class="crm-kpi">Total Orders</div><div class="crm-kpi-value">${orders.length}</div></div>
      <div class="card"><div class="crm-kpi">Valid Orders</div><div class="crm-kpi-value">${x.valid.length}</div></div>
      <div class="card"><div class="crm-kpi">Total Spent</div><div class="crm-kpi-value" style="font-size:17px;">${fmtMoney(x.spend)}</div></div>
      <div class="card"><div class="crm-kpi">Average Order</div><div class="crm-kpi-value" style="font-size:17px;">${fmtMoney(x.average)}</div></div>
    </div>
    <div class="grid g2" style="margin-bottom:14px;"><div class="card"><div class="crm-kpi">First Order</div><b>${x.first?fmtDate(x.first.date):'—'}</b></div><div class="card"><div class="crm-kpi">Last Order</div><b>${x.last?fmtDate(x.last.date):'—'}</b></div></div>
    <div class="panel" style="margin-bottom:14px;"><div class="panel-head"><h3>Frequently Ordered Items</h3></div><div class="panel-body">${x.topItems.length?x.topItems.map(i=>`<div class="tot-row"><span>${esc(i.name)}</span><b>${fmtNum(i.qty,0)} ordered</b></div>`).join(''):'<div class="empty">No item history available.</div>'}</div></div>
    <div class="panel"><div class="panel-head"><h3>Complete Order History (${orders.length})</h3></div><div class="tbl-wrap"><table><thead><tr><th>Order</th><th>Date</th><th>Items</th><th>Channel</th><th>Payment</th><th class="num">Total</th><th>Status</th><th></th></tr></thead>
      <tbody>${orders.length?orders.map(o=>`<tr><td class="mono">${esc(o.orderNumber||'')}</td><td>${fmtDate(o.date)}</td><td>${(o.items||[]).map(i=>`${esc(i.name)} ×${Number(i.qty)||0}`).join(', ')}</td><td>${esc(o.channel||'')}</td><td>${esc(o.paymentMethod||'')}</td><td class="num">${fmtMoney(o.total)}</td><td>${statusBadge(o.status)}</td><td><button class="btn sm ghost" data-crm-order="${esc(o.id)}">Open</button></td></tr>`).join(''):`<tr><td colspan="8" class="empty">No orders linked to this customer yet.</td></tr>`}</tbody>
    </table></div></div><div class="foot-note">Cancelled orders remain visible in history but are excluded from spending and loyalty calculations.</div>
  `,foot:`<button class="btn" id="crmProfileEdit">Edit Customer</button><button class="btn primary" data-modal-close>Close</button>`,onMount:wrap=>{
    wrap.querySelector('#crmProfileEdit').onclick=()=>{closeModal();openCRMCustomerModal(c);};
    wrap.querySelectorAll('[data-crm-order]').forEach(b=>b.onclick=()=>{const oid=b.getAttribute('data-crm-order');closeModal();openOrderModal(oid);});
  }});
}
function bindCRMEvents(app){
  const search=document.getElementById('crmSearch');
  if(search) search.oninput=()=>{view.crmSearch=search.value;const pos=search.selectionStart;render();const next=document.getElementById('crmSearch');if(next){next.focus();next.setSelectionRange(pos,pos);}};
  const segment=document.getElementById('crmSegment');
  if(segment) segment.onchange=()=>{view.crmSegment=segment.value;render();};
  const add=document.getElementById('crmAddCustomer'); if(add)add.onclick=()=>openCRMCustomerModal();
  app.querySelectorAll('[data-crm-open]').forEach(b=>b.onclick=()=>openCRMProfile(b.getAttribute('data-crm-open')));
  app.querySelectorAll('[data-crm-edit]').forEach(b=>b.onclick=()=>{const c=(state.customers||[]).find(x=>String(x.id)===String(b.getAttribute('data-crm-edit')));if(c)openCRMCustomerModal(c);});
}

function renderOrders(){
  const f = view.ordersFilter;
  // Newest order sequence first: ORD-1039, ORD-1038, ORD-1037...
  let list = [...state.orders].sort((a,b)=>{
    const seqA = orderSequenceValue(a), seqB = orderSequenceValue(b);
    if(seqA !== seqB) return seqB - seqA;
    return orderDateTimeValue(b) - orderDateTimeValue(a);
  });
  if(f.q) list = list.filter(o=> (o.orderNumber+" "+ (o.customerName||"") + " " + (o.customerPhone||"")).toLowerCase().includes(f.q.toLowerCase()));
  if(f.channel) list = list.filter(o=>o.channel===f.channel);
  if(f.payment) list = list.filter(o=>o.paymentMethod===f.payment);
  if(f.status) list = list.filter(o=>o.status===f.status);
  if(f.from) list = list.filter(o=>o.date>=f.from);
  if(f.to) list = list.filter(o=>o.date<=f.to);

  const preparedLossTotal=list.reduce((sum,o)=>sum+(o.status==="Cancelled" && o.cancellationType==="prepared" ? Number(o.cancellationCost ?? o.cogs ?? 0) : 0),0);
  const preparedLossCount=list.filter(o=>o.status==="Cancelled" && o.cancellationType==="prepared").length;
  return `
  <div class="stat-card bad" style="margin-bottom:14px;">
    <div class="label">Prepared Order Cancellation Loss</div>
    <div class="value">${fmtMoney(preparedLossTotal)}</div>
    <div class="sub">${preparedLossCount} prepared order${preparedLossCount===1?'':'s'} cancelled · ingredient/product cost only</div>
  </div>
  <div class="panel">
    <div class="panel-head">
      <h3>All Orders</h3>
      <div class="btn-row" style="flex-wrap:wrap;justify-content:flex-end;">
        <button class="btn sm ${f.range==='today'?'primary':'ghost'}" type="button" data-ord-range="today">Today</button>
        <button class="btn sm ${f.range==='week'?'primary':'ghost'}" type="button" data-ord-range="week">This Week</button>
        <button class="btn sm ${f.range==='custom'?'primary':'ghost'}" type="button" data-ord-range="custom">Custom Dates</button>
        <button class="btn sm ${(!f.range || f.range==='all')?'primary':'ghost'}" type="button" data-ord-range="all">All Dates</button>
        <button class="btn ghost" id="refreshOrdersBtn" type="button">↻ Refresh</button>
        <input type="text" id="ordSearch" placeholder="Search order #, customer, phone…" value="${esc(f.q||'')}" style="width:220px;">
        <select id="ordChannel"><option value="">All channels</option>${getChannels().map(c=>`<option ${f.channel===c?'selected':''}>${c}</option>`).join("")}</select>
        <select id="ordPayment"><option value="">All payments</option>${PAYMENT_METHODS.map(c=>`<option ${f.payment===c?'selected':''}>${c}</option>`).join("")}</select>
        <select id="ordStatus"><option value="">All statuses</option>${ORDER_STATUSES.map(c=>`<option ${f.status===c?'selected':''}>${c}</option>`).join("")}</select>
        <input type="date" id="ordFrom" value="${f.from||''}"><input type="date" id="ordTo" value="${f.to||''}">
      </div>
    </div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Order</th><th>Date/Time</th><th>Customer / Owner</th><th>Channel</th><th>Payment</th><th class="num">Net Total</th><th class="num">COGS</th><th class="num">Cancellation Loss</th><th class="num">Profit</th><th>Status</th><th></th></tr></thead>
      <tbody>
      ${list.length? list.map(o=>{
        const profit = o.status==="Cancelled"
          ? (o.cancellationType==="prepared" ? -Math.max(0,Number(o.cancellationCost??o.cogs??0)) : 0)
          : o.total - (o.cogs||0) - o.commission;
        return `<tr>
          <td class="mono">${o.orderNumber}</td>
          <td>${fmtDate(o.date)} ${o.time}</td>
          <td>${o.ownerName?`<b style="color:var(--accent);">${esc(o.ownerName)} (Owner)</b>`:esc(o.customerName||'—')}</td>
          <td>${o.channel}</td>
          <td>${o.paymentMethod}</td>
          <td class="num">${fmtMoney(o.total)}</td>
          <td class="num dim">${fmtMoney(o.cogs||0)}</td>
          <td class="num" style="color:${o.cancellationType==='prepared'?'var(--bad)':'var(--text-faint)'}">${o.cancellationType==='prepared'?fmtMoney(o.cancellationCost??o.cogs??0):'—'}</td>
          <td class="num ${profit<0?'':''}" style="color:${profit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(profit)}</td>
          <td>${statusBadge(o.status)}</td>
          <td><div class="btn-row" style="justify-content:flex-end;gap:6px;"><button class="btn sm ghost" data-open-order="${o.id}">Open</button><button class="btn sm danger" data-delete-order="${o.id}" title="Delete this order permanently">Delete</button></div></td>
        </tr>`;
      }).join("") : `<tr><td colspan="11" class="empty">No orders match these filters.</td></tr>`}
      </tbody></table></div>
  </div>`;
}

function ownerPaymentsTotal(name){
  return (state.ownerPayments||[]).filter(p=>p.ownerName===name).reduce((sum,p)=>sum+Math.max(0,Number(p.amount)||0),0);
}
function ownerOrderAmountFor(name){
  return state.orders.filter(o=>o.ownerName===name).reduce((sum,o)=>sum+Number(o.ownerCost||o.cogs||0),0)
    + state.orders.filter(o=>o.orderType==='PR').reduce((sum,o)=>sum+Math.max(0,Number(o.prShare)||0),0);
}
function recordOwnerPayment(){
  const ownerName=document.getElementById('ownerPaymentOwner')?.value||'';
  const amount=Number(document.getElementById('ownerPaymentAmount')?.value||0);
  const note=(document.getElementById('ownerPaymentNote')?.value||'').trim();
  if(!OWNER_NAMES.includes(ownerName)){toast('Select an owner');return;}
  if(!Number.isFinite(amount)||amount<=0){toast('Enter a payment amount greater than zero');return;}
  const totalCost=ownerOrderAmountFor(ownerName);
  const balance=Math.max(0,totalCost-ownerPaymentsTotal(ownerName));
  if(amount>balance+0.001){toast('Payment cannot exceed outstanding balance of '+fmtMoney(balance));return;}
  mutate(()=>{state.ownerPayments ||= [];state.ownerPayments.unshift({id:uid('opay'),ownerName,amount,date:todayISO(),time:nowTimeStr(),note,receivingAccount:document.getElementById('ownerPaymentAccount')?.value||'Cash'});});
  toast('Payment recorded for '+ownerName);
}
function renderOwnerOrders(){
  const filter=view.ownerFilter||"All";
  let list=state.orders.filter(o=>OWNER_NAMES.includes(String(o.ownerName||"")) || o.orderType==='PR');
  if(filter!=="All") list=list.filter(o=>o.ownerName===filter || (o.orderType==='PR' && OWNER_NAMES.includes(filter)));
  list.sort((a,b)=>orderDateTimeValue(b)-orderDateTimeValue(a));
  const summary=OWNER_NAMES.map(name=>{
    const rows=state.orders.filter(o=>o.ownerName===name || o.orderType==='PR');
    const retail=rows.reduce((s,o)=>s+Number(o.subtotal||0),0);
    const cost=ownerOrderAmountFor(name);
    const paid=ownerPaymentsTotal(name);
    return {name,orders:rows.length,retail,cost,paid,balance:Math.max(0,cost-paid)};
  });
  const payments=(state.ownerPayments||[]).filter(p=>filter==='All'||p.ownerName===filter).slice().sort((a,b)=>orderDateTimeValue(b)-orderDateTimeValue(a));
  return `
  <div class="grid g2">
    ${summary.map(x=>`<div class="stat-card accent"><div class="label">${esc(x.name)} — Owner Account</div><div class="value">${fmtMoney(x.balance)}</div><div class="sub">Outstanding · Owner orders + 50% PR share ${fmtMoney(x.cost)} · Received ${fmtMoney(x.paid)} · ${x.orders} records</div></div>`).join("")}
  </div>
  <div class="panel" style="margin-top:18px;">
    <div class="panel-head"><h3>Receive Owner Payment</h3></div>
    <div class="panel-body">
      <div class="grid g3" style="align-items:end;">
        <div class="field"><label>Owner</label><select id="ownerPaymentOwner">${OWNER_NAMES.map(n=>`<option value="${esc(n)}">${esc(n)}</option>`).join("")}</select></div>
        <div class="field"><label>Amount Received (Rs.)</label><input id="ownerPaymentAmount" type="number" min="0.01" step="0.01" placeholder="e.g. 1000"></div>
        <div class="field"><label>Received into</label><select id="ownerPaymentAccount"><option>Cash</option><option>Bank</option></select></div>
        <div class="field"><label>Note (optional)</label><input id="ownerPaymentNote" placeholder="Details"></div>
      </div>
      <button class="btn primary" id="recordOwnerPaymentBtn">＋ Record Payment</button>
      <div class="foot-note">Payments reduce only the selected owner's outstanding balance. You can record multiple partial payments for both owners.</div>
    </div>
  </div>
  <div class="panel" style="margin-top:18px;">
    <div class="panel-head"><h3>Owner Order Log</h3><div class="btn-row">${listSearchHTML('ownerOrders','Search order # or item…')}<select id="ownerOrderFilter" style="width:180px;"><option value="All" ${filter==="All"?'selected':''}>All Owners</option>${OWNER_NAMES.map(n=>`<option value="${esc(n)}" ${filter===n?'selected':''}>${esc(n)}</option>`).join("")}</select></div></div>
    <div class="tbl-wrap" data-list-scope="ownerOrders"><table>
      <thead><tr><th>Order</th><th>Date/Time</th><th>Owner</th><th>Items</th><th class="num">Retail Value</th><th class="num">Owner Cost</th><th>Status</th><th></th></tr></thead>
      <tbody>${list.length?list.map(o=>`<tr data-list-item><td class="mono">${esc(o.orderNumber)}</td><td>${fmtDate(o.date)} ${esc(o.time||"")}</td><td><b>${esc(o.ownerName)}</b></td><td>${o.items.map(i=>`${esc(i.name)} ×${i.qty}`).join(", ")}</td><td class="num">${fmtMoney(o.subtotal||0)}</td><td class="num" style="color:var(--warn)">${fmtMoney(o.ownerCost||o.cogs||0)}</td><td>${statusBadge(o.status)}</td><td><button class="btn sm ghost" data-open-order="${esc(o.id)}">Open</button></td></tr>`).join(""):`<tr><td colspan="8" class="empty">No owner orders recorded yet.</td></tr>`}</tbody>
    </table></div>
  </div>
  <div class="panel" style="margin-top:18px;"><div class="panel-head"><h3>Payment History</h3></div><div class="tbl-wrap"><table>
    <thead><tr><th>Date/Time</th><th>Owner</th><th class="num">Amount Received</th><th>Note</th></tr></thead>
    <tbody>${payments.length?payments.map(p=>`<tr><td>${fmtDate(p.date)} ${esc(p.time||'')}</td><td><b>${esc(p.ownerName)}</b></td><td class="num" style="color:var(--ok)">${fmtMoney(p.amount)}</td><td>${esc(p.note||'—')}</td></tr>`).join(''):`<tr><td colspan="4" class="empty">No owner payments recorded yet.</td></tr>`}</tbody>
  </table></div></div>`;
}

/* Owner orders are excluded from normal sales/profit reporting because they are not customer sales. */
/* Order detail modal content */
function orderDetailHTML(order){
  const profit = order.status==="Cancelled"
    ? (order.cancellationType==="prepared" ? -Math.max(0,Number(order.cancellationCost??order.cogs??0)) : 0)
    : order.total - (order.cogs||0) - order.commission;
  const isOwnerOrder=!!String(order.ownerName||"").trim();
  const isPROrder=order.orderType==='PR';
  return `
  ${isPROrder?`<div class="card" style="margin-bottom:14px;border-color:rgba(216,255,79,.3);"><div style="font-weight:800;color:var(--accent);">PR PACKAGE — SPLIT BETWEEN BOTH OWNERS</div><div class="dim" style="font-size:12px;">Total food cost: ${fmtMoney(order.prTotalValue||order.cogs||0)} · Mustafa share: ${fmtMoney(order.prShare||0)} · Ayaan share: ${fmtMoney(order.prShare||0)} · Customer charge: ${fmtMoney(0)}</div></div>`:isOwnerOrder?`<div class="card" style="margin-bottom:14px;border-color:rgba(216,255,79,.3);"><div style="font-weight:800;color:var(--accent);">OWNER ORDER — ${esc(order.ownerName)}</div><div class="dim" style="font-size:12px;">Customer charge: ${fmtMoney(0)} · Actual food cost: ${fmtMoney(order.ownerCost||order.cogs||0)}</div></div>`:''}
  <div class="field-row">
    <div class="field"><label>Order Status</label><div style="padding-top:8px;">${statusBadge(order.status||"Accepted")}</div></div>
    <div class="field"><label>Order #</label><div class="mono" style="padding-top:8px;">${order.orderNumber}</div></div>
  </div>
  <div class="grid g3" style="margin-bottom:14px;">
    <div class="card"><div class="faint" style="font-size:11px;">Customer</div><div>${esc(order.customerName||'—')}</div><div class="dim" style="font-size:12px;">${esc(order.customerPhone||'')}</div></div>
    <div class="card"><div class="faint" style="font-size:11px;">Channel / Payment</div><div>${order.channel}</div><div class="dim" style="font-size:12px;">${order.paymentMethod}</div></div>
    <div class="card"><div class="faint" style="font-size:11px;">Placed</div><div>${fmtDate(order.date)}</div><div class="dim" style="font-size:12px;">${order.time}</div></div>
  </div>
  <table style="margin-bottom:10px;"><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Price</th><th class="num">Total</th></tr></thead>
  <tbody>${order.items.map(i=>`<tr><td>${esc(i.name)}${dealContentsHTML(i,'font-size:11px;')}${(i.modifiers||[]).length?`<div class="faint" style="font-size:11px;">${esc(i.modifiers.map(x=>x.group+': '+modifierPriceLabel(x)).join(' · '))}</div>`:''}${i.notes?`<div class="faint" style="font-size:11px;">${esc(i.notes)}</div>`:''}</td><td class="num">${i.qty}</td><td class="num">${fmtMoney(i.price)}</td><td class="num">${fmtMoney(i.price*i.qty)}</td></tr>`).join("")}</tbody></table>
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
  ${order.status==="Cancelled" && order.cancellationType==="prepared"?`<div class="card" style="margin-top:12px;border-color:rgba(255,77,95,.45);"><div style="font-weight:850;color:var(--bad);">PREPARED ORDER — FOOD LOSS</div><div class="tot-row"><span>Cost of goods wasted</span><b class="num" style="color:var(--bad)">${fmtMoney(order.cancellationCost??order.cogs??0)}</b></div><div class="foot-note">${esc(order.cancellationNote||'Food prepared before customer cancellation. Ingredients were not restocked.')}</div></div>`:order.status==="Cancelled"?`<div class="foot-note" style="margin-top:10px;">${esc(order.cancellationNote||'Order cancelled.')}</div>`:''}
  ${order.notes?`<div class="foot-note">Notes: ${esc(order.notes)}</div>`:''}
  <div class="btn-row" style="margin-top:16px;">
    ${order.status!=="Cancelled"?`<button class="btn danger" data-cancel-prepared-order="${order.id}">Cancel — Food Prepared (Record Loss)</button><button class="btn ghost" data-cancel-unprepared-order="${order.id}">Cancel — Not Prepared (Restock)</button>`:''}
    <button class="btn danger" data-delete-order="${order.id}">Delete Order</button>
  </div>`;
}


/* ---- Deals Management ---- */
function dealCost(deal){
  return (deal?.items||[]).reduce((sum,line)=>{
    const item=getMenuItem(line.menuItemId);
    return sum+(item?menuItemFoodCost(item):0)*(Math.max(0,Number(line.qty)||0));
  },0);
}
function dealItemSummary(deal){
  return (deal?.items||[]).map(line=>{
    const item=getMenuItem(line.menuItemId);
    return item ? `${item.name} × ${Number(line.qty)||0}` : `Deleted menu item × ${Number(line.qty)||0}`;
  }).join(" · ") + ((deal?.beverageOptions||[]).length ? ` · Beverage choice: ${(deal.beverageOptions||[]).map(id=>getMenuItem(id)?.name).filter(Boolean).join(" / ")}` : "");
}
function getDeal(id){ return (state.deals||[]).find(d=>String(d.id)===String(id)); }
function dealLineCost(deal){ return dealCost(deal); }
function dealCanFulfil(deal,qty=1){
  // Stock shortage must not block an order. Only missing/disabled products
  // prevent a deal from being selected; inventory may go negative on sale.
  return !!deal && (deal.items||[]).length>0 && (deal.items||[]).every(line=>{
    const item=getMenuItem(line.menuItemId);
    return !!item && item.available!==false;
  });
}
function applyDealInventory(orderItem, order, direction){
  const deal=getDeal(orderItem.dealId);
  const lines=orderItem.dealSnapshot || (deal?.items||[]).map(line=>{
    const item=getMenuItem(line.menuItemId);
    return {name:item?.name||"Deal product",qty:line.qty,recipe:item?.recipe||[]};
  });
  lines.forEach(line=>{
    (line.recipe||[]).forEach(recipeLine=>{
      const ing=getIngredient(recipeLine.ingredientId);
      if(!ing) return;
      const amount=convert(recipeLine.qty*(Number(line.qty)||0)*(Number(orderItem.qty)||0),recipeLine.unit,ing.unit)*direction;
      ing.currentStock+=amount;
      logMovement(ing.id,direction<0?"Sale/Recipe Deduction":"Order Cancellation Restock",amount,order.orderNumber,`${deal?.name||orderItem.name}: ${line.name||"Product"} x${(Number(line.qty)||0)*(Number(orderItem.qty)||0)}`);
    });
  });
}
function renderDeals(){
  state.deals ||= [];
  const deals=state.deals;
  const totalCost=deals.reduce((n,d)=>n+dealCost(d),0);
  const totalProfit=deals.reduce((n,d)=>n+(Number(d.price)||0)-dealCost(d),0);
  return `
    <div class="grid g3" style="margin-bottom:16px;">
      <div class="stat-card"><div class="label">Saved Deals</div><div class="value">${deals.length}</div><div class="sub">Your configured combo offers</div></div>
      <div class="stat-card"><div class="label">Combined Deal Cost</div><div class="value small">${fmtMoney(totalCost)}</div><div class="sub">Cost of one of each saved deal</div></div>
      <div class="stat-card ok"><div class="label">Combined Profit</div><div class="value small">${fmtMoney(totalProfit)}</div><div class="sub">Selling price less product costs, one of each deal</div></div>
    </div>
    <div class="panel">
      <div class="panel-head">
        <div><h3>Deals & Combo Builder</h3><div class="foot-note">Combine existing menu products, set a deal price and see the calculated cost and profit.</div></div>
        <button class="btn primary" id="addDealBtn">+ Create Deal</button>
      </div>
      ${!deals.length?`<div class="empty"><div class="big">No deals created yet</div>Create your first deal using products already saved in Menu / Products.</div>`:`
      <div class="grid g2" style="padding:16px;">
        ${deals.map(d=>{
          const cost=dealCost(d), price=Number(d.price)||0, profit=price-cost, margin=price>0?profit/price*100:0;
          return `<div class="card">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start;">
              <div><div style="font-size:17px;font-weight:850;">${esc(d.name)}</div><div class="foot-note">${(d.items||[]).length} product line${(d.items||[]).length===1?'':'s'}</div></div>
              <span class="badge ${profit<0?'out':'ok2'}">${profit<0?'Loss':'Profitable'}</span>
            </div>
            <div class="foot-note" style="margin:10px 0;">${esc(dealItemSummary(d))}</div>
            <div class="grid g3" style="gap:8px;">
              <div><div class="faint">Deal Price</div><div class="mono">${fmtMoney(price)}</div></div>
              <div><div class="faint">Total Cost</div><div class="mono">${fmtMoney(cost)}</div></div>
              <div><div class="faint">Profit</div><div class="mono" style="color:${profit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(profit)}</div></div>
            </div>
            <div class="foot-note" style="margin-top:8px;">Profit margin: ${fmtNum(margin,2)}%</div>
            <div class="btn-row" style="margin-top:12px;">
              <button class="btn sm ghost" data-edit-deal="${esc(d.id)}">Edit Deal</button>
              <button class="btn sm danger" data-delete-deal="${esc(d.id)}">Delete</button>
            </div>
          </div>`;
        }).join("")}
      </div>`}
    </div>
    <div class="foot-note">Deal cost uses the base products' saved costs. If beverage choices are enabled, the selected drink's cost is added to that order's actual COGS and its recipe is deducted from inventory.</div>`;
}
function dealDraftRowHTML(line,idx){
  const options=state.menu.map(m=>`<option value="${esc(m.id)}" ${String(line.menuItemId)===String(m.id)?'selected':''} data-detail="Cost ${esc(fmtMoney(menuItemFoodCost(m)))}">${esc(m.name)}</option>`).join("");
  return `<div class="card" data-deal-row="${idx}" style="padding:11px;margin-bottom:9px;">
    <div class="field-row" style="align-items:flex-end;">
      <div class="field" style="flex:3;"><label>Menu Product</label><select class="deal-product"><option value="">Select a menu item</option>${options}</select></div>
      <div class="field" style="max-width:110px;"><label>Quantity</label><input class="deal-qty" type="number" min="1" step="1" value="${Math.max(1,Number(line.qty)||1)}"></div>
      <div style="padding-bottom:12px;"><button type="button" class="btn sm danger" data-remove-deal-row="${idx}">Remove</button></div>
    </div>
  </div>`;
}
function openDealModal(existing){
  if(!state.menu.length){toast("Add menu products before creating a deal.");return;}
  const isNew=!existing;
  const draft=existing?JSON.parse(JSON.stringify(existing)):{id:uid("deal"),name:"",price:0,items:[{menuItemId:state.menu[0].id,qty:1}]};
  draft.items ||= [];
  openModal({
    title:isNew?"Create Deal":"Edit Deal",
    wide:true,
    body:`<div class="field"><label>Deal Name</label><input id="dealName" value="${esc(draft.name||"")}" placeholder="e.g. Family Deal, Burger Combo"></div>
      <div style="display:flex;justify-content:space-between;align-items:center;margin:12px 0 8px;"><b>Deal Products</b><span class="foot-note">Choose existing menu items and quantities</span></div>
      <div id="dealRows"></div>
      <button type="button" class="btn ghost" id="addDealRowBtn">+ Add Menu Item</button>
      <div class="card" style="margin-top:14px;padding:13px;">
        <b>Customer's Beverage Choice (Optional)</b>
        <div class="foot-note" style="margin:5px 0 10px;">Select the drinks customers may choose when this deal is ordered. The cashier will select one drink at the POS.</div>
        <div class="grid g3" id="dealBeverageOptions" style="gap:8px;">
          ${state.menu.map(m=>`<label class="check" style="padding:5px 0;"><input type="checkbox" class="deal-beverage-option" value="${esc(m.id)}" ${(draft.beverageOptions||[]).some(id=>String(id)===String(m.id))?'checked':''}> ${esc(m.name)}</label>`).join('')}
        </div>
        ${!state.menu.length?'<div class="faint">Add beverage products in Menu / Products first.</div>':''}
      </div>
      <div class="grid g2" style="margin-top:16px;">
        <div class="field"><label>Deal Selling Price (${esc(state.settings.currencySymbol||"Rs.")})</label><input id="dealPrice" type="number" min="0" step="0.01" value="${Number(draft.price)||0}" placeholder="Enter deal price"></div>
        <div class="card" style="padding:12px;"><div class="faint">Automatically Calculated Total Cost</div><div id="dealCostPreview" class="mono" style="font-size:19px;font-weight:850;margin:4px 0;">${fmtMoney(0)}</div><div class="faint">Base deal cost. Customer-selected beverage cost is added when the order is placed.</div></div>
      </div>
      <div class="card" style="margin-top:8px;padding:13px;">
        <div class="grid g2">
          <div><div class="faint">Deal Profit</div><div id="dealProfitPreview" class="mono" style="font-size:20px;font-weight:850;">${fmtMoney(0)}</div></div>
          <div><div class="faint">Profit Margin</div><div id="dealMarginPreview" class="mono" style="font-size:20px;font-weight:850;">0.00%</div></div>
        </div>
      </div>`,
    foot:`<button class="btn ghost" id="dealCancelBtn">Cancel</button><button class="btn primary" id="dealSaveBtn">Save Deal</button>`,
    onMount:wrap=>{
      const rows=wrap.querySelector("#dealRows");
      function syncRows(){
        draft.items=[...rows.querySelectorAll("[data-deal-row]")].map(row=>({
          menuItemId:row.querySelector(".deal-product").value,
          qty:Math.max(1,Number(row.querySelector(".deal-qty").value)||1)
        })).filter(x=>x.menuItemId);
      }
      function updatePreview(){
        syncRows();
        const cost=draft.items.reduce((sum,line)=>sum+menuItemFoodCost(getMenuItem(line.menuItemId))*line.qty,0);
        const price=Math.max(0,Number(wrap.querySelector("#dealPrice").value)||0);
        const profit=price-cost;
        wrap.querySelector("#dealCostPreview").textContent=fmtMoney(cost);
        wrap.querySelector("#dealProfitPreview").textContent=fmtMoney(profit);
        wrap.querySelector("#dealProfitPreview").style.color=profit<0?"var(--bad)":"var(--ok)";
        wrap.querySelector("#dealMarginPreview").textContent=(price>0?profit/price*100:0).toFixed(2)+"%";
      }
      function bindRows(){
        rows.querySelectorAll(".deal-product,.deal-qty").forEach(el=>{el.onchange=updatePreview;el.oninput=updatePreview;});
        rows.querySelectorAll("[data-remove-deal-row]").forEach(btn=>btn.onclick=()=>{
          syncRows();draft.items.splice(Number(btn.dataset.removeDealRow),1);rebuild();
        });
      }
      function rebuild(){
        rows.innerHTML=draft.items.map(dealDraftRowHTML).join("");
        bindRows();updatePreview();
      }
      wrap.querySelector("#addDealRowBtn").onclick=()=>{
        syncRows();
        draft.items.push({menuItemId:state.menu[0]?.id||"",qty:1});
        rebuild();
      };
      wrap.querySelector("#dealPrice").oninput=updatePreview;
      wrap.querySelector("#dealCancelBtn").onclick=closeModal;
      wrap.querySelector("#dealSaveBtn").onclick=()=>{
        const name=wrap.querySelector("#dealName").value.trim();
        const price=Number(wrap.querySelector("#dealPrice").value);
        syncRows();
        draft.beverageOptions=[...wrap.querySelectorAll('.deal-beverage-option:checked')].map(el=>el.value);
        if(!name){toast("Enter a deal name.");return;}
        if(!Number.isFinite(price)||price<0){toast("Enter a valid deal selling price.");return;}
        if(!draft.items.length){toast("Add at least one menu product to the deal.");return;}
        if(draft.items.some(x=>!getMenuItem(x.menuItemId))){toast("Choose a valid menu product for every row.");return;}
        draft.name=name;draft.price=price;
        mutate(()=>{
          state.deals ||= [];
          const idx=state.deals.findIndex(d=>d.id===draft.id);
          if(idx>=0)state.deals[idx]=JSON.parse(JSON.stringify(draft));
          else state.deals.push(JSON.parse(JSON.stringify(draft)));
        });
        closeModal();toast(isNew?"Deal created successfully":"Deal updated successfully");
      };
      rebuild();
    }
  });
}
function bindDealsEvents(app){
  const add=app.querySelector("#addDealBtn");
  if(add)add.onclick=()=>openDealModal(null);
  app.querySelectorAll("[data-edit-deal]").forEach(btn=>btn.onclick=()=>{
    const deal=state.deals.find(d=>String(d.id)===String(btn.dataset.editDeal));
    if(deal)openDealModal(deal);
  });
  app.querySelectorAll("[data-delete-deal]").forEach(btn=>btn.onclick=()=>{
    const id=btn.dataset.deleteDeal, deal=state.deals.find(d=>String(d.id)===String(id));
    if(!deal||!confirm(`Delete deal "${deal.name}"?`))return;
    mutate(()=>{state.deals=state.deals.filter(d=>String(d.id)!==String(id));});
    toast("Deal deleted");
  });
}

function modifierGroupRowHTML(g,idx){
  const options=Array.isArray(g.options)?g.options:[];
  return `<div class="card modifier-group-row" data-modifier-group-idx="${idx}" style="margin-top:10px;border:1px solid var(--border);">
    <div class="field-row" style="align-items:flex-end;">
      <div class="field"><label>Section Name</label><input class="mgName" value="${esc(g.name||'') }" placeholder="e.g. Peri Peri or Extra Cheese"></div>
      <div class="field"><label>Type</label><select class="mgType"><option value="spices" ${(g.type||'spices')==='spices'?'selected':''}>Spices / Seasoning</option><option value="addons" ${g.type==='addons'?'selected':''}>Add-ons (extra items)</option></select></div>
      <div class="field"><label>Selection</label><select class="mgMulti"><option value="single" ${!g.multi?'selected':''}>Choose one</option><option value="multi" ${g.multi?'selected':''}>Choose multiple</option></select></div>
      <label class="check" style="padding-bottom:9px;"><input type="checkbox" class="mgRequired" ${g.required?'checked':''}> Required</label>
      <button type="button" class="btn sm danger" data-remove-modifier-group="${idx}">✕</button>
    </div>
    <div class="field"><label>Choices / Options</label><div class="foot-note">For add-ons, enter extra selling prices. For spices, options can usually be free.</div>
      <div class="modifier-options" data-modifier-options="${idx}">
        ${options.map((o,oi)=>`<div class="field-row modifier-option-row" data-modifier-option-idx="${oi}" style="margin:5px 0;align-items:center;">
          <input class="moName" value="${esc(typeof o==='string'?o:(o.name||''))}" placeholder="e.g. Extra cheese slice" style="flex:2;min-width:180px;">
          <input class="moPrice" type="number" min="0" step="0.01" value="${typeof o==='string'?'0':Number(o.price||0)}" placeholder="Selling price Rs." title="Extra selling price" style="max-width:150px;">
          <input class="moCost" type="number" min="0" step="0.01" value="${typeof o==='string'?'0':Number(o.cost||0)}" placeholder="Product cost Rs." title="Product cost" style="max-width:140px;">
          <input class="moPandaPrice" type="number" min="0" step="0.01" value="${typeof o==='string'?'0':Number(o.pandaPrice||0)}" placeholder="Panda rate Rs." title="Foodpanda selling rate" style="max-width:140px;">
          <button type="button" class="btn sm danger" data-remove-modifier-option="${oi}">✕</button>
        </div>`).join('')}
      </div>
      <button type="button" class="small-btn-add" data-add-modifier-option="${idx}">+ Add Option</button>
    </div>
    <div class="foot-note">${g.type==='addons'?'Add-on choices can have extra prices.':(g.required?'Customer must choose a spice/seasoning.':'Spices/seasoning are optional.')}</div>
  </div>`;
}
function modifierFormHTML(item){
  const enabled=item.customizationEnabled===true;
  const groups=Array.isArray(state.settings?.globalModifierGroups)?state.settings.globalModifierGroups:[];
  const usable=groups.filter(g=>Array.isArray(g.options)&&g.options.length);
  return `<div class="panel" style="margin-top:14px;padding:14px;background:var(--panel-2);">
    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;flex-wrap:wrap;">
      <div><b>Order Customization</b><div class="foot-note">Enable this product to use the shared customization choices below. Configure Seasoning, Dips, Sauces, etc. once and every enabled product uses the same list.</div></div>
      <label class="checkbox-row" style="white-space:nowrap;"><input type="checkbox" id="mfCustomizationEnabled" ${enabled?'checked':''}> <b>Enable</b></label>
    </div>
    <div class="field-row" style="margin-top:12px;">
      <label class="checkbox-row"><input type="checkbox" id="mfEnableSpices" ${(item.enableSpices!==false)?'checked':''}> <b>Enable Spices / Seasoning</b></label>
      <label class="checkbox-row"><input type="checkbox" id="mfEnableAddons" ${item.enableAddons===true?'checked':''}> <b>Enable Add-ons</b></label>
    </div>
    <div class="foot-note">Choose independently for this product. For example, enable Spices only and leave Add-ons off.</div>
    <div style="margin-top:12px;padding:12px;border:1px solid var(--border);border-radius:9px;background:#19191e;">
      <div style="display:flex;justify-content:space-between;align-items:center;gap:10px;flex-wrap:wrap;">
        <div><div style="font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:.6px;color:var(--text-dim);">Global customization choices</div><div class="foot-note">Changes here are shared with all products that have customization enabled.</div></div>
        <div style="display:flex;gap:8px;flex-wrap:wrap;"><button type="button" class="btn primary sm" id="addProductModifierGroupBtn">+ Add Section</button></div>
      </div>
      <div id="productGlobalModifierGroups" style="margin-top:8px;">
        ${groups.length?groups.map((g,i)=>modifierGroupRowHTML(g,i)).join(''):'<div class="empty" style="padding:12px 0;">No customization sections yet. Add one such as Seasoning or Dip.</div>'}
      </div>
    </div>
  </div>`;
}

function menuFormHTML(item){
  const recipe = item.recipe||[];
  const categories = [...new Set([...(state.menuCategories||[]), ...(state.menu||[]).map(m=>m.category), item.category||''].map(c=>String(c||'').trim()).filter(Boolean))];
  const selectedCategory = String(item.category||categories[0]||'Uncategorized');
  if(!categories.includes(selectedCategory)) categories.unshift(selectedCategory);
  return `
  <div class="field-row">
    <div class="field"><label>Item Name</label><input type="text" id="mfName" value="${esc(item.name||'')}"></div>
    <div class="field"><label>Category</label><select id="mfCategory">${categories.map(c=>`<option value="${esc(c)}" ${c===selectedCategory?'selected':''}>${esc(c)}</option>`).join('')}</select></div>
  </div>
  <div class="field"><label>Description</label><input type="text" id="mfDesc" value="${esc(item.description||'')}"></div>
  <div class="field-row">
    <div class="field"><label>Direct / Normal Selling Price (Rs.)</label><input type="number" id="mfPrice" value="${item.price??0}" min="0" step="0.01"></div>
    <div class="field"><label>Foodpanda Price (Rs.)</label><input type="number" id="mfFoodpandaPrice" value="${item.foodpandaPrice??item.price??0}" min="0" step="0.01"><div class="foot-note">Used automatically when Order Channel = Foodpanda.</div></div>
  </div>
  <div class="field"><label>Cost of Product (Rs.) — Enter Your Calculated Cost</label><input type="number" id="mfCostPrice" value="${item.costPrice!==undefined && item.costPrice!==null && item.costPrice!=='' ? item.costPrice : menuItemRecipeCost(item)}" min="0" step="0.01"><div class="foot-note">This cost is used for profit and owner-order cost. Recipe ingredients still control stock deduction.</div></div>
  <div class="card" style="margin:0 0 12px;padding:12px;background:#19191e;">
    <div style="font-weight:800;margin-bottom:7px">Automatic Profit Preview</div>
    <div id="mfProfitPreview" class="foot-note">Profit updates when prices or product cost change.</div>
  </div>
  <div class="field"><label>Availability</label><select id="mfAvail"><option value="1" ${item.available!==false?'selected':''}>Available</option><option value="0" ${item.available===false?'selected':''}>Unavailable</option></select></div>
  <div class="field"><label>Preparation Notes</label><input type="text" id="mfPrep" value="${esc(item.prepNotes||'')}"></div>
  ${modifierFormHTML(item)}

  <label style="margin-top:6px;">Recipe (ingredients consumed per 1 item sold)</label>
  <div id="recipeRows">
    ${recipe.map((r,idx)=>recipeRowHTML(r,idx)).join("")}
  </div>
  <button type="button" class="small-btn-add" id="addRecipeLineBtn">+ Add Ingredient Line</button>
  <div class="foot-note" id="mfCostPreview"></div>
  `;
}
function recipeRowHTML(r,idx){
  const ing=getIngredient(r.ingredientId);
  const unit=ing?ing.unit:(r.unit||'g');
  return `<div class="recipe-row" data-recipe-idx="${idx}">
    <div class="recipe-ingredient-picker"><input type="search" class="rIngSearch" placeholder="Search ingredient..." autocomplete="off" spellcheck="false" value="${esc(ing?ing.name:'')}" aria-label="Search recipe ingredient"><input type="hidden" class="rIng" value="${esc(r.ingredientId||'')}"><div class="recipe-ingredient-results" hidden></div></div>
    <input type="number" class="rQty" value="${r.qty||0}" min="0" step="0.01" placeholder="Qty">
    <input class="rUnit" value="${esc(unit)}" readonly title="Unit comes from Inventory. Change it in Inventory to update recipe entry." style="max-width:82px;">
    <button type="button" class="btn sm danger" data-remove-recipe-line="${idx}">✕</button>
  </div>`;
}
function bindRecipeIngredientPicker(row,onChoose){
  const search=row.querySelector('.rIngSearch'), hidden=row.querySelector('.rIng'), results=row.querySelector('.recipe-ingredient-results');
  if(!search||!hidden||!results||search.dataset.bound) return;
  search.dataset.bound='1';
  let highlighted=0;
  const filtered=()=>{const q=search.value.trim().toLowerCase();return state.ingredients.filter(i=>!q||`${i.name} ${i.sku||''} ${i.category||''}`.toLowerCase().includes(q)).slice(0,50);};
  const choose=ing=>{if(!ing)return;hidden.value=ing.id;search.value=ing.name;const unit=row.querySelector('.rUnit');if(unit)unit.value=ing.unit;results.hidden=true;if(onChoose)onChoose(ing);};
  const render=()=>{
    const matches=filtered();
    if(!matches.length){results.innerHTML='<div class="purchase-ingredient-results is-empty">No matching ingredients found</div>';results.hidden=false;highlighted=-1;return;}
    if(highlighted<0)highlighted=0;if(highlighted>=matches.length)highlighted=matches.length-1;
    results.innerHTML=matches.map((i,idx)=>`<button type="button" class="purchase-ingredient-result ${idx===highlighted?'is-highlighted':''}" data-recipe-pick="${esc(i.id)}" role="option" aria-selected="${idx===highlighted?'true':'false'}"><span class="pir-name">${esc(i.name)}</span><span class="pir-unit">${esc(i.unit)}</span></button>`).join('');
    results.hidden=false;
    results.querySelectorAll('[data-recipe-pick]').forEach(btn=>{btn.addEventListener('mousedown',e=>e.preventDefault());btn.onclick=()=>choose(getIngredient(btn.dataset.recipePick));});
  };
  search.addEventListener('focus',()=>{highlighted=0;render();});
  search.addEventListener('input',()=>{hidden.value='';highlighted=0;render();});
  search.addEventListener('keydown',e=>{
    const matches=filtered();
    if(e.key==='ArrowDown'){e.preventDefault();if(results.hidden)render();highlighted=Math.min(matches.length-1,highlighted<0?0:highlighted+1);render();}
    else if(e.key==='ArrowUp'){e.preventDefault();if(results.hidden)render();highlighted=Math.max(0,highlighted<0?matches.length-1:highlighted-1);render();}
    else if(e.key==='Enter'){e.preventDefault();if(matches.length)choose(matches[Math.max(0,Math.min(matches.length-1,highlighted<0?0:highlighted))]);}
    else if(e.key==='Escape')results.hidden=true;
  });
  document.addEventListener('click',e=>{if(!row.contains(e.target))results.hidden=true;});
}

/* ==================================================================
   RECIPES / FOOD COST VIEW
================================================================== */

function renderMenu(){
  const categories = [...new Set([...(state.menuCategories||[]),"DEALS"])];
  const activeCat = view.menuCatFilter || "All";
  const q = String(view.menuSearch||"").trim().toLowerCase();
  const filtered = state.menu.filter(m=>{
    const catOk = activeCat==="All" || (activeCat!=="DEALS" && m.category===activeCat);
    const text = [m.name,m.category,m.description,m.prepNotes].join(" ").toLowerCase();
    return catOk && (!q || text.includes(q));
  });
  const visibleDeals=(activeCat==="All"||activeCat==="DEALS"?(state.deals||[]):[]).filter(d=>!q||[d.name,dealItemSummary(d),"DEALS"].join(" ").toLowerCase().includes(q));
  return `
  <div class="panel" style="margin-bottom:14px;">
    <div class="panel-head">
      <div><h3>Menu & Products</h3><div class="foot-note">Search products and manage the categories used by the POS.</div></div>
      <button class="btn primary" id="addMenuItemBtn">+ Add Menu Item</button>
    </div>
    <div class="menu-tools">
      <div class="menu-search-wrap"><span class="menu-search-icon">⌕</span><input id="menuSearch" type="search" value="${esc(view.menuSearch||"")}" placeholder="Search product, category or description…"></div>
      <div class="cat-filter menu-category-filter">
        ${["All",...categories].map(c=>`<button class="cat-chip ${c===activeCat?'active':''}" data-menu-cat="${esc(c)}">${esc(c)}</button>`).join("")}
      </div>
    </div>
    <div class="category-manager">
      <div class="category-manager-title"><b>Product Categories</b><span class="faint">${categories.length} categor${categories.length===1?'y':'ies'}</span></div>
      <div class="category-manager-list">
        ${categories.map(c=>`<div class="category-manager-item"><span>${esc(c)}</span>${c==="DEALS"?`<span class="badge accepted">Auto category</span>`:`<span class="category-manager-actions"><button class="btn sm ghost" data-edit-menu-cat="${esc(c)}">Edit</button><button class="btn sm danger" data-delete-menu-cat="${esc(c)}">Delete</button></span>`}</div>`).join("")}
        <button class="btn sm primary" id="addMenuCategoryBtn">+ Add Category</button>
      </div>
    </div>
  </div>
  <div class="menu-result-head"><span>${filtered.length+visibleDeals.length} item${filtered.length+visibleDeals.length===1?'':'s'}</span>${q?`<span class="faint">matching “${esc(view.menuSearch)}”</span>`:''}</div>
  <div class="grid g3">
    ${filtered.map(m=>{
      const cost = menuItemFoodCost(m);
      const directProfit = channelProfit(m,'Direct').profit;
      const pandaStats = channelProfit(m,'Foodpanda');
      const margin = m.price? (directProfit/m.price*100):0;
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
          <div><div class="faint" style="font-size:10.5px;">Direct Price</div><div class="mono">${fmtMoney(m.price)}</div></div>
          <div><div class="faint" style="font-size:10.5px;">Product Cost</div><div class="mono">${fmtMoney(cost)}</div></div>
          <div><div class="faint" style="font-size:10.5px;">Direct Profit</div><div class="mono" style="color:${directProfit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(directProfit)}</div></div>
          <div><div class="faint" style="font-size:10.5px;">Panda Price</div><div class="mono">${fmtMoney(pandaStats.price)}</div></div>
          <div><div class="faint" style="font-size:10.5px;">Panda Commission</div><div class="mono">${fmtMoney(pandaStats.commission)}</div></div>
          <div><div class="faint" style="font-size:10.5px;">Panda Profit</div><div class="mono" style="color:${pandaStats.profit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(pandaStats.profit)}</div></div>
        </div>
        <div class="btn-row" style="margin-top:12px;">
          <button class="btn sm ghost" data-edit-menu="${m.id}">Edit</button>
          <button class="btn sm ${m.available?'danger':'ghost'}" data-toggle-avail="${m.id}">${m.available?'Mark Unavailable':'Mark Available'}</button>
          <button class="btn sm danger" data-delete-menu="${m.id}">Delete</button>
        </div>
      </div>`;
    }).join("")}
    ${visibleDeals.map(d=>`<div class="card" style="border-color:rgba(255,106,42,.35);">
      <div style="display:flex;justify-content:space-between;align-items:flex-start;gap:8px;"><div><div style="font-family:var(--serif);font-size:16px;">${esc(d.name)}</div><div class="faint" style="font-size:11.5px;">DEALS · ${esc(dealItemSummary(d))}</div></div><span class="badge accepted">Deal</span></div>
      <div class="grid g3" style="gap:8px;margin-top:12px;"><div><div class="faint">Deal Price</div><div class="mono">${fmtMoney(d.price)}</div></div><div><div class="faint">Product Cost</div><div class="mono">${fmtMoney(dealCost(d))}</div></div><div><div class="faint">Profit</div><div class="mono">${fmtMoney(Number(d.price||0)-dealCost(d))}</div></div></div>
      <div class="btn-row" style="margin-top:12px;"><button class="btn sm ghost" data-edit-deal="${esc(d.id)}">Edit Deal</button></div>
    </div>`).join("")}
    ${!filtered.length&&!visibleDeals.length?`<div class="empty" style="grid-column:1/-1;">No products or deals match the current search/category.</div>`:''}
  </div>`;
}

/* ---- Deals Management ---- */
function dealCost(deal){
  return (deal?.items||[]).reduce((sum,line)=>{
    const item=getMenuItem(line.menuItemId);
    return sum+(item?menuItemFoodCost(item):0)*(Math.max(0,Number(line.qty)||0));
  },0);
}
function dealItemSummary(deal){
  return (deal?.items||[]).map(line=>{
    const item=getMenuItem(line.menuItemId);
    return item ? `${item.name} × ${Number(line.qty)||0}` : `Deleted menu item × ${Number(line.qty)||0}`;
  }).join(" · ") + ((deal?.beverageOptions||[]).length ? ` · Beverage choice: ${(deal.beverageOptions||[]).map(id=>getMenuItem(id)?.name).filter(Boolean).join(" / ")}` : "");
}
function getDeal(id){ return (state.deals||[]).find(d=>String(d.id)===String(id)); }
function dealLineCost(deal){ return dealCost(deal); }
function dealCanFulfil(deal,qty=1){
  // Stock shortage must not block an order. Only missing/disabled products
  // prevent a deal from being selected; inventory may go negative on sale.
  return !!deal && (deal.items||[]).length>0 && (deal.items||[]).every(line=>{
    const item=getMenuItem(line.menuItemId);
    return !!item && item.available!==false;
  });
}
function applyDealInventory(orderItem, order, direction){
  const deal=getDeal(orderItem.dealId);
  const lines=orderItem.dealSnapshot || (deal?.items||[]).map(line=>{
    const item=getMenuItem(line.menuItemId);
    return {name:item?.name||"Deal product",qty:line.qty,recipe:item?.recipe||[]};
  });
  lines.forEach(line=>{
    (line.recipe||[]).forEach(recipeLine=>{
      const ing=getIngredient(recipeLine.ingredientId);
      if(!ing) return;
      const amount=convert(recipeLine.qty*(Number(line.qty)||0)*(Number(orderItem.qty)||0),recipeLine.unit,ing.unit)*direction;
      ing.currentStock+=amount;
      logMovement(ing.id,direction<0?"Sale/Recipe Deduction":"Order Cancellation Restock",amount,order.orderNumber,`${deal?.name||orderItem.name}: ${line.name||"Product"} x${(Number(line.qty)||0)*(Number(orderItem.qty)||0)}`);
    });
  });
}
function renderDeals(){
  state.deals ||= [];
  const deals=state.deals;
  const totalCost=deals.reduce((n,d)=>n+dealCost(d),0);
  const totalProfit=deals.reduce((n,d)=>n+(Number(d.price)||0)-dealCost(d),0);
  return `
    <div class="grid g3" style="margin-bottom:16px;">
      <div class="stat-card"><div class="label">Saved Deals</div><div class="value">${deals.length}</div><div class="sub">Your configured combo offers</div></div>
      <div class="stat-card"><div class="label">Combined Deal Cost</div><div class="value small">${fmtMoney(totalCost)}</div><div class="sub">Cost of one of each saved deal</div></div>
      <div class="stat-card ok"><div class="label">Combined Profit</div><div class="value small">${fmtMoney(totalProfit)}</div><div class="sub">Selling price less product costs, one of each deal</div></div>
    </div>
    <div class="panel">
      <div class="panel-head">
        <div><h3>Deals & Combo Builder</h3><div class="foot-note">Combine existing menu products, set a deal price and see the calculated cost and profit.</div></div>
        <button class="btn primary" id="addDealBtn">+ Create Deal</button>
      </div>
      ${!deals.length?`<div class="empty"><div class="big">No deals created yet</div>Create your first deal using products already saved in Menu / Products.</div>`:`
      <div class="grid g2" style="padding:16px;">
        ${deals.map(d=>{
          const cost=dealCost(d), price=Number(d.price)||0, profit=price-cost, margin=price>0?profit/price*100:0;
          return `<div class="card">
            <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start;">
              <div><div style="font-size:17px;font-weight:850;">${esc(d.name)}</div><div class="foot-note">${(d.items||[]).length} product line${(d.items||[]).length===1?'':'s'}</div></div>
              <span class="badge ${profit<0?'out':'ok2'}">${profit<0?'Loss':'Profitable'}</span>
            </div>
            <div class="foot-note" style="margin:10px 0;">${esc(dealItemSummary(d))}</div>
            <div class="grid g3" style="gap:8px;">
              <div><div class="faint">Deal Price</div><div class="mono">${fmtMoney(price)}</div></div>
              <div><div class="faint">Total Cost</div><div class="mono">${fmtMoney(cost)}</div></div>
              <div><div class="faint">Profit</div><div class="mono" style="color:${profit<0?'var(--bad)':'var(--ok)'}">${fmtMoney(profit)}</div></div>
            </div>
            <div class="foot-note" style="margin-top:8px;">Profit margin: ${fmtNum(margin,2)}%</div>
            <div class="btn-row" style="margin-top:12px;">
              <button class="btn sm ghost" data-edit-deal="${esc(d.id)}">Edit Deal</button>
              <button class="btn sm danger" data-delete-deal="${esc(d.id)}">Delete</button>
            </div>
          </div>`;
        }).join("")}
      </div>`}
    </div>
    <div class="foot-note">Deal cost uses each menu product's saved manual cost, or its recipe ingredient cost when no manual cost is set. Changing a menu product's cost automatically updates its deals.</div>`;
}
function dealDraftRowHTML(line,idx){
  const options=state.menu.map(m=>`<option value="${esc(m.id)}" ${String(line.menuItemId)===String(m.id)?'selected':''} data-detail="Cost ${esc(fmtMoney(menuItemFoodCost(m)))}">${esc(m.name)}</option>`).join("");
  return `<div class="card" data-deal-row="${idx}" style="padding:11px;margin-bottom:9px;">
    <div class="field-row" style="align-items:flex-end;">
      <div class="field" style="flex:3;"><label>Menu Product</label><select class="deal-product"><option value="">Select a menu item</option>${options}</select></div>
      <div class="field" style="max-width:110px;"><label>Quantity</label><input class="deal-qty" type="number" min="1" step="1" value="${Math.max(1,Number(line.qty)||1)}"></div>
      <div style="padding-bottom:12px;"><button type="button" class="btn sm danger" data-remove-deal-row="${idx}">Remove</button></div>
    </div>
  </div>`;
}
function openDealModal(existing){
  if(!state.menu.length){toast("Add menu products before creating a deal.");return;}
  const isNew=!existing;
  const draft=existing?JSON.parse(JSON.stringify(existing)):{id:uid("deal"),name:"",price:0,items:[{menuItemId:state.menu[0].id,qty:1}]};
  draft.items ||= [];
  openModal({
    title:isNew?"Create Deal":"Edit Deal",
    wide:true,
    body:`<div class="field"><label>Deal Name</label><input id="dealName" value="${esc(draft.name||"")}" placeholder="e.g. Family Deal, Burger Combo"></div>
      <div style="display:flex;justify-content:space-between;align-items:center;margin:12px 0 8px;"><b>Deal Products</b><span class="foot-note">Choose existing menu items and quantities</span></div>
      <div id="dealRows"></div>
      <button type="button" class="btn ghost" id="addDealRowBtn">+ Add Menu Item</button>
      <div class="grid g2" style="margin-top:16px;">
        <div class="field"><label>Deal Selling Price (${esc(state.settings.currencySymbol||"Rs.")})</label><input id="dealPrice" type="number" min="0" step="0.01" value="${Number(draft.price)||0}" placeholder="Enter deal price"></div>
        <div class="card" style="padding:12px;"><div class="faint">Automatically Calculated Total Cost</div><div id="dealCostPreview" class="mono" style="font-size:19px;font-weight:850;margin:4px 0;">${fmtMoney(0)}</div><div class="faint">Based on selected menu products and quantities</div></div>
      </div>
      <div class="card" style="margin-top:8px;padding:13px;">
        <div class="grid g2">
          <div><div class="faint">Deal Profit</div><div id="dealProfitPreview" class="mono" style="font-size:20px;font-weight:850;">${fmtMoney(0)}</div></div>
          <div><div class="faint">Profit Margin</div><div id="dealMarginPreview" class="mono" style="font-size:20px;font-weight:850;">0.00%</div></div>
        </div>
      </div>`,
    foot:`<button class="btn ghost" id="dealCancelBtn">Cancel</button><button class="btn primary" id="dealSaveBtn">Save Deal</button>`,
    onMount:wrap=>{
      const rows=wrap.querySelector("#dealRows");
      function syncRows(){
        draft.items=[...rows.querySelectorAll("[data-deal-row]")].map(row=>({
          menuItemId:row.querySelector(".deal-product").value,
          qty:Math.max(1,Number(row.querySelector(".deal-qty").value)||1)
        })).filter(x=>x.menuItemId);
      }
      function updatePreview(){
        syncRows();
        const cost=draft.items.reduce((sum,line)=>sum+menuItemFoodCost(getMenuItem(line.menuItemId))*line.qty,0);
        const price=Math.max(0,Number(wrap.querySelector("#dealPrice").value)||0);
        const profit=price-cost;
        wrap.querySelector("#dealCostPreview").textContent=fmtMoney(cost);
        wrap.querySelector("#dealProfitPreview").textContent=fmtMoney(profit);
        wrap.querySelector("#dealProfitPreview").style.color=profit<0?"var(--bad)":"var(--ok)";
        wrap.querySelector("#dealMarginPreview").textContent=(price>0?profit/price*100:0).toFixed(2)+"%";
      }
      function bindRows(){
        rows.querySelectorAll(".deal-product,.deal-qty").forEach(el=>{el.onchange=updatePreview;el.oninput=updatePreview;});
        rows.querySelectorAll(".deal-product").forEach(sel=>makeSelectSearchable(sel,{placeholder:'Search menu item…'}));
        rows.querySelectorAll("[data-remove-deal-row]").forEach(btn=>btn.onclick=()=>{
          syncRows();draft.items.splice(Number(btn.dataset.removeDealRow),1);rebuild();
        });
      }
      function rebuild(){
        rows.innerHTML=draft.items.map(dealDraftRowHTML).join("");
        bindRows();updatePreview();
      }
      wrap.querySelector("#addDealRowBtn").onclick=()=>{
        syncRows();
        draft.items.push({menuItemId:state.menu[0]?.id||"",qty:1});
        rebuild();
      };
      wrap.querySelector("#dealPrice").oninput=updatePreview;
      wrap.querySelector("#dealCancelBtn").onclick=closeModal;
      wrap.querySelector("#dealSaveBtn").onclick=()=>{
        const name=wrap.querySelector("#dealName").value.trim();
        const price=Number(wrap.querySelector("#dealPrice").value);
        syncRows();
        if(!name){toast("Enter a deal name.");return;}
        if(!Number.isFinite(price)||price<0){toast("Enter a valid deal selling price.");return;}
        if(!draft.items.length){toast("Add at least one menu product to the deal.");return;}
        if(draft.items.some(x=>!getMenuItem(x.menuItemId))){toast("Choose a valid menu product for every row.");return;}
        draft.name=name;draft.price=price;
        mutate(()=>{
          state.deals ||= [];
          const idx=state.deals.findIndex(d=>d.id===draft.id);
          if(idx>=0)state.deals[idx]=JSON.parse(JSON.stringify(draft));
          else state.deals.push(JSON.parse(JSON.stringify(draft)));
        });
        closeModal();toast(isNew?"Deal created successfully":"Deal updated successfully");
      };
      rebuild();
    }
  });
}
function bindDealsEvents(app){
  const add=app.querySelector("#addDealBtn");
  if(add)add.onclick=()=>openDealModal(null);
  app.querySelectorAll("[data-edit-deal]").forEach(btn=>btn.onclick=()=>{
    const deal=state.deals.find(d=>String(d.id)===String(btn.dataset.editDeal));
    if(deal)openDealModal(deal);
  });
  app.querySelectorAll("[data-delete-deal]").forEach(btn=>btn.onclick=()=>{
    const id=btn.dataset.deleteDeal, deal=state.deals.find(d=>String(d.id)===String(id));
    if(!deal||!confirm(`Delete deal "${deal.name}"?`))return;
    mutate(()=>{state.deals=state.deals.filter(d=>String(d.id)!==String(id));});
    toast("Deal deleted");
  });
}

function modifierGroupRowHTML(g,idx){
  const options=Array.isArray(g.options)?g.options:[];
  return `<div class="card modifier-group-row" data-modifier-group-idx="${idx}" style="margin-top:10px;border:1px solid var(--border);">
    <div class="field-row" style="align-items:flex-end;">
      <div class="field"><label>Section Name</label><input class="mgName" value="${esc(g.name||'') }" placeholder="e.g. Peri Peri or Extra Cheese"></div>
      <div class="field"><label>Type</label><select class="mgType"><option value="spices" ${(g.type||'spices')==='spices'?'selected':''}>Spices / Seasoning</option><option value="addons" ${g.type==='addons'?'selected':''}>Add-ons (extra items)</option></select></div>
      <div class="field"><label>Selection</label><select class="mgMulti"><option value="single" ${!g.multi?'selected':''}>Choose one</option><option value="multi" ${g.multi?'selected':''}>Choose multiple</option></select></div>
      <label class="check" style="padding-bottom:9px;"><input type="checkbox" class="mgRequired" ${g.required?'checked':''}> Required</label>
      <button type="button" class="btn sm danger" data-remove-modifier-group="${idx}">✕</button>
    </div>
    <div class="field"><label>Choices / Options</label><div class="foot-note">For add-ons, enter extra selling prices. For spices, options can usually be free.</div>
      <div class="modifier-options" data-modifier-options="${idx}">
        ${options.map((o,oi)=>`<div class="field-row modifier-option-row" data-modifier-option-idx="${oi}" style="margin:5px 0;align-items:center;">
          <input class="moName" value="${esc(typeof o==='string'?o:(o.name||''))}" placeholder="e.g. Extra cheese slice" style="flex:2;min-width:180px;">
          <input class="moPrice" type="number" min="0" step="0.01" value="${typeof o==='string'?'0':Number(o.price||0)}" placeholder="Selling price Rs." title="Extra selling price" style="max-width:150px;">
          <input class="moCost" type="number" min="0" step="0.01" value="${typeof o==='string'?'0':Number(o.cost||0)}" placeholder="Product cost Rs." title="Product cost" style="max-width:140px;">
          <input class="moPandaPrice" type="number" min="0" step="0.01" value="${typeof o==='string'?'0':Number(o.pandaPrice||0)}" placeholder="Panda rate Rs." title="Foodpanda selling rate" style="max-width:140px;">
          <button type="button" class="btn sm danger" data-remove-modifier-option="${oi}">✕</button>
        </div>`).join('')}
      </div>
      <button type="button" class="small-btn-add" data-add-modifier-option="${idx}">+ Add Option</button>
    </div>
    <div class="foot-note">${g.type==='addons'?'Add-on choices can have extra prices.':(g.required?'Customer must choose a spice/seasoning.':'Spices/seasoning are optional.')}</div>
  </div>`;
}
function menuFormHTML(item){
  const recipe = item.recipe||[];
  const categories = [...new Set([...(state.menuCategories||[]), ...(state.menu||[]).map(m=>m.category), item.category||''].map(c=>String(c||'').trim()).filter(Boolean))];
  const selectedCategory = String(item.category||categories[0]||'Uncategorized');
  if(!categories.includes(selectedCategory)) categories.unshift(selectedCategory);
  return `
  <div class="field-row">
    <div class="field"><label>Item Name</label><input type="text" id="mfName" value="${esc(item.name||'')}"></div>
    <div class="field"><label>Category</label><select id="mfCategory">${categories.map(c=>`<option value="${esc(c)}" ${c===selectedCategory?'selected':''}>${esc(c)}</option>`).join('')}</select></div>
  </div>
  <div class="field"><label>Description</label><input type="text" id="mfDesc" value="${esc(item.description||'')}"></div>
  <div class="field-row">
    <div class="field"><label>Direct / Normal Selling Price (Rs.)</label><input type="number" id="mfPrice" value="${item.price??0}" min="0" step="0.01"></div>
    <div class="field"><label>Foodpanda Price (Rs.)</label><input type="number" id="mfFoodpandaPrice" value="${item.foodpandaPrice??item.price??0}" min="0" step="0.01"><div class="foot-note">Used automatically when Order Channel = Foodpanda.</div></div>
  </div>
  <div class="field"><label>Cost of Product (Rs.) — Enter Your Calculated Cost</label><input type="number" id="mfCostPrice" value="${item.costPrice!==undefined && item.costPrice!==null && item.costPrice!=='' ? item.costPrice : menuItemRecipeCost(item)}" min="0" step="0.01"><div class="foot-note">This cost is used for profit and owner-order cost. Recipe ingredients still control stock deduction.</div></div>
  <div class="card" style="margin:0 0 12px;padding:12px;background:#19191e;">
    <div style="font-weight:800;margin-bottom:7px">Automatic Profit Preview</div>
    <div id="mfProfitPreview" class="foot-note">Profit updates when prices or product cost change.</div>
  </div>
  <div class="field"><label>Availability</label><select id="mfAvail"><option value="1" ${item.available!==false?'selected':''}>Available</option><option value="0" ${item.available===false?'selected':''}>Unavailable</option></select></div>
  <div class="field"><label>Preparation Notes</label><input type="text" id="mfPrep" value="${esc(item.prepNotes||'')}"></div>
  ${modifierFormHTML(item)}

  <label style="margin-top:6px;">Recipe (ingredients consumed per 1 item sold)</label>
  <div id="recipeRows">
    ${recipe.map((r,idx)=>recipeRowHTML(r,idx)).join("")}
  </div>
  <button type="button" class="small-btn-add" id="addRecipeLineBtn">+ Add Ingredient Line</button>
  <div class="foot-note" id="mfCostPreview"></div>
  `;
}
function recipeRowHTML(r,idx){
  const ing=getIngredient(r.ingredientId);
  const unit=ing?ing.unit:(r.unit||'g');
  return `<div class="recipe-row" data-recipe-idx="${idx}">
    <div class="recipe-ingredient-picker"><input type="search" class="rIngSearch" placeholder="Search ingredient..." autocomplete="off" spellcheck="false" value="${esc(ing?ing.name:'')}" aria-label="Search recipe ingredient"><input type="hidden" class="rIng" value="${esc(r.ingredientId||'')}"><div class="recipe-ingredient-results" hidden></div></div>
    <input type="number" class="rQty" value="${r.qty||0}" min="0" step="0.01" placeholder="Qty">
    <input class="rUnit" value="${esc(unit)}" readonly title="Unit comes from Inventory. Change it in Inventory to update recipe entry." style="max-width:82px;">
    <button type="button" class="btn sm danger" data-remove-recipe-line="${idx}">✕</button>
  </div>`;
}
function bindRecipeIngredientPicker(row,onChoose){
  const search=row.querySelector('.rIngSearch'), hidden=row.querySelector('.rIng'), results=row.querySelector('.recipe-ingredient-results');
  if(!search||!hidden||!results||search.dataset.bound) return;
  search.dataset.bound='1';
  let highlighted=0;
  const filtered=()=>{const q=search.value.trim().toLowerCase();return state.ingredients.filter(i=>!q||`${i.name} ${i.sku||''} ${i.category||''}`.toLowerCase().includes(q)).slice(0,50);};
  const choose=ing=>{if(!ing)return;hidden.value=ing.id;search.value=ing.name;const unit=row.querySelector('.rUnit');if(unit)unit.value=ing.unit;results.hidden=true;if(onChoose)onChoose(ing);};
  const render=()=>{
    const matches=filtered();
    if(!matches.length){results.innerHTML='<div class="purchase-ingredient-results is-empty">No matching ingredients found</div>';results.hidden=false;highlighted=-1;return;}
    if(highlighted<0)highlighted=0;if(highlighted>=matches.length)highlighted=matches.length-1;
    results.innerHTML=matches.map((i,idx)=>`<button type="button" class="purchase-ingredient-result ${idx===highlighted?'is-highlighted':''}" data-recipe-pick="${esc(i.id)}" role="option" aria-selected="${idx===highlighted?'true':'false'}"><span class="pir-name">${esc(i.name)}</span><span class="pir-unit">${esc(i.unit)}</span></button>`).join('');
    results.hidden=false;
    results.querySelectorAll('[data-recipe-pick]').forEach(btn=>{btn.addEventListener('mousedown',e=>e.preventDefault());btn.onclick=()=>choose(getIngredient(btn.dataset.recipePick));});
  };
  search.addEventListener('focus',()=>{highlighted=0;render();});
  search.addEventListener('input',()=>{hidden.value='';highlighted=0;render();});
  search.addEventListener('keydown',e=>{
    const matches=filtered();
    if(e.key==='ArrowDown'){e.preventDefault();if(results.hidden)render();highlighted=Math.min(matches.length-1,highlighted<0?0:highlighted+1);render();}
    else if(e.key==='ArrowUp'){e.preventDefault();if(results.hidden)render();highlighted=Math.max(0,highlighted<0?matches.length-1:highlighted-1);render();}
    else if(e.key==='Enter'){e.preventDefault();if(matches.length)choose(matches[Math.max(0,Math.min(matches.length-1,highlighted<0?0:highlighted))]);}
    else if(e.key==='Escape')results.hidden=true;
  });
  document.addEventListener('click',e=>{if(!row.contains(e.target))results.hidden=true;});
}


function renderRecipes(){
  return `
  <div class="panel">
    <div class="panel-head"><h3>Food Cost Breakdown</h3><div class="btn-row">${listSearchHTML('recipes','Search menu item or ingredient…')}<span class="faint" style="font-size:11.5px;">Costs recalculate automatically from current ingredient prices</span><button class="btn primary" id="addRecipeBtn">+ Add Recipe</button></div></div>
    <div class="tbl-wrap" data-list-scope="recipes"><table>
      <thead><tr><th>Menu Item</th><th>Recipe</th><th class="num">Price</th><th class="num">Food Cost</th><th class="num">Food Cost %</th><th class="num">Gross Profit</th><th class="num">Margin</th><th></th></tr></thead>
      <tbody>
      ${state.menu.map(m=>{
        const cost = menuItemFoodCost(m);
        const pct = m.price? cost/m.price*100 : 0;
        const profit = m.price-cost;
        const margin = m.price? profit/m.price*100 : 0;
        const costText = fmtMoney(cost);
        return `<tr data-list-item>
          <td><b>${esc(m.name)}</b></td>
          <td class="dim" style="font-size:11.5px;">${(m.recipe||[]).map(r=>{const ing=getIngredient(r.ingredientId);return `${r.qty}${r.unit} ${ing?esc(ing.name):'?'}`;}).join(", ")}</td>
          <td class="num">${fmtMoney(m.price)}</td>
          <td class="num">${costText}</td>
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
   PRODUCTION / BATCHES
================================================================== */
function inventoryUnitCost(ing){
  if(!ing) return null;

  // Production costing is based on the ingredient's cost PER INVENTORY UNIT.
  // Example: inventory unit = g, average cost = Rs 0.35/g.
  const avg=Number(ing.avgCost);
  if(Number.isFinite(avg) && avg>0) return avg;

  // If inventory has no cost yet, recover a per-inventory-unit cost from
  // purchases. This is only a fallback; an ingredient with no real price
  // remains uncosted and contributes Rs 0 to production.
  let purchaseQty=0, purchaseValue=0;
  (state.purchases||[]).filter(p=>String(p.ingredientId)===String(ing.id)).forEach(p=>{
    const qty=Number(p.qty)||0;
    const price=Number(p.pricePerUnit ?? p.unitPrice ?? p.total ?? 0);
    if(qty<=0 || price<=0) return;
    if(UNIT_FAMILY[p.unit]!==UNIT_FAMILY[ing.unit]) return;
    const factor=UNIT_TO_BASE[p.unit]/UNIT_TO_BASE[ing.unit];
    if(!Number.isFinite(factor) || factor<=0) return;
    const inventoryQty=qty*factor;
    const pricePerInventoryUnit=price/factor;
    purchaseQty+=inventoryQty;
    purchaseValue+=inventoryQty*pricePerInventoryUnit;
  });
  return purchaseQty>0 ? purchaseValue/purchaseQty : null;
}

function productionRecipeCostDetails(recipe){
  const details=[];
  let total=0, missingCost=false, unitError=false;
  (recipe.recipe||[]).forEach(line=>{
    const ing=getIngredient(line.ingredientId);
    const qty=Number(line.qty)||0;
    if(!ing || qty<=0) return;

    if(UNIT_FAMILY[line.unit]!==UNIT_FAMILY[ing.unit]){
      unitError=true;
      details.push({ingredient:ing?ing.name:'Unknown ingredient',qty,unit:line.unit,inventoryUnit:ing?ing.unit:'',status:'unit'});
      return;
    }

    const qtyInInventoryUnit=convert(qty,line.unit,ing.unit);
    const unitCost=inventoryUnitCost(ing);
    if(unitCost===null){
      missingCost=true;
      details.push({ingredient:ing.name,qty,unit:line.unit,inventoryUnit:ing.unit,qtyInInventoryUnit,status:'missing'});
      return;
    }

    const cost=qtyInInventoryUnit*unitCost;
    total+=cost;
    details.push({ingredient:ing.name,qty,unit:line.unit,inventoryUnit:ing.unit,qtyInInventoryUnit,unitCost,cost,status:'ok'});
  });
  return {total,details,missingCost,unitError};
}

function productionRecipeCost(recipe){
  const d=productionRecipeCostDetails(recipe);
  return d.unitError ? NaN : d.total;
}
function productionOutputName(recipe){
  const out=getIngredient(recipe.outputIngredientId);
  return out ? out.name : "Unassigned output";
}
function renderProduction(){
  const recipes=state.productionRecipes||[];
  const logs=(state.productionLogs||[]).slice().sort((a,b)=>((b.date||'')+(b.time||'')).localeCompare((a.date||'')+(a.time||'')));
  const totalBatches=logs.reduce((s,l)=>s+Number(l.batches||1),0);
  return `
  <div class="grid g3" style="margin-bottom:16px;">
    <div class="stat-card accent"><div class="label">Production Recipes</div><div class="value small">${recipes.length}</div><div class="sub">ready to batch</div></div>
    <div class="stat-card"><div class="label">Batches Made</div><div class="value small">${fmtNum(totalBatches)}</div><div class="sub">all recorded production</div></div>
    <div class="stat-card"><div class="label">Finished Goods</div><div class="value small">${state.ingredients.filter(i=>i.currentStock>0).length}</div><div class="sub">inventory items currently in stock</div></div>
  </div>
  <div class="panel">
    <div class="panel-head"><div><h3>Batch Recipes</h3><div class="foot-note">Each recipe defines exactly what one batch consumes and what finished quantity it creates.</div></div><button class="btn primary" id="addProductionBtn">+ New Production Recipe</button></div>
    <div class="field" style="position:relative;max-width:520px;margin:0 0 14px;">
      <label for="productionRecipeSearch">Search Production by Name</label>
      <input type="search" id="productionRecipeSearch" placeholder="Type a production or finished item name..." autocomplete="off" spellcheck="false" aria-controls="productionRecipeSearchResults" aria-autocomplete="list">
      <div id="productionRecipeSearchResults" class="production-ingredient-results" role="listbox" hidden></div>
      <div class="foot-note">Use ↑ / ↓ to move through matches, press Enter to select, or click a result.</div>
    </div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Production Item</th><th>Batch Recipe</th><th class="num">Batch Yield</th><th class="num">Batch Cost</th><th>Inventory</th><th></th></tr></thead>
      <tbody id="productionRecipeTableBody">
      ${recipes.length?recipes.map(r=>{
        const out=getIngredient(r.outputIngredientId), costInfo=productionRecipeCostDetails(r);
        // A saved manual batch cost takes priority over the ingredient-based estimate.
        const hasManualCost=r.batchCost!=='' && r.batchCost!=null && Number.isFinite(Number(r.batchCost)) && Number(r.batchCost)>=0;
        const cost=hasManualCost?Number(r.batchCost):(costInfo.unitError?NaN:costInfo.total);
        const costText=hasManualCost?`${fmtMoney(cost)} <span class="faint" style="font-size:10px;">manual</span>`:(costInfo.unitError?'Unit error':(costInfo.missingCost?`${fmtMoney(cost)} <span class="faint" style="font-size:10px;">partial</span>`:fmtMoney(cost)));
        const unitCost=out && Number(r.outputQty)>0 && Number.isFinite(cost)
          ? cost/convert(Number(r.outputQty),r.outputUnit,out.unit)
          : NaN;
        return `<tr data-production-search-row="${esc(r.id)}" data-production-search-text="${esc(`${r.name||''} ${out?out.name:''}`.toLowerCase())}">
          <td><b>${esc(r.name)}</b><div class="faint" style="font-size:11px;">Output: ${out?esc(out.name):'Not set'}</div></td>
          <td class="dim" style="font-size:11.5px;">${(r.recipe||[]).map(x=>{const i=getIngredient(x.ingredientId);return `${fmtNum(x.qty,2)} ${esc(x.unit)} ${i?esc(i.name):'?'}`;}).join(', ')}</td>
          <td class="num">${fmtNum(r.outputQty,2)} ${esc(r.outputUnit)}</td>
          <td class="num">${costText}</td>
          <td>${out?`<span class="badge ${stockStatus(out)==='out'?'out':stockStatus(out)==='low'?'low':'ok2'}">${fmtNum(out.currentStock,2)} ${esc(out.unit)}</span>`:'—'}</td>
          <td><div class="btn-row"><button class="btn sm primary" data-make-production="${r.id}">Make Batch</button><button class="btn sm ghost" data-edit-production="${r.id}">Edit</button><button class="btn sm danger" data-delete-production="${r.id}">Delete</button></div></td>
        </tr>`;
      }).join(''):`<tr><td colspan="6" class="empty"><div class="big">No production recipes yet</div>Create your first batch recipe, such as Honey Mustard Sauce.</td></tr>`}
      </tbody></table></div>
  </div>
  <div class="panel" style="margin-top:16px;">
    <div class="panel-head"><h3>Production History</h3><span class="faint" style="font-size:11.5px;">Every batch shows its inventory consumption and output</span></div>
    <div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Production</th><th class="num">Batches</th><th class="num">Output</th><th class="num">Cost</th></tr></thead><tbody>
    ${logs.length?logs.map(l=>`<tr><td>${fmtDate(l.date)} <span class="faint">${esc(l.time||'')}</span></td><td><b>${esc(l.recipeName)}</b></td><td class="num">${fmtNum(l.batches)}</td><td class="num">${fmtNum(l.outputQty,2)} ${esc(l.outputUnit)}</td><td class="num">${fmtMoney(l.cost)}</td></tr>`).join(''):`<tr><td colspan="5" class="empty">No production recorded yet.</td></tr>`}
    </tbody></table></div>
  </div>`;
}
function productionFormHTML(draft){
  const output=getIngredient(draft.outputIngredientId);
  return `<div class="field"><label>Production Name</label><input type="text" id="pfName" value="${esc(draft.name||'')}" placeholder="e.g. Honey Mustard Sauce"></div>
  <div class="field-row">
    <div class="field"><label>Finished Inventory Item</label><div class="production-ingredient-picker" data-production-picker="output"><input type="search" id="pfOutputSearch" placeholder="Type to search finished item..." autocomplete="off" spellcheck="false" value="${esc(output?output.name:'')}"><input type="hidden" id="pfOutput" value="${esc(draft.outputIngredientId||'')}"><div class="production-ingredient-results" id="pfOutputResults" role="listbox" hidden></div></div><div class="foot-note">Type any part of the item name to see matching results.</div></div>
    <div class="field"><label>Yield Per Batch</label><div class="field-row" style="gap:6px;margin:0"><input type="number" id="pfYield" min="0" step="0.01" value="${draft.outputQty||0}"><input id="pfYieldUnit" value="${esc(output?.unit||draft.outputUnit||'g')}" readonly title="Yield unit is fixed to the Finished Inventory item's unit" style="max-width:90px;"></div></div>
  </div>
  <div class="field"><label>Manual Batch Cost (Rs.) — optional</label><input type="number" id="pfBatchCost" min="0" step="0.01" value="${draft.batchCost??''}" placeholder="Enter your calculated cost for 1 batch"><div class="foot-note">If entered, this amount overrides the ingredient-based calculation. Leave blank to calculate from ingredient costs.</div></div>
  <label style="margin-top:6px;">Ingredients consumed per 1 batch</label>
  <div id="productionRows">${(draft.recipe||[]).map((r,i)=>productionRowHTML(r,i)).join('')}</div>
  <button type="button" class="small-btn-add" id="addProductionLineBtn">+ Add Ingredient</button>
  <div class="foot-note">Type an ingredient name in each search box and select the matching result. When you click <b>Make Batch</b>, these ingredients are deducted from main inventory and the finished item is added to inventory automatically.</div>`;
}
function productionRowHTML(r,idx){
  const ing=getIngredient(r.ingredientId);
  const inventoryUnit=ing?ing.unit:(r.unit||'g');
  return `<div class="recipe-row" data-production-idx="${idx}"><div class="production-ingredient-picker" data-production-picker="ingredient"><input type="search" class="pIngSearch" placeholder="Search ingredient..." autocomplete="off" spellcheck="false" value="${esc(ing?ing.name:'')}"><input type="hidden" class="pIng" value="${esc(r.ingredientId||'')}"><div class="production-ingredient-results pIngResults" role="listbox" hidden></div></div><input type="number" class="pQty" value="${r.qty||0}" min="0" step="0.01" placeholder="Qty"><input class="pUnit" value="${esc(inventoryUnit)}" readonly title="Unit is fixed to the ingredient's Inventory unit" style="max-width:90px;"><button type="button" class="btn sm danger" data-remove-production-line="${idx}">✕</button></div>`;
}
function openProductionModal(recipe){
  const isNew=!recipe;
  const draft=JSON.parse(JSON.stringify(recipe||{id:'',name:'',outputIngredientId:state.ingredients[0]?.id||'',outputQty:0,outputUnit:state.ingredients[0]?.unit||'g',recipe:[]}));
  openModal({title:isNew?'New Production Recipe':'Edit Production Recipe',wide:true,body:productionFormHTML(draft),foot:`<button class="btn ghost" id="pCancel">Cancel</button><button class="btn primary" id="pSave">${isNew?'Save Recipe':'Save Changes'}</button>`,onMount:wrap=>{
    function sync(){draft.recipe=[];wrap.querySelectorAll('[data-production-idx]').forEach(row=>{const ingredientId=row.querySelector('.pIng').value,qty=Number(row.querySelector('.pQty').value)||0,ing=getIngredient(ingredientId),unit=ing?ing.unit:'';if(ingredientId&&qty>0&&unit)draft.recipe.push({ingredientId,qty,unit});});}
    function bindSearchPicker(picker,search,hidden,results,onChoose){
      if(!picker||!search||!hidden||!results)return;
      const items=state.ingredients.map(i=>({id:String(i.id),name:String(i.name||''),unit:String(i.unit||'')}));
      let selectedId=String(hidden.value||''),highlighted=0;
      const filtered=()=>{const q=search.value.trim().toLowerCase();return items.filter(i=>!q||i.name.toLowerCase().includes(q)||i.unit.toLowerCase().includes(q));};
      const render=()=>{const list=filtered();if(!list.length){results.innerHTML='<div class="purchase-ingredient-results is-empty">No matching items found</div>';results.hidden=false;highlighted=-1;return;}if(highlighted<0)highlighted=0;if(highlighted>=list.length)highlighted=list.length-1;results.innerHTML=list.map((item,idx)=>`<button type="button" class="purchase-ingredient-result ${item.id===selectedId?'is-selected':''} ${idx===highlighted?'is-highlighted':''}" data-prod-pick="${esc(item.id)}" role="option" aria-selected="${item.id===selectedId?'true':'false'}"><span class="pir-name">${esc(item.name)}</span><span class="pir-unit">${esc(item.unit)}</span></button>`).join('');results.hidden=false;results.querySelectorAll('[data-prod-pick]').forEach(btn=>{btn.addEventListener('mousedown',e=>e.preventDefault());btn.addEventListener('click',()=>{const item=items.find(x=>x.id===String(btn.dataset.prodPick));if(!item)return;selectedId=item.id;hidden.value=item.id;search.value=item.name;results.hidden=true;onChoose(item);});});};
      search.addEventListener('input',()=>{const current=items.find(i=>i.id===hidden.value);if(!current||search.value.trim().toLowerCase()!==current.name.trim().toLowerCase())hidden.value='';selectedId=hidden.value;highlighted=0;render();});
      search.addEventListener('focus',render);
      search.addEventListener('keydown',e=>{const list=filtered();if(e.key==='ArrowDown'){e.preventDefault();highlighted=Math.min(list.length-1,highlighted<0?0:highlighted+1);render();}else if(e.key==='ArrowUp'){e.preventDefault();highlighted=Math.max(0,highlighted<0?list.length-1:highlighted-1);render();}else if(e.key==='Enter'){e.preventDefault();if(list.length){const item=list[Math.max(0,Math.min(list.length-1,highlighted<0?0:highlighted))];selectedId=item.id;hidden.value=item.id;search.value=item.name;results.hidden=true;onChoose(item);}}else if(e.key==='Escape'){results.hidden=true;}});
      document.addEventListener('click',e=>{if(!picker.contains(e.target))results.hidden=true;});
    }
    function bindRows(){
      const outPicker=wrap.querySelector('[data-production-picker="output"]');
      if(outPicker&&!outPicker.dataset.bound){outPicker.dataset.bound='1';bindSearchPicker(outPicker,outPicker.querySelector('#pfOutputSearch'),outPicker.querySelector('#pfOutput'),outPicker.querySelector('#pfOutputResults'),item=>{const u=wrap.querySelector('#pfYieldUnit');if(u)u.value=item.unit;});}
      wrap.querySelectorAll('[data-production-idx]').forEach(row=>{const picker=row.querySelector('[data-production-picker="ingredient"]');if(picker&&!picker.dataset.bound){picker.dataset.bound='1';bindSearchPicker(picker,picker.querySelector('.pIngSearch'),picker.querySelector('.pIng'),picker.querySelector('.pIngResults'),item=>{const unitEl=row.querySelector('.pUnit');if(unitEl)unitEl.value=item.unit;});}});
      wrap.querySelectorAll('[data-remove-production-line]').forEach(btn=>btn.onclick=()=>{sync();draft.recipe.splice(Number(btn.getAttribute('data-remove-production-line')),1);rebuild();});
    }
    function rebuild(){wrap.querySelector('#productionRows').innerHTML=draft.recipe.map((r,i)=>productionRowHTML(r,i)).join('');bindRows();}
    wrap.querySelector('#addProductionLineBtn').onclick=()=>{sync();if(!state.ingredients.length){toast('Add ingredients in Inventory first.');return;}const i=state.ingredients[0];draft.recipe.push({ingredientId:i.id,qty:0,unit:i.unit});rebuild();};
    bindRows();wrap.querySelector('#pCancel').onclick=closeModal;
    const outputSelect=wrap.querySelector('#pfOutput');
    if(outputSelect) outputSelect.onchange=()=>{const out=getIngredient(outputSelect.value),u=wrap.querySelector('#pfYieldUnit');if(out&&u)u.value=out.unit;};
    wrap.querySelector('#pSave').onclick=()=>{sync();const name=wrap.querySelector('#pfName').value.trim(),outputIngredientId=wrap.querySelector('#pfOutput').value,outputQty=Number(wrap.querySelector('#pfYield').value)||0,out=getIngredient(outputIngredientId),outputUnit=out?out.unit:'';if(!name){toast('Production name is required');return;}if(!outputIngredientId){toast('Select a finished inventory item');return;}if(outputQty<=0){toast('Yield must be greater than zero');return;}if(!draft.recipe.length){toast('Add at least one ingredient');return;}const batchCostRaw=wrap.querySelector('#pfBatchCost').value.trim(),batchCost=batchCostRaw===''?null:Number(batchCostRaw);if(batchCost!==null&&(!Number.isFinite(batchCost)||batchCost<0)){toast('Manual batch cost must be zero or greater.');return;}const payload={id:draft.id||uid('prod'),name,outputIngredientId,outputQty,outputUnit,batchCost,recipe:draft.recipe};mutate(()=>{if(isNew)state.productionRecipes.unshift(payload);else Object.assign(state.productionRecipes.find(x=>x.id===draft.id),payload);});closeModal();toast('Production recipe saved');};
  }});
}
function makeProductionBatch(id){
  const recipe=(state.productionRecipes||[]).find(r=>r.id===id);if(!recipe)return;
  const batches=Number(prompt(`How many batches of "${recipe.name}" do you want to make?`,`1`));if(!Number.isFinite(batches)||batches<=0)return;
  const requirements=(recipe.recipe||[]).map(line=>{const ing=getIngredient(line.ingredientId);return {line,ing,need:ing?convert(line.qty*batches,line.unit,ing.unit):0};});
  const missing=requirements.filter(x=>!x.ing||x.ing.currentStock+1e-9<x.need);
  if(missing.length){toast('Not enough inventory: '+missing.map(x=>x.ing?x.ing.name:'Unknown ingredient').join(', '));return;}
  const output=getIngredient(recipe.outputIngredientId);if(!output){toast('Finished inventory item no longer exists.');return;}
  const costInfo=productionRecipeCostDetails(recipe);
  const manualCost=recipe.batchCost;
  const hasManualCost=manualCost!=='' && manualCost!=null && Number.isFinite(Number(manualCost)) && Number(manualCost)>=0;
  if(costInfo.unitError && !hasManualCost){
    const bad=costInfo.details.filter(x=>x.status==='unit').map(x=>x.ingredient).join(', ');
    toast('Production recipe has incompatible units: '+bad);
    return;
  }
  const singleBatchCost=hasManualCost?Number(manualCost):costInfo.total;
  const cost=singleBatchCost*batches;
  if(UNIT_FAMILY[recipe.outputUnit]!==UNIT_FAMILY[output.unit]){toast('Production yield unit is incompatible with the finished inventory unit.');return;}
  const oldQty=Number(output.currentStock)||0,oldCost=inventoryUnitCost(output),addQty=convert(Number(recipe.outputQty||0)*batches,recipe.outputUnit,output.unit);
  if(addQty<=0){toast('Production yield is incompatible with the output inventory unit.');return;}
  const missingCostNames=hasManualCost?[]:costInfo.details.filter(x=>x.status==='missing').map(x=>x.ingredient);
  const costBreakdown=hasManualCost?`Manual batch cost entered: ${fmtMoney(singleBatchCost)} per batch`:costInfo.details.filter(x=>x.status==='ok').map(x=>`• ${x.ingredient}: ${fmtNum(x.qty,2)} ${x.unit} × ${fmtMoney(x.unitCost)}/${x.inventoryUnit} = ${fmtMoney(x.cost)}`).join('\n');
  const missingNote=missingCostNames.length?`\n\nNo cost recorded for: ${missingCostNames.join(', ')}\nThese ingredients are excluded from the batch cost until a purchase or inventory cost is entered.`:'';
  if(!confirm(`Make ${fmtNum(batches)} batch${batches===1?'':'es'} of ${recipe.name}?\n\n${costBreakdown||'No ingredient costs are currently recorded.'}\n\nBatch cost: ${fmtMoney(cost)}${missingNote}\n\nIngredients will be deducted from main inventory and ${fmtNum(addQty,2)} ${output.unit} will be added to ${output.name}.`))return;
  mutate(()=>{
    requirements.forEach(x=>{x.ing.currentStock-=x.need;logMovement(x.ing.id,'Production Consumption',-x.need,recipe.id,recipe.name+' × '+batches+' batch'+(batches===1?'':'es'));});
    output.currentStock=oldQty+addQty;
    const addedUnitCost=cost/addQty;
    output.avgCost=oldQty>0?(oldQty*oldCost+addQty*addedUnitCost)/(oldQty+addQty):addedUnitCost;
    logMovement(output.id,'Production Output',addQty,recipe.id,recipe.name+' × '+batches+' batch'+(batches===1?'':'es'));
    state.productionLogs.unshift({id:uid('plog'),date:todayISO(),time:nowTimeStr(),recipeId:recipe.id,recipeName:recipe.name,batches,outputIngredientId:output.id,outputQty:addQty,outputUnit:output.unit,cost});
  });
  toast(`${recipe.name}: ${fmtNum(addQty,2)} ${output.unit} produced`);
}

/* ==================================================================
   INVENTORY
================================================================== */
function renderInventory(){
  const search = String(view.invSearch||"").trim().toLowerCase();
  let list = state.ingredients.filter(i=>{
    if(!search) return true;
    return [i.name,i.sku,i.category,i.supplier].some(v=>String(v||"").toLowerCase().includes(search));
  });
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
      <div class="inventory-toolbar">
        <div class="inventory-toolbar-title"><h3>Inventory</h3></div>
        <div class="inventory-toolbar-controls">
          <div class="inv-search-wrap">
            <span class="inv-search-icon">⌕</span>
            <input type="text" id="invSearch" placeholder="Search ingredient..." value="${esc(view.invSearch||"")}" autocomplete="off" spellcheck="false">
          </div>
          <select id="invSortSelect">
            <option value="name" ${sortKey==='name'?'selected':''}>Sort: Name</option>
            <option value="low" ${sortKey==='low'?'selected':''}>Sort: Lowest stock first</option>
            <option value="value" ${sortKey==='value'?'selected':''}>Sort: Highest value</option>
            <option value="category" ${sortKey==='category'?'selected':''}>Sort: Category</option>
          </select>
          <div class="inventory-toolbar-actions">
            <button class="btn ghost" id="exportInvCsv">Export CSV</button>
            <button class="btn primary" id="addIngredientBtn">+ Add Ingredient</button>
          </div>
        </div>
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
          <td><div class="btn-row"><button class="btn sm ghost" data-edit-ing="${i.id}">Edit</button><button class="btn sm ghost" data-adjust-ing="${i.id}">Adjust</button><button class="btn sm danger" data-delete-ing="${i.id}">Delete</button></div></td>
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
  const search = String(view.purchaseSearch||"").trim().toLowerCase();
  const list = [...state.purchases]
    .filter(p=>{
      if(!search) return true;
      const ing=getIngredient(p.ingredientId);
      return [p.date,p.invoiceNumber,p.unit,p.paymentStatus,p.notes,ing?ing.name:"",supplierName(p.supplierId)]
        .some(v=>String(v||"").toLowerCase().includes(search));
    })
    .sort((a,b)=>b.date.localeCompare(a.date));
  const today = todayISO();
  const todayTotal = state.purchases.filter(p=>p.date===today).reduce((s,p)=>s+p.total,0)+state.expenses.filter(e=>e.date===today).reduce((s,e)=>s+Number(e.amount||0),0);
  const allPurchasePlusExpenses=state.purchases.reduce((s,p)=>s+Number(p.total||0),0)+state.expenses.reduce((s,e)=>s+Number(e.amount||0),0);
  const expenseRows=state.expenses.filter(e=>{if(!search)return true;return [e.date,e.category,e.description,e.supplier,e.receiptRef,e.notes].some(v=>String(v||'').toLowerCase().includes(search));}).map(e=>({isExpense:true,id:e.id,date:e.date,invoiceNumber:e.receiptRef||'Expense',supplierId:'',category:e.category,description:e.description,supplier:e.supplier||'',total:Number(e.amount)||0,paymentStatus:e.paymentMethod||'Expense'}));
  const combinedList=[...list,...expenseRows].sort((a,b)=>String(b.date||'').localeCompare(String(a.date||'')));
  return `
  <div class="grid g3" style="margin-bottom:16px;">
    <div class="stat-card accent"><div class="label">Today's Purchases + Expenses</div><div class="value small">${fmtMoney(todayTotal)}</div></div>
    <div class="stat-card"><div class="label">Purchase + Expense Entries</div><div class="value small">${state.purchases.length+state.expenses.length}</div></div>
    <div class="stat-card"><div class="label">All-Time Purchases + Expenses</div><div class="value small">${fmtMoney(allPurchasePlusExpenses)}</div></div>
  </div>
  <div class="panel">
    <div class="panel-head"><h3>Purchase Entries</h3>
      <div class="btn-row"><button class="btn ghost" id="exportPurchCsv">Export CSV</button><button class="btn primary" id="addPurchaseBtn">+ Record Purchase</button></div>
    </div>
    <div style="padding:0 16px 14px;">
      <input type="search" id="purchaseSearch" value="${esc(view.purchaseSearch||"")}" placeholder="Search purchases by item, supplier, invoice, date..." style="width:100%;box-sizing:border-box;">
      <div class="foot-note" style="margin-top:6px;">Showing ${combinedList.length} purchase and expense entries.</div>
    </div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Date</th><th>Invoice</th><th>Supplier</th><th>Item</th><th class="num">Qty</th><th class="num">Unit Price</th><th class="num">Total</th><th>Payment</th><th>Expiry</th><th>Action</th></tr></thead>
      <tbody>
      ${combinedList.length? combinedList.map(p=>{
        if(p.isExpense)return `<tr><td>${fmtDate(p.date)}</td><td class="mono">${esc(p.invoiceNumber||'Expense')}</td><td>${esc(p.supplier||'—')}</td><td><b>Expense</b><div class="foot-note">${esc(p.category||'')}</div>${esc(p.description||'')}</td><td class="num">—</td><td class="num">—</td><td class="num">${fmtMoney(p.total)}</td><td>${esc(p.paymentStatus||'')}</td><td>—</td><td><span class="badge">Expense</span></td></tr>`;
        const ing = getIngredient(p.ingredientId);
        return `<tr><td>${fmtDate(p.date)}</td><td class="mono">${esc(p.invoiceNumber||'—')}</td><td>${esc(supplierName(p.supplierId))}</td>
          <td>${ing?esc(ing.name):'—'}</td><td class="num">${fmtNum(p.qty,2)} ${p.unit}</td><td class="num">${fmtMoney(purchaseUnitPrice(p))}</td>
          <td class="num">${fmtMoney(p.total)}</td><td>${esc(p.paymentStatus||'')}<div class="foot-note">${fmtMoney(p.paidAmount!=null?p.paidAmount:(p.paymentStatus==='Paid'?p.total:0))} paid · ${esc(p.paymentAccount||'Account unassigned')}</div></td><td>${p.expiryDate?fmtDate(p.expiryDate):'—'}</td>
          <td><button class="btn sm ghost" data-edit-purchase="${esc(p.id)}" title="Edit purchase">Edit</button><button class="btn sm danger" data-delete-purchase="${esc(p.id)}" title="Delete purchase and reverse stock">Delete</button></td></tr>`;
      }).join("") : `<tr><td colspan="10" class="empty">No purchases or expenses recorded yet.</td></tr>`}
      </tbody></table></div>
  </div>`;
}
function supplierName(id){ const s=state.suppliers.find(s=>s.id===id); return s? s.name : "—"; }
// Purchases saved by the app store pricePerUnit; purchases seeded from the old
// MySQL tables store unitPrice instead.
function purchaseUnitPrice(p){ const v=Number(p?.pricePerUnit ?? p?.unitPrice ?? 0); return Number.isFinite(v)?v:0; }

function purchaseFormHTML(){
  return `
  <div class="field-row">
    <div class="field"><label>Purchase Date</label><input type="date" id="pfDate" value="${todayISO()}"></div>
    <div class="field"><label>Invoice # (optional)</label><input type="text" id="pfInvoice"></div>
  </div>
  <div class="field"><label>Supplier</label>
    <select id="pfSupplier"><option value="">— Select —</option>${state.suppliers.map(s=>`<option value="${esc(s.id)}" data-detail="${esc(s.phone||'')}" data-keywords="${esc(s.phone||'')} ${esc(s.contact||'')}">${esc(s.name)}</option>`).join("")}</select>
  </div>
  <div class="field"><label>Ingredient</label>
    <div class="purchase-ingredient-picker" id="pfIngredientPicker">
      <input type="search" id="pfIngredientSearch" placeholder="Search ingredient by name..." autocomplete="off" spellcheck="false">
      <input type="hidden" id="pfIngredient" value="">
      <div class="purchase-ingredient-results" id="pfIngredientResults" role="listbox" aria-label="Ingredient results"></div>
    </div>
    <div class="foot-note">Type any part of the ingredient name, then click a result or press Enter. Use ↑ / ↓ to move through results.</div>
  </div>
  <div class="field-row">
    <div class="field"><label>Quantity</label><input type="number" id="pfQty" min="0" value="0"></div>
    <div class="field"><label>Unit</label><select id="pfUnit">${UNITS.map(u=>`<option value="${u}">${u}</option>`).join("")}</select></div>
  </div>
  <div class="field-row">
    <div class="field"><label>Price per Unit</label><input type="number" id="pfPrice" min="0" step="0.01" value="0"></div>
    <div class="field"><label>Total Purchase Price</label><input type="number" id="pfTotal" min="0" step="0.01" value="0"></div>
  </div>
  <div class="field-row">
    <div class="field"><label>Expiry Date (optional)</label><input type="date" id="pfExpiry"></div>
    <div class="field"><label>Payment Status</label><select id="pfPayStatus"><option>Paid</option><option>Unpaid</option><option>Partial</option></select></div>
  </div>
  <div class="field-row">
    <div class="field"><label>Amount actually paid</label><input type="number" id="pfPaidAmount" min="0" step="0.01" value=""></div>
    <div class="field"><label>Paid from</label><select id="pfPaymentAccount"><option value="">Unassigned / not paid</option><option>Cash</option><option>Bank</option></select></div>
  </div>
  <div class="field"><label>Notes</label><input type="text" id="pfNotes"></div>
  <div class="foot-note">Inventory increases automatically. Only the amount actually paid from Cash or Bank reduces that account. Unpaid balances remain supplier payable.</div>
  `;
}

function bindPurchaseIngredientPicker(wrap, initialId=""){
  const search=wrap.querySelector('#pfIngredientSearch');
  const hidden=wrap.querySelector('#pfIngredient');
  const results=wrap.querySelector('#pfIngredientResults');
  const unit=wrap.querySelector('#pfUnit');
  if(!search||!hidden||!results) return;

  const items=state.ingredients.map(i=>({
    id:String(i.id), name:String(i.name||''), unit:String(i.unit||''),
    label:`${i.name} (stock unit: ${i.unit})`
  }));
  let selectedId=String(initialId||hidden.value||"");
  let highlightedIndex=0;

  function filtered(){
    const q=search.value.trim().toLowerCase();
    return items.filter(i=>!q||i.name.toLowerCase().includes(q)||i.label.toLowerCase().includes(q));
  }
  function renderResults(){
    const list=filtered();
    if(!list.length){
      results.classList.add('is-empty'); results.textContent='No ingredients found'; highlightedIndex=-1; return;
    }
    results.classList.remove('is-empty');
    if(highlightedIndex<0) highlightedIndex=0;
    if(highlightedIndex>=list.length) highlightedIndex=list.length-1;
    results.innerHTML=list.map((item,idx)=>`
      <button type="button" class="purchase-ingredient-result ${item.id===selectedId?'is-selected':''} ${idx===highlightedIndex?'is-highlighted':''}"
        data-purchase-ingredient-id="${esc(item.id)}" role="option" aria-selected="${item.id===selectedId?'true':'false'}">
        <span class="pir-name">${esc(item.name)}</span><span class="pir-unit">${esc(item.unit)}</span>
      </button>`).join('');
    results.querySelectorAll('[data-purchase-ingredient-id]').forEach(btn=>{
      const choose=()=>{
        const item=items.find(x=>x.id===String(btn.getAttribute('data-purchase-ingredient-id')));
        if(!item) return;
        selectedId=item.id; hidden.value=item.id; search.value=item.name;
        if(unit) unit.value=item.unit||unit.value;
        highlightedIndex=list.findIndex(x=>x.id===item.id);
        renderResults();
        search.focus();
        search.setSelectionRange(search.value.length,search.value.length);
      };
      btn.addEventListener('mousedown',e=>e.preventDefault());
      btn.addEventListener('click',choose);
    });
  }

  search.addEventListener('input',()=>{
    const current=items.find(i=>i.id===hidden.value);
    if(!current || search.value.trim().toLowerCase()!==current.name.trim().toLowerCase()) hidden.value='';
    selectedId=hidden.value||"";
    highlightedIndex=0;
    renderResults();
  });
  search.addEventListener('keydown',e=>{
    const list=filtered();
    if(e.key==='ArrowDown'){
      e.preventDefault(); if(list.length){highlightedIndex=Math.min(list.length-1,highlightedIndex<0?0:highlightedIndex+1);renderResults();} return;
    }
    if(e.key==='ArrowUp'){
      e.preventDefault(); if(list.length){highlightedIndex=Math.max(0,highlightedIndex<0?list.length-1:highlightedIndex-1);renderResults();} return;
    }
    if(e.key==='Enter'){
      e.preventDefault();
      if(list.length){
        const item=list[Math.max(0,Math.min(list.length-1,highlightedIndex<0?0:highlightedIndex))];
        selectedId=item.id; hidden.value=item.id; search.value=item.name;
        if(unit) unit.value=item.unit||unit.value;
        highlightedIndex=0; renderResults();
        search.focus(); search.setSelectionRange(search.value.length,search.value.length);
      }
    }
    if(e.key==='Escape') results.style.display='none';
  });
  search.addEventListener('focus',()=>{results.style.display='';renderResults();});

  hidden.value=selectedId;
  if(selectedId){
    const item=items.find(i=>i.id===selectedId);
    if(item){search.value=item.name;if(unit) unit.value=item.unit||unit.value;}
  }
  renderResults();
}
/* ==================================================================
   SUPPLIERS
================================================================== */
function renderSuppliers(){
  return `
  <div class="panel-head" style="background:transparent;border:none;padding:0 0 12px 0;"><div></div><div class="btn-row">${listSearchHTML('suppliers','Search supplier, contact, phone…')}<button class="btn primary" id="addSupplierBtn">+ Add Supplier</button></div></div>
  <div class="grid g3" data-list-scope="suppliers">
  ${state.suppliers.map(s=>{
    const purchases = state.purchases.filter(p=>p.supplierId===s.id);
    const total = purchases.reduce((sum,p)=>sum+p.total,0);
    return `<div class="card" data-list-item>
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
  // Calendar month to date, like "Today's Expenses" beside it (this page lists expenses by their date).
  const monthTotal = state.expenses.filter(e=>inRange(e.date,"month",{})).reduce((s,e)=>s+Number(e.amount),0);
  return `
  <div class="grid g3" style="margin-bottom:16px;">
    <div class="stat-card accent"><div class="label">Today's Expenses</div><div class="value small">${fmtMoney(todayTotal)}</div></div>
    <div class="stat-card"><div class="label">This Month</div><div class="value small">${fmtMoney(monthTotal)}</div></div>
    <div class="stat-card"><div class="label">Total Entries</div><div class="value small">${state.expenses.length}</div></div>
  </div>
  <div class="panel">
    <div class="panel-head"><h3>Expenses</h3><div class="btn-row">${listSearchHTML('expenses','Search description, category, vendor…')}<button class="btn ghost" id="exportExpCsv">Export CSV</button><button class="btn primary" id="addExpenseBtn">+ Add Expense</button></div></div>
    <div class="tbl-wrap" data-list-scope="expenses"><table>
      <thead><tr><th>Date</th><th>Category</th><th>Description</th><th class="num">Amount</th><th>Payment</th><th>Vendor</th><th>Recurring</th><th></th></tr></thead>
      <tbody>
      ${list.length? list.map(e=>`<tr data-list-item>
        <td>${fmtDate(e.date)}</td><td>${esc(e.category)}</td><td class="dim">${esc(e.description||'')}</td>
        <td class="num">${fmtMoney(e.amount)}</td><td>${esc(e.paymentMethod||'')}<div class="foot-note">${fmtMoney(e.paidAmount??e.amount)} paid · ${esc(e.paymentAccount||moneyAccountForMethod(e.paymentMethod)||'Account unassigned')}</div></td><td>${esc(e.supplier||'—')}</td><td>${e.recurring?'Yes':'—'}</td>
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
  <div class="field-row"><div class="field"><label>Paid from</label><select id="efPaymentAccount"><option>Cash</option><option>Bank</option></select></div><div class="field"><label>Amount actually paid</label><input type="number" id="efPaidAmount" min="0" step="0.01" value=""></div></div>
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
    <div class="stat-card"><div class="label">This Month</div><div class="value small">${fmtMoney(state.waste.filter(w=>inRange(w.date,'month',{})).reduce((s,w)=>s+Number(w.cost||0),0))}</div></div>
  </div>
  <div class="panel">
    <div class="panel-head"><h3>Waste Log</h3><div class="btn-row">${listSearchHTML('waste','Search ingredient, reason, notes…')}<button class="btn primary" id="addWasteBtn">+ Log Waste</button></div></div>
    <div class="tbl-wrap" data-list-scope="waste"><table>
      <thead><tr><th>Date</th><th>Ingredient</th><th class="num">Qty</th><th>Reason</th><th class="num">Cost</th><th>Notes</th></tr></thead>
      <tbody>
      ${list.length? list.map(w=>{const ing=getIngredient(w.ingredientId); return `<tr data-list-item><td>${fmtDate(w.date)}</td><td>${ing?esc(ing.name):'—'}</td><td class="num">${fmtNum(w.qty,2)} ${w.unit}</td><td>${esc(w.reason)}</td><td class="num">${fmtMoney(w.cost)}</td><td class="dim">${esc(w.notes||'')}</td></tr>`;}).join("") : `<tr><td colspan="6" class="empty">No waste logged yet — good.</td></tr>`}
      </tbody></table></div>
  </div>`;
}
function wasteFormHTML(){
  return `
  <div class="field-row">
    <div class="field"><label>Date</label><input type="date" id="wfDate" value="${todayISO()}"></div>
    <div class="field"><label>Ingredient</label><select id="wfIngredient">${state.ingredients.map(i=>`<option value="${esc(i.id)}" data-detail="${esc(fmtNum(i.currentStock,2)+' '+i.unit)} in stock">${esc(i.name)}</option>`).join("")}</select></div>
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
  const range=view.plRange||"today", custom=view.plCustom||{from:null,to:null};
  const orders=financialPeriodOrders(range,custom), extras=financialPeriodExtras(range,custom);
  const f=calculateProfitSummary(orders,extras);
  const grossMargin=f.netSales?f.grossProfit/f.netSales*100:0;
  const netMargin=f.netSales?f.netProfit/f.netSales*100:0;
  const label=range==="today"?"Business Day":range==="week"?"This Week":range==="month"?"This Month":range==="yesterday"?"Yesterday":"Custom Range";
  return `
  <div class="tabs">${[["today","Business Day"],["yesterday","Yesterday"],["week","This Week"],["month","This Month"],["custom","Custom Range"]].map(([k,l])=>`<button class="tab ${range===k?'active':''}" data-pl-range="${k}">${l}</button>`).join("")}</div>
  ${range==="custom"?`<div class="field-row" style="max-width:400px;margin-bottom:16px;"><div class="field"><label>From</label><input type="date" id="plFrom" value="${custom.from||currentBusinessDate()}"></div><div class="field"><label>To</label><input type="date" id="plTo" value="${custom.to||currentBusinessDate()}"></div></div>`:''}
  <div class="panel"><div class="panel-head"><div><h3>Profit &amp; Loss Statement</h3><div class="foot-note">${label} · orders grouped by business date</div></div><button class="btn ghost" id="printPL">Print Report</button></div><div class="panel-body">
  <table><tbody>
    <tr><td>Gross Item Sales</td><td class="num">${fmtMoney(f.grossSales)}</td></tr>
    <tr><td class="dim">− Discounts</td><td class="num dim">− ${fmtMoney(f.discounts)}</td></tr>
    <tr><td><b>Net Sales</b></td><td class="num"><b>${fmtMoney(f.netSales)}</b></td></tr>
    <tr><td class="dim">− Food Cost (COGS)</td><td class="num dim">− ${fmtMoney(f.cogs)}</td></tr>
    <tr><td><b>Gross Profit</b></td><td class="num"><b>${fmtMoney(f.grossProfit)}</b></td></tr>
    <tr><td class="dim">− Platform Commissions</td><td class="num dim">− ${fmtMoney(f.commission)}</td></tr>
    <tr><td class="dim">− Operating Expenses</td><td class="num dim">− ${fmtMoney(f.expenses)}</td></tr>
    <tr><td class="dim">− Waste Cost</td><td class="num dim">− ${fmtMoney(f.waste)}</td></tr>
    <tr><td class="dim">− Prepared Cancellation Loss</td><td class="num dim">− ${fmtMoney(f.cancellationLoss)}</td></tr>
    <tr style="border-top:1px solid var(--border);"><td style="font-family:var(--serif);font-size:16px;"><b>NET PROFIT</b></td><td class="num" style="font-family:var(--serif);font-size:16px;color:${f.netProfit<0?'var(--bad)':'var(--ok)'}"><b>${fmtMoney(f.netProfit)}</b></td></tr>
  </tbody></table>
  <div class="grid g2" style="margin-top:16px;"><div class="card"><div class="faint" style="font-size:11px;">Gross Margin</div><div class="mono" style="font-size:18px;">${fmtNum(grossMargin,1)}%</div></div><div class="card"><div class="faint" style="font-size:11px;">Net Margin</div><div class="mono" style="font-size:18px;">${fmtNum(netMargin,1)}%</div></div></div>
  </div></div>
  <div class="foot-note" style="margin-top:10px;">Inventory purchases are not deducted again here; they are stock purchases. Recorded operating expenses, logged waste, and prepared-order food losses are deducted.</div>`;
}

/* ==================================================================
   REPORTS / SALES ANALYTICS
================================================================== */
function renderReports(){
  const range=view.repRange||"month", custom=view.repCustom||{from:null,to:null};
  // Same calculation as the CSV export and the printed report.
  const f=salesReportData(), {orders,byDay,byItem,byCat,byChannel,byPay}=f;
  const days=Object.keys(byDay).sort(),maxDay=Math.max(1,...Object.values(byDay));
  const itemRows=Object.entries(byItem).sort((a,b)=>b[1].rev-a[1].rev);
  const periodLabel=range==="today"?"Business Day":range==="week"?"This Week":range==="month"?"This Month":range==="yesterday"?"Yesterday":"Custom Range";
  return `
  <div class="panel" style="margin-bottom:16px;"><div class="panel-head"><div><h3>Sales Report Period</h3><div class="foot-note">${periodLabel} · date filters follow the configured business-day boundary.</div></div><div class="btn-row">${[["today","Business Day"],["week","This Week"],["month","This Month"],["custom","Custom Range"]].map(([k,l])=>`<button class="tab ${range===k?'active':''}" data-rep-range="${k}">${l}</button>`).join("")}<button class="btn ghost" id="exportSalesSummaryCSVBtn">↓ Export CSV</button><button class="btn ghost" id="previewSalesReportBtn">👁 Preview Report</button><button class="btn primary" id="printSalesReportBtn">🖨 Print Summary</button></div></div>
  ${range==="custom"?`<div class="panel-body" style="padding-top:0;"><div class="field-row" style="max-width:440px;margin:0;"><div class="field"><label>From</label><input type="date" id="repFrom" value="${custom.from||currentBusinessDate()}"></div><div class="field"><label>To</label><input type="date" id="repTo" value="${custom.to||currentBusinessDate()}"></div></div></div>`:''}</div>
  <div class="grid g4" style="margin-bottom:16px;"><div class="stat-card accent"><div class="label">Net Sales</div><div class="value small">${fmtMoney(f.netSales)}</div></div><div class="stat-card"><div class="label">Orders</div><div class="value small">${orders.length}</div></div><div class="stat-card"><div class="label">Gross Profit</div><div class="value small">${fmtMoney(f.grossProfit)}</div></div><div class="stat-card ${f.netProfit<0?'bad':'ok'}"><div class="label">NET PROFIT</div><div class="value small">${fmtMoney(f.netProfit)}</div></div></div>
  <div class="panel" style="margin-bottom:16px;"><div class="panel-head"><h3>Sales by Business Day (Net Sales)</h3></div><div class="panel-body">${days.length?`<div style="display:flex;align-items:flex-end;gap:6px;height:140px;">${days.map(d=>`<div style="flex:1;display:flex;flex-direction:column;align-items:center;gap:4px;"><div style="width:100%;background:var(--ember);border-radius:3px 3px 0 0;height:${Math.max(3,byDay[d]/maxDay*110)}px;" title="${fmtMoney(byDay[d])}"></div><div class="faint" style="font-size:9.5px;writing-mode:vertical-rl;transform:rotate(180deg);height:34px;">${fmtDate(d).slice(0,6)}</div></div>`).join('')}</div>`:`<div class="empty">No sales in this period.</div>`}</div></div>
  <div class="panel" style="margin-bottom:16px;"><div class="panel-head"><h3>Profit Calculation</h3></div><div class="panel-body"><table><tbody><tr><td>Gross Item Sales</td><td class="num">${fmtMoney(f.grossSales)}</td></tr><tr><td>Discounts</td><td class="num">− ${fmtMoney(f.discounts)}</td></tr><tr><td><b>Net Sales</b></td><td class="num"><b>${fmtMoney(f.netSales)}</b></td></tr><tr><td>Food Cost (COGS)</td><td class="num">− ${fmtMoney(f.cogs)}</td></tr><tr><td><b>Gross Profit</b></td><td class="num"><b>${fmtMoney(f.grossProfit)}</b></td></tr><tr><td>Platform Commissions</td><td class="num">− ${fmtMoney(f.commission)}</td></tr><tr><td>Operating Expenses</td><td class="num">− ${fmtMoney(f.expenses)}</td></tr><tr><td>Waste Cost</td><td class="num">− ${fmtMoney(f.waste)}</td></tr><tr><td>Prepared Cancellation Loss</td><td class="num">− ${fmtMoney(f.cancellationLoss)}</td></tr><tr><td><b>NET PROFIT</b></td><td class="num"><b>${fmtMoney(f.netProfit)}</b></td></tr></tbody></table></div></div>
  <div class="grid g3"><div class="panel"><div class="panel-head"><h3>By Menu Item</h3></div><div class="tbl-wrap"><table><thead><tr><th>Item</th><th class="num">Qty</th><th class="num">Gross Revenue</th></tr></thead><tbody>${itemRows.length?itemRows.map(([n,d])=>`<tr><td>${esc(n)}</td><td class="num">${d.qty}</td><td class="num">${fmtMoney(d.rev)}</td></tr>`).join(''):`<tr><td colspan="3" class="empty">No data.</td></tr>`}</tbody></table></div></div><div class="panel"><div class="panel-head"><h3>By Category</h3></div><div class="tbl-wrap"><table>${Object.entries(byCat).length?Object.entries(byCat).sort((a,b)=>b[1]-a[1]).map(([c,v])=>`<tr><td>${esc(c)}</td><td class="num">${fmtMoney(v)}</td></tr>`).join(''):`<tr><td class="empty">No data.</td></tr>`}</table></div></div><div class="panel"><div class="panel-head"><h3>By Channel / Payment</h3></div><div class="panel-body" style="font-size:12.5px;"><div class="dim">Channel · Net Sales</div>${Object.entries(byChannel).map(([c,v])=>`<div class="tot-row"><span>${esc(c)}</span><span class="num">${fmtMoney(v)}</span></div>`).join('')||'<div class="empty">No data.</div>'}<div class="dim" style="margin:10px 0 4px;">Payment Method · Net Sales</div>${Object.entries(byPay).map(([c,v])=>`<div class="tot-row"><span>${esc(c)}</span><span class="num">${fmtMoney(v)}</span></div>`).join('')||'<div class="empty">No data.</div>'}</div></div></div>`;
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
      <div class="field"><label>POS Brand Logo <span class="faint">(top-left)</span></label><input type="file" id="stBrandLogo" accept="image/png,image/jpeg,image/webp" style="padding:6px;"><div style="margin-top:8px;display:flex;align-items:center;gap:10px;flex-wrap:wrap;">${s.brandLogo?`<div style="background:#0d0d10;border:1px solid var(--border);border-radius:8px;padding:8px;min-height:76px;display:flex;align-items:center;"><img src="${esc(s.brandLogo)}" style="max-width:190px;max-height:72px;object-fit:contain;"></div><button class="btn sm danger" type="button" id="removeBrandLogo">Remove</button>`:'<span class="faint">No POS logo uploaded</span>'}</div><div class="foot-note">Recommended: transparent PNG. You can upload up to 10 MB. The POS automatically optimizes the logo for reliable saving while keeping it sharp. The logo is displayed clearly at up to 190 × 72 px in the top-left.</div></div>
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

    <div class="panel"><div class="panel-head"><h3>Restaurant Business Hours</h3></div><div class="panel-body">
      <div class="field-row"><div class="field"><label>Business day starts</label><input type="time" id="stBusinessStart" value="${esc(s.businessDayStart||'17:00')}"></div>
      <div class="field"><label>Business day ends</label><input type="time" id="stBusinessEnd" value="${esc(s.businessDayEnd||'06:00')}"></div></div>
      <div class="foot-note">Example: 5:00 PM to 6:00 AM. Orders after midnight count with the previous evening's business day.</div>
    </div></div>
    <div class="panel"><div class="panel-head"><h3>Printing & Receipt</h3><button class="btn primary sm" id="previewReceiptSettingsBtn">👁 Preview Slip</button><button class="btn ghost sm" id="testPrintReceiptSettingsBtn">🖨 Test Print</button></div><div class="panel-body">
      <div class="field"><label>Thermal Printer Width</label><select id="stPrinterWidth">${['57.5mm','58mm','72mm','76mm','80mm','100mm','110mm','112mm'].map(w=>`<option value="${w}" ${s.printerWidth===w?'selected':''}>${w}</option>`).join('')}</select></div>
      <label class="checkbox-row" style="margin:10px 0 12px;"><input type="checkbox" id="stAutoPrintReceipt" ${s.autoPrintReceipt!==false?'checked':''}> <span><b>Automatically print customer slip + kitchen KOT after Punch Order</b><div class="foot-note" style="margin-top:3px;">After Punch Order, the customer slip and kitchen KOT print separately to the Windows default printer. For silent printing, launch Chrome/Edge with kiosk printing enabled.</div></span></label>
      <div class="field"><label>Receipt Logo</label><input type="file" id="stReceiptLogo" accept="image/png,image/jpeg,image/webp" style="padding:6px;"><div style="margin-top:8px;">${s.receiptLogo?`<img src="${esc(s.receiptLogo)}" style="max-width:180px;max-height:70px;object-fit:contain;background:#fff;padding:5px;border-radius:4px;"><button class="btn sm danger" type="button" id="removeReceiptLogo" style="margin-left:8px;">Remove</button>`:'<span class="faint">No logo uploaded</span>'}</div></div>
      <div class="field"><label>Slip Layout</label><select id="stReceiptLayout"><option value="classic" ${s.receiptLayout==='classic'?'selected':''}>Classic</option><option value="compact" ${s.receiptLayout==='compact'?'selected':''}>Compact</option><option value="minimal" ${s.receiptLayout==='minimal'?'selected':''}>Minimal</option></select></div>
      <div class="grid g2"><label class="checkbox-row"><input type="checkbox" id="stShowLogo" ${s.receiptShowLogo!==false?'checked':''}> Show Logo</label><label class="checkbox-row"><input type="checkbox" id="stShowAddress" ${s.receiptShowAddress!==false?'checked':''}> Show Address</label><label class="checkbox-row"><input type="checkbox" id="stShowPhone" ${s.receiptShowPhone!==false?'checked':''}> Show Phone</label><label class="checkbox-row"><input type="checkbox" id="stShowOrderMeta" ${s.receiptShowOrderMeta!==false?'checked':''}> Show Order Details</label><label class="checkbox-row"><input type="checkbox" id="stShowPayment" ${s.receiptShowPayment!==false?'checked':''}> Show Payment</label><label class="checkbox-row"><input type="checkbox" id="stShowFooter" ${s.receiptShowFooter!==false?'checked':''}> Show Footer</label></div>
      <div class="field"><label>Receipt Footer Message</label><textarea id="stFooter" rows="2">${esc(s.receiptFooter||'')}</textarea></div>
      <div class="foot-note">Preview uses the settings currently selected on this page. You can check the slip before saving or printing.</div>
    </div></div>

    <div class="panel" style="grid-column:1 / -1;"><div class="panel-head"><div><h3>Global Order Customization</h3><div class="foot-note">Create the customization sections once here. Any product with <b>Order Customization → Enable</b> turned on will use these same choices in POS.</div></div><button class="btn primary sm" type="button" id="addGlobalModifierGroupBtn">+ Add Section</button></div><div class="panel-body"><div id="globalModifierGroups">${(Array.isArray(s.globalModifierGroups)?s.globalModifierGroups:[]).map((g,i)=>modifierGroupRowHTML(g,i)).join('')}</div>${(s.globalModifierGroups||[]).length?'':'<div class="empty" style="padding:12px 0;">No global customization sections yet. Add one section such as Seasoning.</div>'}<div class="foot-note" style="margin-top:10px;">Example: Seasoning → Peri Peri, Cheese, BBQ, Salt & Pepper. Change it once here and all enabled products immediately use the updated list.</div></div></div>

    <div class="panel"><div class="panel-head"><h3>Shift</h3></div><div class="panel-body">
      <div class="field"><label>Current Status</label><div class="shift-status ${s.shiftOn?'on':''}" style="margin-top:0;"><span class="shift-dot"></span><span>${s.shiftOn?'Shift On':'Shift Off'}</span></div></div>
      <div class="field-row"><div class="field"><label>Current Shift Start</label><input type="text" value="${esc(s.shiftStart||'')}" disabled></div>
      <div class="field"><label>Current Shift End</label><input type="text" value="${esc(s.shiftEnd||'')}" disabled></div></div>
      <div class="btn-row"><button class="btn ghost" id="settingsShiftStartBtn">Shift Start</button><button class="btn danger" id="settingsShiftEndBtn">Shift End</button></div>
      <div class="foot-note" style="margin-top:10px;">Shift times are saved automatically when you start or end a shift.</div>
    </div></div>

    <div class="panel" style="grid-column:1 / -1;"><div class="panel-head"><h3>Shift History</h3><div class="foot-note">Saved start/end times for each shift. Delete incorrect records anytime.</div></div><div class="tbl-wrap"><table><thead><tr><th>Date</th><th>Start</th><th>End</th><th>Status</th><th>Actions</th></tr></thead><tbody>
      ${(state.shifts||[]).map(sh=>`<tr><td>${esc(sh.startDate||'')}</td><td class="mono">${esc(sh.startTime||'')}</td><td class="mono">${esc(sh.endTime||'')}</td><td><span class="badge ${sh.endTime?'ok2':'warn'}">${sh.endTime?'Completed':'Open'}</span></td><td><button class="btn sm danger" data-delete-shift="${esc(sh.id)}">Delete</button></td></tr>`).join('')}
      ${!(state.shifts||[]).length?`<tr><td colspan="5"><div class="empty">No shift records yet. Start a shift to create the first record.</div></td></tr>`:''}
      </tbody></table></div></div>

    <div class="panel"><div class="panel-head"><h3>Inventory</h3></div><div class="panel-body">
      <div class="field"><label>Costing Method</label><select id="stCosting" disabled><option>Weighted Average</option></select></div>
      <div class="field"><label>Low-Stock Expiry Alert (days before)</label><input type="number" id="stExpiryDays" value="${s.lowStockGlobalDays}" min="0"></div>
    </div></div>
  </div>
  <div class="btn-row" style="margin-top:16px;"><button class="btn primary" id="saveSettingsBtn">Save Settings</button></div>

  <div class="section-title">Delivery Platforms &amp; Commission</div>
  <div class="panel">
    <div class="panel-head" style="display:flex;align-items:center;justify-content:space-between;gap:12px;flex-wrap:wrap;">
      <div><h3 style="margin:0;">Channels</h3><div class="foot-note">Add your delivery/order channels and set their commission. New channels automatically appear in New Order / POS.</div></div>
      <button class="btn primary" id="addPlatformBtn">+ Add Channel</button>
    </div>
    <div class="tbl-wrap"><table>
      <thead><tr><th>Platform</th><th class="num">Commission %</th><th class="num">Fixed Commission</th><th class="num">Tax on Commission %</th><th>Notes</th><th>Actions</th></tr></thead>
      <tbody>
      ${state.platforms.map(p=>`<tr>
        <td><input type="text" data-plat-field="name" data-plat-id="${p.id}" value="${esc(p.name||'')}" style="min-width:130px;"></td>
        <td class="num"><input type="number" data-plat-field="commissionPercent" data-plat-id="${p.id}" value="${p.commissionPercent}" style="width:80px;text-align:right;" min="0"></td>
        <td class="num"><input type="number" data-plat-field="fixedCommission" data-plat-id="${p.id}" value="${p.fixedCommission}" style="width:90px;text-align:right;" min="0"></td>
        <td class="num"><input type="number" data-plat-field="taxOnCommission" data-plat-id="${p.id}" value="${p.taxOnCommission}" style="width:90px;text-align:right;" min="0"></td>
        <td><input type="text" data-plat-field="notes" data-plat-id="${p.id}" value="${esc(p.notes||'')}"></td>
        <td><div class="btn-row"><button class="btn sm ghost" data-save-plat="${p.id}">Save</button><button class="btn sm danger" data-delete-plat="${p.id}">Delete</button></div></td>
      </tr>`).join("")}
      ${!state.platforms.length?`<tr><td colspan="6"><div class="empty">No delivery platforms added yet. Click “+ Add Channel” to create one.</div></td></tr>`:''}
      </tbody></table></div>
  </div>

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
  prepareMobileLayout(wrap);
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
  const area=document.getElementById('print-area');
  if(!area) return;

  const selectedWidth=(state.settings&&state.settings.printerWidth)||'80mm';
  // Keep the receipt inside the printer's real printable area.
  const printableWidth = (selectedWidth==='57.5mm' || selectedWidth==='58mm') ? '48mm' :
                         (selectedWidth==='72mm' ? '60mm' :
                         (selectedWidth==='76mm' ? '64mm' :
                         (selectedWidth==='80mm' ? '72mm' : selectedWidth)));

  area.innerHTML = `<style id="activeReceiptPrintStyle">
    @page{size:${selectedWidth} auto;margin:0;}
    #print-area{
      width:${selectedWidth} !important;
      max-width:${selectedWidth} !important;
      margin:0 !important;
      padding:0 !important;
    }
    #print-area .print-doc{
      width:${printableWidth} !important;
      max-width:${printableWidth} !important;
      margin:0 !important;
      padding:1mm 0.8mm !important;
      box-sizing:border-box !important;
      font-size:9.5px !important;
      line-height:1.2 !important;
      overflow:visible !important;
      overflow-wrap:anywhere !important;
      word-break:break-word !important;
    }
    /* On 57.5/58mm rolls, keep the receipt body at 48mm, but make the
       logo/header and footer use the full 58mm roll and center them. */
    #print-area .print-doc .receipt-header,
    #print-area .print-doc .receipt-footer{
      width:${(selectedWidth==='57.5mm' || selectedWidth==='58mm') ? '58mm' : printableWidth} !important;
      max-width:none !important;
      margin-left:0 !important;
      margin-right:0 !important;
      box-sizing:border-box !important;
      text-align:center !important;
    }
    #print-area .print-doc .receipt-header img{
      display:block !important;
      width:auto !important;
      max-width:56mm !important;
      max-height:70px !important;
      margin:0 auto !important;
      object-fit:contain !important;
    }
  </style><div class="print-doc">${html}</div>`;
  document.body.classList.add('printing');

  // Silent printing is provided by the browser's kiosk-printing mode.
  // When Chrome/Edge is launched with --kiosk-printing, window.print()
  // sends directly to the configured default Windows printer without
  // showing the print dialog. No printer model is hard-coded here.
  setTimeout(()=>{
    try{ window.print(); }
    catch(e){ console.error('Print failed',e); }
    setTimeout(()=>document.body.classList.remove('printing'), 800);
  }, 80);
}
// Products inside a deal line, with quantities for the whole line. Uses the
// copy saved with the order, so later edits to the deal do not change reprints.
function dealContents(it){
  if(!it.dealId) return [];
  const lines=it.dealSnapshot || (getDeal(it.dealId)?.items||[]).map(l=>({name:getMenuItem(l.menuItemId)?.name||'Deal product',qty:l.qty}));
  return lines.map(l=>(Number(l.qty)||0)*(Number(it.qty)||0)+'× '+l.name);
}
// The chosen beverage is already one of the saved products, so it is only
// printed separately when there is no product list to show.
function dealContentsHTML(it,style){
  const lines=dealContents(it);
  if(!lines.length && it.beverageSelection) lines.push('Beverage: '+it.beverageSelection);
  return lines.map(t=>`<div style="${style}">${esc(t)}</div>`).join('');
}
function kotHTML(order){
  return `
  <div class="center bold" style="font-size:14px;">KITCHEN ORDER TICKET</div>
  <div class="center" style="font-size:11px;">${esc(state.settings.restaurantName)}</div>
  <hr>
  <table><tr><td>Order #</td><td class="right bold">${order.orderNumber}</td></tr>
  <tr><td>Date</td><td class="right">${fmtDate(order.date)}</td></tr>
  <tr><td>Time</td><td class="right">${order.time}</td></tr>
  <tr><td>Channel</td><td class="right">${esc(order.channel||'')}</td></tr>${order.platformOrderNumber?`<tr><td>Foodpanda Order #</td><td class="right bold">${esc(order.platformOrderNumber)}</td></tr>`:''}</table>
  <hr>
  ${order.items.map(it=>`<div style="margin-bottom:6px;"><b>${it.qty} × ${esc(it.name)}</b>${dealContentsHTML(it,'padding-left:10px;')}${(it.modifiers||[]).length?`<div style="padding-left:10px;">Seasoning: ${esc(it.modifiers.map(x=>x.name+((Number(x.qty)||1)>1?' ×'+x.qty:'')).join(', '))}</div>`:''}${it.notes?`<div style="padding-left:10px;">- ${esc(it.notes)}</div>`:''}</div>`).join("")}
  ${order.notes?`<hr><div>Kitchen notes: ${esc(order.notes)}</div>`:''}
  <hr>
  <div class="center" style="font-size:10px;">Printed ${new Date().toLocaleString()}</div>
  `;
}
function receiptHTML(order){
  const s=state.settings||{};
  const layout=s.receiptLayout||"classic";
  const logo=s.receiptShowLogo!==false&&s.receiptLogo?`<div class="center"><img src="${esc(s.receiptLogo)}" style="max-width:70%;max-height:70px;object-fit:contain;"></div>`:'';
  const restaurant=`<div class="center bold">${esc(s.restaurantName)}</div>`;
  const contact=`${s.receiptShowAddress!==false&&s.address?`<div class="center" style="font-size:10px;">${esc(s.address)}</div>`:''}${s.receiptShowPhone!==false&&s.phone?`<div class="center" style="font-size:10px;">${esc(s.phone)}</div>`:''}`;
  const header=`<div class="receipt-header">${logo}${restaurant}${contact}</div>`;
  const meta=`<table><tr><td>Order #</td><td class="right">${esc(order.orderNumber)}</td></tr><tr><td>Date/Time</td><td class="right">${fmtDate(order.date)}<br>${esc(order.time||'')}</td></tr><tr><td>Channel</td><td class="right">${esc(order.channel||'')}</td></tr>${order.platformOrderNumber?`<tr><td>Foodpanda Order #</td><td class="right">${esc(order.platformOrderNumber)}</td></tr>`:''}${order.customerName?`<tr><td>Customer</td><td class="right">${esc(order.customerName)}</td></tr>`:''}${order.customerPhone?`<tr><td>Phone</td><td class="right">${esc(order.customerPhone)}</td></tr>`:''}${order.address?`<tr><td colspan="2">Address: ${esc(order.address)}</td></tr>`:''}</table>`;
  const items=order.items.map(it=>`<tr><td>${it.qty}× ${esc(it.name)}${dealContentsHTML(it,'font-size:9px;padding-left:8px;')}${(it.modifiers||[]).length?`<div style="font-size:9px;padding-left:8px;">${esc(it.modifiers.map(x=>x.group+': '+modifierPriceLabel(x)).join(' · '))}</div>`:''}</td><td class="right">${fmtMoney(it.price*it.qty)}</td></tr>`).join('');
  // Customer receipt: retain original menu prices and subtotal, disclose only
  // the discount percentage (not the discount amount), then show final payable total.
  const receiptSubtotal=Number(order.subtotal)||0;
  const receiptDiscount=Number(order.discountAmount)||0;
  const receiptDiscountPercent=receiptSubtotal>0 ? (receiptDiscount/receiptSubtotal*100) : 0;
  const discountPercentLabel=receiptDiscount>0 ? `${fmtNum(receiptDiscountPercent,1).replace(/\\.0$/,'')}%` : '';
  const totals=`<table><tr><td>Subtotal</td><td class="right">${fmtMoney(receiptSubtotal)}</td></tr>${receiptDiscount>0?`<tr><td>Discount (${discountPercentLabel})</td><td class="right">Applied</td></tr>`:''}${order.taxAmount?`<tr><td>Tax</td><td class="right">${fmtMoney(order.taxAmount)}</td></tr>`:''}${order.serviceAmount?`<tr><td>Service</td><td class="right">${fmtMoney(order.serviceAmount)}</td></tr>`:''}${order.deliveryCharge?`<tr><td>Delivery</td><td class="right">${fmtMoney(order.deliveryCharge)}</td></tr>`:''}${order.tip?`<tr><td>Tip</td><td class="right">${fmtMoney(order.tip)}</td></tr>`:''}<tr><td class="bold">TOTAL</td><td class="right bold">${fmtMoney(order.total)}</td></tr>${s.receiptShowPayment!==false?`<tr><td>Payment</td><td class="right">${esc(order.paymentMethod||'')}</td></tr>`:''}</table>`;
  const footer=s.receiptShowFooter!==false&&s.receiptFooter?`<div class="receipt-footer center">${esc(s.receiptFooter)}</div>`:'';

  if(layout==='compact'){
    return `<div style="font-size:10px;line-height:1.2;">${header}<hr><div style="display:flex;justify-content:space-between;"><span class="bold">#${esc(order.orderNumber)}</span><span>${fmtDate(order.date)} ${esc(order.time||'')}</span></div><div>${esc(order.channel||'')}${order.platformOrderNumber?' · FP #'+esc(order.platformOrderNumber):''}${order.customerName?' · '+esc(order.customerName):''}</div><hr><table>${items}</table><hr>${totals}${footer?`<hr>${footer}`:''}</div>`;
  }

  if(layout==='minimal'){
    return `<div style="font-size:10px;line-height:1.25;"><div class="receipt-header">${restaurant}</div><div class="center" style="font-size:9px;">#${esc(order.orderNumber)} · ${fmtDate(order.date)} ${esc(order.time||'')}</div>${order.platformOrderNumber?`<div class="center" style="font-size:9px;font-weight:700;">Foodpanda Order # ${esc(order.platformOrderNumber)}</div>`:''}<hr><table>${order.items.map(it=>`<tr><td>${it.qty}× ${esc(it.name)}${dealContentsHTML(it,'font-size:9px;padding-left:8px;')}${(it.modifiers||[]).length?`<div style="font-size:9px;">${esc(it.modifiers.map(x=>x.group+': '+modifierPriceLabel(x)).join(' · '))}</div>`:''}</td><td class="right">${fmtMoney(it.price*it.qty)}</td></tr>`).join('')}</table><hr><div style="display:flex;justify-content:space-between;"><span>Subtotal</span><span>${fmtMoney(receiptSubtotal)}</span></div>${receiptDiscount>0?`<div style="display:flex;justify-content:space-between;"><span>Discount (${discountPercentLabel})</span><span>Applied</span></div>`:''}<div style="display:flex;justify-content:space-between;font-size:14px;font-weight:700;margin-top:4px;"><span>TOTAL</span><span>${fmtMoney(order.total)}</span></div><div class="center" style="font-size:9px;margin-top:6px;">${esc(order.paymentMethod||'')}</div>${footer?`<hr>${footer}`:''}</div>`;
  }

  return `${header}${s.receiptShowOrderMeta!==false?`<hr>${meta}`:''}<hr><table>${items}</table><hr>${totals}${footer?`<hr>${footer}`:''}`;
}

function receiptPreviewOrder(){
  const latest = state.orders && state.orders.length ? state.orders[0] : null;
  if(latest) return latest;

  const sampleItem = state.menu && state.menu.length ? state.menu[0] : null;
  const secondItem = state.menu && state.menu.length > 1 ? state.menu[1] : null;
  const items = sampleItem ? [
    {menuItemId:sampleItem.id,name:sampleItem.name,price:Number(sampleItem.price)||0,qty:1,notes:""},
    ...(secondItem ? [{menuItemId:secondItem.id,name:secondItem.name,price:Number(secondItem.price)||0,qty:1,notes:""}] : [])
  ] : [
    {menuItemId:"sample-1",name:"Zinger Burger",price:650,qty:1,notes:""},
    {menuItemId:"sample-2",name:"Fries",price:250,qty:1,notes:""}
  ];
  const subtotal=items.reduce((sum,it)=>sum+it.price*it.qty,0);
  return {
    id:"preview", orderNumber:(state.settings.orderPrefix||"ORD")+"-1001",
    date:todayISO(), time:nowTimeStr(), channel:"Direct",
    customerName:"Sample Customer", customerPhone:state.settings.phone||"0300 0000000",
    address:state.settings.address||"Sample address", notes:"", paymentMethod:"Cash",
    items, discountType:"percent", discountValue:0, subtotal, discountAmount:0,
    commission:0, taxAmount:0, serviceAmount:0, deliveryCharge:0, tip:0, total:subtotal,
    status:"Completed", inventoryDeducted:false, cogs:0, cashReceived:subtotal
  };
}

function testPrintReceiptFromSettings(){
  const ids = {
    printerWidth:"stPrinterWidth", receiptLayout:"stReceiptLayout",
    receiptShowLogo:"stShowLogo", receiptShowAddress:"stShowAddress",
    receiptShowPhone:"stShowPhone", receiptShowOrderMeta:"stShowOrderMeta",
    receiptShowPayment:"stShowPayment", receiptShowFooter:"stShowFooter",
    receiptFooter:"stFooter"
  };
  const previous = {};
  Object.entries(ids).forEach(([key,id])=>{
    const el=document.getElementById(id);
    if(!el) return;
    previous[key]=state.settings[key];
    state.settings[key]=el.type==="checkbox" ? el.checked : el.value;
  });

  const sample=receiptPreviewOrder();
  const html=receiptHTML(sample);
  const selectedWidth=state.settings.printerWidth||"80mm";

  // The roll is 57.5/58mm wide, but the printer normally has only about
  // 48mm of actual printable area. Keep the receipt body inside that area.
  const printableWidth = (selectedWidth==='57.5mm' || selectedWidth==='58mm') ? '48mm' :
                         (selectedWidth==='72mm' ? '60mm' :
                         (selectedWidth==='76mm' ? '64mm' :
                         (selectedWidth==='80mm' ? '72mm' : selectedWidth)));
  const area=document.getElementById('print-area');
  if(!area) return;

  area.innerHTML = `<style id="activeReceiptTestPrintStyle">
    @page{size:${selectedWidth} auto;margin:0;}
    #print-area{width:${selectedWidth} !important;max-width:${selectedWidth} !important;margin:0 !important;padding:0 !important;}
    #print-area .test-print-doc{
      width:${printableWidth} !important;
      max-width:${printableWidth} !important;
      margin:0 !important;
      padding:1mm 0.8mm !important;
      box-sizing:border-box !important;
      font-size:9.5px !important;
      line-height:1.2 !important;
      overflow:visible !important;
      overflow-wrap:anywhere !important;
      word-break:break-word !important;
    }
    #print-area .test-print-doc .receipt-header,
    #print-area .test-print-doc .receipt-footer{
      width:${(selectedWidth==='57.5mm' || selectedWidth==='58mm') ? '58mm' : printableWidth} !important;
      max-width:none !important;
      margin-left:0 !important;
      margin-right:0 !important;
      box-sizing:border-box !important;
      text-align:center !important;
    }
    #print-area .test-print-doc .receipt-header img{
      display:block !important;
      width:auto !important;
      max-width:56mm !important;
      max-height:70px !important;
      margin:0 auto !important;
      object-fit:contain !important;
    }
  </style><div class="print-doc test-print-doc">${html}</div>`;
  document.body.classList.add('printing');

  // Restore the in-memory settings after building the test receipt;
  // the user still needs Save Settings to persist changes.
  Object.assign(state.settings,previous);

  setTimeout(()=>{
    try{ window.print(); }
    catch(e){ console.error('Test print failed',e); toast('⚠ Test print failed'); }
    setTimeout(()=>{
      document.body.classList.remove('printing');
      area.innerHTML='';
    },900);
  },80);
}

function previewReceiptFromSettings(){
  const ids = {
    printerWidth:"stPrinterWidth", receiptLayout:"stReceiptLayout",
    receiptShowLogo:"stShowLogo", receiptShowAddress:"stShowAddress",
    receiptShowPhone:"stShowPhone", receiptShowOrderMeta:"stShowOrderMeta",
    receiptShowPayment:"stShowPayment", receiptShowFooter:"stShowFooter",
    receiptFooter:"stFooter"
  };
  const previous = {};
  Object.entries(ids).forEach(([key,id])=>{
    const el=document.getElementById(id);
    if(!el) return;
    previous[key]=state.settings[key];
    state.settings[key]=el.type==="checkbox" ? el.checked : el.value;
  });

  const selectedWidth=state.settings.printerWidth||"80mm";
  const selectedLayout=state.settings.receiptLayout||"classic";
  const html=receiptHTML(receiptPreviewOrder());
  const widthMap={"57.5mm":217,"58mm":220,"72mm":272,"76mm":287,"80mm":302,"100mm":378,"110mm":416,"112mm":423};
  const width=widthMap[selectedWidth]||302;

  Object.assign(state.settings,previous);

  openModal({
    title:"Receipt Preview",
    wide:true,
    body:`<div class="receipt-preview-meta"><span>Live preview · ${esc(selectedWidth)} · ${esc(selectedLayout.charAt(0).toUpperCase()+selectedLayout.slice(1))}</span><span>Preview only — not saved</span></div><div class="receipt-preview-shell" id="receiptPreviewShell"></div>`,
    foot:`<button class="btn ghost" id="closeReceiptPreviewBtn">Close</button>`
  });

  setTimeout(()=>{
    const shell=document.getElementById('receiptPreviewShell');
    if(!shell) return;
    const paper=document.createElement("div");
    paper.className="receipt-preview-paper";
    paper.style.width=width+"px";
    if(selectedLayout==="compact") paper.style.padding="8px";
    if(selectedLayout==="minimal") paper.style.padding="7px";

    const doc=document.createElement("div");
    doc.className="print-doc";
    doc.innerHTML=html;
    if(selectedLayout==="compact" || selectedLayout==="minimal") doc.style.fontSize="10px";
    paper.appendChild(doc);
    shell.appendChild(paper);

    const close=document.getElementById('closeReceiptPreviewBtn');
    if(close) close.onclick=closeModal;
  },0);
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
  <table>${order.items.map(it=>`<tr><td>${it.qty}× ${esc(it.name)}</td></tr>${it.beverageSelection?`<tr><td style="padding-left:10px;">Beverage: ${esc(it.beverageSelection)}</td></tr>`:''}${(it.modifiers||[]).length?`<tr><td style="padding-left:10px;">${esc(it.modifiers.map(x=>x.group+': '+modifierPriceLabel(x)).join(' · '))}</td></tr>`:''}${it.notes?`<tr><td style="padding-left:10px;">- ${esc(it.notes)}</td></tr>`:''}`).join("")}</table>
  <hr>
  <table><tr><td>Payment Status</td><td class="right">${order.paymentMethod}</td></tr><tr><td class="bold">Total Due</td><td class="right bold">${fmtMoney(order.total)}</td></tr></table>
  `;
}
function salesReportPeriodLabel(){
  const range=view.repRange||"month", custom=view.repCustom||{from:null,to:null};
  if(range==="today") return "Business Day — "+fmtDate(currentBusinessDate());
  if(range==="yesterday"){const d=new Date(currentBusinessDate()+"T12:00:00");d.setDate(d.getDate()-1);return "Yesterday — "+fmtDate(localISODate(d));}
  if(range==="week"){const t=currentBusinessDate(),d=new Date(t+"T12:00:00");d.setDate(d.getDate()-((d.getDay()+6)%7));return "This Week — "+fmtDate(localISODate(d))+" to "+fmtDate(t);}
  if(range==="month"){const t=currentBusinessDate();return "This Month — "+fmtDate(t.slice(0,7)+"-01")+" to "+fmtDate(t);}
  if(custom.from&&custom.to) return "Custom Range — "+fmtDate(custom.from)+" to "+fmtDate(custom.to);
  return "Custom Range";
}

function salesReportData(){
  const range=view.repRange||"month",custom=view.repCustom||{from:null,to:null};
  const orders=financialPeriodOrders(range,custom),extras=financialPeriodExtras(range,custom),f=calculateProfitSummary(orders,extras);
  const byDay={},byItem={},byCat={},byChannel={},byPay={};
  orders.forEach(o=>{const day=businessDateForRecord(o),sale=Math.max(0,Number(o.subtotal||0)-Number(o.discountAmount||0));byDay[day]=(byDay[day]||0)+sale;byChannel[o.channel]=(byChannel[o.channel]||0)+sale;byPay[o.paymentMethod]=(byPay[o.paymentMethod]||0)+sale;(o.items||[]).forEach(it=>{if(!byItem[it.name])byItem[it.name]={qty:0,rev:0};byItem[it.name].qty+=Number(it.qty||0);byItem[it.name].rev+=Number(it.price||0)*Number(it.qty||0);const mi=getMenuItem(it.menuItemId),cat=it.dealId?"DEALS":(mi?mi.category:"Other");byCat[cat]=(byCat[cat]||0)+Number(it.price||0)*Number(it.qty||0);});});
  return {orders,byDay,byItem,byCat,byChannel,byPay,...f};
}

function salesReportPrintHTML(){
  const d=salesReportData(), period=salesReportPeriodLabel();
  const itemRows=Object.entries(d.byItem).sort((a,b)=>b[1].rev-a[1].rev);
  const catRows=Object.entries(d.byCat).sort((a,b)=>b[1]-a[1]);
  const dayRows=Object.entries(d.byDay).sort((a,b)=>a[0].localeCompare(b[0]));
  const channelRows=Object.entries(d.byChannel).sort((a,b)=>b[1]-a[1]);
  const payRows=Object.entries(d.byPay).sort((a,b)=>b[1]-a[1]);
  return `
    <div class="center bold" style="font-size:16px;">${esc(state.settings.restaurantName||"Bunkr22")}</div>
    <div class="center bold" style="font-size:13px;">SALES REPORT</div>
    <div class="center">${esc(period)}</div>
    <div class="center" style="font-size:9px;">Printed ${new Date().toLocaleString()}</div>
    <hr>
    <table>
      <tr><td>Orders</td><td class="right">${d.orders.length}</td></tr>
      <tr><td>Gross Item Sales</td><td class="right">${fmtMoney(d.grossSales)}</td></tr>
      <tr><td>Discounts</td><td class="right">-${fmtMoney(d.discounts)}</td></tr>
      <tr><td>Net Sales</td><td class="right">${fmtMoney(d.netSales)}</td></tr>
      <tr><td>Platform Commission</td><td class="right">-${fmtMoney(d.commission)}</td></tr>
      <tr><td>COGS</td><td class="right">-${fmtMoney(d.cogs)}</td></tr>
      <tr><td class="bold">GROSS PROFIT</td><td class="right bold">${fmtMoney(d.grossProfit)}</td></tr>
      <tr><td>Operating Expenses</td><td class="right">-${fmtMoney(d.expenses)}</td></tr>
      <tr><td>Waste Cost</td><td class="right">-${fmtMoney(d.waste)}</td></tr>
      <tr><td>Prepared Cancellation Loss</td><td class="right">-${fmtMoney(d.cancellationLoss)}</td></tr>
      <tr><td class="bold">NET PROFIT</td><td class="right bold">${fmtMoney(d.netProfit)}</td></tr>
    </table>
    <hr>
    <div class="bold">SALES BY DAY</div>
    <table>${dayRows.length?dayRows.map(([date,v])=>`<tr><td>${fmtDate(date)}</td><td class="right">${fmtMoney(v)}</td></tr>`).join(""):`<tr><td>No sales</td></tr>`}</table>
    <hr>
    <div class="bold">SALES BY MENU ITEM</div>
    <table><tr><th>Item</th><th class="right">Qty</th><th class="right">Revenue</th></tr>
      ${itemRows.length?itemRows.map(([n,v])=>`<tr><td>${esc(n)}</td><td class="right">${fmtNum(v.qty)}</td><td class="right">${fmtMoney(v.rev)}</td></tr>`).join(""):`<tr><td colspan="3">No data</td></tr>`}
    </table>
    <hr>
    <div class="bold">SALES BY CATEGORY</div>
    <table>${catRows.length?catRows.map(([n,v])=>`<tr><td>${esc(n)}</td><td class="right">${fmtMoney(v)}</td></tr>`).join(""):`<tr><td>No data</td></tr>`}</table>
    <hr>
    <div class="bold">SALES BY CHANNEL</div>
    <table>${channelRows.length?channelRows.map(([n,v])=>`<tr><td>${esc(n)}</td><td class="right">${fmtMoney(v)}</td></tr>`).join(""):`<tr><td>No data</td></tr>`}</table>
    <hr>
    <div class="bold">SALES BY PAYMENT METHOD</div>
    <table>${payRows.length?payRows.map(([n,v])=>`<tr><td>${esc(n)}</td><td class="right">${fmtMoney(v)}</td></tr>`).join(""):`<tr><td>No data</td></tr>`}</table>
    `;

}

function exportSalesSummaryCSV(){
  const d=salesReportData();
  const rows=[
    ["Report Type","Name","Quantity","Sales"],
    ["Report Period",salesReportPeriodLabel(),"",""],
    ["Financial Summary","Gross Item Sales","",Number(d.grossSales||0).toFixed(2)],
    ["Financial Summary","Discounts","",Number(d.discounts||0).toFixed(2)],
    ["Financial Summary","Net Sales","",Number(d.netSales||0).toFixed(2)],
    ["Financial Summary","COGS","",Number(d.cogs||0).toFixed(2)],
    ["Financial Summary","Gross Profit","",Number(d.grossProfit||0).toFixed(2)],
    ["Financial Summary","Platform Commission","",Number(d.commission||0).toFixed(2)],
    ["Financial Summary","Operating Expenses","",Number(d.expenses||0).toFixed(2)],
    ["Financial Summary","Waste Cost","",Number(d.waste||0).toFixed(2)],
    ["Financial Summary","Prepared Cancellation Loss","",Number(d.cancellationLoss||0).toFixed(2)],
    ["Financial Summary","NET PROFIT","",Number(d.netProfit||0).toFixed(2)]
  ];
  Object.entries(d.byDay).sort((a,b)=>a[0].localeCompare(b[0])).forEach(([date,total])=>{
    rows.push(["Sales by Day",date,"",Number(total||0).toFixed(2)]);
  });
  Object.entries(d.byItem).sort((a,b)=>b[1].rev-a[1].rev).forEach(([name,v])=>{
    rows.push(["Sales by Menu Item",name,Number(v.qty||0),Number(v.rev||0).toFixed(2)]);
  });
  Object.entries(d.byCat).sort((a,b)=>b[1]-a[1]).forEach(([category,total])=>{
    rows.push(["Sales by Category",category,"",Number(total||0).toFixed(2)]);
  });
  Object.entries(d.byChannel).sort((a,b)=>b[1]-a[1]).forEach(([channel,total])=>{
    rows.push(["Sales by Channel",channel,"",Number(total||0).toFixed(2)]);
  });
  Object.entries(d.byPay).sort((a,b)=>b[1]-a[1]).forEach(([method,total])=>{
    rows.push(["Sales by Payment Method",method,"",Number(total||0).toFixed(2)]);
  });
  downloadFile("sales-summary-"+todayISO()+".csv","\uFEFF"+toCSV(rows),"text/csv;charset=utf-8");
}

function previewSalesReport(){
  const html=salesReportPrintHTML();
  openModal({
    title:"Sales Report Preview",
    wide:true,
    body:`<div class="receipt-preview-meta"><span>${esc(salesReportPeriodLabel())}</span><span>Preview only — nothing is printed yet</span></div><div class="receipt-preview-shell" id="salesReportPreviewShell"></div>`,
    foot:`<button class="btn ghost" id="closeSalesPreviewBtn">Close</button><button class="btn primary" id="printSalesFromPreviewBtn">🖨 Print Report</button>`,
    onMount:()=>{
      setTimeout(()=>{
        const shell=document.getElementById("salesReportPreviewShell"); if(!shell)return;
        const paper=document.createElement("div"); paper.className="receipt-preview-paper"; paper.style.width="820px"; paper.style.maxWidth="100%"; paper.style.padding="28px";
        const doc=document.createElement("div"); doc.className="print-doc"; doc.style.fontFamily="var(--sans)"; doc.style.fontSize="12px"; doc.style.lineHeight="1.45"; doc.innerHTML=html;
        paper.appendChild(doc); shell.appendChild(paper);
        const close=document.getElementById("closeSalesPreviewBtn"); if(close)close.onclick=closeModal;
        const print=document.getElementById("printSalesFromPreviewBtn"); if(print)print.onclick=()=>printDoc(salesReportPrintHTML());
      },0);
    }
  });
}

function plPrintHTML(){
  const range=view.plRange||"today",custom=view.plCustom||{from:null,to:null};
  const orders=financialPeriodOrders(range,custom),extras=financialPeriodExtras(range,custom),f=calculateProfitSummary(orders,extras);
  return `<div class="center bold" style="font-size:14px;">${esc(state.settings.restaurantName)}</div><div class="center">Profit &amp; Loss Report — ${esc(range)}</div><hr><table>
  <tr><td>Gross Item Sales</td><td class="right">${fmtMoney(f.grossSales)}</td></tr><tr><td>Discounts</td><td class="right">-${fmtMoney(f.discounts)}</td></tr><tr><td class="bold">Net Sales</td><td class="right bold">${fmtMoney(f.netSales)}</td></tr><tr><td>COGS</td><td class="right">-${fmtMoney(f.cogs)}</td></tr><tr><td class="bold">Gross Profit</td><td class="right bold">${fmtMoney(f.grossProfit)}</td></tr><tr><td>Platform Commissions</td><td class="right">-${fmtMoney(f.commission)}</td></tr><tr><td>Operating Expenses</td><td class="right">-${fmtMoney(f.expenses)}</td></tr><tr><td>Waste Cost</td><td class="right">-${fmtMoney(f.waste)}</td></tr><tr><td>Prepared Cancellation Loss</td><td class="right">-${fmtMoney(f.cancellationLoss)}</td></tr><tr><td class="bold">NET PROFIT</td><td class="right bold">${fmtMoney(f.netProfit)}</td></tr></table>`;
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
  state.purchases.forEach(p=>rows.push([p.date,p.invoiceNumber,supplierName(p.supplierId),(getIngredient(p.ingredientId)||{}).name,p.qty,p.unit,purchaseUnitPrice(p),p.total,p.paymentStatus]));
  state.expenses.forEach(e=>rows.push([e.date,e.receiptRef||'Expense',e.supplier||'',`Expense: ${e.category||''} ${e.description||''}`,'','','',e.amount,e.paymentMethod||'Expense']));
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

  app.querySelectorAll('[data-nav]').forEach(el=>el.onclick = async (e)=>{
    e.preventDefault(); e.stopPropagation();
    const target=el.getAttribute('data-nav'); if(!target) return;
    view.nav=target;
    view.mobileMenuOpen=false;
    // Always reload the persisted database state when opening Order History.
    // This prevents an older browser tab from displaying a stale orders array.
    if(target==='orders' || target==='credits' || target==='crm'){
      render();
      const ok=await loadState();
      if(!ok){ toast('Could not load the latest Order History from MySQL.'); return; }
    }
    render();
  });

  app.querySelectorAll('[data-device-mode]').forEach(btn=>btn.onclick=()=>{
    const mode=btn.getAttribute('data-device-mode');setDeviceView(mode);
    app.querySelectorAll('[data-device-mode]').forEach(b=>b.classList.toggle('active',b.getAttribute('data-device-mode')===mode));
  });
  const optionsBtn=document.getElementById('openOptionsBtn');if(optionsBtn) optionsBtn.onclick=openOptionsModal;
  app.querySelectorAll('[data-mobile-menu]').forEach(el=>el.onclick=(e)=>{ e.preventDefault(); setMobileMenu(!view.mobileMenuOpen); });
  app.querySelectorAll('[data-mobile-menu-close]').forEach(el=>el.onclick=(e)=>{ e.preventDefault(); setMobileMenu(false); });
  const resetBtn=document.getElementById('resetPageBtn');
  if(resetBtn) resetBtn.onclick=resetCurrentPage;
  const shiftStartBtn=document.getElementById('shiftStartBtn');
  if(shiftStartBtn) shiftStartBtn.onclick=()=>{
    const now=nowTimeStr(), today=todayISO();
    mutate(()=>{
      state.settings.shiftOn=true;
      state.settings.shiftStart=now;
      state.settings.shiftEnd="";
      state.shifts ||= [];
      // Close any stale open shift before starting a new one.
      state.shifts.forEach(sh=>{ if(!sh.endTime){ sh.endTime=now; sh.endDate=sh.startDate||today; } });
      state.shifts.unshift({id:uid('shift'),startDate:today,startTime:now,endDate:'',endTime:''});
    });
    toast("Shift started");
  };
  const shiftEndBtn=document.getElementById('shiftEndBtn');
  if(shiftEndBtn) shiftEndBtn.onclick=()=>{
    const now=nowTimeStr(), today=todayISO();
    mutate(()=>{
      state.settings.shiftOn=false;
      state.settings.shiftEnd=now;
      state.shifts ||= [];
      const open=state.shifts.find(sh=>!sh.endTime);
      if(open){ open.endTime=now; open.endDate=today; }
      else state.shifts.unshift({id:uid('shift'),startDate:today,startTime:state.settings.shiftStart||now,endDate:today,endTime:now});
    });
    toast("Shift ended");
  };

  /* ---- Dashboard / generic order open ---- */
  app.querySelectorAll('[data-dashboard-range]').forEach(el=>el.onclick=()=>{ view.dashboardRange=el.getAttribute('data-dashboard-range'); render(); });
  const dashboardFrom=document.getElementById('dashboardFrom'), dashboardTo=document.getElementById('dashboardTo');
  if(dashboardFrom) dashboardFrom.onchange=()=>{ view.dashboardCustom.from=dashboardFrom.value; if(view.dashboardCustom.to && view.dashboardCustom.to<dashboardFrom.value) view.dashboardCustom.to=dashboardFrom.value; render(); };
  if(dashboardTo) dashboardTo.onchange=()=>{ view.dashboardCustom.to=dashboardTo.value; if(view.dashboardCustom.from && view.dashboardCustom.from>dashboardTo.value) view.dashboardCustom.from=dashboardTo.value; render(); };
  app.querySelectorAll('[data-open-order]').forEach(el=>el.onclick=()=>openOrderModal(el.getAttribute('data-open-order')));
  app.querySelectorAll('[data-delete-order]').forEach(el=>el.onclick=()=>deleteOrder(el.getAttribute('data-delete-order')));

  const ownerFilterEl=document.getElementById('ownerOrderFilter');
  if(ownerFilterEl) ownerFilterEl.onchange=()=>{ view.ownerFilter=ownerFilterEl.value; render(); };
  const ownerPayBtn=document.getElementById('recordOwnerPaymentBtn');
  if(ownerPayBtn) ownerPayBtn.onclick=recordOwnerPayment;

  if(view.nav==="pos") bindPOSEvents(app);
  if(view.nav==="orders") bindOrdersEvents(app);
  if(view.nav==="crm") bindCRMEvents(app);
  if(view.nav==="settlements") bindPlatformSettlementEvents(app);
  if(view.nav==="moneyFlow" || view.nav==="cashFlow" || view.nav==="bankFlow") bindMoneyFlowEvents(app);
  if(view.nav==="credits") bindCreditEvents(app);
  if(view.nav==="menu") bindMenuEvents(app);
  if(view.nav==="deals") bindDealsEvents(app);
  if(view.nav==="recipes") bindRecipesEvents(app);
  if(view.nav==="production") bindProductionEvents(app);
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
// "Cheese slice: 2 × Rs. 50.00 = Rs. 100.00" (amounts are per single item).
function modifierPriceLabel(x){
  const qty=Number(x.qty)||1, price=Number(x.price)||0;
  if(price<=0) return x.name+(qty>1?' ×'+qty:'');
  return x.name+': '+qty+' × '+fmtMoney(price)+' = '+fmtMoney(price*qty);
}
function addPOSCartLine(m,modifiers,notes=''){
  const modifierKey=(modifiers||[]).map(x=>x.group+':'+x.name+'@'+(Number(x.price)||0)+'x'+(Number(x.qty)||1)).join('|');
  const linePrice=getMenuItemPrice(m,view.posOrder.channel||"Direct")+(modifiers||[]).reduce((sum,x)=>sum+(Number(x.price)||0)*(Number(x.qty)||1),0);
  const existing=view.posCart.find(l=>l.menuItemId===m.id && (l.modifierKey||'')===modifierKey && !l.notes);
  if(existing) existing.qty++;
  else view.posCart.push({menuItemId:m.id,name:m.name,basePrice:getMenuItemPrice(m,view.posOrder.channel||"Direct"),price:linePrice,qty:1,notes,modifiers:modifiers||[],modifierKey});
  render();
}
function posModifierModalHTML(m){
  const groups=getModifierGroupsForItem(m);
  if(!groups.length){
    return `<div class="pos-customizer"><div class="foot-note">Customize <b>${esc(m.name)}</b>.</div><div class="empty" style="padding:18px 0;">No enabled customization choices are configured for this product yet. Add an Add-ons section in Menu → Order Customization, then save the product.</div></div>`;
  }
  let lastType='';
  return `<div class="pos-customizer">
    <div class="foot-note" style="margin-bottom:12px;">Does this <b>${esc(m.name)}</b> order have any extras? Choose add-ons below, or continue without them.</div>
    ${groups.map((g,gi)=>{
      const type=g.type||'spices';
      const heading=type==='addons'?'Add-ons / Extra Items':'Spices / Seasoning';
      const sectionHeading=type!==lastType?`<div class="foot-note" style="font-weight:900;text-transform:uppercase;letter-spacing:.6px;margin:12px 0 8px;">${heading}</div>`:'';
      lastType=type;
      return `${sectionHeading}<div class="card" style="margin-bottom:10px;padding:12px;">
        <div style="font-weight:800;margin-bottom:4px;">${esc(g.name||'Options')} ${g.required?'<span style="color:var(--bad)">*</span>':''}</div>
        <div class="foot-note" style="margin-bottom:9px;">${g.multi?'Select one or more — you can choose multiple':'Select one'}${!g.required?' · Optional':''}</div>
        <div class="modifier-pos-options">
          ${g.options.map((o,oi)=>{const n=typeof o==='string'?o:(o.name||''); const p=typeof o==='string'?0:((view.posOrder.channel==='Foodpanda' && Number(o.pandaPrice)>0)?Number(o.pandaPrice):(Number(o.price)||0)); return `<div style="display:flex;align-items:center;gap:6px;"><button type="button" class="modifier-pos-choice" data-pos-mod-group="${gi}" data-pos-mod-option="${oi}"><span>${esc(n)}${p>0?` <small>+ ${fmtMoney(p)} each</small>`:''}</span><b class="modifier-pos-check">✓</b></button><input class="modifier-option-qty" data-pos-qty-group="${gi}" data-pos-qty-option="${oi}" type="number" min="1" step="1" value="1" aria-label="${esc(n)} quantity" style="display:none;width:68px;padding:8px 5px;text-align:center;"></div>`;}).join('')}
          ${!g.required?`<button type="button" class="modifier-pos-choice pos-mod-none" data-pos-mod-group="${gi}" data-pos-mod-option="-1"><span>No ${esc((g.name||'option').toLowerCase())}</span><b class="modifier-pos-check">✓</b></button>`:''}
        </div>
      </div>`;
    }).join('')}
  </div>`;
}
function openPOSModifierModal(m){
  openModal({
    title:`Customize ${m.name}`, wide:true,
    body:posModifierModalHTML(m),
    foot:`<button class="btn ghost" id="posModCancel">Cancel</button><button class="btn primary" id="posModAdd">Add to Order</button>`,
    onMount:wrap=>{
      wrap.querySelector('#posModCancel').onclick=closeModal;
      const groups=getModifierGroupsForItem(m);
      wrap.querySelectorAll('[data-pos-mod-group]').forEach(btn=>{
        btn.addEventListener('click',()=>{
          const gi=+btn.getAttribute('data-pos-mod-group');
          const oi=+btn.getAttribute('data-pos-mod-option');
          const group=groups[gi];
          if(!group) return;
          const choices=[...wrap.querySelectorAll(`[data-pos-mod-group="${gi}"]`)];
          const allowMultiple=group.multi;
          if(allowMultiple){
            btn.classList.toggle('selected');
            if(oi===-1 && btn.classList.contains('selected')){
              choices.filter(x=>x!==btn).forEach(x=>x.classList.remove('selected'));
            }else if(oi!==-1){
              const none=choices.find(x=>+x.getAttribute('data-pos-mod-option')===-1);
              if(none) none.classList.remove('selected');
            }
          }else{
            choices.forEach(x=>x.classList.remove('selected'));
            btn.classList.add('selected');
          }
          const qtyInput=wrap.querySelector(`[data-pos-qty-group="${gi}"][data-pos-qty-option="${oi}"]`);
          if(qtyInput) qtyInput.style.display=btn.classList.contains('selected')?'block':'none';
          if(oi===-1 && btn.classList.contains('selected')){
            wrap.querySelectorAll(`[data-pos-qty-group="${gi}"]`).forEach(input=>input.style.display='none');
          }
        });
      });
      wrap.querySelector('#posModAdd').onclick=()=>{
        const selected=[];
        let valid=true;
        groups.forEach((g,gi)=>{
          const choices=[...wrap.querySelectorAll(`[data-pos-mod-group="${gi}"].selected`)];
          const realChoices=choices.filter(btn=>+btn.getAttribute('data-pos-mod-option')!==-1);
          if(g.required && choices.length===0) valid=false;
          realChoices.forEach(btn=>{
            const oi=+btn.getAttribute('data-pos-mod-option');
            const o=g.options[oi];
            if(o!==undefined){ const directPrice=typeof o==='string'?0:(Number(o.price)||0); const pandaPrice=typeof o==='string'?0:(Number(o.pandaPrice)||0); const activePrice=(view.posOrder.channel==='Foodpanda' && pandaPrice>0)?pandaPrice:directPrice; const qtyInput=wrap.querySelector(`[data-pos-qty-group="${gi}"][data-pos-qty-option="${oi}"]`);
              const optionQty=Math.max(1,Math.floor(Number(qtyInput?.value)||1));
              selected.push({group:g.name||'Options',name:typeof o==='string'?o:o.name,price:activePrice,directPrice,pandaPrice,cost:typeof o==='string'?0:(Number(o.cost)||0),qty:optionQty}); }
          });
        });
        if(!valid){toast('Please choose all required options');return;}
        closeModal(); addPOSCartLine(m,selected);
      };
    }
  });
}

function renderPOS(){
  const cart = view.posCart;
  const o = view.posOrder;
  const categories = ["All", ...new Set([...(state.menuCategories||[]).filter(c=>c!=="All"),"DEALS"])];
  const activeCat = view.posCatFilter || "All";
  const search = String(view.posSearch||"").trim().toLowerCase();
  const items = state.menu.filter(m=>
    activeCat!=="DEALS" && (activeCat==="All" || m.category===activeCat) &&
    (!search || String(m.name||"").toLowerCase().includes(search) || String(m.category||"").toLowerCase().includes(search))
  );
  const posDeals=(activeCat==="All"||activeCat==="DEALS"?(state.deals||[]):[]).filter(d=>!search||[d.name,dealItemSummary(d),"DEALS"].join(" ").toLowerCase().includes(search));

  const opts = {
    channel:o.channel||"Direct", discountType:o.discountType||"percent", discountValue:o.discountValue||0,
    deliveryCharge:o.deliveryCharge||0, tip:o.tip||0,
    enableTax:state.settings.enableTax, taxRate:state.settings.taxRate,
    enableService:state.settings.enableService, serviceRate:state.settings.serviceChargeRate,
  };
  const totals = calcOrderTotals(cart, opts);
  const ownerOrder = !!String(o.ownerName||"").trim();
  const isPROrder = o.ownerName==='PR';
  const ownerFoodCostPreview = ownerOrder && !isPROrder ? computeCartCOGS(cart) : 0;
  const prTotalCostPreview = isPROrder ? Math.max(0,Number(computeCartCOGS(cart))||0) : 0;
  const prSplitPreview = isPROrder ? Math.round((prTotalCostPreview/2)*100)/100 : 0;
  if(ownerOrder) totals.total = 0;
  // Mobile layout shows one pane at a time: the menu, or the order ticket.
  const posPane = view.posPane==='cart' ? 'cart' : 'menu';
  const cartQty = cart.reduce((n,l)=>n+(Number(l.qty)||0),0);
  const qtyInCart = id => cart.filter(l=>!l.dealId && String(l.menuItemId)===String(id)).reduce((n,l)=>n+(Number(l.qty)||0),0);
  const dealQtyInCart = id => cart.filter(l=>String(l.dealId)===String(id)).reduce((n,l)=>n+(Number(l.qty)||0),0);

  return `
  <div class="pos-wrap pane-${posPane}">
    <div>
      <div class="pos-search-wrap" style="margin-bottom:10px;">
        <div class="field">
          <label>Search Products</label>
          <input type="search" id="posProductSearch" value="${esc(view.posSearch||"")}" placeholder="Search product name or category…" autocomplete="off">
        </div>
      </div>
      <div class="cat-filter">
        ${categories.map(c=>`<button class="cat-chip ${c===activeCat?'active':''}" data-cat="${esc(c)}">${esc(c)}</button>`).join("")}
      </div>
      <div class="menu-grid">
        ${items.map(m=>{
          const stockOk = canFulfil(m,1);
          return `<button class="menu-tile ${!m.available?'unavailable':''}" data-add-item="${m.id}" ${!m.available?'disabled':''} title="${!stockOk?'Low stock on one or more ingredients':''}">
            ${qtyInCart(m.id)?`<span class="mt-count" aria-label="${qtyInCart(m.id)} in order">${qtyInCart(m.id)}</span>`:''}
            <div class="mt-name">${esc(m.name)}</div>
            <div class="mt-cat">${esc(m.category)}${!stockOk?' · ⚠ low stock':''}</div>
            <div class="mt-price">${fmtMoney(getMenuItemPrice(m,opts.channel))}</div>
          </button>`;
        }).join("")}
        ${posDeals.map(d=>`<button class="menu-tile" data-add-deal="${esc(d.id)}" ${!dealCanFulfil(d,1)?'disabled':''} title="${!dealCanFulfil(d,1)?'Low stock or unavailable product in this deal':''}" style="border-color:rgba(255,106,42,.45);">
          ${dealQtyInCart(d.id)?`<span class="mt-count" aria-label="${dealQtyInCart(d.id)} in order">${dealQtyInCart(d.id)}</span>`:''}<div class="mt-name">${esc(d.name)}</div><div class="mt-cat">DEALS · ${esc(dealItemSummary(d))}</div><div class="mt-price">${fmtMoney(d.price)}</div>
        </button>`).join("")}
        ${!items.length&&!posDeals.length?`<div class="empty" style="grid-column:1/-1;">${search?`No products or deals found for “${esc(view.posSearch)}”.`:`No items in this category.`}</div>`:''}
      </div>
    </div>

    <div class="ticket">
      <div class="ticket-mobile-head">
        <button type="button" class="btn ghost" data-pos-pane="menu">← Add items</button>
        <div><b>Current order</b><div class="faint">${cartQty} item${cartQty===1?'':'s'} · ${fmtMoney(totals.total)}</div></div>
      </div>
      <div class="ticket-head">
        <div class="field-row">
          <div class="field"><label>Order Channel</label>
            <select id="posChannel">${getChannels().map(c=>`<option value="${c}" ${opts.channel===c?'selected':''}>${c}</option>`).join("")}</select>
          </div>
          <div class="field"><label>Order Type</label>
            <select id="posOwner">
              <option value="" ${!o.ownerName?'selected':''}>Normal Customer</option>
              ${OWNER_NAMES.map(n=>`<option value="${esc(n)}" ${o.ownerName===n?'selected':''}>${esc(n)} — Owner Order</option>`).join("")}
              <option value="PR" ${o.ownerName==='PR'?'selected':''}>PR Package — Split 50/50</option>
            </select>
          </div>
        </div>
        ${String(opts.channel||'').toLowerCase()==='foodpanda'?`<div class="field"><label>Foodpanda Platform Order Number *</label><input type="text" id="posPlatformOrderNumber" value="${esc(o.platformOrderNumber||'')}" placeholder="Enter Foodpanda order number" required></div>`:''}
        ${o.ownerName==='PR'?`<div class="foot-note" style="margin:-4px 0 10px;color:var(--accent);">PR package: only the food cost (manual Cost of Product, not selling price) is split 50/50 and added to both owners' records. It is not counted as a sale.</div>`:o.ownerName?`<div class="foot-note" style="margin:-4px 0 10px;color:var(--accent);">Owner orders are not counted as sales; only the entered product cost is recorded.</div>`:''}
        <div class="field-row">
          <div class="field"><label>Customer Name</label><input type="text" id="posCustName" list="posCustomerList" value="${esc(o.customerName||'')}" placeholder="Search or enter customer"><datalist id="posCustomerList">${(state.customers||[]).map(c=>`<option value="${esc(crmPickerLabel(c))}"></option>`).join('')}</datalist></div>
          <div class="field"><label>Phone</label><input type="tel" id="posCustPhone" value="${esc(o.customerPhone||'')}" placeholder="Optional"></div>
        </div>
        <div class="field"><label>Delivery Address</label><input type="text" id="posAddress" value="${esc(o.address||'')}" placeholder="Optional"></div>
        <div class="field"><label>Order Notes</label><input type="text" id="posNotes" value="${esc(o.notes||'')}" placeholder="e.g. ring the bell twice"></div>
        <details style="margin-top:8px;padding:0;border:1px solid var(--line);border-radius:8px;background:rgba(255,255,255,.015);">
          <summary style="padding:8px 10px;cursor:pointer;font-size:12px;color:var(--muted);user-select:none;">＋ Change order date <span style="font-size:10px;opacity:.75;">(optional — for manual/backdated orders)</span></summary>
          <div class="field" style="margin:0;padding:0 10px 10px;">
            <label style="font-size:11px;">Order Date</label>
            <input type="date" id="posOrderDate" value="${esc(o.orderDate||todayISO())}" max="${todayISO()}" style="max-width:190px;">
            <div class="foot-note" style="margin-top:4px;">Choose the date from your manual order record. Otherwise, today's date is used.</div>
          </div>
        </details>
      </div>

      <div class="ticket-lines">
        ${cart.length? cart.map((l,idx)=>`
          <div class="ticket-line">
            <div class="tl-name">${esc(l.name)}${dealContentsHTML(l,'font-size:11px;margin-top:2px;')}${(l.modifiers||[]).length?`<div class="notes" style="margin-top:2px;">${esc(l.modifiers.map(x=>x.group+': '+modifierPriceLabel(x)).join(' · '))}</div>`:''}<span class="notes">${esc(l.notes||'')}</span>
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
        ${isPROrder?`<div class="tot-row"><span>PR Package Total Cost</span><span class="num">${fmtMoney(prTotalCostPreview)}</span></div><div class="tot-row"><span>Added to Mustafa</span><span class="num">${fmtMoney(prSplitPreview)}</span></div><div class="tot-row"><span>Added to Ayaan</span><span class="num">${fmtMoney(prSplitPreview)}</span></div>`:ownerOrder?`<div class="tot-row"><span>Owner Order Retail Value</span><span class="num">${fmtMoney(totals.subtotal)}</span></div><div class="tot-row"><span>Owner Food Cost</span><span class="num">${fmtMoney(ownerFoodCostPreview)}</span></div>`:''}
        <div class="tot-row grand"><span>${ownerOrder?'Owner Total Due':'Total Due'}</span><span class="num">${fmtMoney(totals.total)}</span></div>
        ${(o.paymentMethod==='Cash' && !ownerOrder)?`
          <div class="field" style="margin-top:8px;"><label>Cash Received</label><input type="number" id="posCashReceived" value="${o.cashReceived||''}" min="0"></div>
          <div class="tot-row"><span>Change Due</span><span class="num">${fmtMoney(Math.max(0,(Number(o.cashReceived||0)-totals.total)))}</span></div>
        `:''}
      </div>

      <div class="ticket-actions">
        <button class="btn primary" id="placeOrderBtn" ${!cart.length?'disabled':''}>Place Order → Send to Kitchen</button>
        <button class="btn ghost" id="clearCartBtn" ${!cart.length?'disabled':''}>Clear Order</button>
      </div>
    </div>
    <div class="pos-mobile-bar">
      <div class="pmb-info"><b>${cartQty?`${cartQty} item${cartQty===1?'':'s'}`:'No items yet'}</b><span>${fmtMoney(totals.total)}</span></div>
      <button type="button" class="btn primary" data-pos-pane="cart">Review order →</button>
    </div>
  </div>`;
}
// A product counts as a drink or dip by its menu category (the name is only
// checked for products that have no category).
function dealChoiceKind(m){
  const cat=String(m?.category||'').trim().toLowerCase();
  const text=(!cat||cat==='uncategorized')?String(m?.name||'').toLowerCase():cat;
  if(/\b(dips?|sauces?)\b/.test(text)) return 'Dip';
  if(/\b(drinks?|beverages?|sodas?)\b/.test(text)) return 'Drink';
  return '';
}
// One slot for every drink and dip included in the deal (quantity 2 = 2 slots).
function dealChoiceSlots(deal){
  const slots=[];
  const allowedDrinks=(deal.beverageOptions||[]).map(String);
  const available=(kind)=>(state.menu||[]).filter(m=>m.available!==false && dealChoiceKind(m)===kind);
  const drinkOptions=()=>{ const list=(state.menu||[]).filter(m=>m.available!==false && allowedDrinks.includes(String(m.id))); return list.length?list:available('Drink'); };
  (deal.items||[]).forEach(line=>{
    const m=getMenuItem(line.menuItemId), kind=dealChoiceKind(m);
    if(!kind) return;
    for(let i=0;i<(Number(line.qty)||0);i++) slots.push({kind,options:kind==='Drink'?drinkOptions():available('Dip')});
  });
  // Older deals that only have a list of beverage choices still ask for one.
  if(!slots.some(x=>x.kind==='Drink') && allowedDrinks.length){
    const options=(state.menu||[]).filter(m=>m.available!==false && allowedDrinks.includes(String(m.id)));
    if(options.length) slots.push({kind:'Drink',options});
  }
  return slots;
}
function addDealToCart(deal, chosen){
  const products=new Map(); // menu item id -> {item, qty}
  const include=(m,qty,id)=>{ const key=String(m?.id||id); const p=products.get(key)||{item:m,qty:0}; p.qty+=qty; products.set(key,p); };
  // Fixed products of the deal; its drinks and dips come from the choices.
  (deal.items||[]).forEach(line=>{ const m=getMenuItem(line.menuItemId); if(!dealChoiceKind(m)) include(m,Number(line.qty)||0,line.menuItemId); });
  (chosen||[]).forEach(m=>include(m,1));
  const list=[...products.values()];
  const snapshot=list.map(p=>({name:p.item?.name||"Deal product",qty:p.qty,recipe:JSON.parse(JSON.stringify(p.item?.recipe||[]))}));
  const cost=list.reduce((sum,p)=>sum+(p.item?menuItemFoodCost(p.item):0)*p.qty,0);
  view.posCart.push({dealId:deal.id,menuItemId:"",name:deal.name,dealSnapshot:snapshot,dealCostSnapshot:cost,basePrice:Number(deal.price)||0,price:Number(deal.price)||0,qty:1,notes:"",modifiers:[]});
  render();
}
function openDealChoicePicker(deal, slots){
  const missing=slots.find(x=>!x.options.length);
  if(missing){toast('No available '+missing.kind.toLowerCase()+' products in the menu.');return;}
  const count=kind=>slots.filter(x=>x.kind===kind).length;
  const summary=['Drink','Dip'].filter(count).map(k=>count(k)+' '+k.toLowerCase()+(count(k)>1?'s':'')).join(' and ');
  const seen={};
  openModal({title:"Choose "+summary+" — "+deal.name,wide:true,
    body:`<div class="foot-note" style="margin-bottom:12px;">This deal includes ${summary}. Select each one.</div>`+
      slots.map((slot,i)=>{ seen[slot.kind]=(seen[slot.kind]||0)+1;
        return `<div class="field"><label>${slot.kind} ${seen[slot.kind]} of ${count(slot.kind)}</label><select data-deal-slot="${i}">${slot.options.length>1?'<option value="">— Select —</option>':''}${slot.options.map(m=>`<option value="${esc(m.id)}">${esc(m.name)}</option>`).join('')}</select></div>`;
      }).join(''),
    foot:`<button class="btn ghost" id="cancelDealChoice">Cancel</button><button class="btn primary" id="confirmDealChoice">Add Deal to Order</button>`,
    onMount:wrap=>{
      wrap.querySelector('#cancelDealChoice').onclick=closeModal;
      wrap.querySelector('#confirmDealChoice').onclick=()=>{
        const chosen=slots.map((slot,i)=>{ const id=wrap.querySelector(`[data-deal-slot="${i}"]`)?.value; return slot.options.find(m=>String(m.id)===String(id)); });
        if(chosen.some(m=>!m)){toast('Choose every drink and dip first.');return;}
        closeModal();addDealToCart(deal,chosen);
      };
    }
  });
}

function bindPOSEvents(app){
  app.querySelectorAll('[data-pos-pane]').forEach(el=>el.onclick=()=>{ view.posPane=el.getAttribute('data-pos-pane')==='cart'?'cart':'menu'; render(); });
  app.querySelectorAll('[data-cat]').forEach(el=>el.onclick=()=>{ view.posCatFilter = el.getAttribute('data-cat'); render(); });
  const posSearch = document.getElementById('posProductSearch');
  if(posSearch){
    posSearch.oninput = ()=>{
      view.posSearch = posSearch.value;
      const value = posSearch.value;
      render();
      const next = document.getElementById('posProductSearch');
      if(next){ next.focus(); next.setSelectionRange(value.length,value.length); }
    };
  }
  app.querySelectorAll('[data-add-deal]').forEach(el=>el.onclick=()=>{
    const d=getDeal(el.getAttribute('data-add-deal'));
    if(!d || !dealCanFulfil(d,1)) { toast("Deal unavailable: check product availability and stock."); return; }
    const slots=dealChoiceSlots(d);
    if(slots.length){ openDealChoicePicker(d,slots); return; }
    addDealToCart(d,[]);
  });
  app.querySelectorAll('[data-add-item]').forEach(el=>el.onclick=()=>{
    const m = getMenuItem(el.getAttribute('data-add-item'));
    if(!m || !m.available) return;
    const groups=getModifierGroupsForItem(m);
    const hasCustomizationEnabled = m.customizationEnabled===true && (m.enableSpices!==false || m.enableAddons===true);
    if(hasCustomizationEnabled){ openPOSModifierModal(m); return; }
    addPOSCartLine(m,[]);
  });
  app.querySelectorAll('[data-qty-inc]').forEach(el=>el.onclick=()=>{ view.posCart[+el.getAttribute('data-qty-inc')].qty++; render(); });
  app.querySelectorAll('[data-qty-dec]').forEach(el=>el.onclick=()=>{
    const idx=+el.getAttribute('data-qty-dec'); view.posCart[idx].qty--; if(view.posCart[idx].qty<=0) view.posCart.splice(idx,1); render();
  });
  app.querySelectorAll('[data-remove-line]').forEach(el=>el.onclick=()=>{ view.posCart.splice(+el.getAttribute('data-remove-line'),1); render(); });
  app.querySelectorAll('[data-line-note]').forEach(el=>el.onchange=()=>{ view.posCart[+el.getAttribute('data-line-note')].notes = el.value; });

  const bind=(id,key,transform)=>{ const el=document.getElementById(id); if(el) el.onchange=()=>{ view.posOrder[key] = transform?transform(el.value):el.value; render(); }; };
  const channelEl=document.getElementById('posChannel');
  if(channelEl) channelEl.onchange=()=>{
    const channel=channelEl.value;
    view.posOrder.channel=channel;
    // Foodpanda orders should be recorded against the platform settlement,
    // unless this is an owner/PR order with its own payment handling.
    if(String(channel).trim().toLowerCase()==='foodpanda' && !view.posOrder.ownerName){
      view.posOrder.paymentMethod='Foodpanda/Platform';
    }
    view.posCart.forEach(line=>{
      const m=getMenuItem(line.menuItemId);
      if(m) (line.modifiers||[]).forEach(x=>{ x.price=(channel==='Foodpanda' && Number(x.pandaPrice)>0)?Number(x.pandaPrice):(Number(x.directPrice??x.price)||0); });
      if(m) line.price=getMenuItemPrice(m,channel)+(line.modifiers||[]).reduce((sum,x)=>sum+((channel==='Foodpanda' && Number(x.pandaPrice)>0)?Number(x.pandaPrice):(Number(x.directPrice??x.price)||0))*(Number(x.qty)||1),0);
    });
    render();
  };
  bind('posPlatformOrderNumber','platformOrderNumber');
  bind('posCustName','customerName'); bind('posCustPhone','customerPhone');
  const posCustomerName=document.getElementById('posCustName');
  const posCustomerPhone=document.getElementById('posCustPhone');
  const fillExistingCustomer=(match)=>{
    if(!match)return;
    view.posOrder.customerId=match.id;
    view.posOrder.customerName=match.name||view.posOrder.customerName||'';
    view.posOrder.customerPhone=match.phone||view.posOrder.customerPhone||'';
    view.posOrder.address=match.address||view.posOrder.address||'';
    render();
  };
  if(posCustomerName) posCustomerName.onchange=()=>{
    const typed=posCustomerName.value;
    // A suggestion ("Name · phone") identifies one customer exactly.
    let match=(state.customers||[]).find(c=>crmPickerLabel(c)===typed.trim());
    // A plain name only auto-fills when exactly one customer has that name.
    if(!match){
      const key=crmNameKey(typed);
      const same=key?(state.customers||[]).filter(c=>crmNameKey(c.name)===key):[];
      if(same.length===1) match=same[0];
      else if(same.length>1) toast(same.length+' customers are named '+typed.trim()+'. Pick one from the list or enter the phone number.');
    }
    if(match) fillExistingCustomer(match); else {view.posOrder.customerId='';view.posOrder.customerName=typed;}
    if(!match) render();
  };
  if(posCustomerPhone) posCustomerPhone.onchange=()=>{
    const key=crmPhoneKey(posCustomerPhone.value);
    const match=key?(state.customers||[]).find(c=>crmPhoneKey(c.phone)===key):null;
    if(match) fillExistingCustomer(match); else {view.posOrder.customerId='';view.posOrder.customerPhone=posCustomerPhone.value;}
    if(!match) render();
  };
  bind('posOwner','ownerName');
  const ownerEl=document.getElementById('posOwner');
  if(ownerEl) ownerEl.onchange=()=>{
    view.posOrder.ownerName=ownerEl.value;
    if(ownerEl.value) view.posOrder.paymentMethod="Owner / No Charge";
    else if(view.posOrder.paymentMethod==="Owner / No Charge") view.posOrder.paymentMethod="Cash";
    render();
  };
  bind('posAddress','address'); bind('posNotes','notes');
  bind('posOrderDate','orderDate');
  bind('posDiscType','discountType');
  bind('posDiscVal','discountValue',Number); bind('posDelivery','deliveryCharge',Number);
  bind('posTip','tip',Number); bind('posPayment','paymentMethod'); bind('posCashReceived','cashReceived',Number);

  const clearBtn = document.getElementById('clearCartBtn');
  if(clearBtn) clearBtn.onclick = ()=>{ view.posCart=[]; view.posOrder={}; view.posPane='menu'; render(); };

  const placeBtn = document.getElementById('placeOrderBtn');
  if(placeBtn) placeBtn.onclick = ()=>placeOrder();
}
let orderSubmissionInProgress=false;
async function placeOrder(){
  if(orderSubmissionInProgress) return;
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
  const selectedOrderType=String(o.ownerName||"").trim();
  const isPROrder=selectedOrderType==='PR';
  const ownerName=selectedOrderType;
  const isOwnerOrder=OWNER_NAMES.includes(ownerName);
  // PR owner accounts must use the manually entered product food cost (or
  // recipe/deal cost fallback), never the menu selling price.
  let prTotalValue=0;
  let prShare=0;
  if(isOwnerOrder || isPROrder) totals.total=0;
  const enteredOrderDate=String(o.orderDate||todayISO());
  const enteredOrderTime=localTimeInputValue();
  if(!/^\d{4}-\d{2}-\d{2}$/.test(enteredOrderDate)){
    toast('Enter a valid order date.'); return;
  }
  if(enteredOrderDate>todayISO()){
    toast('Order date cannot be in the future.'); return;
  }
  if(String(opts.channel).toLowerCase()==='foodpanda' && !String(o.platformOrderNumber||'').trim()){toast('Enter the Foodpanda platform order number.');return;}
  if(!isOwnerOrder && !isPROrder && String(o.paymentMethod||"Cash")==="Credit" && !String(o.customerName||"").trim()){toast('Enter the customer name before saving a credit order.');return;}
  // Snapshot before nextOrderNumber() advances the counter, so a failed save
  // rolls the counter back too and no order number is skipped.
  const previousState=JSON.parse(JSON.stringify(state));
  const order = {
    id:uid('ord'), orderNumber:nextOrderNumber(), date:enteredOrderDate, time:enteredOrderTime,
    enteredAt:new Date().toISOString(), entryType:(enteredOrderDate!==todayISO()?'Backdated':'POS'),
    channel:opts.channel, platformOrderNumber:String(o.platformOrderNumber||'').trim(), ownerName, orderType:isPROrder?'PR':(isOwnerOrder?'Owner':''), prTotalValue, prShare, customerId:o.customerId||"", customerName:o.customerName||"", customerPhone:o.customerPhone||"",
    address:o.address||"", notes:o.notes||"", paymentMethod:(isOwnerOrder||isPROrder)?"Owner / No Charge":(o.paymentMethod||"Cash"),
    items: cart.map(l=>{
      const d=l.dealId?getDeal(l.dealId):null;
      return {menuItemId:l.menuItemId||"",dealId:l.dealId||"",name:l.name,price:l.price,qty:l.qty,notes:l.notes||"",modifiers:l.modifiers||[],
        beverageSelection:l.beverageSelection||"",
        dealCostSnapshot:d?(Number.isFinite(Number(l.dealCostSnapshot))?Number(l.dealCostSnapshot):dealCost(d)):undefined,
        dealSnapshot:d?(l.dealSnapshot|| (d.items||[]).map(line=>{const m=getMenuItem(line.menuItemId);return {name:m?.name||"Deal product",qty:Number(line.qty)||0,recipe:JSON.parse(JSON.stringify(m?.recipe||[]))};})).map(line=>JSON.parse(JSON.stringify(line))):undefined};
    }),
    discountType:opts.discountType, discountValue:opts.discountValue,
    subtotal:totals.subtotal, discountAmount:totals.discountAmount, commission:totals.commission,
    taxAmount:totals.taxAmount, serviceAmount:totals.serviceAmount, deliveryCharge:totals.deliveryCharge,
    tip:totals.tip, total:totals.total, status:"Accepted", inventoryDeducted:false, cogs:0,
    ownerCost:0, cashReceived:isOwnerOrder?0:(o.cashReceived||0)
  };
  // Save the order synchronously before telling the cashier it reached the kitchen.
  // A failed save restores the previous in-memory state and keeps the POS cart intact.
  orderSubmissionInProgress=true;
  const placeBtn=document.getElementById('placeOrderBtn');
  if(placeBtn){ placeBtn.disabled=true; placeBtn.textContent='Saving Order…'; }
  try{
    deductInventoryForOrder(order);
    if(isOwnerOrder) order.ownerCost=Number(order.cogs)||0;
    if(isPROrder){
      // computeOrderCOGS uses menuItemFoodCost(), which prioritizes the
      // manually entered Cost of Product, and dealCostSnapshot for deals.
      prTotalValue=Math.max(0,Number(order.cogs)||0);
      prShare=Math.round((prTotalValue/2)*100)/100;
      order.prTotalValue=prTotalValue;
      order.prShare=prShare;
      order.ownerCost=prTotalValue;
    }
    crmUpsertFromOrder(order);
    state.orders.unshift(order);
    if(order.paymentMethod==="Credit"){state.credits||=[];state.credits.unshift({id:uid('credit'),orderId:String(order.id),orderNumber:order.orderNumber,name:String(order.customerName||'').trim(),phone:String(order.customerPhone||''),reference:String(order.notes||''),createdDate:order.date,createdTime:order.time,amount:Number(order.total)||0,paid:0,balance:Number(order.total)||0,payments:[]});}
    const savedCart=JSON.parse(JSON.stringify(view.posCart));
    const savedOrderForm=JSON.parse(JSON.stringify(view.posOrder));
    const saved=await persist(false);
    if(!saved || saved.ok!==true){
      state=previousState;
      view.posCart=savedCart;
      view.posOrder=savedOrderForm;
      render();
      toast('Order was NOT saved: '+(saved?.error||'database did not confirm the save.'));
      return;
    }
    // Verify from a fresh server read, not just the in-memory response to the write.
    const verified=await api('state');
    const confirmed=verified?.ok===true && Array.isArray(verified.state?.orders) && verified.state.orders.some(x=>String(x.id)===String(order.id));
    if(!confirmed){
      view.posCart=savedCart;
      view.posOrder=savedOrderForm;
      render();
      toast('Save was sent, but the server could not confirm this order in Order History. Check the database/API file path.');
      return;
    }
    view.posCart=[]; view.posOrder={}; view.posPane='menu';
    const savedOrder=state.orders.find(x=>String(x.id)===String(order.id))||order;
    render();
    toast('Order '+savedOrder.orderNumber+' accepted and saved');
    if(state.settings.autoPrintReceipt!==false){
      // window.print() pauses this sequence until the current print dialog/job
      // is handed off, so the customer slip and kitchen KOT print separately.
      setTimeout(()=>{
        printDoc(receiptHTML(savedOrder));
        setTimeout(()=>printDoc(kotHTML(savedOrder)),1000);
      },80);
    }
    openOrderModal(savedOrder.id);
  }catch(err){
    state=previousState;
    render();
    console.error('Order save failed:',err);
    toast('Order was NOT saved. Please try again.');
  }finally{
    orderSubmissionInProgress=false;
  }
}

/* ---- Order deletion ---- */
async function deleteOrder(id){
  // HTML data attributes always return strings; database/state IDs may be numbers.
  const order = (state.orders||[]).find(o=>String(o.id)===String(id));
  if(!order){
    toast("Order not found. Refresh Order History and try again.");
    return;
  }
  const orderId = order.id;
  const orderNumber = order.orderNumber || ("Order "+orderId);
  const settledIn=(state.platformSettlements||[]).filter(r=>
    (r.allocations && Object.prototype.hasOwnProperty.call(r.allocations,String(orderId))) ||
    (r.orderIds||[]).map(String).includes(String(orderId)));
  const settlementNote=settledIn.length
    ? `\n\nThis order is part of ${settledIn.length} recorded Foodpanda payout${settledIn.length===1?'':'s'}. The payout record and the money received stay as they are; only this order's share is removed from it.`
    : '';
  const ok = confirm(`Delete ${orderNumber} permanently?\n\nThis will remove it from Order History and restore any inventory deducted for this order. This cannot be undone.${settlementNote}`);
  if(!ok) return;

  // Snapshot before changing anything so a failed database save can be rolled back.
  const previousState = JSON.stringify(state);
  const previousOrder = order;
  if(serverSaveTimer){ clearTimeout(serverSaveTimer); serverSaveTimer=null; }

  try{
    if(previousOrder.inventoryDeducted) restoreInventoryForOrder(previousOrder);
    // Drop this order's share from any Foodpanda payout record that covered it.
    settledIn.forEach(r=>{
      if(r.allocations) delete r.allocations[String(orderId)];
      if(Array.isArray(r.orderIds)) r.orderIds=r.orderIds.filter(x=>String(x)!==String(orderId));
    });
    state.orders = (state.orders||[]).filter(o=>String(o.id)!==String(orderId));
    render();

    // Wait for MySQL confirmation; never report success before the save completes.
    const saved = await persist(false);
    if(!saved){
      state = JSON.parse(previousState);
      render();
      toast(`Could not delete ${orderNumber}. Database save failed; the order was restored.`);
      return;
    }

    closeModal();
    render();
    toast(`${orderNumber} deleted successfully. Inventory restored where applicable.`);
  }catch(err){
    state = JSON.parse(previousState);
    render();
    console.error("Order deletion failed:",err);
    toast(`Could not delete ${orderNumber}. The order was restored.`);
  }
}

/* Cancel an order while preserving its food cost as a recorded loss when it was already prepared. */
async function cancelOrder(id, prepared){
  const order=(state.orders||[]).find(o=>String(o.id)===String(id));
  if(!order){toast("Order not found. Refresh Order History and try again.");return;}
  if(order.status==="Cancelled"){toast("This order is already cancelled.");return;}
  const orderNumber=order.orderNumber||("Order "+order.id);
  const prompt=prepared
    ? `Cancel ${orderNumber} as PREPARED / FOOD WASTED?\n\nThe order will be marked Cancelled. Ingredients will NOT be restocked because the food has already been prepared. Its product/ingredient cost will be recorded as a cancellation loss.`
    : `Cancel ${orderNumber} as NOT PREPARED?\n\nThe order will be marked Cancelled and deducted ingredients will be returned to inventory.`;
  if(!confirm(prompt)) return;

  const previousState=JSON.stringify(state);
  if(serverSaveTimer){clearTimeout(serverSaveTimer);serverSaveTimer=null;}
  try{
    if(prepared){
      // Keep the COGS snapshot saved when the order was accepted. Only older
      // records without a COGS value need a fallback calculation.
      if(order.cogs===undefined || order.cogs===null || order.cogs===""){
        order.cogs=computeOrderCOGS(order);
      }
      order.cancellationType="prepared";
      order.cancellationCost=Math.max(0,Number(order.cogs)||0);
      order.cancellationDate=todayISO();
      order.cancellationTime=nowTimeStr();
      order.cancellationNote="Food prepared; customer cancelled; recorded as food loss.";
      // Deliberately do not call restoreInventoryForOrder().
    }else{
      if(order.inventoryDeducted) restoreInventoryForOrder(order);
      order.cancellationType="not_prepared";
      order.cancellationCost=0;
      order.cancellationDate=todayISO();
      order.cancellationTime=nowTimeStr();
      order.cancellationNote="Not prepared; ingredients restocked.";
    }
    order.status="Cancelled";
    render();
    const saved=await persist(false);
    if(!saved){
      state=JSON.parse(previousState);
      render();
      toast(`Could not cancel ${orderNumber}. Database save failed; the order was restored.`);
      return;
    }
    closeModal();
    render();
    toast(prepared
      ? `${orderNumber} cancelled. Food loss recorded: ${fmtMoney(order.cancellationCost)}`
      : `${orderNumber} cancelled and deducted ingredients restocked.`);
  }catch(err){
    state=JSON.parse(previousState);
    render();
    console.error("Order cancellation failed:",err);
    toast(`Could not cancel ${orderNumber}. The order was restored.`);
  }
}

/* ---- Order modal / history ---- */
function openOrderModal(id){
  const order = (state.orders||[]).find(o=>String(o.id)===String(id));
  if(!order) return;
  openModal({
    title:"Order "+order.orderNumber, wide:true,
    body:orderDetailHTML(order),
    foot:`<button class="btn ghost" id="modalCancelClose">Close</button><button class="btn ghost" id="reprintKotBtn">Print KOT</button><button class="btn primary" id="reprintReceiptBtn">Print Customer Slip</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#modalCancelClose').onclick=closeModal;
      wrap.querySelector('#reprintReceiptBtn').onclick=()=>printDoc(receiptHTML(order));
      wrap.querySelector('#reprintKotBtn').onclick=()=>printDoc(kotHTML(order));
      const preparedCancelBtn=wrap.querySelector('[data-cancel-prepared-order]');
      if(preparedCancelBtn) preparedCancelBtn.onclick=()=>cancelOrder(id,true);
      const unpreparedCancelBtn=wrap.querySelector('[data-cancel-unprepared-order]');
      if(unpreparedCancelBtn) unpreparedCancelBtn.onclick=()=>cancelOrder(id,false);
      const deleteBtn = wrap.querySelector('[data-delete-order]');
      if(deleteBtn) deleteBtn.onclick=()=>deleteOrder(id);
    }
  });
}
function bindOrdersEvents(app){
  const bind=(id,key)=>{ const el=document.getElementById(id); if(el) el.oninput=()=>{ view.ordersFilter[key]=el.value; render(); }; };
  bind('ordSearch','q'); bind('ordChannel','channel'); bind('ordPayment','payment'); bind('ordStatus','status');
  ['ordFrom','ordTo'].forEach(id=>{
    const el=document.getElementById(id);
    if(el) el.onchange=()=>{
      view.ordersFilter.range='custom';
      view.ordersFilter[id==='ordFrom'?'from':'to']=el.value;
      render();
    };
  });
  app.querySelectorAll('[data-ord-range]').forEach(btn=>btn.onclick=()=>{
    const range=btn.getAttribute('data-ord-range');
    const f=view.ordersFilter;
    f.range=range;
    if(range==='today'){
      const today=localISODate();
      f.from=today; f.to=today;
    }else if(range==='week'){
      f.from=orderWeekStartISO(); f.to=localISODate();
    }else if(range==='all'){
      f.from=''; f.to='';
    }
    render();
  });
  const refreshBtn=document.getElementById('refreshOrdersBtn');
  if(refreshBtn) refreshBtn.onclick=async()=>{
    refreshBtn.disabled=true;
    refreshBtn.textContent='Refreshing…';
    const ok=await loadState();
    if(ok){ render(); toast('Order History refreshed from MySQL'); }
    else { refreshBtn.disabled=false; refreshBtn.textContent='↻ Refresh'; toast('Could not refresh orders. Check the database connection.'); }
  };
}

/* ---- Menu ---- */
function bindMenuEvents(app){
  const addBtn = document.getElementById('addMenuItemBtn');
  if(addBtn) addBtn.onclick = ()=>openMenuModal({available:true, recipe:[], category:(view.menuCatFilter&&view.menuCatFilter!=="All")?view.menuCatFilter:(state.menuCategories||[])[0]||"Uncategorized"});

  const search=document.getElementById('menuSearch');
  if(search){
    search.oninput=()=>{ view.menuSearch=search.value; render(); const el=document.getElementById('menuSearch'); if(el){ el.focus(); el.setSelectionRange(el.value.length,el.value.length); } };
  }
  app.querySelectorAll('[data-menu-cat]').forEach(el=>el.onclick=()=>{ view.menuCatFilter=el.getAttribute('data-menu-cat'); render(); });

  const addCat=document.getElementById('addMenuCategoryBtn');
  if(addCat) addCat.onclick=()=>{
    const name=prompt('Enter the new product category name:','');
    const c=String(name||'').trim();
    if(!c || c.toLowerCase()==='all') { if(c) toast('“All” is reserved'); return; }
    if((state.menuCategories||[]).some(x=>x.toLowerCase()===c.toLowerCase())){ toast('Category already exists'); return; }
    view.menuCatFilter=c;
    mutate(()=>{ state.menuCategories ||= []; state.menuCategories.push(c); });
    toast('Category added');
  };

  app.querySelectorAll('[data-edit-menu-cat]').forEach(el=>el.onclick=()=>{
    const old=el.getAttribute('data-edit-menu-cat');
    const name=prompt('Edit category name:',old);
    const c=String(name||'').trim();
    if(!c || c===old) return;
    if(c.toLowerCase()==='all'){ toast('“All” is reserved'); return; }
    if((state.menuCategories||[]).some(x=>x!==old && x.toLowerCase()===c.toLowerCase())){ toast('Category already exists'); return; }
    if(view.menuCatFilter===old) view.menuCatFilter=c;
    if(view.posCatFilter===old) view.posCatFilter=c;
    mutate(()=>{
      const idx=state.menuCategories.indexOf(old);
      if(idx>=0) state.menuCategories[idx]=c;
      state.menu.forEach(m=>{ if(m.category===old) m.category=c; });
    });
    toast('Category updated');
  });

  app.querySelectorAll('[data-delete-menu-cat]').forEach(el=>el.onclick=()=>{
    const cat=el.getAttribute('data-delete-menu-cat');
    const used=state.menu.filter(m=>m.category===cat).length;
    const msg=used ? `Delete "${cat}"? ${used} product${used===1?' uses':'s use'} this category and will be moved to "Uncategorized".` : `Delete category "${cat}"?`;
    if(!confirm(msg)) return;
    if(view.menuCatFilter===cat) view.menuCatFilter="All";
    if(view.posCatFilter===cat) view.posCatFilter="All";
    mutate(()=>{
      state.menuCategories=(state.menuCategories||[]).filter(c=>c!==cat);
      if(used) state.menu.forEach(m=>{ if(m.category===cat) m.category="Uncategorized"; });
      if(used && !state.menuCategories.includes("Uncategorized")) state.menuCategories.push("Uncategorized");
    });
    toast('Category deleted');
  });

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
        const costInput=wrap.querySelector('#mfCostPrice');
        const costPrice=costInput && costInput.value!=='' ? Math.max(0,Number(costInput.value)||0) : cost;
        const pandaPrice=Number(wrap.querySelector('#mfFoodpandaPrice')?.value)||0;
        const plat=getPlatform('Foodpanda');
        let pandaCommission=pandaPrice*(Number(plat.commissionPercent)||0)/100+(Number(plat.fixedCommission)||0);
        if(Number(plat.taxOnCommission)>0) pandaCommission+=pandaCommission*(Number(plat.taxOnCommission)/100);
        const preview = wrap.querySelector('#mfCostPreview');
        const profitPreview=wrap.querySelector('#mfProfitPreview');
        if(preview) preview.textContent = `Recipe ingredient estimate: ${fmtMoney(cost)} · Manual product cost: ${fmtMoney(costPrice)}`;
        if(profitPreview) profitPreview.textContent = `Direct profit: ${fmtMoney(price-costPrice)} · Foodpanda commission: ${fmtMoney(pandaCommission)} · Foodpanda profit after commission: ${fmtMoney(pandaPrice-costPrice-pandaCommission)}`;
      }
      function syncDomToDraft(){
        const rows = [];
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          const ingredientId=row.querySelector('.rIng').value, ing=getIngredient(ingredientId); rows.push({ingredientId, qty:Number(row.querySelector('.rQty').value)||0, unit:ing?ing.unit:row.querySelector('.rUnit').value});
        });
        draft.recipe = rows;
      }
      function syncGlobalModifiersFromWrap(){
        const groups=[];
        wrap.querySelectorAll('#productGlobalModifierGroups [data-modifier-group-idx]').forEach(row=>{
          const options=[];
          row.querySelectorAll('.modifier-option-row').forEach(or=>{
            const name=or.querySelector('.moName')?.value.trim();
            if(name) options.push({name, price:Math.max(0,Number(or.querySelector('.moPrice')?.value)||0), cost:Math.max(0,Number(or.querySelector('.moCost')?.value)||0), pandaPrice:Math.max(0,Number(or.querySelector('.moPandaPrice')?.value)||0)});
          });
          const name=row.querySelector('.mgName')?.value.trim();
          if(name) groups.push({name, type:row.querySelector('.mgType')?.value||'spices', required:!!row.querySelector('.mgRequired')?.checked, multi:row.querySelector('.mgMulti')?.value==='multi', options});
        });
        state.settings.globalModifierGroups=groups;
      }
      function redrawModifierGroups(focusSelector){
        const host=wrap.querySelector('#productGlobalModifierGroups');
        if(!host) return;
        const groups=state.settings.globalModifierGroups||[];
        host.innerHTML=groups.length?groups.map((g,i)=>modifierGroupRowHTML(g,i)).join(''):'<div class="empty" style="padding:12px 0;">No customization sections yet. Add one such as Spices or Add-ons.</div>';
        bindGlobalModifierEventsInMenu();
        if(focusSelector) host.querySelector(focusSelector)?.focus();
      }
      function bindGlobalModifierEventsInMenu(){
        wrap.querySelectorAll('#productGlobalModifierGroups [data-remove-modifier-group]').forEach(btn=>btn.onclick=()=>{
          syncGlobalModifiersFromWrap();
          const idx=+btn.getAttribute('data-remove-modifier-group');
          state.settings.globalModifierGroups.splice(idx,1);
          redrawModifierGroups();
        });
        wrap.querySelectorAll('#productGlobalModifierGroups [data-remove-modifier-option]').forEach(btn=>btn.onclick=()=>{
          syncGlobalModifiersFromWrap();
          const group=+btn.closest('[data-modifier-group-idx]').getAttribute('data-modifier-group-idx');
          const option=+btn.getAttribute('data-remove-modifier-option');
          if(state.settings.globalModifierGroups[group]) state.settings.globalModifierGroups[group].options.splice(option,1);
          redrawModifierGroups();
        });
        wrap.querySelectorAll('#productGlobalModifierGroups [data-add-modifier-option]').forEach(btn=>btn.onclick=()=>{
          syncGlobalModifiersFromWrap();
          const group=+btn.getAttribute('data-add-modifier-option');
          if(state.settings.globalModifierGroups[group]) state.settings.globalModifierGroups[group].options.push({name:'',price:0,cost:0});
          redrawModifierGroups(`#productGlobalModifierGroups [data-modifier-group-idx="${group}"] .moName:last-of-type`);
        });
        const addSection=()=>{
          syncGlobalModifiersFromWrap();
          // A section's Type selector determines whether it is Spices or Add-ons.
          // Product checkboxes independently decide which types appear at order time.
          state.settings.globalModifierGroups.push({name:'',type:'spices',required:false,multi:false,options:[{name:'',price:0,cost:0,pandaPrice:0}]});
          redrawModifierGroups();
          const rows=wrap.querySelectorAll('#productGlobalModifierGroups .modifier-group-row');
          const last=rows[rows.length-1];
          if(last) last.querySelector('.mgName')?.focus();
        };
        const addGroup=wrap.querySelector('#addProductModifierGroupBtn');
        if(addGroup) addGroup.onclick=addSection;
      }
      bindGlobalModifierEventsInMenu();

      function bindRecipeRowEvents(){
        wrap.querySelectorAll('[data-remove-recipe-line]').forEach(btn=>btn.onclick=()=>{
          syncDomToDraft();
          const idx=+btn.getAttribute('data-remove-recipe-line'); draft.recipe.splice(idx,1); rebuildRows();
        });
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>bindRecipeIngredientPicker(row,refreshCostPreview));
        wrap.querySelectorAll('.rQty').forEach(inp=>inp.addEventListener('input',refreshCostPreview));
      }
      function rebuildRows(){
        wrap.querySelector('#recipeRows').innerHTML = draft.recipe.map((r,idx)=>recipeRowHTML(r,idx)).join("");
        bindRecipeRowEvents(); refreshCostPreview();
      }
      wrap.querySelector('#addRecipeLineBtn').onclick=()=>{
        syncDomToDraft();
        if(!state.ingredients.length){toast('Add ingredients in Inventory first.');return;}
        draft.recipe.push({ingredientId:state.ingredients[0].id, qty:0, unit:state.ingredients[0].unit});
        rebuildRows();
      };
      ['#mfPrice','#mfFoodpandaPrice','#mfCostPrice'].forEach(sel=>wrap.querySelector(sel)?.addEventListener('input',refreshCostPreview));
      bindRecipeRowEvents(); refreshCostPreview();
      wrap.querySelector('#mCancel').onclick = closeModal;
      wrap.querySelector('#mSave').onclick = ()=>{
        syncGlobalModifiersFromWrap();
        const name = wrap.querySelector('#mfName').value.trim();
        if(!name){ toast("Item name is required"); return; }
        const recipe = [];
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          const ingredientId=row.querySelector('.rIng').value, ing=getIngredient(ingredientId); recipe.push({ingredientId, qty:Number(row.querySelector('.rQty').value)||0, unit:ing?ing.unit:row.querySelector('.rUnit').value});
        });
        const category = wrap.querySelector('#mfCategory').value.trim()||"Uncategorized";
        const payload = {
          name, category,
          description:wrap.querySelector('#mfDesc').value, price:Number(wrap.querySelector('#mfPrice').value)||0, foodpandaPrice:Number(wrap.querySelector('#mfFoodpandaPrice')?.value)||Number(wrap.querySelector('#mfPrice').value)||0, costPrice:Math.max(0,Number(wrap.querySelector('#mfCostPrice')?.value)||0),
          available: wrap.querySelector('#mfAvail').value==="1", prepNotes:wrap.querySelector('#mfPrep').value, recipe,
          customizationEnabled: !!wrap.querySelector('#mfCustomizationEnabled')?.checked,
          enableSpices: !!wrap.querySelector('#mfEnableSpices')?.checked,
          enableAddons: !!wrap.querySelector('#mfEnableAddons')?.checked,
          // Keep old modifierGroups field for backward compatibility, but the POS
          // now reads the shared global groups whenever customization is enabled.
          modifierGroups: Array.isArray(draft.modifierGroups)?draft.modifierGroups:[]
        };
        mutate(()=>{
          state.menuCategories ||= [];
          if(!state.menuCategories.some(c=>c.toLowerCase()===category.toLowerCase())) state.menuCategories.push(category);
          if(isNew){ payload.id=uid('menu'); state.menu.push(payload); }
          else Object.assign(getMenuItem(item.id), payload);
        });
        closeModal(); toast("Menu item saved");
      };
    }
  });
}

/* ---- Recipes ---- */
function bindProductionEvents(app){
  const addBtn=document.getElementById('addProductionBtn');if(addBtn)addBtn.onclick=()=>openProductionModal(null);
  const search=document.getElementById('productionRecipeSearch');
  const results=document.getElementById('productionRecipeSearchResults');
  if(search&&results){
    const recipes=(state.productionRecipes||[]).map(r=>{const out=getIngredient(r.outputIngredientId);return {id:String(r.id),name:String(r.name||''),output:String(out?out.name:''),text:`${r.name||''} ${out?out.name:''}`.toLowerCase()};});
    let highlighted=-1;
    const renderResults=()=>{
      const q=search.value.trim().toLowerCase();
      const matches=q?recipes.filter(r=>r.text.includes(q)):[];
      if(!matches.length){results.innerHTML=q?'<div class="purchase-ingredient-results is-empty">No matching production found</div>':'';results.hidden=!q;highlighted=-1;return;}
      if(highlighted<0)highlighted=0;if(highlighted>=matches.length)highlighted=matches.length-1;
      results.innerHTML=matches.map((r,i)=>`<button type="button" class="purchase-ingredient-result ${i===highlighted?'is-highlighted':''}" role="option" aria-selected="${i===highlighted?'true':'false'}" data-production-search-pick="${esc(r.id)}"><span class="pir-name">${esc(r.name)}</span><span class="pir-unit">${esc(r.output||'Production')}</span></button>`).join('');
      results.hidden=false;
      results.querySelectorAll('[data-production-search-pick]').forEach(btn=>{btn.addEventListener('mousedown',e=>e.preventDefault());btn.addEventListener('click',()=>choose(btn.getAttribute('data-production-search-pick')));});
    };
    const filterRows=()=>{const q=search.value.trim().toLowerCase();app.querySelectorAll('[data-production-search-row]').forEach(row=>{row.hidden=!!q&&!row.getAttribute('data-production-search-text').includes(q);});};
    const choose=id=>{const r=recipes.find(x=>x.id===String(id));if(!r)return;search.value=r.name;results.hidden=true;app.querySelectorAll('[data-production-search-row]').forEach(row=>{row.hidden=row.getAttribute('data-production-search-row')!==r.id;});};
    search.addEventListener('input',()=>{highlighted=0;filterRows();renderResults();});
    search.addEventListener('focus',renderResults);
    search.addEventListener('keydown',e=>{const q=search.value.trim().toLowerCase();const matches=q?recipes.filter(r=>r.text.includes(q)):[];if(e.key==='ArrowDown'&&matches.length){e.preventDefault();highlighted=Math.min(matches.length-1,highlighted<0?0:highlighted+1);renderResults();}else if(e.key==='ArrowUp'&&matches.length){e.preventDefault();highlighted=Math.max(0,highlighted<0?matches.length-1:highlighted-1);renderResults();}else if(e.key==='Enter'){if(matches.length){e.preventDefault();choose(matches[Math.max(0,Math.min(matches.length-1,highlighted<0?0:highlighted))].id);}}else if(e.key==='Escape'){results.hidden=true;}});
    document.addEventListener('click',e=>{if(!search.contains(e.target)&&!results.contains(e.target))results.hidden=true;});
  }
  app.querySelectorAll('[data-make-production]').forEach(el=>el.onclick=()=>makeProductionBatch(el.getAttribute('data-make-production')));
  app.querySelectorAll('[data-edit-production]').forEach(el=>el.onclick=()=>{const r=(state.productionRecipes||[]).find(x=>x.id===el.getAttribute('data-edit-production'));if(r)openProductionModal(r);});
  app.querySelectorAll('[data-delete-production]').forEach(el=>el.onclick=()=>{const id=el.getAttribute('data-delete-production'),r=(state.productionRecipes||[]).find(x=>x.id===id);if(!r)return;if(!confirm(`Delete production recipe "${r.name}"?`))return;mutate(()=>{state.productionRecipes=state.productionRecipes.filter(x=>x.id!==id);});toast('Production recipe deleted');});
}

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
    foodpandaPrice:0,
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
        const costInput=wrap.querySelector('#mfCostPrice');
        const costPrice=costInput && costInput.value!=='' ? Math.max(0,Number(costInput.value)||0) : cost;
        const pandaPrice=Number(wrap.querySelector('#mfFoodpandaPrice')?.value)||0;
        const plat=getPlatform('Foodpanda');
        let pandaCommission=pandaPrice*(Number(plat.commissionPercent)||0)/100+(Number(plat.fixedCommission)||0);
        if(Number(plat.taxOnCommission)>0) pandaCommission+=pandaCommission*(Number(plat.taxOnCommission)/100);
        const preview=wrap.querySelector('#mfCostPreview');
        const profitPreview=wrap.querySelector('#mfProfitPreview');
        if(preview) preview.textContent=`Recipe ingredient estimate: ${fmtMoney(cost)} · Manual product cost: ${fmtMoney(costPrice)}`;
        if(profitPreview) profitPreview.textContent=`Direct profit: ${fmtMoney(price-costPrice)} · Foodpanda commission: ${fmtMoney(pandaCommission)} · Foodpanda profit after commission: ${fmtMoney(pandaPrice-costPrice-pandaCommission)}`;
      }

      function syncRows(){
        draft.recipe=[];
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>{
          const ingId=row.querySelector('.rIng').value;
          const q=Number(row.querySelector('.rQty').value)||0;
          const ing=getIngredient(ingId), unit=ing?ing.unit:row.querySelector('.rUnit').value;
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
        wrap.querySelectorAll('[data-recipe-idx]').forEach(row=>bindRecipeIngredientPicker(row,refreshCostPreview));
        wrap.querySelectorAll('.rQty').forEach(el=>{el.addEventListener('input',refreshCostPreview);el.addEventListener('change',refreshCostPreview);});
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

      ['#mfPrice','#mfFoodpandaPrice','#mfCostPrice'].forEach(sel=>wrap.querySelector(sel)?.addEventListener('input',refreshCostPreview));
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
          costPrice:Math.max(0,Number(wrap.querySelector('#mfCostPrice')?.value)||0),
          available:wrap.querySelector('#mfAvail').value==="1",
          foodpandaPrice:Number(wrap.querySelector('#mfFoodpandaPrice')?.value)||price,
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
  app.querySelectorAll('[data-delete-ing]').forEach(el=>el.onclick=()=>{
    const id = el.getAttribute('data-delete-ing');
    const ing = getIngredient(id);
    if(!ing) return;

    const usedInRecipe = state.menu.some(m=>m.recipe && m.recipe.some(r=>r.ingredientId===id));
    const hasHistory = state.purchases.some(p=>p.ingredientId===id) || state.stockMovements.some(mv=>mv.ingredientId===id) || state.waste.some(w=>w.ingredientId===id);

    const warning = usedInRecipe
      ? `Delete "${ing.name}"? It's used in one or more menu item recipes — those recipes will keep referencing a missing ingredient. This cannot be undone.`
      : hasHistory
        ? `Delete "${ing.name}"? It has purchase/stock history, which will remain but no longer link to an ingredient name. This cannot be undone.`
        : `Delete "${ing.name}"? This cannot be undone.`;

    if(!confirm(warning)) return;

    mutate(()=>{ state.ingredients = state.ingredients.filter(x=>x.id!==id); });
    toast(`"${ing.name}" deleted`);
  });
  const searchInput = document.getElementById('invSearch');
  if(searchInput){
    searchInput.oninput=()=>{
      view.invSearch=searchInput.value;
      const pos=searchInput.selectionStart;
      render();
      const next=document.getElementById('invSearch');
      if(next){ next.focus(); next.setSelectionRange(pos,pos); }
    };
  }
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
  const searchInput=document.getElementById('purchaseSearch');
  if(searchInput){
    searchInput.oninput=()=>{
      view.purchaseSearch=searchInput.value;
      const pos=searchInput.selectionStart;
      render();
      const next=document.getElementById('purchaseSearch');
      if(next){next.focus();next.setSelectionRange(pos,pos);}
    };
  }
  const addBtn = document.getElementById('addPurchaseBtn'); if(addBtn) addBtn.onclick=openPurchaseModal;
  const exportBtn = document.getElementById('exportPurchCsv'); if(exportBtn) exportBtn.onclick=exportPurchasesCSV;
  app.querySelectorAll('[data-edit-purchase]').forEach(btn=>{
    btn.onclick=()=>{ const p=state.purchases.find(x=>x.id===btn.getAttribute('data-edit-purchase')); if(p) openPurchaseEditModal(p); };
  });
  app.querySelectorAll('[data-delete-purchase]').forEach(btn=>{
    btn.onclick=()=>deletePurchase(btn.getAttribute('data-delete-purchase'));
  });
}

function deletePurchase(id){
  const purchase = state.purchases.find(p=>p.id===id);
  if(!purchase) return;

  const ing = getIngredient(purchase.ingredientId);
  const ingredientName = ing ? ing.name : "this ingredient";
  const confirmed = confirm(
    `Delete this purchase of ${purchase.qty} ${purchase.unit} ${ingredientName} for ${fmtMoney(purchase.total)}?\n\n` +
    `The purchase entry will be removed and the purchased quantity will be removed from inventory. This cannot be undone.`
  );
  if(!confirmed) return;

  mutate(()=>{
    if(ing){
      const factor = UNIT_FAMILY[purchase.unit]===UNIT_FAMILY[ing.unit]
        ? UNIT_TO_BASE[purchase.unit]/UNIT_TO_BASE[ing.unit]
        : 1;
      const convQty = Number(purchase.qty||0)*factor;

      // Reverse the stock added by this purchase.
      ing.currentStock = Math.max(0, Number(ing.currentStock||0)-convQty);

      // Recalculate purchase-based average/last cost after removing the entry.
      const remaining = state.purchases.filter(p=>p.id!==id && p.ingredientId===purchase.ingredientId);
      let totalQty = 0;
      let totalValue = 0;
      remaining.forEach(p=>{
        const f = UNIT_FAMILY[p.unit]===UNIT_FAMILY[ing.unit]
          ? UNIT_TO_BASE[p.unit]/UNIT_TO_BASE[ing.unit]
          : 1;
        const q = Number(p.qty||0)*f;
        const unitCost = f ? purchaseUnitPrice(p)/f : purchaseUnitPrice(p);
        totalQty += q;
        totalValue += q*unitCost;
      });
      ing.avgCost = totalQty>0 ? totalValue/totalQty : 0;

      const latest = remaining.slice().sort((a,b)=>{
        const da=(a.date||"")+" "+(a.id||"");
        const db=(b.date||"")+" "+(b.id||"");
        return db.localeCompare(da);
      })[0];
      if(latest){
        const f = UNIT_FAMILY[latest.unit]===UNIT_FAMILY[ing.unit]
          ? UNIT_TO_BASE[latest.unit]/UNIT_TO_BASE[ing.unit]
          : 1;
        ing.lastCost = f ? purchaseUnitPrice(latest)/f : purchaseUnitPrice(latest);
        ing.expiryDate = latest.expiryDate || "";
        if(latest.supplierId) ing.supplier = supplierName(latest.supplierId);
      }else{
        ing.lastCost = 0;
        ing.expiryDate = "";
        ing.supplier = "";
      }

      logMovement(ing.id,"Purchase Deletion / Reversal",-convQty,purchase.invoiceNumber||purchase.id,
        "Deleted purchase "+purchase.qty+" "+purchase.unit);
    }
    state.purchases = state.purchases.filter(p=>p.id!==id);
  });

  toast("Purchase deleted — inventory stock reversed");
}

function openPurchaseEditModal(purchase){
  const draft = Object.assign({}, purchase);
  openModal({
    title:"Edit Purchase",
    body:purchaseFormHTML(),
    foot:`<button class="btn ghost" id="pCancel">Cancel</button><button class="btn primary" id="pSave">Update Purchase</button>`,
    onMount:(wrap)=>{
      wrap.querySelector('#pfDate').value=draft.date||todayISO();
      wrap.querySelector('#pfInvoice').value=draft.invoiceNumber||"";
      wrap.querySelector('#pfSupplier').value=draft.supplierId||"";
      makeSelectSearchable(wrap.querySelector('#pfSupplier'),{placeholder:'Search supplier…'});
      wrap.querySelector('#pfIngredient').value=draft.ingredientId||"";
      bindPurchaseIngredientPicker(wrap, draft.ingredientId||"");
      wrap.querySelector('#pfQty').value=draft.qty||0;
      wrap.querySelector('#pfUnit').value=draft.unit||"g";
      wrap.querySelector('#pfPrice').value=purchaseUnitPrice(draft).toFixed(2);
      wrap.querySelector('#pfTotal').value=Number(draft.total||0).toFixed(2);
      wrap.querySelector('#pfExpiry').value=draft.expiryDate||"";
      wrap.querySelector('#pfPayStatus').value=draft.paymentStatus||"Paid";
      wrap.querySelector('#pfNotes').value=draft.notes||"";

      let priceEditSource="unit";
      const updateTotalFromUnit=()=>{
        const q=Number(wrap.querySelector('#pfQty').value)||0, pr=Number(wrap.querySelector('#pfPrice').value)||0;
        wrap.querySelector('#pfTotal').value=(q*pr).toFixed(2);
      };
      const updateUnitFromTotal=()=>{
        const q=Number(wrap.querySelector('#pfQty').value)||0, t=Number(wrap.querySelector('#pfTotal').value)||0;
        wrap.querySelector('#pfPrice').value=q>0?(t/q).toFixed(2):"0.00";
      };
      wrap.querySelector('#pfQty').addEventListener('input',()=>priceEditSource==="total"?updateUnitFromTotal():updateTotalFromUnit());
      wrap.querySelector('#pfPrice').addEventListener('input',()=>{priceEditSource="unit";updateTotalFromUnit();});
      wrap.querySelector('#pfTotal').addEventListener('input',()=>{priceEditSource="total";updateUnitFromTotal();});
      wrap.querySelector('#pCancel').onclick=closeModal;

      wrap.querySelector('#pSave').onclick=()=>{
        const ingredientId=wrap.querySelector('#pfIngredient').value;
        const qty=Number(wrap.querySelector('#pfQty').value)||0;
        const unit=wrap.querySelector('#pfUnit').value;
        let pricePerUnit=Number(wrap.querySelector('#pfPrice').value)||0;
        let totalPurchasePrice=Number(wrap.querySelector('#pfTotal').value)||0;
        if(qty<=0){toast("Enter a quantity greater than zero");return;}
        if(priceEditSource==="total") pricePerUnit=totalPurchasePrice/qty;
        else totalPurchasePrice=qty*pricePerUnit;
        const newIng=getIngredient(ingredientId);
        if(!newIng){toast("Select an ingredient");return;}
        const paidAmount=Math.max(0,Number(wrap.querySelector('#pfPaidAmount').value)||0);
        const paymentAccount=wrap.querySelector('#pfPaymentAccount').value;
        if(paidAmount>totalPurchasePrice+0.001){toast("Amount paid cannot exceed purchase total.");return;}
        if(paidAmount>0&&!['Cash','Bank'].includes(paymentAccount)){toast("Choose whether the payment came from Cash or Bank.");return;}

        const oldIng=getIngredient(purchase.ingredientId);
        if(!oldIng){toast("Original ingredient no longer exists");return;}
        const oldFactor=UNIT_FAMILY[purchase.unit]===UNIT_FAMILY[oldIng.unit]?UNIT_TO_BASE[purchase.unit]/UNIT_TO_BASE[oldIng.unit]:1;
        const oldQty=Number(purchase.qty||0)*oldFactor;
        const oldUnitCost=oldFactor?purchaseUnitPrice(purchase)/oldFactor:purchaseUnitPrice(purchase);
        const oldValue=oldQty*oldUnitCost;
        const newFactor=UNIT_FAMILY[unit]===UNIT_FAMILY[newIng.unit]?UNIT_TO_BASE[unit]/UNIT_TO_BASE[newIng.unit]:1;
        const newQty=qty*newFactor;
        const newUnitCost=newFactor?pricePerUnit/newFactor:pricePerUnit;
        if(UNIT_FAMILY[unit]!==UNIT_FAMILY[newIng.unit]){toast("Purchase unit must match the ingredient's unit family");return;}
        if(UNIT_FAMILY[purchase.unit]!==UNIT_FAMILY[oldIng.unit]){toast("The original purchase has an incompatible unit and cannot be edited safely");return;}

        mutate(()=>{
          // Remove the old purchase contribution from stock/cost first.
          oldIng.currentStock=Number(oldIng.currentStock||0)-oldQty;
          const baseAfterRemoval=Math.max(0,Number(oldIng.currentStock||0));
          const remainingValue=Math.max(0,baseAfterRemoval*Number(oldIng.avgCost||0)-oldValue);
          oldIng.avgCost=baseAfterRemoval>0?remainingValue/baseAfterRemoval:0;

          // If the ingredient changed, add the edited purchase to its new ingredient.
          newIng.currentStock=Number(newIng.currentStock||0)+newQty;
          const existingValue=Number(newIng.currentStock||0)*Number(newIng.avgCost||0)-newQty*newUnitCost;
          newIng.avgCost=Number(newIng.currentStock||0)>0?(Math.max(0,existingValue)+newQty*newUnitCost)/Number(newIng.currentStock||0):newUnitCost;
          newIng.lastCost=newUnitCost;
          if(draft.expiryDate) newIng.expiryDate=draft.expiryDate;
          if(draft.supplierId) newIng.supplier=supplierName(draft.supplierId);

          Object.assign(purchase,{
            date:wrap.querySelector('#pfDate').value||todayISO(),
            invoiceNumber:wrap.querySelector('#pfInvoice').value,
            supplierId:wrap.querySelector('#pfSupplier').value,
            ingredientId,qty,unit,pricePerUnit,total:totalPurchasePrice,
            expiryDate:wrap.querySelector('#pfExpiry').value,
            paymentStatus:wrap.querySelector('#pfPayStatus').value,
            paidAmount,paymentAccount,paymentDate:wrap.querySelector('#pfDate').value||todayISO(),
            notes:wrap.querySelector('#pfNotes').value
          });
          logMovement(oldIng.id,"Purchase Edit / Reversal",-oldQty,purchase.invoiceNumber||purchase.id,"Removed previous purchase values during edit");
          logMovement(newIng.id,"Purchase Edit / Replacement",newQty,purchase.invoiceNumber||purchase.id,"Updated purchase to "+qty+" "+unit);
        });
        closeModal(); toast("Purchase updated — inventory and cost recalculated");
      };
    }
  });
}

function openPurchaseModal(){
  openModal({
    title:"Record Purchase",
    body:purchaseFormHTML(),
    foot:`<button class="btn ghost" id="pCancel">Cancel</button><button class="btn primary" id="pSave">Save Purchase</button>`,
    onMount:(wrap)=>{
      let priceEditSource = "unit";
      function updateTotalFromUnit(){
        const qty=Number(wrap.querySelector('#pfQty').value)||0, price=Number(wrap.querySelector('#pfPrice').value)||0;
        wrap.querySelector('#pfTotal').value = (qty*price).toFixed(2);
      }
      function updateUnitFromTotal(){
        const qty=Number(wrap.querySelector('#pfQty').value)||0, total=Number(wrap.querySelector('#pfTotal').value)||0;
        wrap.querySelector('#pfPrice').value = qty>0 ? (total/qty).toFixed(2) : "0.00";
      }
      bindPurchaseIngredientPicker(wrap);
      makeSelectSearchable(wrap.querySelector('#pfSupplier'),{placeholder:'Search supplier…'});
      wrap.querySelector('#pfQty').addEventListener('input',()=>{
        if(priceEditSource === "total") updateUnitFromTotal();
        else updateTotalFromUnit();
      });
      wrap.querySelector('#pfPrice').addEventListener('input',()=>{
        priceEditSource = "unit";
        updateTotalFromUnit();
      });
      wrap.querySelector('#pfTotal').addEventListener('input',()=>{
        priceEditSource = "total";
        updateUnitFromTotal();
      });
      wrap.querySelector('#pCancel').onclick=closeModal;
      wrap.querySelector('#pSave').onclick=()=>{
        const ingredientId = wrap.querySelector('#pfIngredient').value;
        const qty = Number(wrap.querySelector('#pfQty').value)||0;
        const unit = wrap.querySelector('#pfUnit').value;
        let pricePerUnit = Number(wrap.querySelector('#pfPrice').value)||0;
        let totalPurchasePrice = Number(wrap.querySelector('#pfTotal').value)||0;
        if(qty<=0){ toast("Enter a quantity greater than zero"); return; }
        if(priceEditSource === "total"){
          pricePerUnit = totalPurchasePrice/qty;
        } else {
          totalPurchasePrice = qty*pricePerUnit;
        }
        const ing = getIngredient(ingredientId);
        if(!ing){ toast("Select an ingredient"); return; }
        const payStatus=wrap.querySelector('#pfPayStatus').value;
        const paidField=wrap.querySelector('#pfPaidAmount').value;
        const paidAmount=paidField===''?(payStatus==='Paid'?totalPurchasePrice:0):Math.max(0,Number(paidField)||0);
        const paymentAccount=wrap.querySelector('#pfPaymentAccount').value;
        if(paidAmount>totalPurchasePrice+0.001){toast("Amount paid cannot exceed purchase total.");return;}
        if(paidAmount>0&&!['Cash','Bank'].includes(paymentAccount)){toast("Choose whether the payment came from Cash or Bank.");return;}
        const purchase = {
          id:uid('pur'), date:wrap.querySelector('#pfDate').value||todayISO(), invoiceNumber:wrap.querySelector('#pfInvoice').value,
          supplierId:wrap.querySelector('#pfSupplier').value, ingredientId, qty, unit, pricePerUnit, total:totalPurchasePrice,
          expiryDate:wrap.querySelector('#pfExpiry').value, paymentStatus:payStatus, paidAmount, paymentAccount, paymentDate:wrap.querySelector('#pfDate').value||todayISO(), notes:wrap.querySelector('#pfNotes').value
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
        const paidAmount=wrap.querySelector('#efPaidAmount').value===''?amount:Math.max(0,Number(wrap.querySelector('#efPaidAmount').value)||0);
        const paymentAccount=wrap.querySelector('#efPaymentAccount').value;
        if(paidAmount>amount+0.001){toast('Amount paid cannot exceed expense amount.');return;}
        if(paidAmount>0&&!['Cash','Bank'].includes(paymentAccount)){toast('Choose Cash or Bank for the payment.');return;}
        const exp = {
          id:uid('exp'), date:wrap.querySelector('#efDate').value||todayISO(), category:wrap.querySelector('#efCategory').value,
          description:wrap.querySelector('#efDesc').value, amount, paidAmount, paymentAccount, paymentDate:wrap.querySelector('#efDate').value||todayISO(), paymentMethod:wrap.querySelector('#efPayment').value,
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
      // The unit starts as the chosen ingredient's own unit (it can still be changed).
      const ingSelect=wrap.querySelector('#wfIngredient'), unitSelect=wrap.querySelector('#wfUnit');
      const matchUnit=()=>{ const ing=getIngredient(ingSelect.value); if(ing && [...unitSelect.options].some(o=>o.value===ing.unit)) unitSelect.value=ing.unit; };
      ingSelect.addEventListener('change',matchUnit);
      matchUnit();
      makeSelectSearchable(ingSelect,{placeholder:'Search ingredient…'});
      wrap.querySelector('#wSave').onclick=()=>{
        const ingredientId = wrap.querySelector('#wfIngredient').value;
        const qty = Number(wrap.querySelector('#wfQty').value)||0;
        const unit = wrap.querySelector('#wfUnit').value;
        const ing = getIngredient(ingredientId);
        if(!ing){ toast("Choose an ingredient"); return; }
        if(qty<=0){ toast("Enter a quantity greater than zero"); return; }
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
  app.querySelectorAll('[data-rep-range]').forEach(el=>el.onclick=()=>{
    view.repRange=el.getAttribute('data-rep-range');
    if(view.repRange==="custom" && (!view.repCustom?.from || !view.repCustom?.to)){
      const t=currentBusinessDate(); view.repCustom={from:t,to:t};
    }
    render();
  });
  const from=document.getElementById('repFrom'), to=document.getElementById('repTo');
  if(from) from.onchange=()=>{ view.repCustom.from=from.value; if(view.repCustom.to && view.repCustom.to<from.value)view.repCustom.to=from.value; render(); };
  if(to) to.onchange=()=>{ view.repCustom.to=to.value; if(view.repCustom.from && view.repCustom.from>to.value)view.repCustom.from=to.value; render(); };
  const exportCSV=document.getElementById('exportSalesSummaryCSVBtn');
  if(exportCSV) exportCSV.onclick=exportSalesSummaryCSV;
  const preview=document.getElementById('previewSalesReportBtn');
  if(preview) preview.onclick=previewSalesReport;
  const print=document.getElementById('printSalesReportBtn');
  if(print) print.onclick=()=>printDoc(salesReportPrintHTML());
}

/* ---- Settings ---- */
function bindSettingsEvents(app){
  const previewReceiptSettingsBtn=document.getElementById('previewReceiptSettingsBtn');
  if(previewReceiptSettingsBtn) previewReceiptSettingsBtn.onclick=previewReceiptFromSettings;

  const testPrintReceiptSettingsBtn=document.getElementById('testPrintReceiptSettingsBtn');
  if(testPrintReceiptSettingsBtn) testPrintReceiptSettingsBtn.onclick=testPrintReceiptFromSettings;

  const settingsShiftStartBtn=document.getElementById('settingsShiftStartBtn');
  if(settingsShiftStartBtn) settingsShiftStartBtn.onclick=()=>{
    const now=nowTimeStr(), today=todayISO();
    mutate(()=>{
      state.settings.shiftOn=true; state.settings.shiftStart=now; state.settings.shiftEnd="";
      state.shifts ||= [];
      state.shifts.forEach(sh=>{ if(!sh.endTime){ sh.endTime=now; sh.endDate=sh.startDate||today; } });
      state.shifts.unshift({id:uid('shift'),startDate:today,startTime:now,endDate:'',endTime:''});
    });
    toast("Shift started and saved");
  };
  const settingsShiftEndBtn=document.getElementById('settingsShiftEndBtn');
  if(settingsShiftEndBtn) settingsShiftEndBtn.onclick=()=>{
    const now=nowTimeStr(), today=todayISO();
    mutate(()=>{
      state.settings.shiftOn=false; state.settings.shiftEnd=now;
      state.shifts ||= [];
      const open=state.shifts.find(sh=>!sh.endTime);
      if(open){ open.endTime=now; open.endDate=today; }
      else state.shifts.unshift({id:uid('shift'),startDate:today,startTime:state.settings.shiftStart||now,endDate:today,endTime:now});
    });
    toast("Shift ended and saved");
  };
  app.querySelectorAll('[data-delete-shift]').forEach(el=>el.onclick=()=>{
    const id=el.getAttribute('data-delete-shift');
    const sh=(state.shifts||[]).find(x=>x.id===id);
    if(!sh || !confirm(`Delete this shift record (${sh.startDate||''} ${sh.startTime||''})?`)) return;
    mutate(()=>{ state.shifts=(state.shifts||[]).filter(x=>x.id!==id); });
    toast('Shift deleted');
  });
  const brandLogoInput=document.getElementById('stBrandLogo');
  if(brandLogoInput) brandLogoInput.onchange=()=>{
    const f=brandLogoInput.files&&brandLogoInput.files[0];
    if(!f)return;
    if(f.size>10000000){toast('POS logo must be smaller than 10 MB');brandLogoInput.value='';return;}
    if(!/^image\/(png|jpeg|webp)$/.test(f.type)){toast('Use PNG, JPG or WEBP');brandLogoInput.value='';return;}
    const r=new FileReader();
    r.onload=()=>{
      const img=new Image();
      img.onload=()=>{
        const maxW=1200,maxH=450;
        const scale=Math.min(1,maxW/img.naturalWidth,maxH/img.naturalHeight);
        const w=Math.max(1,Math.round(img.naturalWidth*scale));
        const h=Math.max(1,Math.round(img.naturalHeight*scale));
        const canvas=document.createElement('canvas'); canvas.width=w; canvas.height=h;
        const ctx=canvas.getContext('2d'); ctx.clearRect(0,0,w,h); ctx.drawImage(img,0,0,w,h);
        let q=.92, data=canvas.toDataURL('image/webp',q);
        while(data.length>480000 && q>.55){ q-=.07; data=canvas.toDataURL('image/webp',q); }
        if(data.length>600000){ toast('Logo could not be optimized small enough. Please use a simpler logo image.'); brandLogoInput.value=''; return; }
        mutate(()=>{state.settings.brandLogo=data;});
        toast('POS logo optimized and saved');
      };
      img.onerror=()=>{toast('Could not read the logo image');brandLogoInput.value='';};
      img.src=r.result;
    };
    r.readAsDataURL(f);
  };
  const removeBrandLogo=document.getElementById('removeBrandLogo');
  if(removeBrandLogo) removeBrandLogo.onclick=()=>mutate(()=>{state.settings.brandLogo='';});
  const logoInput=document.getElementById('stReceiptLogo');
  if(logoInput) logoInput.onchange=()=>{const f=logoInput.files&&logoInput.files[0];if(!f)return;if(f.size>500000){toast('Logo must be smaller than 500 KB');logoInput.value='';return;}const r=new FileReader();r.onload=()=>mutate(()=>{state.settings.receiptLogo=r.result;});r.readAsDataURL(f);};
  const removeLogo=document.getElementById('removeReceiptLogo');
  if(removeLogo) removeLogo.onclick=()=>mutate(()=>{state.settings.receiptLogo='';});
  function syncGlobalModifiersFromDom(){
    const groups=[];
    app.querySelectorAll('#globalModifierGroups [data-modifier-group-idx]').forEach(row=>{
      const options=[];
      row.querySelectorAll('.modifier-option-row').forEach(or=>{
        const name=or.querySelector('.moName')?.value.trim();
        if(name) options.push({name, price:Math.max(0,Number(or.querySelector('.moPrice')?.value)||0), cost:Math.max(0,Number(or.querySelector('.moCost')?.value)||0), pandaPrice:Math.max(0,Number(or.querySelector('.moPandaPrice')?.value)||0)});
      });
      const name=row.querySelector('.mgName')?.value.trim();
      if(name) groups.push({name,type:row.querySelector('.mgType')?.value||'spices',required:!!row.querySelector('.mgRequired')?.checked,multi:row.querySelector('.mgMulti')?.value==='multi',options});
    });
    state.settings.globalModifierGroups=groups;
  }
  function renderGlobalModifierGroupsInSettings(){
    const host=document.getElementById('globalModifierGroups');
    if(!host) return;
    host.innerHTML=(state.settings.globalModifierGroups||[]).map((g,i)=>modifierGroupRowHTML(g,i)).join('') || '<div class="empty" style="padding:12px 0;">No global customization sections yet. Add one section such as Seasoning.</div>';
    bindGlobalModifierEvents();
  }
  function bindGlobalModifierEvents(){
    app.querySelectorAll('#globalModifierGroups [data-remove-modifier-group]').forEach(btn=>btn.onclick=()=>{
      syncGlobalModifiersFromDom();
      const idx=+btn.getAttribute('data-remove-modifier-group');
      state.settings.globalModifierGroups.splice(idx,1);
      renderGlobalModifierGroupsInSettings();
    });
    app.querySelectorAll('#globalModifierGroups [data-remove-modifier-option]').forEach(btn=>btn.onclick=()=>{
      syncGlobalModifiersFromDom();
      const group=+btn.closest('[data-modifier-group-idx]').getAttribute('data-modifier-group-idx');
      const option=+btn.getAttribute('data-remove-modifier-option');
      if(state.settings.globalModifierGroups[group]) state.settings.globalModifierGroups[group].options.splice(option,1);
      renderGlobalModifierGroupsInSettings();
    });
    app.querySelectorAll('#globalModifierGroups [data-add-modifier-option]').forEach(btn=>btn.onclick=()=>{
      syncGlobalModifiersFromDom();
      const group=+btn.getAttribute('data-add-modifier-option');
      if(state.settings.globalModifierGroups[group]) state.settings.globalModifierGroups[group].options.push({name:''});
      renderGlobalModifierGroupsInSettings();
      const rows=document.querySelectorAll('#globalModifierGroups .modifier-option-row');
      const last=rows[rows.length-1]?.querySelector('.moName'); if(last) last.focus();
    });
  }
  const addGlobalModifierGroupBtn=document.getElementById('addGlobalModifierGroupBtn');
  if(addGlobalModifierGroupBtn) addGlobalModifierGroupBtn.onclick=()=>{
    syncGlobalModifiersFromDom();
    state.settings.globalModifierGroups.push({name:'',type:'spices',required:false,multi:false,options:[{name:'',price:0,cost:0}]});
    renderGlobalModifierGroupsInSettings();
  };
  bindGlobalModifierEvents();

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
      s.businessDayStart = document.getElementById('stBusinessStart').value || '17:00';
      s.businessDayEnd = document.getElementById('stBusinessEnd').value || '06:00';
      s.printerWidth = document.getElementById('stPrinterWidth').value;
      s.autoPrintReceipt = document.getElementById('stAutoPrintReceipt').checked;
      s.receiptFooter = document.getElementById('stFooter').value;
      s.receiptLayout = document.getElementById('stReceiptLayout').value;
      s.receiptShowLogo = document.getElementById('stShowLogo').checked;
      s.receiptShowAddress = document.getElementById('stShowAddress').checked;
      s.receiptShowPhone = document.getElementById('stShowPhone').checked;
      s.receiptShowOrderMeta = document.getElementById('stShowOrderMeta').checked;
      s.receiptShowPayment = document.getElementById('stShowPayment').checked;
      s.receiptShowFooter = document.getElementById('stShowFooter').checked;
      s.lowStockGlobalDays = Number(document.getElementById('stExpiryDays').value)||2;
      syncGlobalModifiersFromDom();
    });
    toast("Settings saved");
  };
  const addPlatformBtn=document.getElementById('addPlatformBtn');
  if(addPlatformBtn) addPlatformBtn.onclick=()=>{
    const name=prompt('Enter channel/platform name (e.g. Careem Food):','');
    const n=String(name||'').trim();
    if(!n) return;
    if(getChannels().some(c=>c.toLowerCase()===n.toLowerCase())){ toast('A channel with this name already exists'); return; }
    mutate(()=>state.platforms.push({id:uid('plat'),name:n,commissionPercent:0,fixedCommission:0,taxOnCommission:0,notes:''}));
    toast('Channel added');
  };
  app.querySelectorAll('[data-save-plat]').forEach(btn=>btn.onclick=()=>{
    const id = btn.getAttribute('data-save-plat');
    const plat = state.platforms.find(p=>p.id===id);
    if(!plat) return;
    const oldName=plat.name;
    let newName=oldName;
    app.querySelectorAll(`[data-plat-id="${id}"]`).forEach(inp=>{
      const field = inp.getAttribute('data-plat-field');
      if(field==='name') newName=String(inp.value||'').trim();
    });
    if(!newName){ toast('Channel name cannot be empty'); return; }
    if(getChannels().some(c=>c!==oldName && c.toLowerCase()===newName.toLowerCase())){ toast('A channel with this name already exists'); return; }
    mutate(()=>{
      app.querySelectorAll(`[data-plat-id="${id}"]`).forEach(inp=>{
        const field = inp.getAttribute('data-plat-field');
        if(field==='name') plat.name=newName;
        else plat[field] = (field==="notes") ? inp.value : Number(inp.value)||0;
      });
    });
    toast("Platform settings saved");
  });
  app.querySelectorAll('[data-delete-plat]').forEach(btn=>btn.onclick=()=>{
    const id=btn.getAttribute('data-delete-plat');
    const plat=state.platforms.find(p=>p.id===id);
    if(!plat) return;
    const used=state.orders.filter(o=>o.channel===plat.name).length;
    const msg=used ? `Delete "${plat.name}"? It is used by ${used} existing order${used===1?'':'s'}. Historical orders will remain unchanged, but this channel will no longer be available for new orders.` : `Delete "${plat.name}"?`;
    if(!confirm(msg)) return;
    mutate(()=>{ state.platforms=state.platforms.filter(p=>p.id!==id); });
    toast('Channel deleted');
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
    // If an order is punched in another POS tab, refresh this History view
    // as soon as the cashier returns to this browser tab.
    let historyRefreshBusy=false;
    const refreshHistoryOnReturn=async()=>{
      if(view.nav!=='orders' || historyRefreshBusy || orderSubmissionInProgress) return;
      historyRefreshBusy=true;
      try{ const refreshed=await loadState(); if(refreshed && view.nav==='orders') render(); }
      finally{ historyRefreshBusy=false; }
    };
    window.addEventListener('focus',refreshHistoryOnReturn);
    if(!window.__bunkrDeviceViewListener){
      window.addEventListener('resize',()=>{if(getDeviceView()==='auto')applyDeviceView();});
      window.__bunkrDeviceViewListener=true;
    }
    document.addEventListener('visibilitychange',()=>{ if(!document.hidden) refreshHistoryOnReturn(); });
    document.addEventListener('keydown',e=>{ if(e.key==='Escape' && view.mobileMenuOpen && !view.modal) setMobileMenu(false); });
    render();
  }catch(e){
    console.error(e);
    document.getElementById('app').innerHTML = `<div style="padding:60px;text-align:center;color:#c1503f;font-family:Georgia,serif;">Could not start Bunkr22 POS: ${esc(String(e.message||e))}</div>`;
  }
})();
</script>
</body>
</html>