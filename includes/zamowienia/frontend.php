<?php
defined('ABSPATH') or die('Brak dostępu');

// Upewnij się, że środowisko WordPress jest załadowane na frontendzie
if (!defined('ABSPATH')) {
    require_once(dirname(__FILE__, 6) . '/wp-load.php');
}

/**
 * Shortcode do wyświetlania zamówień użytkownika na frontend
 */
function kv_moje_zamowienia_shortcode($atts) {
    // Sprawdź czy użytkownik jest zalogowany
    if (!is_user_logged_in()) {
        return '<div class="kv-notice kv-notice-error">
            <p>Musisz być zalogowany, aby zobaczyć swoje zamówienia. <a href="' . wp_login_url() . '">Zaloguj się</a></p>
        </div>';
    }

    $user_id = get_current_user_id();
    $user_role = kv_get_user_configurator_role($user_id);
    if (empty($user_role)) {
        error_log('KV: Nie wykryto roli użytkownika o ID ' . $user_id);
        $user_role = 'klient';
    }
    
    $notice = '';
    // Obsługa akcji
    if (isset($_POST['kv_action'], $_POST['kv_frontend_nonce'], $_POST['order_id']) && is_scalar($_POST['kv_frontend_nonce']) && is_scalar($_POST['order_id']) && wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['kv_frontend_nonce'])), 'kv_frontend_action')) {
        $order_id = intval($_POST['order_id']);
        
        // Sprawdź uprawnienia w zależności od roli
        $order = kv_get_order_by_id($order_id);
        if (!$order) {
            return '<div class="kv-notice kv-notice-error"><p>Zamówienie nie istnieje.</p></div>';
        }
        
        // Sprawdź uprawnienia w zależności od roli
        $has_permission = false;
        switch ($user_role) {
            case 'administrator':
                $has_permission = true; // Administrator ma dostęp do wszystkiego
                break;
            case 'handlowiec':
                $has_permission = kv_user_can('kv_manage_client_orders'); // Handlowiec może zarządzać zamówieniami klientów
                break;
            case 'biuro':
                $has_permission = kv_user_can('kv_process_orders'); // Biuro może przetwarzać zamówienia
                break;
            case 'klient':
            default:
                $has_permission = ($order->user_id == $user_id); // Klient tylko swoje zamówienia
                break;
        }
        
        if (!$has_permission) {
            return '<div class="kv-notice kv-notice-error"><p>Nie masz uprawnień do tej akcji.</p></div>';
        }
        
        switch ($_POST['kv_action']) {
            case 'cancel_order':
                if (in_array($order->status, array('draft', 'submitted'), true) && kv_cancel_order($order_id)) {
                    $notice = '<div class="kv-notice kv-notice-success"><p>Zamówienie zostało anulowane.</p></div>';
                } else {
                    $notice = '<div class="kv-notice kv-notice-error"><p>Błąd podczas anulowania zamówienia.</p></div>';
                }
                break;
                

        }
    }
    
    ob_start();
    ?>
    
    <div class="kv-frontend-orders">
        <?php echo $notice; ?>
        <h2>Moje zamówienia 
            <small>(<?php echo esc_html(kv_get_role_display_name($user_role)); ?>)</small>
        </h2>
        
        <?php
        // Pobierz zamówienia w zależności od roli użytkownika
        switch ($user_role) {
            case 'administrator':
                // Administrator widzi wszystkie zamówienia
                $orders = kv_get_orders();
                break;
            case 'handlowiec':
                // Handlowiec widzi zamówienia swoich klientów (można rozszerzyć o przypisanie klientów)
                $orders = kv_get_orders(); // Na razie wszystkie, można dodać filtrowanie
                break;
            case 'biuro':
                // Biuro widzi zamówienia do przetworzenia (submitted, processing)
                $orders = kv_get_orders_by_status(['submitted', 'processing']);
                break;
            case 'klient':
            default:
                // Klient widzi tylko swoje zamówienia
                $orders = kv_get_user_orders($user_id);
                break;
        }
        
        if (empty($orders)) {
            if ($user_role === 'klient') {
                echo '<p>Nie masz jeszcze żadnych zamówień. <a href="' . site_url('/konfigurator/') . '">Rozpocznij konfigurację</a></p>';
            } else {
                echo '<p>Brak zamówień do wyświetlenia.</p>';
            }
        } else {
            ?>
            <div class="kv-orders-table-container">
                <table class="kv-orders-table">
                    <thead>
                        <tr>
                            <th>Nr zamówienia</th>
                            <th>Nr zamówienia klienta</th>
                            <th>Data utworzenia</th>
                            <th>Status</th>
                            <th>Szczegóły</th>
                            <th>Akcje</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($orders as $order): $order = (object) $order; ?>
                            <tr>
                                <td><?php echo esc_html($order->order_number); ?></td>
                                <td><?php echo esc_html($order->customer_order_number ?: '-'); ?></td>
                                <td><?php echo esc_html(!empty($order->created_at) && strtotime($order->created_at) ? mysql2date('d.m.Y H:i', $order->created_at) : '—'); ?></td>
                                <td>
                                    <span class="kv-status kv-status-<?php echo esc_attr($order->status); ?>">
                                        <?php echo kv_get_status_label($order->status); ?>
                                    </span>
                                </td>
                                <td>
                                    <button type="button" class="kv-btn kv-btn-secondary" aria-expanded="false" aria-controls="order-details-<?php echo (int) $order->id; ?>" onclick="toggleOrderDetails(<?php echo (int) $order->id; ?>, this)">
                                        Pokaż szczegóły
                                    </button>
                                </td>
                                <td>
                                    <div class="kv-actions">
                                        <?php if ($order->status === 'draft'): ?>
                                            <a class="kv-btn kv-btn-primary" href="<?php echo esc_url(add_query_arg(array('edit_order' => (int) $order->id, 'step' => 5, 'return_url' => get_permalink()), site_url('/konfigurator/'))); ?>">Edytuj</a>
                                        <?php endif; ?>
                                        
                                        <?php if (in_array($order->status, ['draft', 'submitted'])): ?>
                                            <form method="post" style="display: inline;" onsubmit="return confirm('Czy na pewno chcesz anulować to zamówienie?')">
                                                <?php wp_nonce_field('kv_frontend_action', 'kv_frontend_nonce'); ?>
                                                <input type="hidden" name="kv_action" value="cancel_order">
                                                <input type="hidden" name="order_id" value="<?php echo $order->id; ?>">
                                                <button type="submit" class="kv-btn kv-btn-danger">Anuluj</button>
                                            </form>
                                        <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                            <tr id="order-details-<?php echo $order->id; ?>" class="kv-order-details-row" style="display: none;">
                                <td colspan="6">
                                    <div class="kv-order-details">
                                        <?php kv_display_order_details_frontend($order); ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
            
            <div class="kv-new-order-section">
                <a href="<?php echo site_url('/konfigurator/?new_order=1'); ?>" class="kv-btn kv-btn-primary kv-btn-large">
                    Utwórz nowe zamówienie
                </a>
            </div>
            <?php
        }
        ?>
    </div>
    
    <style>
    .kv-frontend-orders {
        width: 100%;
        min-width: 0;
        box-sizing: border-box;
        max-width: 1200px;
        margin: 0 auto;
        padding: 20px;
    }
    
    .kv-frontend-orders .kv-btn {
        line-height: 1.4;
        min-height: 0;
        letter-spacing: normal;
        text-transform: none;
        white-space: normal;
    }

    .kv-orders-table-container {
        overflow-x: auto;
        margin: 20px 0;
    }
    
    .kv-orders-table {
        width: 100%;
        border-collapse: collapse;
        background: white;
        box-shadow: 0 2px 4px rgba(0,0,0,0.1);
    }
    
    .kv-orders-table th,
    .kv-orders-table td {
        padding: 12px;
        text-align: left;
        border-bottom: 1px solid #ddd;
    }
    
    .kv-orders-table th {
        background-color: #f8f9fa;
        font-weight: 600;
    }
    
    .kv-orders-table tbody tr:hover {
        background-color: #f5f5f5;
    }
    
    .kv-status {
        padding: 4px 8px;
        border-radius: 4px;
        font-size: 12px;
        font-weight: 600;
        text-transform: uppercase;
    }
    
    .kv-status-draft {
        background-color: #fff3cd;
        color: #856404;
    }
    
    .kv-status-new {
        background-color: #e0cffc;
        color: #6f42c1;
    }
    
    .kv-status-submitted {
        background-color: #d1ecf1;
        color: #0c5460;
    }
    
    .kv-status-processing {
        background-color: #fff3cd;
        color: #856404;
    }
    
    .kv-status-partially_completed {
        background-color: #ffeaa7;
        color: #d63384;
    }
    
    .kv-status-completed {
        background-color: #d4edda;
        color: #155724;
    }
    
    .kv-status-cancelled {
        background-color: #f8d7da;
        color: #721c24;
    }
    
    .kv-btn {
        padding: 8px 16px;
        border: none;
        border-radius: 4px;
        cursor: pointer;
        text-decoration: none;
        display: inline-block;
        font-size: 14px;
        margin: 2px;
        transition: background-color 0.2s;
    }
    
    .kv-btn-primary {
        background-color: #007cba;
        color: white;
    }
    
    .kv-btn-primary:hover {
        background-color: #005a87;
    }
    
    .kv-btn-secondary {
        background-color: #6c757d;
        color: white;
    }
    
    .kv-btn-secondary:hover {
        background-color: #545b62;
    }
    
    .kv-btn-danger {
        background-color: #dc3545;
        color: white;
    }
    
    .kv-btn-danger:hover {
        background-color: #c82333;
    }
    
    .kv-btn-large {
        padding: 12px 24px;
        font-size: 16px;
    }
    
    .kv-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 4px;
    }
    
    .kv-order-details {
        background-color: #f8f9fa;
        padding: 20px;
        border-radius: 4px;
        margin: 10px 0;
    }
    
    .kv-notice {
        padding: 12px;
        margin: 20px 0;
        border-radius: 4px;
    }
    
    .kv-notice-success {
        background-color: #d4edda;
        color: #155724;
        border: 1px solid #c3e6cb;
    }
    
    .kv-notice-error {
        background-color: #f8d7da;
        color: #721c24;
        border: 1px solid #f5c6cb;
    }
    
    .kv-new-order-section {
        text-align: center;
        margin-top: 30px;
        padding: 30px;
        background-color: #f8f9fa;
        border-radius: 8px;
    }
    
    @media (max-width: 768px) {
        .kv-orders-table {
            font-size: 12px;
        }
        
        .kv-btn {
            padding: 6px 12px;
            font-size: 12px;
        }
    }
    </style>
    
    <script>
    function toggleOrderDetails(orderId, button) {
        var row = document.getElementById('order-details-' + orderId);
        if (!row || !button) return;
        
        if (row.style.display === 'none') {
            row.style.display = 'table-row';
            button.textContent = 'Ukryj szczegóły';
            button.setAttribute('aria-expanded', 'true');
        } else {
            row.style.display = 'none';
            button.textContent = 'Pokaż szczegóły';
            button.setAttribute('aria-expanded', 'false');
        }
    }
    </script>
    
    <?php
    return ob_get_clean();
}

/**
 * Pobiera zamówienia konkretnego użytkownika
 */
function kv_get_user_orders($user_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'vectis_orders';
    
    $orders = $wpdb->get_results($wpdb->prepare(
        "SELECT * FROM $table_name WHERE user_id = %d ORDER BY created_at DESC",
        $user_id
    ));
    
    return $orders ? $orders : array();
}

/**
 * Pobiera pojedyncze zamówienie po ID
 */
function kv_get_order_by_id($order_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'vectis_orders';
    
    return $wpdb->get_row($wpdb->prepare(
        "SELECT * FROM $table_name WHERE id = %d",
        $order_id
    ));
}

/**
 * Anuluje zamówienie
 */
function kv_cancel_order($order_id) {
    global $wpdb;
    $table_name = $wpdb->prefix . 'vectis_orders';
    
    $result = $wpdb->update(
        $table_name,
        array('status' => 'cancelled'),
        array('id' => $order_id),
        array('%s'),
        array('%d')
    );
    
    return $result !== false;
}

/**
 * Wyświetla szczegóły zamówienia na frontend
 */
function kv_display_order_details_frontend($order) {
    $order = (object) $order;
    $order_data = maybe_unserialize($order->order_data ?? '');
    if (is_string($order_data)) {
        $order_data = json_decode($order_data, true);
    }
    if (!is_array($order_data)) {
        $order_data = array();
    }
    
    // Pobierz opcje z bazy danych
    $seria_options = get_option('kv_seria_options', array());
    $ksztalt_options = get_option('kv_ksztalt_options', array());
    $uklad_options = get_option('kv_uklad_options', array());
    $kolor_ramki_options = get_option('kv_kolor_ramki_options', array());
    $mechanizm_options = get_option('kv_mechanizm_options', array());
    $technologia_options = get_option('kv_technologia_options', array());
    $kolor_mechanizmu_options = get_option('kv_kolor_mechanizmu_options', array());
    
    echo '<div class="order-details-frontend">';
    
    // Wyświetl numer zamówienia klienta jeśli istnieje
    if (!empty($order->customer_order_number)) {
        echo '<div class="customer-order-number">';
        echo '<h4>Twój numer zamówienia:</h4>';
        echo '<p><strong>' . esc_html($order->customer_order_number) . '</strong></p>';
        echo '</div>';
    }
    
    // Wyświetl uwagi do zamówienia jeśli istnieją
    if (!empty($order->order_notes)) {
        echo '<div class="order-notes">';
        echo '<h4>Uwagi do zamówienia:</h4>';
        echo '<p>' . nl2br(esc_html($order->order_notes)) . '</p>';
        echo '</div>';
    }
    
    // Jeśli brak danych zamówienia, pokaż komunikat i zakończ
    if (empty($order_data) || !isset($order_data['items'])) {
        if (empty($order->customer_order_number) && empty($order->order_notes)) {
            echo '<p>Brak szczegółów zamówienia.</p>';
        }
        echo '</div>';
        return;
    }
    
    if (isset($order_data['items']) && is_array($order_data['items'])) {
        echo '<h4>Pozycje zamówienia (' . count($order_data['items']) . '):</h4>';
        
        foreach (array_values($order_data['items']) as $index => $item) {
            if (!is_array($item)) continue;
            // Konfigurator zapisuje sloty jako mechanizm_0, technologia_0 itd.
            if (!isset($item['mechanizmy'])) {
                $item['mechanizmy'] = array();
                for ($slot = 0; $slot < 10; $slot++) {
                    if (!empty($item['mechanizm_' . $slot])) {
                        $item['mechanizmy'][$slot] = array(
                            'mechanizm_id' => $item['mechanizm_' . $slot],
                            'technologia_id' => $item['technologia_' . $slot] ?? '',
                            'kolor_mechanizmu_id' => $item['kolor_mechanizmu_' . $slot] ?? '',
                        );
                    }
                }
            }
            echo '<div class="order-item-frontend">';
            echo '<h5>Pozycja ' . ($index + 1) . '</h5>';
            
            // Kod produktu
            $product_code = kv_generate_product_code_frontend($item, $seria_options, $ksztalt_options, $uklad_options, $kolor_ramki_options, $mechanizm_options);
            if ($product_code) {
                echo '<div class="product-code-frontend"><strong>Kod produktu:</strong> ' . esc_html($product_code) . '</div>';
            }
            
            echo '<div class="order-detail-grid">';
            
            if (!isset($item['quantity'])) $item['quantity'] = 1;
            if (isset($item['quantity'])) {
                echo '<div class="detail-item"><span class="label">Ilość:</span> ' . esc_html($item['quantity']) . '</div>';
            }
            if (isset($item['seria']) && !isset($seria_options[$item['seria']])) {
                echo '<div class="detail-item"><span class="label">Seria:</span> ' . esc_html($item['seria']) . '</div>';
            }
            // Seria
            if (isset($item['seria']) && isset($seria_options[$item['seria']])) {
                echo '<div class="detail-item"><span class="label">Seria:</span> ' . esc_html($seria_options[$item['seria']]['name']) . '</div>';
            }
            
            // Kształt
            if (isset($item['ksztalt']) && isset($ksztalt_options[$item['ksztalt']])) {
                echo '<div class="detail-item"><span class="label">Kształt:</span> ' . esc_html($ksztalt_options[$item['ksztalt']]['name']) . '</div>';
            }
            
            // Układ
            if (isset($item['uklad']) && isset($uklad_options[$item['uklad']])) {
                echo '<div class="detail-item"><span class="label">Układ:</span> ' . esc_html($uklad_options[$item['uklad']]['name']) . '</div>';
            }
            
            // Kolor ramki
            if (isset($item['kolor_ramki']) && isset($kolor_ramki_options[$item['kolor_ramki']])) {
                echo '<div class="detail-item"><span class="label">Kolor ramki:</span> ' . esc_html($kolor_ramki_options[$item['kolor_ramki']]['name']) . '</div>';
            }
            
            // Mechanizmy
            if (isset($item['mechanizmy']) && is_array($item['mechanizmy'])) {
                echo '<div class="mechanisms-section">';
                echo '<h6>Mechanizmy:</h6>';
                
                foreach ($item['mechanizmy'] as $slot_index => $slot_data) {
                    if (empty($slot_data)) continue;
                    
                    echo '<div class="mechanism-slot">';
                    echo '<strong>Pozycja ' . ($slot_index + 1) . ':</strong><br>';
                    
                    if (isset($slot_data['mechanizm_id']) && isset($mechanizm_options[$slot_data['mechanizm_id']])) {
                        echo 'Mechanizm: ' . esc_html($mechanizm_options[$slot_data['mechanizm_id']]['name']) . '<br>';
                    }
                    
                    if (isset($slot_data['technologia_id']) && isset($technologia_options[$slot_data['technologia_id']])) {
                        echo 'Technologia: ' . esc_html(($technologia_options[$slot_data['technologia_id']]['technology'] ?? $technologia_options[$slot_data['technologia_id']]['name'] ?? $slot_data['technologia_id'])) . '<br>';
                    }
                    
                    if (isset($slot_data['kolor_mechanizmu_id']) && isset($kolor_mechanizmu_options[$slot_data['kolor_mechanizmu_id']])) {
                        echo 'Kolor: ' . esc_html($kolor_mechanizmu_options[$slot_data['kolor_mechanizmu_id']]['name']) . '<br>';
                    }
                    
                    echo '</div>';
                }
                echo '</div>';
            }
            
            echo '</div>';
            echo '</div>';
        }
    }
    
    echo '</div>';
    
    // Style dla szczegółów
    echo '<style>
    .order-details-frontend {
        font-size: 14px;
        line-height: 1.5;
    }
    
    .order-item-frontend {
        background: white;
        border: 1px solid #ddd;
        border-radius: 4px;
        padding: 15px;
        margin-bottom: 15px;
    }
    
    .order-item-frontend h5 {
        margin: 0 0 10px 0;
        color: #333;
        border-bottom: 1px solid #eee;
        padding-bottom: 5px;
    }
    
    .order-item-frontend h6 {
        margin: 10px 0 5px 0;
        color: #555;
    }
    
    .product-code-frontend {
        background: #e3f2fd;
        padding: 8px;
        border-radius: 4px;
        margin-bottom: 10px;
        font-family: monospace;
    }
    
    .order-detail-grid {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(200px, 1fr));
        gap: 10px;
    }
    
    .detail-item {
        padding: 5px 0;
    }
    
    .detail-item .label {
        font-weight: 600;
        color: #555;
    }
    
    .mechanisms-section {
        grid-column: 1 / -1;
        margin-top: 15px;
        padding-top: 15px;
        border-top: 1px solid #eee;
    }
    
    .mechanism-slot {
        background: #f8f9fa;
        padding: 10px;
        border-radius: 4px;
        margin-bottom: 8px;
    }
    
    .customer-order-number {
        background: #e3f2fd;
        padding: 10px;
        border-radius: 4px;
        margin-bottom: 15px;
    }
    
    .customer-order-number h4 {
        margin: 0 0 5px 0;
        color: #0c5460;
    }
    
    .customer-order-number p {
        margin: 0;
        color: #0c5460;
    }
    
    .order-notes {
        background: #fff3cd;
        padding: 10px;
        border-radius: 4px;
        margin-bottom: 15px;
    }
    
    .order-notes h4 {
        margin: 0 0 5px 0;
        color: #856404;
    }
    
    .order-notes p {
        margin: 0;
        color: #856404;
    }
    </style>';
}

/**
 * Generuje kod produktu dla frontend
 */
function kv_generate_product_code_frontend($item, $seria_options, $ksztalt_options, $uklad_options, $kolor_ramki_options, $mechanizm_options) {
        // Kod serii
        $seria_code = 'IS';
        if (isset($item['seria'])) {
            foreach ($seria_options as $seria_option) {
                if (isset($seria_option['name']) && $seria_option['name'] === $item['seria'] && isset($seria_option['fragment'])) {
                    $seria_code = $seria_option['fragment'];
                    break;
                }
            }
        }
        
        // Kod kształtu  
        $ksztalt_code = '0';
        if (isset($item['ksztalt']) && isset($ksztalt_options[$item['ksztalt']]['snippet'])) {
            $ksztalt_code = $ksztalt_options[$item['ksztalt']]['snippet'];
        }
        
        // Kod układu
        $uklad_code = '00';
        if (isset($item['uklad'])) {
            $uklad_data = $uklad_options[$item['uklad']] ?? [];
            if (isset($uklad_data['code']) && !empty($uklad_data['code'])) {
                $uklad_code = $uklad_data['code'];
            } elseif (isset($uklad_data['snippet']) && !empty($uklad_data['snippet'])) {
                $uklad_code = $uklad_data['snippet'];
            }
        }
        
        // Kod koloru ramki
        $frame_color_code = '00';
        if (isset($item['kolor_ramki']) && isset($kolor_ramki_options[$item['kolor_ramki']])) {
            $color_data = $kolor_ramki_options[$item['kolor_ramki']];
            if (isset($color_data['code']) && !empty($color_data['code'])) {
                $frame_color_code = $color_data['code'];
            } elseif (isset($color_data['snippet']) && !empty($color_data['snippet'])) {
                $frame_color_code = $color_data['snippet'];
            }
        }
        
        // Kod mechanizmów
        $mech_code = '';
        for ($i = 0; $i < 10; $i++) {
            if (isset($item['mechanizm_' . $i])) {
                $mech_id = $item['mechanizm_' . $i];
                if (isset($mechanizm_options[$mech_id]['snippet'])) {
                    $mech_code .= $mechanizm_options[$mech_id]['snippet'];
                }
            }
        }
        
        $mech_code = str_pad($mech_code, 5, '0');
        $uklad_code = str_pad($uklad_code, 2, '0');
        $frame_color_code = str_pad($frame_color_code, 2, '0');
        
        return strtoupper($seria_code . $ksztalt_code . "0-" . $mech_code . "-" . $uklad_code . $frame_color_code);
    }

// Rejestracja shortcode
add_shortcode('moje-zamowienia', 'kv_moje_zamowienia_shortcode');
