<?php
defined('ABSPATH') or die('Brak dostępu');

function kv_salesperson_id($client_id) {
    return (int) get_user_meta($client_id, 'kv_salesperson_id', true);
}

// Zlecenie klienta musi mieć rzeczywistego odbiorcę, także dla starszych kont.
function kv_has_order_reviewer($owner_id) {
    if (kv_get_user_configurator_role($owner_id) !== 'klient') return true;
    $sales_id = kv_salesperson_id($owner_id);
    return $sales_id > 0 && kv_get_user_configurator_role($sales_id) === 'handlowiec';
}

function kv_missing_reviewer_message() {
    return 'Nie można zlecić zamówienia do sprawdzenia: do konta klienta nie przypisano aktywnego handlowca. Skontaktuj się z administratorem. Zamówienie nie zostało przekazane.';
}

function kv_can_manage_client($client_id, $actor_id = null) {
    $actor_id = $actor_id === null ? get_current_user_id() : (int) $actor_id;
    $role = kv_get_user_configurator_role($actor_id);
    $client = get_userdata($client_id);
    if (!$actor_id || !$client || !in_array('subscriber', (array) $client->roles, true)) return false;
    return in_array($role, array('administrator', 'biuro'), true)
        || ($role === 'handlowiec' && kv_salesperson_id($client_id) === $actor_id);
}

function kv_can_view_order($order, $actor_id = null) {
    $actor_id = $actor_id === null ? get_current_user_id() : (int) $actor_id;
    if (!$order || !$actor_id) return false;
    $order = (object) $order;
    $role = kv_get_user_configurator_role($actor_id);
    if ($role === 'administrator') return true;
    // Sam status nigdy nie wystarcza: musi istnieć zapis przekazania.
    if ($role === 'biuro') return !empty($order->handed_over_at);
    if ($role === 'handlowiec') return (int) $order->user_id === $actor_id || kv_can_manage_client($order->user_id, $actor_id);
    return $role === 'klient' && (int) $order->user_id === $actor_id;
}

function kv_can_edit_order($order, $actor_id = null) {
    if (!kv_can_view_order($order, $actor_id)) return false;
    $order = (object) $order;
    return empty($order->handed_over_at) && in_array($order->status, array('draft', 'returned'), true);
}

function kv_allowed_order_transitions($order, $actor_id = null) {
    $actor_id = $actor_id === null ? get_current_user_id() : (int) $actor_id;
    if (!kv_can_view_order($order, $actor_id)) return array();
    $order = (object) $order;
    $role = kv_get_user_configurator_role($actor_id);
    if (empty($order->handed_over_at)) {
        if (in_array($order->status, array('draft', 'returned'), true)) return array('new', 'cancelled');
        // submitted z poprzedniej wersji pozostaje do jawnego sprawdzenia/przekazania.
        if (in_array($order->status, array('new', 'submitted'), true) && in_array($role, array('handlowiec', 'administrator'), true)) {
            return array('returned', 'submitted');
        }
        if ($role === 'administrator' && in_array($order->status, array('processing', 'partially_completed', 'completed', 'cancelled'), true)) return array($order->status);
        return array();
    }
    if (!in_array($role, array('biuro', 'administrator'), true)) return array();
    $transitions = array(
        'submitted' => array('processing', 'cancelled'),
        'processing' => array('partially_completed', 'completed', 'cancelled'),
        'partially_completed' => array('completed', 'cancelled'),
    );
    return $transitions[$order->status] ?? array();
}

function kv_transition_order($order_id, $new_status) {
    global $wpdb;
    $order = kv_get_order_by_id($order_id);
    if (!in_array($new_status, kv_allowed_order_transitions($order), true)) return false;
    if ($new_status === 'new' && !kv_has_order_reviewer($order->user_id)) return false;
    $values = array('status' => $new_status, 'updated_at' => current_time('mysql'));
    if ($new_status === 'submitted' || (empty($order->handed_over_at) && $new_status === $order->status)) $values['handed_over_at'] = current_time('mysql');
    // Compare-and-swap chroni przed równoczesnym zwrotem i przekazaniem.
    $where = array('id' => (int) $order_id, 'status' => $order->status, 'handed_over_at' => $order->handed_over_at ?? null);
    $result = $wpdb->update($wpdb->prefix . 'vectis_orders', $values, $where);
    if ($result !== 1) return false;
    kv_send_order_status_notification($order_id, $order->status, $new_status);
    return 1;
}

function kv_order_owner_for_save($data) {
    $actor = get_current_user_id();
    $owner = (int) ($data['client_user_id'] ?? $actor);
    if (!$actor || !kv_get_user_configurator_role($actor)) return 0;
    // Biuro może przygotować zamówienie dla klienta; widzi je dopiero po przekazaniu.
    if (kv_get_user_configurator_role($actor) === 'biuro' && $owner === $actor) return 0;
    return $owner === $actor || kv_can_manage_client($owner) ? $owner : 0;
}

function kv_order_action_form($order) {
    $order = (object) $order;
    $labels = array('new' => 'Zleć do sprawdzenia', 'returned' => 'Zwróć klientowi do poprawy', 'submitted' => 'Sprawdzone — przekaż do biura');
    if (in_array($order->status, array('draft', 'returned', 'new'), true) && !kv_has_order_reviewer($order->user_id)) {
        echo '<p role="alert">' . esc_html(kv_missing_reviewer_message()) . '</p>';
    }
    foreach (kv_allowed_order_transitions($order) as $status) {
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin:4px">';
        wp_nonce_field('kv_transition_' . $order->id);
        echo '<input type="hidden" name="action" value="kv_transition"><input type="hidden" name="order_id" value="' . (int) $order->id . '">';
        echo '<button class="button" name="status" value="' . esc_attr($status) . '">' . esc_html(empty($order->handed_over_at) && $status === $order->status && $status !== 'submitted' ? 'Potwierdź wcześniejsze przekazanie do biura' : ($labels[$status] ?? kv_get_status_label($status))) . '</button></form>';
    }
}

function kv_handle_transition() {
    $id = absint($_POST['order_id'] ?? 0);
    check_admin_referer('kv_transition_' . $id);
    $status = is_string($_POST['status'] ?? null) ? sanitize_key($_POST['status']) : '';
    $order = kv_get_order_by_id($id);
    if ($order && $status === 'new' && !kv_has_order_reviewer($order->user_id)) wp_die(kv_missing_reviewer_message());
    if (!kv_transition_order($id, $status)) wp_die('Brak uprawnień lub zamówienie zmieniło już status.', '', array('response' => 403));
    wp_safe_redirect(wp_get_referer() ?: home_url('/moje-konto/'));
    exit;
}
add_action('admin_post_kv_transition', 'kv_handle_transition');

// Nie pozwól przenieść stanu zamówienia pomiędzy kontami w tej samej przeglądarce.
function kv_bind_session_to_user() {
    $id = get_current_user_id();
    if (isset($_SESSION['kv_actor_id']) && (int) $_SESSION['kv_actor_id'] !== $id) {
        unset($_SESSION['kv_configurator'], $_SESSION['configurator']);
    }
    $_SESSION['kv_actor_id'] = $id;
}
add_action('init', 'kv_bind_session_to_user', 3);
