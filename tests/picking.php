<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/render.php';
$actor = 4;
$wpdb->rows[10] = order_fixture('processing',5,current_time('mysql'));
$wpdb->rows[10]->order_data = serialize(array('items'=>array($preview_item,$preview_item)));
$rows = kv_stock_totals(kv_picking_items($wpdb->rows[10]));
check(count($rows)===3 && array_column($rows,1)===array(4,4,4),'Aggregate frames and mechanisms by quantity');
$changed = $preview_item;
$changed['kolor_mechanizmu_1'] = 3;
check(count(kv_stock_totals(array($preview_item,$changed)))===4,'Do not mix colors');
$mail = array();
$_POST=array('order_id'=>10,'revision'=>'0','sets'=>array(
    array('picked'=>'2','sent'=>'1','note'=>'Tylko ramka'),
    array('picked'=>'0','sent'=>'0','note'=>'Brak mechanizmów')
));
redirected('kv_save_picking','Office records whole sets');
check($wpdb->rows[10]->status==='processing' && !$mail,'No automatic status or mail');
denied('kv_save_picking','Stale progress blocked');
$_POST['revision']='1';
foreach (array(array('3','0'),array('-1','0'),array('1','2'),array('0.5','0')) as list($picked,$sent)) {
    $_POST['sets'][0]=compact('picked','sent')+array('note'=>'');
    denied('kv_save_picking','Invalid progress');
}
$_POST['sets'][0]=array('picked'=>'2','sent'=>'2','note'=>'');
foreach(array(5,2) as $actor) {
    denied('kv_save_picking','Only office and admin edit progress');
    check(strpos(kv_moje_zamowienia_shortcode(array()),'Brak mechanizmów')===false,'Private warehouse notes');
}
$actor=1;
redirected('kv_save_picking','Admin saves progress');
check(kv_fulfillment($wpdb->rows[10])['picking'][0]['sent']===2,'Final quantity');
echo "PASS: $checks checks including picking.\n";
