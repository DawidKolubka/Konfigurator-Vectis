<?php
defined('ABSPATH') or die('Brak dostępu');

/**
 * System powiadomień mailowych dla konfiguratora Vectis
 */

/**
 * Tymczasowe wyłączenie adresu z powiadomień zamówień na prośbę właściciela.
 * Nie zmienia uprawnień konta ani pozostałej poczty WordPressa.
 */
function kv_order_notification_email_allowed($email) {
    return strtolower(trim($email)) !== 'patrik.bielek@isdvectis.pl';
}

function kv_filter_order_notification_emails($emails) {
    return array_values(array_filter($emails, 'kv_order_notification_email_allowed'));
}

function kv_send_order_email($email, $subject, $message, $headers) {
    if (!kv_order_notification_email_allowed($email)) return false;
    return wp_mail($email, $subject, $message, $headers);
}

/**
 * Wysyła powiadomienie email o nowym zamówieniu
 */
function kv_send_new_order_notification($order_id, $order_data, $created_order = null) {
    // Pobierz szczegóły zamówienia
    $order = $created_order ?: kv_get_order_by_id($order_id);
    if (!$order) {
        return false;
    }
    
    $customer_email = '';
    $customer_name = 'Klient';
    
    // Jeśli klient jest zalogowany, pobierz jego dane
    if ($order->user_id > 0) {
        $user = get_userdata($order->user_id);
        if ($user) {
            $customer_email = $user->user_email;
            $customer_name = $user->display_name ?: $user->user_login;
        }
    }
    
    if ($order->status === 'draft') return true;

    // Wysłij powiadomienie do uprawnionych opiekunów
    kv_notify_admin_new_order($order, $order_data, $customer_name);
    
    // Wysłij potwierdzenie do klienta (jeśli jest zalogowany)
    if (!empty($customer_email) && !in_array($customer_email, kv_workflow_notification_emails($order), true)) {
        kv_notify_customer_order_confirmation($order, $order_data, $customer_email, $customer_name);
    }
    
    return true;
}

/**
 * Wysyła powiadomienie do administratorów o nowym zamówieniu
 */
function kv_notify_admin_new_order($order, $order_data, $customer_name) {
    // Pobierz adresy email administratorów i biura
    $recipients = kv_workflow_notification_emails($order);
    
    if (empty($recipients)) {
        return false;
    }
    
    $subject = kv_review_title($order) . ' - ' . $order->order_number;
    
    $message = kv_get_new_order_admin_email_template($order, $order_data, $customer_name);
    
    $headers = array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . get_option('blogname') . ' <' . get_option('admin_email') . '>'
    );
    
    $sent = false;
    foreach ($recipients as $email) {
        $result = kv_send_order_email($email, $subject, $message, $headers);
        if ($result) {
            $sent = true;
        }
    }
    
    return $sent;
}

/**
 * Wysyła potwierdzenie zamówienia do klienta
 */
function kv_notify_customer_order_confirmation($order, $order_data, $customer_email, $customer_name) {
    $subject = 'Potwierdzenie zamówienia ' . $order->order_number . ' - ' . get_option('blogname');
    
    $message = kv_get_order_confirmation_email_template($order, $order_data, $customer_name);
    
    $headers = array(
        'Content-Type: text/html; charset=UTF-8',
        'From: ' . get_option('blogname') . ' <' . get_option('admin_email') . '>'
    );
    
    return kv_send_order_email($customer_email, $subject, $message, $headers);
}

/**
 * Wysyła powiadomienie o zmianie statusu zamówienia
 */
function kv_review_title($order) {
    return !empty($order->handed_over_at) ? 'Zamówienie przekazane do biura' : 'Nowe zamówienie do sprawdzenia';
}

function kv_order_mail_url($order, $staff) {
    $id = (int) $order->id;
    return $staff ? admin_url('admin.php?page=konfigurator-vectis#kv-order-' . $id)
        : site_url('/moje-konto/?kv_order=' . $id . '#order-details-' . $id);
}

function kv_delivery_recipients($order) {
    $recipients = array();
    foreach (array((int) $order->user_id, kv_salesperson_id($order->user_id)) as $id) {
        if (!$id || !kv_can_view_order($order, $id)) continue;
        if ($id !== (int) $order->user_id && kv_get_user_configurator_role($id) !== 'handlowiec') continue;
        $user = get_userdata($id);
        if ($user && kv_order_notification_email_allowed($user->user_email)) {
            $recipients[strtolower(trim($user->user_email))] = $user;
        }
    }
    return $recipients;
}

function kv_send_order_status_notification($order_id, $old_status, $new_status) {
    $order = kv_get_order_by_id($order_id);
    if (!$order || $order->user_id == 0) {
        return false;
    }
    
    $user = get_userdata($order->user_id);
    if (!$user) {
        return false;
    }
    
    $subjects = array(
        'returned' => 'Zamówienie wymaga poprawy',
        'new' => 'Zamówienie oczekuje na sprawdzenie',
        'submitted' => 'Zamówienie przekazane do biura',
        'processing' => 'Zamówienie przyjęte do realizacji',
        'partially_completed' => 'Zamówienie częściowo zrealizowane',
        'completed' => 'Zamówienie zrealizowane',
        'cancelled' => 'Zamówienie niezrealizowane'
    );
    if (!isset($subjects[$new_status])) return false;
    $recipients = kv_delivery_recipients($order);
    if (in_array($new_status, array('new', 'submitted'), true)) {
        kv_notify_admin_new_order($order, maybe_unserialize($order->order_data), $user->display_name);
        foreach (kv_workflow_notification_emails($order) as $email) unset($recipients[strtolower(trim($email))]);
    }
    $sent = false;
    foreach ($recipients as $recipient) {
        if ($new_status === 'returned' && $recipient->ID != $order->user_id) continue;
        $staff = kv_get_user_configurator_role($recipient->ID) !== 'klient';
        $message = kv_get_status_change_email_template($order, $old_status, $new_status, $recipient->display_name, $staff);
        $subject = $subjects[$new_status] . ' - ' . $order->order_number;
        $sent = kv_send_order_email($recipient->user_email, $subject, $message, array('Content-Type: text/html; charset=UTF-8')) || $sent;
    }
    return $sent;
}

/**
 * Pobiera adresy email do powiadomień administratorów
 */
function kv_get_admin_notification_emails() {
    $emails = array();
    
    // Dodaj email głównego administratora
    $admin_email = get_option('admin_email');
    if ($admin_email) {
        $emails[] = $admin_email;
    }
    
    // Pobierz użytkowników z rolą administrator, handlowiec i biuro
    $admin_roles = array('administrator', 'editor', 'author'); // WordPress roles
    
    foreach ($admin_roles as $role) {
        $users = get_users(array('role' => $role));
        foreach ($users as $user) {
            if (!in_array($user->user_email, $emails)) {
                $emails[] = $user->user_email;
            }
        }
    }
    
    // Pozwól na filtrowanie adresów
    return kv_filter_order_notification_emails(apply_filters('kv_admin_notification_emails', $emails));
}

/**
 * Template email dla administratorów o nowym zamówieniu
 */
function kv_get_new_order_admin_email_template($order, $order_data, $customer_name) {
    $admin_url = kv_order_mail_url($order, true);
    $site_name = get_option('blogname');
    
    ob_start();
    ?>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .header { background-color: #0073aa; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; }
            .order-details { background-color: #f9f9f9; padding: 15px; margin: 20px 0; border-left: 4px solid #0073aa; }
            .button { background-color: #0073aa; color: white; padding: 12px 24px; text-decoration: none; border-radius: 4px; display: inline-block; margin: 10px 0; }
            .footer { background-color: #f1f1f1; padding: 15px; text-align: center; font-size: 12px; color: #666; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1><?php echo esc_html(kv_review_title($order)); ?></h1>
            <p><?php echo esc_html($site_name); ?></p>
        </div>
        
        <div class="content">
            <p>Witaj!</p>
            <p><?php echo !empty($order->handed_over_at) ? 'Handlowiec sprawdził zamówienie i przekazał je do biura.' : 'Zamówienie oczekuje na sprawdzenie przez handlowca.'; ?></p>
            
            <div class="order-details">
                <h3>📋 Szczegóły zamówienia</h3>
                <p><strong>Numer zamówienia:</strong> <?php echo esc_html($order->order_number); ?></p>
                <p><strong>Klient:</strong> <?php echo esc_html($customer_name); ?></p>
                <p><strong>Data utworzenia:</strong> <?php echo date('d.m.Y H:i', strtotime($order->created_at)); ?></p>
                <p><strong>Status:</strong> <?php echo esc_html(kv_get_status_label($order->status)); ?></p>
                
                <?php if (!empty($order->customer_order_number)): ?>
                <p><strong>Numer zamówienia klienta:</strong> <?php echo esc_html($order->customer_order_number); ?></p>
                <?php endif; ?>
                
                <?php if (!empty($order->order_notes)): ?>
                <p><strong>Uwagi do zamówienia:</strong><br>
                <?php echo nl2br(esc_html($order->order_notes)); ?></p>
                <?php endif; ?>
            </div>
            
            <p>Możesz przejrzeć szczegóły zamówienia i zarządzać nim w panelu administracyjnym.</p>
            
            <a href="<?php echo esc_url($admin_url); ?>" class="button">👀 Zobacz zamówienie w panelu</a>
        </div>
        
        <div class="footer">
            <p>To powiadomienie zostało wysłane automatycznie przez system <?php echo esc_html($site_name); ?></p>
            <p>Data wysłania: <?php echo date('d.m.Y H:i'); ?></p>
        </div>
    </body>
    </html>
    <?php
    return ob_get_clean();
}

/**
 * Template email potwierdzenia dla klienta
 */
function kv_get_order_confirmation_email_template($order, $order_data, $customer_name) {
    $site_name = get_option('blogname');
    $my_account_url = kv_order_mail_url($order, $staff ?? false); // Dostosuj URL do swojej strony
    
    ob_start();
    ?>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .header { background-color: #28a745; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; }
            .order-details { background-color: #f9f9f9; padding: 15px; margin: 20px 0; border-left: 4px solid #28a745; }
            .button { background-color: #28a745; color: white; padding: 12px 24px; text-decoration: none; border-radius: 4px; display: inline-block; margin: 10px 5px; }
            .footer { background-color: #f1f1f1; padding: 15px; text-align: center; font-size: 12px; color: #666; }
            .highlight { background-color: #fff3cd; padding: 10px; border-left: 4px solid #ffc107; margin: 15px 0; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1>✅ Potwierdzenie zamówienia</h1>
            <p><?php echo esc_html($site_name); ?></p>
        </div>
        
        <div class="content">
            <p>Witaj <?php echo esc_html($customer_name); ?>!</p>
            <p>Dziękujemy za złożenie zamówienia w naszym konfiguratorze. Twoje zamówienie zostało pomyślnie zapisane w systemie.</p>
            
            <div class="order-details">
                <h3>📋 Twoje zamówienie</h3>
                <p><strong>Numer zamówienia:</strong> <?php echo esc_html($order->order_number); ?></p>
                <p><strong>Data złożenia:</strong> <?php echo date('d.m.Y H:i', strtotime($order->created_at)); ?></p>
                <p><strong>Aktualny status:</strong> <?php echo esc_html(kv_get_status_label($order->status)); ?></p>
                
                <?php if (!empty($order->customer_order_number)): ?>
                <p><strong>Numer zamówienia klienta:</strong> <?php echo esc_html($order->customer_order_number); ?></p>
                <?php endif; ?>
                
                <?php if (!empty($order->order_notes)): ?>
                <p><strong>Uwagi do zamówienia:</strong><br>
                <?php echo nl2br(esc_html($order->order_notes)); ?></p>
                <?php endif; ?>
            </div>
            
            <div class="highlight">
                <h4>📧 Co dalej?</h4>
                <p>Nasze biuro skontaktuje się z Tobą w ciągu <strong>24 godzin</strong> w celu potwierdzenia szczegółów zamówienia.</p>
                <p>O wszelkich zmianach statusu zamówienia będziemy Cię informować na bieżąco.</p>
            </div>
            
            <p>Możesz śledzić status swojego zamówienia i zarządzać nim w swoim koncie.</p>
            
            <div style="text-align: center;">
                <a href="<?php echo esc_url($my_account_url); ?>" class="button">👤 Moje konto</a>
                <a href="<?php echo esc_url(site_url('/konfigurator/')); ?>" class="button" style="background-color: #0073aa;">🆕 Nowe zamówienie</a>
            </div>
        </div>
        
        <div class="footer">
            <p>Dziękujemy za zaufanie i wybór <?php echo esc_html($site_name); ?></p>
            <p>W razie pytań skontaktuj się z nami: <?php echo esc_html(get_option('admin_email')); ?></p>
            <p>Data wysłania: <?php echo date('d.m.Y H:i'); ?></p>
        </div>
    </body>
    </html>
    <?php
    return ob_get_clean();
}

/**
 * Template email powiadomienia o zmianie statusu
 */
function kv_get_status_change_email_template($order, $old_status, $new_status, $customer_name, $staff = false) {
    $site_name = get_option('blogname');
    $my_account_url = kv_order_mail_url($order, $staff ?? false);
    
    $status_colors = array(
        'new' => '#6f42c1',
        'submitted' => '#17a2b8',
        'processing' => '#ffc107',
        'partially_completed' => '#fd7e14',
        'completed' => '#28a745',
        'cancelled' => '#dc3545'
    );
    
    $status_icons = array(
        'new' => '🆕',
        'submitted' => '📤',
        'processing' => '⚙️',
        'partially_completed' => '🔄',
        'completed' => '✅',
        'cancelled' => '❌'
    );
    
    $color = isset($status_colors[$new_status]) ? $status_colors[$new_status] : '#6c757d';
    $icon = isset($status_icons[$new_status]) ? $status_icons[$new_status] : '📋';
    
    ob_start();
    ?>
    <html>
    <head>
        <meta charset="UTF-8">
        <style>
            body { font-family: Arial, sans-serif; line-height: 1.6; color: #333; }
            .header { background-color: <?php echo $color; ?>; color: white; padding: 20px; text-align: center; }
            .content { padding: 20px; }
            .status-update { background-color: #f9f9f9; padding: 15px; margin: 20px 0; border-left: 4px solid <?php echo $color; ?>; text-align: center; }
            .order-details { background-color: #f8f9fa; padding: 15px; margin: 20px 0; border: 1px solid #dee2e6; border-radius: 4px; }
            .button { background-color: <?php echo $color; ?>; color: white; padding: 12px 24px; text-decoration: none; border-radius: 4px; display: inline-block; margin: 10px 0; }
            .footer { background-color: #f1f1f1; padding: 15px; text-align: center; font-size: 12px; color: #666; }
        </style>
    </head>
    <body>
        <div class="header">
            <h1><?php echo $icon; ?> Aktualizacja statusu zamówienia</h1>
            <p><?php echo esc_html($site_name); ?></p>
        </div>
        
        <div class="content">
            <p>Witaj <?php echo esc_html($customer_name); ?>!</p>
            
            <div class="status-update">
                <h3>Zmiana statusu zamówienia</h3>
                <p style="font-size: 18px; margin: 15px 0;">
                    <strong>Zamówienie:</strong> <?php echo esc_html($order->order_number); ?>
                </p>
                <p style="font-size: 16px; margin: 10px 0;">
                    <span style="color: #6c757d;"><?php echo esc_html(kv_get_status_label($old_status)); ?></span> 
                    → 
                    <span style="color: <?php echo $color; ?>; font-weight: bold;"><?php echo esc_html(kv_get_status_label($new_status)); ?></span>
                </p>
            </div>
            
            <div class="order-details">
                <h4>Szczegóły zamówienia</h4>
                <p><strong>Numer zamówienia:</strong> <?php echo esc_html($order->order_number); ?></p>
                <p><strong>Data złożenia:</strong> <?php echo date('d.m.Y H:i', strtotime($order->created_at)); ?></p>
                
                <?php if (!empty($order->customer_order_number)): ?>
                <p><strong>Numer zamówienia klienta:</strong> <?php echo esc_html($order->customer_order_number); ?></p>
                <?php endif; ?>
            </div>
            
            <?php
            $messages = array(
                'returned' => 'Handlowiec zwrócił zamówienie do poprawy. Po edycji prześlij je ponownie do sprawdzenia.',
                'new' => 'Zamówienie oczekuje na sprawdzenie przez handlowca.',
                'submitted' => 'Handlowiec przekazał sprawdzone zamówienie do biura.',
                'processing' => 'Biuro przyjęło zamówienie do realizacji. Magazyn przygotowuje produkty.',
                'partially_completed' => 'Część zamówienia została zrealizowana. Pozostałe produkty czekają na realizację.',
                'completed' => 'Wszystkie pozycje zamówienia zostały zrealizowane.',
                'cancelled' => 'Zamówienie oznaczono jako niezrealizowane. W razie pytań prosimy o kontakt z biurem.'
            );
            echo '<p>' . esc_html($messages[$new_status] ?? '') . '</p>';
            ?>
            
            <div style="text-align: center; margin: 20px 0;">
                <a href="<?php echo esc_url($my_account_url); ?>" class="button">👀 Zobacz szczegóły zamówienia</a>
            </div>
        </div>
        
        <div class="footer">
            <p>Dziękujemy za zaufanie - <?php echo esc_html($site_name); ?></p>
            <p>Kontakt: <?php echo esc_html(get_option('admin_email')); ?></p>
            <p>Data wysłania: <?php echo date('d.m.Y H:i'); ?></p>
        </div>
    </body>
    </html>
    <?php
    return ob_get_clean();
}

/**
 * Pobiera etykietę statusu zamówienia
 */
if (!function_exists('kv_get_status_label')) {
    function kv_get_status_label($status) {
        $labels = array(
            'draft' => 'Wersja robocza',
            'new' => 'Do sprawdzenia przez handlowca',
            'returned' => 'Zwrócone do poprawy',
            'submitted' => 'Przekazane do biura',
            'processing' => 'W realizacji',
            'partially_completed' => 'Częściowo zrealizowane',
            'completed' => 'Zrealizowane',
            'cancelled' => 'Niezrealizowane'
        );
        
        return isset($labels[$status]) ? $labels[$status] : ucfirst($status);
    }
}
function kv_workflow_notification_emails($order) {
    $roles = !empty($order->handed_over_at) ? array('administrator', 'author') : array('administrator');
    $emails = array();
    foreach ($roles as $role) {
        foreach (get_users(array('role' => $role)) as $user) {
            if (kv_can_view_order($order, $user->ID)) $emails[] = $user->user_email;
        }
    }
    $sales_id = kv_salesperson_id($order->user_id);
    if (kv_get_user_configurator_role($order->user_id) === 'handlowiec') $sales_id = $order->user_id;
    $sales = $sales_id ? get_userdata($sales_id) : false;
    if ($sales && kv_can_view_order($order, $sales->ID)) $emails[] = $sales->user_email;
    return kv_filter_order_notification_emails(array_unique($emails));
}
