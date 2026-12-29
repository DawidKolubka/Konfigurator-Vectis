<?php
defined('ABSPATH') or die('Brak dostępu');

// Stary dokument pozostaje pod dotychczasowym kluczem, bez kopiowania PDF.
function kv_fulfillment($order) {
    if (($order->fulfillment ?? '') !== '') {
        $state = json_decode($order->fulfillment, true);
        if (!isset($state['revision']) || !is_array($state['shipments'] ?? null)) {
            return null;
        }
        return $state;
    }
    $state = array('revision' => 0, 'shipments' => array());
    $name = get_option('kv_invoice_name_' . $order->id);
    if ($name || !empty($order->tracking_number)) {
        $state['shipments'][] = array('tracking' => $order->tracking_number ?? '', 'date' => '',
            'contents' => '', 'files' => $name ? array('legacy' => $name) : array());
    }
    return $state;
}

function kv_shipping_text($field, $limit) {
    $value = $_POST[$field] ?? '';
    if (!is_string($value)) wp_die('Nieprawidłowa wartość pola.');
    $value = sanitize_text_field(wp_unslash($value));
    if (preg_match_all('/./us', $value) > $limit) wp_die('Za długa wartość pola.');
    return $value;
}

function kv_check_revision($state) {
    if (!$state || ($_POST['revision'] ?? null) !== (string) $state['revision']) {
        wp_die('Dane realizacji zmieniły się lub są niedostępne. Odśwież zamówienie.');
    }
}

// Równoczesny zapis z innej karty nie może nadpisać wysyłki.
function kv_store_fulfillment($order, $state, $tracking = null) {
    global $wpdb;
    ++$state['revision'];
    $json = json_encode($state, JSON_UNESCAPED_UNICODE);
    if ($json === false) return false;
    $fields = array('fulfillment' => $json);
    if ($tracking !== null) $fields['tracking_number'] = $tracking;
    return 1 === $wpdb->update($wpdb->prefix . 'vectis_orders', $fields, array(
        'id' => $order->id, 'fulfillment' => $order->fulfillment ?? null,
        'handed_over_at' => $order->handed_over_at, 'status' => $order->status
    ));
}

function kv_invoice_option($order, $key) {
    if (!is_string($key) || !preg_match('/^(legacy|[a-f0-9-]{36})$/D', $key)) return false;
    foreach (kv_fulfillment($order)['shipments'] ?? array() as $shipment) {
        if (isset($shipment['files'][$key])) {
            return 'kv_invoice_data_' . (int) $order->id . ($key === 'legacy' ? '' : '_' . $key);
        }
    }
    return false;
}

function kv_shipment_panel($order) {
    $state = kv_fulfillment($order);
    if (!$state) {
        echo '<p>Nie można odczytać historii wysyłek. Skontaktuj się z administratorem.</p>';
        return;
    }
    $id = (int) $order->id;
    foreach ($state['shipments'] as $i => $shipment) {
        echo '<p style="overflow-wrap:anywhere"><strong>Wysyłka ' . ($i + 1) . '</strong><br>';
        echo esc_html($shipment['date'] ?: 'Archiwalna');
        if ($shipment['tracking'] !== '') echo '<br>Numer listu: ' . esc_html($shipment['tracking']);
        if ($shipment['contents'] !== '') echo '<br>' . esc_html($shipment['contents']);
        foreach ($shipment['files'] as $key => $name) {
            $url = add_query_arg(array('action' => 'kv_download_invoice', 'order_id' => $id, 'file' => $key), admin_url('admin-post.php'));
            echo '<br><a href="' . esc_url(wp_nonce_url($url, 'kv_invoice_' . $id)) . '">Pobierz fakturę: ' . esc_html($name) . '</a>';
        }
        echo '</p>';
    }
    if (!kv_can_process_order($order)) return;
    foreach (array('new', 'attach') as $mode) {
        if ($mode === 'attach' && !$state['shipments']) continue;
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('kv_documents_' . $id);
        echo '<input type="hidden" name="action" value="kv_save_documents"><input type="hidden" name="order_id" value="' . $id . '">';
        echo '<input type="hidden" name="revision" value="' . (int) $state['revision'] . '">';
        if ($mode === 'new') {
            echo '<h4>Nowa wysyłka</h4><input type="hidden" name="shipment" value="new">';
            echo '<label>Numer listu przewozowego <input style="max-width:100%" name="tracking_number" maxlength="190"></label>';
            echo '<p><label>Co wysłano (widoczne dla klienta)<textarea name="contents" maxlength="500" placeholder="Np. tylko ramki, poz. 2"></textarea></label></p>';
            echo '<p>Podaj numer listu lub opis. Status zmieniasz oddzielnie.</p>';
        } else {
            echo '<h4>Dodatkowa faktura</h4><label>Wybierz wysyłkę <select name="shipment" required style="max-width:100%"><option value="">Wybierz</option>';
            foreach ($state['shipments'] as $i => $shipment) {
                echo '<option value="' . (int) $i . '">#' . ($i + 1) . ' ' . esc_html($shipment['tracking'] ?: $shipment['date']) . '</option>';
            }
            echo '</select></label>';
        }
        echo '<p><label>Faktura PDF (do 2 MB)<input style="max-width:100%" type="file" name="invoice" accept="application/pdf" ' . ($mode === 'attach' ? 'required' : '') . '></label></p>';
        echo '<button class="button" style="white-space:normal;height:auto">' . ($mode === 'new' ? 'Zapisz wysyłkę i powiadom' : 'Dodaj fakturę bez powiadomienia') . '</button></form>';
    }
}

function kv_notify_shipment($order, $shipment) {
    foreach (kv_delivery_recipients($order) as $recipient) {
        $staff = kv_get_user_configurator_role($recipient->ID) !== 'klient';
        $body = '<h2>Wysyłka do zamówienia ' . esc_html($order->order_number) . '</h2>';
        if ($shipment['tracking'] !== '') $body .= '<p>Numer listu: ' . esc_html($shipment['tracking']) . '</p>';
        if ($shipment['contents'] !== '') $body .= '<p>' . esc_html($shipment['contents']) . '</p>';
        $body .= '<p><a href="' . esc_url(kv_order_mail_url($order, $staff)) . '">Zobacz zamówienie i dokumenty</a></p>';
        if (!kv_send_order_email($recipient->user_email, 'Wysyłka do zamówienia ' . $order->order_number, $body, array('Content-Type: text/html; charset=UTF-8'))) {
            error_log('KV: nie udało się wysłać powiadomienia o wysyłce dla zamówienia ' . (int) $order->id);
        }
    }
}
