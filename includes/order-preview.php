<?php
defined('ABSPATH') or die('Brak dostępu');

function kv_slot_image($mechanism) {
    return !empty($mechanism['frame_image']) ? $mechanism['frame_image'] : ($mechanism['image'] ?? '');
}

// Starsze zamówienia przechowują sloty jako osobną tablicę.
function kv_flat_order_item($item) {
    foreach ((array) ($item['mechanizmy'] ?? array()) as $i => $slot) {
        if (!is_numeric($i) || !is_array($slot)) continue;
        foreach (array('mechanizm', 'technologia', 'kolor_mechanizmu') as $field) {
            if (isset($slot[$field . '_id']) && !isset($item[$field . '_' . $i])) {
                $item[$field . '_' . $i] = $slot[$field . '_id'];
            }
        }
    }
    return $item;
}

function kv_order_preview($item) {
    $layouts = get_option('kv_uklad_options', array());
    $layout = $layouts[$item['uklad'] ?? '']['name'] ?? '';
    $frames = get_option('kv_kolor_ramki_options', array());
    $frame = $frames[$item['kolor_ramki'] ?? ''] ?? array();
    $shapes = get_option('kv_ksztalt_options', array());
    $shape = strtolower($shapes[$item['ksztalt'] ?? '']['name'] ?? '');
    $radius = $shape === 'round' ? '60px' : ($shape === 'cube' ? '0' : '6px');
    $mechanisms = get_option('kv_mechanizm_options', array());
    $direction = stripos($layout, 'pionowy') !== false ? 'column' : 'row';
    $count = kv_item_slots($item);
    if (!$layout) {
        for ($i = 1; $i < 10; ++$i) {
            if (isset($item['mechanizm_' . $i])) $count = $i + 1;
        }
    }
    echo '<div class="kv-order-preview" style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;margin:10px 0">';
    echo '<div style="max-width:100%;overflow:auto"><div style="display:flex;width:max-content;background:#f4f6f8;border:1px solid #bec7d0;padding:9px;gap:5px;border-radius:' . $radius . ';flex-direction:' . $direction . '">';
    for ($i = 0; $i < $count; ++$i) {
        $id = $item['mechanizm_' . $i] ?? '';
        $mechanism = $mechanisms[$id] ?? array();
        $url = kv_slot_image($mechanism);
        $label = ($i + 1) . '. ' . ($mechanism['name'] ?? ($id === '' ? 'Puste miejsce' : 'ID ' . $id));
        if ($url) {
            echo '<img loading="lazy" style="width:54px;height:54px;object-fit:contain" src="' . esc_url($url) . '" alt="' . esc_attr($label) . '" title="' . esc_attr($label) . '">';
        } else {
            echo '<span style="display:grid;place-items:center;min-height:54px;max-width:78px;font-size:12px;text-align:center;overflow-wrap:anywhere">' . esc_html($label) . '</span>';
        }
    }
    echo '</div></div>';
    if (!empty($frame['image'])) {
        echo '<img loading="lazy" style="width:42px;height:42px;object-fit:contain" src="' . esc_url($frame['image']) . '" alt="' . esc_attr($frame['name'] ?? 'Kolor ramki') . '">';
    }
    if (!$layout) echo '<small>Układ niedostępny w katalogu. Sprawdź dane pozycji.</small>';
    echo '</div>';
}
