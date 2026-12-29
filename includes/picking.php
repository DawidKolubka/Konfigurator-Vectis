<?php
defined('ABSPATH') or die('Brak dostępu');

function kv_picking_items($order) {
    $data = maybe_unserialize($order->order_data ?? '');
    if (is_string($data)) $data = json_decode($data, true);
    $items = array();
    if (!is_array($data['items'] ?? null)) return $items;
    foreach (array_values($data['items']) as $i => $item) {
        if (!is_array($item)) continue;
        $item['quantity'] = max(1, (int) ($item['quantity'] ?? 1));
        $items[$i] = kv_flat_order_item($item);
    }
    return $items;
}

// Lista pomocnicza dla całego zamówienia. Postęp jest zapisywany na poziomie zestawu.
function kv_stock_totals($items) {
    $groups = array();
    $mechanisms = get_option('kv_mechanizm_options', array());
    $techs = get_option('kv_technologia_options', array());
    $colors = get_option('kv_kolor_mechanizmu_options', array());
    foreach ($items as $item) {
        $ids = $names = array();
        foreach (array('seria', 'ksztalt', 'uklad', 'kolor_ramki') as $field) {
            $catalog = get_option('kv_' . $field . '_options', array());
            $id = (string) ($item[$field] ?? '');
            $ids[] = $id;
            $names[] = $catalog[$id]['name'] ?? ($id !== '' ? $id : '?');
        }
        $key = 'frame:' . json_encode($ids);
        if (!isset($groups[$key])) $groups[$key] = array('Ramka · ' . implode(' / ', $names), 0);
        $groups[$key][1] += $item['quantity'];
        for ($i = 0; $i < 10; ++$i) {
            $m = (string) ($item['mechanizm_' . $i] ?? '');
            if ($m === '') continue;
            $t = (string) ($item['technologia_' . $i] ?? '');
            $c = (string) ($item['kolor_mechanizmu_' . $i] ?? '');
            $tech = kv_resolve_summary_technology($techs, $t, $m, $c);
            $key = 'mechanism:' . json_encode(array($ids[0], $m, $t, $c));
            $parts = array($names[0], $mechanisms[$m]['name'] ?? 'ID ' . $m,
                $tech['technology'] ?? $techs[$t]['technology'] ?? $t, $colors[$c]['name'] ?? $c);
            if (!isset($groups[$key])) $groups[$key] = array('Mechanizm · ' . implode(' / ', array_filter($parts, 'strlen')), 0);
            $groups[$key][1] += $item['quantity'];
        }
    }
    return $groups;
}

function kv_picking_panel($order) {
    $order = (object) $order;
    if (!kv_can_process_order($order)) return;
    $items = kv_picking_items($order);
    $state = kv_fulfillment($order);
    if (!$state || !$items) return;
    $total = $picked = $sent = 0;
    foreach ($items as $i => $item) {
        $total += $item['quantity'];
        $picked += $state['picking'][$i]['picked'] ?? 0;
        $sent += $state['picking'][$i]['sent'] ?? 0;
    }
    echo '<details style="margin:12px 0"><summary style="cursor:pointer;font-weight:600">Kompletowanie · zebrano ' . $picked . '/' . $total . ' · wysłano ' . $sent . '/' . $total . '</summary>';
    echo '<details><summary>Lista magazynowa całego zamówienia</summary><ul>';
    foreach (kv_stock_totals($items) as list($label, $count)) {
        echo '<li><strong>' . $count . ' × </strong>' . esc_html($label) . '</li>';
    }
    echo '</ul></details>';
    echo '<p>Wpisuj łączne liczby pełnych zestawów od początku realizacji. Zebrane obejmują również wysłane. Przy wysyłce części zestawu opisz braki poniżej.</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
    wp_nonce_field('kv_pick_' . $order->id);
    echo '<input type="hidden" name="action" value="kv_pick"><input type="hidden" name="order_id" value="' . (int) $order->id . '">';
    echo '<input type="hidden" name="revision" value="' . (int) $state['revision'] . '">';
    foreach ($items as $i => $item) {
        $row = $state['picking'][$i] ?? array('picked'=>0, 'sent'=>0, 'note'=>'');
        $max = $item['quantity'];
        echo '<fieldset style="border:1px solid #ccd0d4;padding:10px;margin:12px 0;min-width:0"><legend>Pozycja ' . ($i+1) . ' · ' . $max . ' szt.</legend>';
        echo '<strong>' . esc_html(kv_item_description($item)) . '</strong>';
        kv_order_preview($item);
        echo '<p>Do zebrania: ' . ($max - $row['picked']) . ' · Do wysłania: ' . ($max - $row['sent']) . '</p>';
        foreach (array('picked'=>'Zebrano', 'sent'=>'Wysłano') as $field => $label) {
            echo '<label style="display:inline-block;margin:4px">' . $label . ' <input required style="width:6em" type="number" min="0" max="' . $max . '" name="sets[' . $i . '][' . $field . ']" value="' . (int) $row[$field] . '"></label>';
        }
        echo '<button type="button" class="button" onclick="const input=this.closest(\'fieldset\').querySelector(\'input\');input.value=input.max">Zebrano wszystkie</button>';
        echo '<p><label>Braki i uwagi wewnętrzne<textarea style="width:100%" maxlength="500" name="sets[' . $i . '][note]">' . esc_textarea($row['note']) . '</textarea></label></p></fieldset>';
    }
    echo '<button class="button button-primary">Zapisz postęp</button><p>Zapis nie zmienia statusu i nie powiadamia klienta. Nadanie zapisz w sekcji „Dokumenty i wysyłka”.</p></form></details>';
}

function kv_save_picking() {
    $id = absint($_POST['order_id'] ?? 0);
    check_admin_referer('kv_pick_' . $id);
    $order = kv_get_order_by_id($id);
    if (!kv_can_process_order($order)) wp_die('Brak uprawnień.', '', array('response'=>403));
    $state = kv_fulfillment($order);
    kv_check_revision($state);
    $items = kv_picking_items($order);
    $sets = $_POST['sets'] ?? null;
    if (!$items || !is_array($sets) || count($sets) !== count($items)) wp_die('Niepełna lista pozycji. Odśwież zamówienie.');
    foreach ($items as $i => $item) {
        $row = $sets[$i] ?? null;
        $limits = array('options'=>array('min_range'=>0, 'max_range'=>$item['quantity']));
        $picked = filter_var($row['picked'] ?? '', FILTER_VALIDATE_INT, $limits);
        $sent = filter_var($row['sent'] ?? '', FILTER_VALIDATE_INT, $limits);
        if ($picked === false || $sent === false || $sent > $picked || !is_string($row['note'] ?? null)) {
            wp_die('Sprawdź pozycję ' . ($i+1) . '. Wysłane nie mogą przekroczyć zebranych ani zamówionych zestawów.');
        }
        $note = sanitize_textarea_field(wp_unslash($row['note']));
        if (preg_match_all('/./us', $note) > 500) wp_die('Uwagi są za długie.');
        $state['picking'][$i] = compact('picked','sent','note');
    }
    if (!kv_store_fulfillment($order, $state)) wp_die('Nie zapisano postępu. Odśwież zamówienie i sprawdź stan.');
    wp_safe_redirect(wp_get_referer() ?: home_url('/moje-konto/'));
    exit;
}
add_action('admin_post_kv_pick', 'kv_save_picking');
