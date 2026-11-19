<?php
defined('ABSPATH') or die('Brak dostępu');

function kv_item_slots($item) {
    $layouts = get_option('kv_uklad_options', array());
    $name = $layouts[$item['uklad'] ?? '']['name'] ?? '';
    if (preg_match('/X(\d+)/i', $name, $m)) return max(1, min(10, (int) $m[1]));
    return stripos($name, 'pionowy') !== false || stripos($name, 'poziomy') !== false ? 2 : 1;
}

function kv_price_value($value) {
    $value = str_replace(',', '.', (string) $value);
    return is_numeric($value) && (float) $value >= 0 ? (float) $value : null;
}

function kv_item_unit_price($item) {
    $frames = get_option('kv_kolor_ramki_options', array());
    $techs = get_option('kv_technologia_options', array());
    $frame = $frames[$item['kolor_ramki'] ?? ''] ?? array();
    $slots = kv_item_slots($item);
    $frame_price = !empty($frame['price_x' . $slots]) ? $frame['price_x' . $slots] : ($frame['price'] ?? null);
    $sum = kv_price_value($frame_price);
    if ($sum === null) return null;
    for ($i = 0; $i < $slots; $i++) {
        $mech = $item['mechanizm_' . $i] ?? ($item['mechanizmy'][$i]['mechanizm_id'] ?? '');
        $id = $item['technologia_' . $i] ?? ($item['mechanizmy'][$i]['technologia_id'] ?? '');
        $color = $item['kolor_mechanizmu_' . $i] ?? ($item['mechanizmy'][$i]['kolor_mechanizmu_id'] ?? '');
        if ($mech === '') continue;
        $tech = kv_resolve_summary_technology($techs, $id, $mech, $color);
        $price = kv_price_value($tech['price'] ?? null);
        if ($price === null) return null;
        $sum += $price;
    }
    return round($sum, 2);
}

function kv_snapshot_order_prices($data) {
    foreach (($data['items'] ?? array()) as $i => $item) {
        if (!is_array($item)) continue;
        unset($data['items'][$i]['kv_unit_price']);
        $price = kv_item_unit_price($item);
        if ($price !== null) $data['items'][$i]['kv_unit_price'] = $price;
    }
    return $data;
}

function kv_item_description($item) {
    $parts = array();
    foreach (array('seria' => 'kv_seria_options', 'ksztalt' => 'kv_ksztalt_options', 'uklad' => 'kv_uklad_options', 'kolor_ramki' => 'kv_kolor_ramki_options') as $field => $option) {
        $options = get_option($option, array());
        $parts[] = $options[$item[$field] ?? '']['name'] ?? (string) ($item[$field] ?? '');
    }
    $techs = get_option('kv_technologia_options', array());
    for ($i = 0; $i < kv_item_slots($item); $i++) {
        $id = $item['technologia_' . $i] ?? ($item['mechanizmy'][$i]['technologia_id'] ?? '');
        $mech = $item['mechanizm_' . $i] ?? ($item['mechanizmy'][$i]['mechanizm_id'] ?? '');
        $color = $item['kolor_mechanizmu_' . $i] ?? ($item['mechanizmy'][$i]['kolor_mechanizmu_id'] ?? '');
        $tech = kv_resolve_summary_technology($techs, $id, $mech, $color);
        if ($tech) $parts[] = ($tech['technology'] ?? $tech['name'] ?? '') . ' ' . ($tech['code'] ?? '');
    }
    return implode(' / ', array_filter($parts, 'strlen'));
}

if (!function_exists('kv_resolve_summary_technology')) {
    function kv_resolve_summary_technology($options, $technology_id, $mechanism_id, $color_id) {
        $selected = $options[$technology_id] ?? null;
        if (!is_array($selected) || !isset($selected['group']) || (string) $selected['group'] !== (string) $mechanism_id) {
            return array();
        }
        if ($color_id === '' || $color_id === null ||
            (isset($selected['color']) && (string) $selected['color'] === (string) $color_id)) {
            return $selected;
        }
        // Zmiana koloru nie może zmienić rodzaju technologii.
        if (!empty($selected['technology'])) {
            foreach ($options as $candidate) {
                if (isset($candidate['group'], $candidate['technology'], $candidate['color']) &&
                    (string) $candidate['group'] === (string) $mechanism_id &&
                    $candidate['technology'] === $selected['technology'] &&
                    (string) $candidate['color'] === (string) $color_id) {
                    return $candidate;
                }
            }
        }
        return $selected;
    }
}


