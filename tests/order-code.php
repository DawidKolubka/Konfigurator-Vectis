<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/render.php';

// Przypadek z zamówienia 49. Dane katalogu ograniczone do pól używanych w podglądzie.
$options['kv_seria_options'] = array(array('name'=>'VECTIS DŹWIGIENKI','fragment'=>'ISD'));
$options['kv_ksztalt_options'] = array(array('name'=>'ROUND','snippet'=>'R'));
$options['kv_uklad_options'] = array(array('name'=>'X3 POZIOMY','code'=>'13'));
$options['kv_kolor_ramki_options'] = array(array('name'=>'PATYNA 04','code'=>'(P4)'));
$options['kv_mechanizm_options'] = array(
    array('name'=>'Pojedyncza dźwigienka','snippet'=>'1'),
    array('name'=>'Podwójna dźwigienka','snippet'=>'2'),
    array('name'=>'Gniazdo','snippet'=>'3')
);
$line = array('seria'=>'VECTIS DŹWIGIENKI','ksztalt'=>0,'uklad'=>0,'kolor_ramki'=>0,
    'mechanizm_0'=>0,'mechanizm_1'=>1,'mechanizm_2'=>2,'quantity'=>10);
$data = array('items'=>array($line));
$order = order_fixture('partially_completed',5,current_time('mysql'));
$order->order_data = serialize($data);
foreach (array('ISDR0-12300-13(P4)', 'ISDR0-12300-XYZ(AB)') as $expected) {
    ob_start();
    kv_display_order_details_frontend($order);
    $front = ob_get_clean();
    ob_start();
    kv_display_order_details($data);
    $admin = ob_get_clean();
    check(strpos($front,$expected)!==false,'Missing account code '.$expected);
    check(strpos($admin,$expected)!==false,'Missing admin code '.$expected);
    $options['kv_uklad_options'][0] = array('name'=>'X3 POZIOMY','snippet'=>'XYZ');
    $options['kv_kolor_ramki_options'][0] = array('name'=>'PATYNA 04','snippet'=>'(AB)');
}
echo "PASS: full product codes in both views.\n";
