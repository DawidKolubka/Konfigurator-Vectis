<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
ob_start(); require __DIR__.'/workflow.php'; ob_end_clean();
require __DIR__.'/../includes/zamowienia/admin.php';
function esc_attr($s) { return htmlspecialchars((string)$s,ENT_QUOTES); }
function esc_textarea($s) { return esc_html($s); }
function esc_js($s) { return addslashes($s); }
function wp_nonce_field(...$a) { echo '<input type="hidden" name="_wpnonce" value="test">'; }
function wp_create_nonce(...$a) { return 'test'; }
function wp_nonce_url($url,...$a) { return $url; }
function current_user_can($cap) { return in_array(kv_get_user_configurator_role(),array('administrator','handlowiec','biuro'),true); }
function selected($a,$b,$echo=true) { return $a==$b?' selected':''; }
function mysql2date($format,$date) { return date($format,strtotime($date)); }
function get_permalink() { return home_url('/moje-konto/'); }
function add_query_arg($args,$url='') { return $url.'?'.http_build_query($args); }
class RenderDB extends FakeDB { function get_var(...$a) { return 0; } function get_results($q,$format=null) { return strpos($q, 'vectis_order_comments') !== false ? array() : parent::get_results($q,$format); } }
$wpdb=new RenderDB(); $_GET=$_POST=array();
$wpdb->rows[10]=order_fixture('new');
$wpdb->rows[11]=order_fixture('submitted',6,'2026-11-19 12:00:00'); $wpdb->rows[11]->id=11; $wpdb->rows[11]->order_number='KV-OFFICE';
$meta[6]['kv_salesperson_id']=3;
foreach(array(1,2,4,5) as $id) {
 $actor=$id; $html=kv_moje_zamowienia_shortcode(array());
 check(strpos($html,'Moje zamówienia')!==false,'Frontend renders '.$id);
 if($id===4) { check(strpos($html,'KV-TEST')===false,'Office frontend hides unforwarded');check(strpos($html,'KV-OFFICE')!==false,'Office frontend includes forwarded'); }
 if($id===2) { check(strpos($html,'KV-OFFICE')===false,'Sales frontend hides other client');check(strpos($html,'Sprawdzone')!==false,'Sales handover action visible'); }
 if($id!==5) { ob_start(); kv_admin_page(); $admin=ob_get_clean(); check(strpos($admin,'Panel administracyjny')!==false,'Admin page renders '.$id); }
}
echo "PASS: frontend and admin render for four roles; $checks assertions including workflow suite.\n";

$options['kv_uklad_options'][2] = array('name'=>'X2 pionowy');
$options['kv_mechanizm_options'][0] = array('name'=>'Gniazdo','image'=>'fallback.svg','frame_image'=>'frame.svg');
$options['kv_mechanizm_options'][1] = array('name'=>'Włącznik','image'=>'switch.svg');
$options['kv_kolor_ramki_options'][2] = array('name'=>'Biel','image'=>'white.svg');
$preview_item = array('uklad'=>2,'kolor_ramki'=>2,'quantity'=>2,'mechanizm_0'=>0,'mechanizm_1'=>1);
$data = array('items'=>array($preview_item));
$actor = 4;
$wpdb->rows[11]->order_data = serialize($data);
ob_start(); kv_display_order_details($data); $admin=ob_get_clean();
$html=kv_moje_zamowienia_shortcode(array());
foreach (array($admin,$html) as $page) {
    foreach (array('frame.svg','switch.svg','white.svg','flex-direction:column') as $part) {
        check(strpos($page,$part)!==false,'Missing preview ' . $part);
    }
    check(strpos($page,'fallback.svg')===false,'Prefer frame image');
}
ob_start(); kv_order_preview(kv_flat_order_item(array('mechanizmy'=>array(1=>array('mechanizm_id'=>99))))); $old=ob_get_clean();
check(strpos($old,'ID 99')!==false,'Missing catalog fallback');
echo "PASS: $checks checks including order graphics.\n";
