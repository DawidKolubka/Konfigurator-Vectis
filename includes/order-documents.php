<?php
defined('ABSPATH') or die('Brak dostępu');

function kv_can_process_order($order) {
    return $order && kv_can_view_order($order) && !empty(((object) $order)->handed_over_at)
        && in_array(kv_get_user_configurator_role(), array('biuro', 'administrator'), true);
}

function kv_order_documents_form($order) {
    $order = (object) $order;
    if (!kv_can_view_order($order)) return;
    echo '<details><summary>Dokumenty i wysyłka</summary>';
    if (!empty($order->tracking_number)) echo '<p>Numer listu: ' . esc_html($order->tracking_number) . '</p>';
    $invoice_name = get_option('kv_invoice_name_' . $order->id);
    if ($invoice_name) {
        $url = wp_nonce_url(add_query_arg(array('action' => 'kv_download_invoice', 'order_id' => $order->id), admin_url('admin-post.php')), 'kv_invoice_' . $order->id);
        echo '<p><a href="' . esc_url($url) . '">Pobierz fakturę: ' . esc_html($invoice_name) . '</a></p>';
    }
    if (kv_can_process_order($order)) {
        echo '<form method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('kv_documents_' . $order->id);
        echo '<input type="hidden" name="action" value="kv_save_documents"><input type="hidden" name="order_id" value="' . (int) $order->id . '">';
        echo '<p><label>Numer listu przewozowego <input name="tracking_number" maxlength="190" value="' . esc_attr($order->tracking_number ?? '') . '"></label></p>';
        echo '<p><label>Faktura PDF (do 2 MB; zastępuje poprzednią) <input type="file" name="invoice" accept="application/pdf"></label></p><button class="button">Zapisz dokumenty</button></form>';
    }
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><h4>Tabela dla klienta</h4>';
    wp_nonce_field('kv_export_' . $order->id);
    echo '<input type="hidden" name="action" value="kv_export_order"><input type="hidden" name="order_id" value="' . (int) $order->id . '">';
    $user = get_userdata(get_current_user_id());
    echo '<p><label>Twoje dane na dokumencie <textarea name="seller_details" required>' . esc_textarea($user->display_name . "\n" . $user->user_email) . '</textarea></label></p>';
    echo '<p><label>Rabat na całość (%) <input name="discount" type="number" min="0" max="100" step="0.01" value="0" required></label></p><button class="button">Pobierz tabelę HTML</button></form>';
    echo '</details>';
}

function kv_save_documents() {
    global $wpdb;
    $id = absint($_POST['order_id'] ?? 0);
    check_admin_referer('kv_documents_' . $id);
    if (!kv_can_process_order(kv_get_order_by_id($id))) wp_die('Brak uprawnień.', '', array('response' => 403));
    $tracking = is_string($_POST['tracking_number'] ?? null) ? sanitize_text_field(wp_unslash($_POST['tracking_number'])) : '';
    if (strlen($tracking) > 190) wp_die('Numer listu jest za długi.');
    $invoice = $_FILES['invoice'] ?? null;
    if ($invoice && ($invoice['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
        if ($invoice['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($invoice['tmp_name']) || filesize($invoice['tmp_name']) > 2 * 1024 * 1024) wp_die('Błąd pliku lub przekroczono limit 2 MB.');
        $content = file_get_contents($invoice['tmp_name']);
        $name = sanitize_file_name($invoice['name']);
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'pdf' || substr($content, 0, 5) !== '%PDF-') wp_die('Wymagany plik PDF.');
        // Prywatne dane, bez publicznego URL do uploads. Nie ładuj plików z autoload.
        $encoded = base64_encode($content);
        if (!update_option('kv_invoice_data_' . $id, $encoded, false) && get_option('kv_invoice_data_' . $id) !== $encoded) wp_die('Nie udało się zapisać faktury.');
        update_option('kv_invoice_name_' . $id, $name, false);
    }
    if ($wpdb->update($wpdb->prefix . 'vectis_orders', array('tracking_number' => $tracking), array('id' => $id)) === false) wp_die('Błąd zapisu numeru listu.');
    wp_safe_redirect(wp_get_referer() ?: home_url('/moje-konto/'));
    exit;
}
add_action('admin_post_kv_save_documents', 'kv_save_documents');

function kv_download_invoice() {
    $id = absint($_GET['order_id'] ?? 0);
    check_admin_referer('kv_invoice_' . $id);
    if (!kv_get_order_by_id($id)) wp_die('Brak uprawnień.', '', array('response' => 403));
    $content = base64_decode(get_option('kv_invoice_data_' . $id, ''), true);
    if (!$content) wp_die('Brak faktury.', '', array('response' => 404));
    while (ob_get_level()) ob_end_clean();
    nocache_headers();
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: attachment; filename="faktura-' . $id . '.pdf"');
    echo $content;
    exit;
}
add_action('admin_post_kv_download_invoice', 'kv_download_invoice');

function kv_export_order() {
    $id = absint($_POST['order_id'] ?? 0);
    check_admin_referer('kv_export_' . $id);
    $order = kv_get_order_by_id($id);
    if (!$order) wp_die('Brak uprawnień.', '', array('response' => 403));
    $discount = is_scalar($_POST['discount'] ?? null) ? str_replace(',', '.', (string) $_POST['discount']) : '';
    if (!is_numeric($discount) || (float) $discount < 0 || (float) $discount > 100) wp_die('Rabat musi mieścić się w zakresie 0–100%.');
    $seller = is_string($_POST['seller_details'] ?? null) ? sanitize_textarea_field(wp_unslash($_POST['seller_details'])) : '';
    if (!$seller) wp_die('Uzupełnij dane sprzedawcy.');
    $data = maybe_unserialize($order->order_data);
    $items = is_array($data) ? ($data['items'] ?? array()) : array();
    if (!$items) wp_die('Brak pozycji do eksportu.');
    $rows = ''; $sum = 0; $current_prices = false;
    foreach ($items as $i => $item) {
        if (!is_array($item)) continue;
        $price = isset($item['kv_unit_price']) ? $item['kv_unit_price'] : kv_item_unit_price($item);
        if ($price === null) wp_die('Nie można ustalić ceny pozycji ' . ((int) $i + 1) . '. Uzupełnij cennik przed eksportem.');
        if (!isset($item['kv_unit_price'])) $current_prices = true;
        $quantity = max(1, (int) ($item['quantity'] ?? 1));
        $line = round($price * $quantity, 2); $sum += $line;
        $rows .= '<tr><td>' . ((int) $i + 1) . '</td><td>' . esc_html(kv_item_description($item)) . '</td><td>' . $quantity . '</td><td>' . number_format($price, 2, ',', ' ') . '</td><td>' . number_format($line, 2, ',', ' ') . '</td></tr>';
    }
    $discount_amount = round($sum * (float) $discount / 100, 2);
    while (ob_get_level()) ob_end_clean();
    nocache_headers();
    header('Content-Type: text/html; charset=UTF-8');
    header('Content-Disposition: attachment; filename="zamowienie-' . $id . '.html"');
    header('X-Content-Type-Options: nosniff');
    echo '<!doctype html><html lang="pl"><meta charset="utf-8"><title>Zestawienie zamówienia</title><style>body{font:15px Arial;margin:40px;color:#222}table{border-collapse:collapse;width:100%}td,th{border:1px solid #ccc;padding:10px;text-align:left}th{background:#eee}</style><h1>Zestawienie ' . esc_html($order->order_number) . '</h1><p>' . nl2br(esc_html($seller)) . '</p>';
    echo '<table><tr><th>Lp.</th><th>Pozycja</th><th>Ilość</th><th>Cena jedn. PLN</th><th>Wartość PLN</th></tr>' . $rows . '</table>';
    echo '<p>Suma: ' . number_format($sum, 2, ',', ' ') . ' PLN<br>Rabat ' . esc_html($discount) . '%: ' . number_format($discount_amount, 2, ',', ' ') . ' PLN<br><strong>Po rabacie: ' . number_format($sum - $discount_amount, 2, ',', ' ') . ' PLN</strong></p>';
    if ($current_prices) echo '<p>Zestawienie według aktualnego cennika — stare zamówienie nie zawiera zapisanych cen.</p>';
    echo '</html>';
    exit;
}
add_action('admin_post_kv_export_order', 'kv_export_order');
