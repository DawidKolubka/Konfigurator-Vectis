<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/render.php';

// Uruchom rzeczywisty renderer kroku 5 bez obsługi formularzy i sesji.
$source = file_get_contents(__DIR__ . '/../includes/konfigurator/frontend/podsumowanie.php');
$start = strpos($source, 'function render_item_row(');
$end = strpos($source, '?>', strpos($source, 'return $cena_calkowita;', $start));
eval(substr($source, $start, $end - $start));
$options['kv_ksztalt_options'] = [
    ['name'=>'SQUARE'], ['name'=>' Round '], ['name'=>'CUBE'], ['name'=>'DOT ROUND']
];
function summary_shape_row($shape, $current, $number) {
    $layouts = [['name'=>'X1','code'=>'11'],['name'=>'X2 POZIOMY','code'=>'12']];
    $item = ['seria'=>'VECTIS','ksztalt'=>$shape,'uklad'=>$shape == 1 ? 1 : 0,
        'kolor_ramki'=>0,'quantity'=>1,'mechanizm_0'=>0,'mechanizm_1'=>0];
    ob_start();
    render_item_row($number, $item, $layouts, [['name'=>'Brąz','code'=>'(LB)']],
        [['name'=>'Dźwigienka','snippet'=>'1']], [], $current, $current ? null : $number-1);
    return ob_get_clean();
}
foreach ([[0,1],[1,'0'],[2,0,1],[0,3,99]] as $ids) {
    foreach ([true,false] as $lastCurrent) {
        $html = '';
        foreach ($ids as $i=>$id) {
            $html .= summary_shape_row($id, $lastCurrent && $i === count($ids)-1, $i+1);
        }
        preg_match_all('/class="ramka-image-container([^"]*)"/', $html, $matches);
        $expected = array_map(function($id) {
            return [0=>'square',1=>'round',2=>'cube',3=>'round'][$id] ?? '';
        }, $ids);
        check(array_map('trim', $matches[1]) === $expected, 'Kształty w podsumowaniu: '.implode(', ', $expected));
    }
}
check(strpos($source, 'selected_shape_name') === false, 'Podsumowanie nie może nadpisywać kształtów ostatnim wyborem');
echo "PASS: independent shapes in saved and current summary rows.\n";
