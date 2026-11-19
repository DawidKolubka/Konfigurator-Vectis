<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
// Test rzeczywistej funkcji z pliku podsumowania, bez uruchamiania sesji WordPress.
$source = file_get_contents(__DIR__ . '/../includes/konfigurator/frontend/podsumowanie.php');
$start = strpos($source, "if (!function_exists('kv_resolve_summary_technology'))");
$end = strpos($source, 'if (session_status()', $start);
eval(substr($source, $start, $end - $start));
set_error_handler(function($severity, $message) { throw new Exception($message); });
$options = [
 10 => ['group'=>1,'technology'=>'Francuskie','color'=>2,'price'=>'22,13','code'=>'FR'],
 11 => ['group'=>1,'technology'=>'TV-R-SAT','color'=>2,'price'=>'45,50','code'=>'TV'],
 12 => ['group'=>1,'technology'=>'TV-R-SAT','color'=>3,'price'=>'50,00','code'=>'TV3'],
 13 => ['group'=>1,'technology'=>'TV-R-SAT','color'=>2,'price'=>'99','code'=>'DUP'],
 14 => ['group'=>2,'technology'=>'TV-R-SAT','color'=>4,'price'=>'60','code'=>'OTHER'],
 0 => ['group'=>1,'technology'=>'Zero','color'=>0,'price'=>'1','code'=>'ZERO'],
];
$cases = [[11,1,2,'TV'],[11,'1','2','TV'],[11,1,3,'TV3'],[11,1,4,'TV'],[11,1,'','TV'],[99,1,2,null],[11,2,2,null],[0,1,0,'ZERO']];
foreach ($cases as [$id,$group,$color,$code]) {
 $actual = kv_resolve_summary_technology($options,$id,$group,$color);
 if (($actual['code'] ?? null) !== $code) throw new Exception('Niepoprawny wariant');
 if ($id === 11 && $group == 1 && ($actual['technology'] ?? '') !== 'TV-R-SAT') throw new Exception('Zmieniono typ technologii');
}
$result = kv_resolve_summary_technology($options,11,1,2);
if (floatval(str_replace(',', '.', $result['price'])) !== 45.5) throw new Exception('Niepoprawna cena');
echo "PASS: 8 przypadków wyboru wariantu i zgodność ceny; brak ostrzeżeń PHP.\n";
