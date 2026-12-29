<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Testy prawdziwych funkcji wtyczki z atrapą API WordPress/bazy; bez wysyłki poczty.
define('ABSPATH', __DIR__ . '/'); define('ARRAY_A', 'ARRAY_A');
$actor = 1; $options = array(); $mail = array(); $meta = array(5 => array('kv_salesperson_id' => 2), 6 => array('kv_salesperson_id' => 3));
$users = array();
foreach (array(1=>'administrator',2=>'editor',3=>'editor',4=>'author',5=>'subscriber',6=>'subscriber',7=>'contributor') as $id=>$role) $users[$id] = (object) array('ID'=>$id,'roles'=>array($role),'user_email'=>"u$id@example.test",'display_name'=>"U$id",'user_login'=>"u$id");
function add_shortcode(...$a) {} function add_action(...$a) {} function add_filter(...$a) {} function register_activation_hook(...$a) {}
function get_current_user_id() { return $GLOBALS['actor']; }
function get_userdata($id) { return $GLOBALS['users'][$id] ?? false; }
function get_user_by($field,$id) { return get_userdata($id); }
function get_user_meta($id,$key,$single=true) { return $GLOBALS['meta'][$id][$key] ?? ''; }
function get_option($key,$default=false) { return $GLOBALS['options'][$key] ?? $default; }
function get_users($args) { return array_filter($GLOBALS['users'],function($u) use($args) { return in_array($args['role'],$u->roles,true); }); }
function current_time($format) { return '2026-11-19 12:00:00'; }
function maybe_unserialize($data) { return is_string($data) ? unserialize($data) : $data; }
function maybe_serialize($data) { return serialize($data); }
function is_user_logged_in() { return get_current_user_id() > 0; }
function esc_html($s) { return htmlspecialchars((string)$s); }
function esc_url($s) { return $s; }
function site_url($s='') { return home_url($s); }
function home_url($s='') { return 'https://example.test'.$s; }
function admin_url($s='') { return home_url('/wp-admin/'.$s); }
function wp_mail($to,$subject,$body,$headers) { $GLOBALS['mail'][]=$to; return true; }
function user_can($id,$cap) { return $id > 0; }
function wp_rand($a,$b) { return 123456; }
function kv_create_orders_table() {} // Schema is covered by WordPress deployment checks.
class FakeDB {
    public $prefix='wp_'; public $users='wp_users'; public $rows=array(); public $insert_id=0; public $last_error=''; public $last_query=''; public $updates=0; public $race=false;
    function prepare($q,...$args) { foreach($args as $arg) { if(is_array($arg)) $arg=reset($arg); $q=preg_replace('/%[ds]/',(string)$arg,$q,1); } return $q; }
    function get_row($q,$format=null) { preg_match('/id = (\d+)/',$q,$m); $row=$this->rows[$m[1]??0]??null; return $row ? ($format===ARRAY_A ? (array)$row : clone $row) : null; }
    function get_results($q,$format=null) { return array_map(function($r)use($format){ return $format===ARRAY_A?(array)$r:clone $r;},array_values($this->rows)); }
    function update($table,$values,$where,...$args) { $this->updates++; if($this->race) return 0; $id=$where['id']; if(!isset($this->rows[$id]))return 0; foreach($where as $k=>$v)if(($this->rows[$id]->$k??null)!=$v)return 0; foreach($values as $k=>$v)$this->rows[$id]->$k=$v; return 1; }
    function insert($table,$values,...$args) { $id=++$this->insert_id+100; $this->insert_id=$id; $values['id']=$id; $values['handed_over_at']=null; $this->rows[$id]=(object)$values;return 1; }
    function delete(...$a) { return 1; }
}
$wpdb=new FakeDB();
require __DIR__.'/../includes/roles.php';
require __DIR__.'/../includes/workflow.php';
require __DIR__.'/../includes/pricing.php';
require __DIR__.'/../includes/accounts.php';
require __DIR__.'/../includes/order-documents.php';
require __DIR__.'/../includes/zamowienia/orders.php';
require __DIR__.'/../includes/zamowienia/frontend.php';
require __DIR__.'/../includes/notifications.php';
$checks=0;
function check($value,$message) { $GLOBALS['checks']++; if(!$value) throw new Exception($message); }
function order_fixture($status='draft',$owner=5,$handover=null) { return (object)array('id'=>10,'user_id'=>$owner,'status'=>$status,'handed_over_at'=>$handover,'order_number'=>'KV-TEST','order_data'=>serialize(array('items'=>array())),'customer_order_number'=>'','order_notes'=>'','created_at'=>'2026-11-19 10:00:00'); }
set_error_handler(function($s,$m,$f,$l){throw new Exception("$m at $f:$l");});
// Pełna macierz ról, właścicieli, etapów i znaczników przekazania.
foreach (array('draft','returned','new','submitted','processing','partially_completed','completed','cancelled') as $status) {
 foreach(array(null,'2026-11-19 10:00:00') as $handover) {
  $o=order_fixture($status,5,$handover);
  foreach(array(0,1,2,3,4,5,6,7) as $id) {
   $actor=$id;
   $visible=in_array($id,array(1,2,5),true)||($id===4 && $handover!==null);
   check(kv_can_view_order($o)===$visible,"visibility $id/$status/$handover");
   check(kv_can_edit_order($o)===($visible && $handover===null && in_array($status,array('draft','returned'),true)),"edit $id/$status");
   check(kv_can_process_order($o)===($visible && $handover!==null && in_array($id,array(1,4),true)),"process $id/$status");
  }
 }
}
$wpdb->rows[10]=order_fixture(); $actor=5;
check(kv_transition_order(10,'submitted')===false,'Client cannot bypass salesperson');
check(kv_transition_order(10,'new')===1,'Client submits to salesperson');
check(!in_array('u4@example.test',$mail,true),'Office does not receive pre-review mail');
$actor=4; check(kv_get_order_by_id(10)===null,'Office direct ID blocked before handover');
$actor=3; check(kv_transition_order(10,'submitted')===false,'Other salesperson blocked');
$actor=2; check(kv_get_order_for_edit(10)===false,'Salesperson cannot edit placed order');
check(kv_transition_order(10,'returned')===1,'Salesperson returns order');
$actor=5; check(kv_can_edit_order(kv_get_order_by_id(10)),'Returned order editable by owner');
check(kv_transition_order(10,'new')===1,'Resubmit');
$actor=2; check(kv_transition_order(10,'submitted')===1,'Handover');
check(in_array('u4@example.test',$mail,true),'Office notified on handover');
$actor=4; check(kv_get_order_by_id(10)!==null,'Office now sees order');
check(kv_transition_order(10,'returned')===false,'Office cannot return into pre-handover phase');
check(kv_update_existing_order(10,array('status'=>'draft'))===false,'Direct content update blocked');
check(kv_update_order_details(10,'x','x','x')===false,'Direct details update blocked');
check(kv_transition_order(10,'processing')===1,'Office starts processing');
check(kv_transition_order(10,'completed')===1,'Office completes');
check(kv_can_view_order(kv_get_order_by_id(10)),'Completed remains visible');
$actor=2; check(kv_transition_order(10,'cancelled')===false,'Salesperson cannot change office status');
$actor=6; check(kv_get_order_by_id(10)===null,'Other client direct read denied'); check(kv_add_order_comment(10,'x')===false,'Other client comment denied'); check(kv_get_order_comments(10)===array(),'Other client comments denied');
$actor=0; check(kv_get_order_for_edit(10)===false,'Guest direct edit denied');check(kv_save_configurator_order(array())===false,'Guest save denied');
$actor=7;check(kv_save_configurator_order(array())===false,'Unknown role save denied');
$actor=2;check(kv_order_owner_for_save(array('client_user_id'=>5))===5,'Own client selected');check(kv_order_owner_for_save(array('client_user_id'=>6))===0,'Other client owner spoof denied');
check(kv_save_configurator_order(array('status'=>'completed'))===false,'Status injection denied');
$wpdb->rows[10]=order_fixture('new'); $wpdb->race=true;
check(kv_transition_order(10,'submitted')===false,'Stale transition rejected');$wpdb->race=false;
$actor=4;check(kv_get_orders()===array(),'Office list excludes unforwarded');
$actor=2;check(count(kv_get_orders())===1,'Salesperson list includes own client');
$actor=3;check(kv_get_orders()===array(),'Other salesperson list excludes client');
// Cenę wybiera serwer, utrzymując rodzinę technologii przy zmianie koloru.
$options['kv_uklad_options']=array(1=>array('name'=>'X1'));
$options['kv_kolor_ramki_options']=array(1=>array('price_x1'=>'10,50'));
$options['kv_technologia_options']=array(11=>array('group'=>1,'technology'=>'TV','color'=>2,'price'=>'45,50'),12=>array('group'=>1,'technology'=>'TV','color'=>3,'price'=>'50,00'),13=>array('group'=>1,'technology'=>'FR','color'=>3,'price'=>'2,00'));
$item=array('uklad'=>1,'kolor_ramki'=>1,'mechanizm_0'=>1,'technologia_0'=>11,'kolor_mechanizmu_0'=>3,'quantity'=>2,'kv_unit_price'=>0.01);
check(kv_item_unit_price($item)===60.5,'Correct technology variant price');
check(kv_snapshot_order_prices(array('items'=>array($item)))['items'][0]['kv_unit_price']===60.5,'Posted price ignored');
$item['technologia_0']=999;check(kv_item_unit_price($item)===null,'Unknown price is not invented');

// Endpointy sprawdzają nonce i uprawnienia niezależnie od przycisków.
class StopRequest extends Exception {}
class RedirectRequest extends Exception {}
function check_admin_referer($action) { if (($GLOBALS['valid_nonce'] ?? true) !== true) throw new StopRequest('nonce'); }
function wp_die($message, ...$args) { throw new StopRequest($message); }
function wp_safe_redirect($url) { throw new RedirectRequest($url); }
function wp_get_referer() { return home_url('/moje-konto/'); }
function absint($n) { return abs((int)$n); }
function sanitize_email($s) { return trim($s); }
function sanitize_text_field($s) { return trim(strip_tags($s)); }
function sanitize_textarea_field($s) { return trim(strip_tags($s)); }
function wp_unslash($s) { return $s; }
function is_email($s) { return filter_var($s,FILTER_VALIDATE_EMAIL); }
function is_wp_error($s) { return false; }
function update_user_meta($id,$key,$value) { $GLOBALS['meta'][$id][$key]=$value; }
function wp_insert_user($data) { $id=20+count($GLOBALS['users']);$GLOBALS['users'][$id]=(object)array('ID'=>$id,'roles'=>array($data['role']),'user_email'=>$data['user_email'],'display_name'=>$data['display_name']);$GLOBALS['last_created']=$id;return $id; }
function denied($callback,$label) { try { $callback(); check(false,$label); } catch(StopRequest $e) { check(true,$label); } }
function redirected($callback,$label) { try { $callback(); check(false,$label); } catch(RedirectRequest $e) { check(true,$label); } }
$actor=2; $_POST=array('account_role'=>'administrator');denied('kv_create_account','Cannot create administrator');
$_POST=array('account_role'=>'editor');denied('kv_create_account','Salesperson cannot create salesperson');
$_POST=array('account_role'=>'subscriber','email'=>'new@example.test','password'=>'example-long-password','display_name'=>'New','salesperson_id'=>3);
redirected('kv_create_account','Salesperson creates client');check(kv_salesperson_id($last_created)===2,'Client belongs to creator, ignores spoofed salesperson');
$valid_nonce=false;denied('kv_create_account','Invalid nonce denies account mutation');$valid_nonce=true;
$actor=5;denied('kv_create_account','Client cannot create users');
$actor=1;$_POST['account_role']='editor';redirected('kv_create_account','Admin creates salesperson');check(kv_get_user_configurator_role($last_created)==='handlowiec','New account gets editor only');
$actor=2;$_POST=array('client_id'=>6,'salesperson_id'=>2);denied('kv_assign_client','Salesperson cannot steal client');
$actor=1;$_POST=array('client_id'=>6,'salesperson_id'=>2);redirected('kv_assign_client','Admin reassigns client');check(kv_salesperson_id(6)===2,'Reassignment persisted');
$actor=4;check(kv_order_owner_for_save(array('client_user_id'=>5))===5,'Office can prepare client order');check(kv_order_owner_for_save(array())===0,'Office must select client');
$wpdb->rows[10]=order_fixture('new');$_POST=array('order_id'=>10,'tracking_number'=>'XYZ','revision'=>'0');$_GET=array('order_id'=>10);
denied('kv_save_documents','Office cannot update unforwarded documents');denied('kv_download_invoice','Office cannot download unforwarded invoice');
$wpdb->rows[10]=order_fixture('submitted',5,'2026-11-19 12:00:00');
redirected('kv_save_documents','Office saves tracking after handover');check($wpdb->rows[10]->tracking_number==='XYZ','Tracking persisted');
$actor=6;denied('kv_download_invoice','Other client cannot download invoice');denied('kv_export_order','Other client cannot export');
$actor=5;$_POST['discount']='101';denied('kv_export_order','Invalid discount denied');
$actor=1;$wpdb->rows[10]=order_fixture('completed');check(kv_transition_order(10,'completed')===1,'Admin confirms legacy handover');
$actor=4;check(kv_get_order_by_id(10)!==null,'Office sees explicitly confirmed legacy order');
echo "PASS: $checks checks (roles, ownership, workflow, CAS, notifications, accounts, documents, pricing).\n";
