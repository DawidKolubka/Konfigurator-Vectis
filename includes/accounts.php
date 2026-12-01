<?php
defined('ABSPATH') or die('Brak dostępu');

function kv_accounts_panel() {
    $role = kv_get_user_configurator_role();
    if (!in_array($role, array('administrator', 'handlowiec', 'biuro'), true)) return '';
    ob_start();
    echo '<details style="margin:20px 0"><summary>Klienci i konta konfiguratora</summary>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><h3>Utwórz konto</h3>';
    wp_nonce_field('kv_create_account');
    echo '<input type="hidden" name="action" value="kv_create_account">';
    echo '<p><label>Nazwa <input name="display_name" required maxlength="100"></label></p>';
    echo '<p><label>E-mail (login) <input type="email" name="email" required></label></p>';
    echo '<p><label>Hasło początkowe <input type="password" name="password" autocomplete="new-password" minlength="12" required></label></p>';
    echo '<p><label>Rola <select name="account_role"><option value="subscriber">Klient</option>';
    if ($role === 'administrator') echo '<option value="editor">Handlowiec</option>';
    echo '</select></label></p>';
    if ($role !== 'handlowiec') kv_salesperson_select();
    echo '<p><button class="button">Utwórz konto</button></p></form>';
    echo '<h3>Klienci</h3><ul>';
    foreach (get_users(array('role' => 'subscriber')) as $client) {
        if (!kv_can_manage_client($client->ID)) continue;
        echo '<li>' . esc_html($client->display_name . ' — ' . $client->user_email);
        $sales = kv_has_order_reviewer($client->ID) ? get_userdata(kv_salesperson_id($client->ID)) : false;
        echo ' / Opiekun: ' . esc_html($sales ? $sales->display_name : 'Nieprzypisany');
        if (in_array($role, array('administrator', 'handlowiec', 'biuro'), true)) {
            echo '<form style="display:inline-block;margin:8px" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('kv_start_client_order');
            echo '<input type="hidden" name="action" value="kv_start_client_order"><input type="hidden" name="client_id" value="' . (int) $client->ID . '"><button class="button">Nowe zamówienie klienta</button></form>';
        }
        if ($role === 'administrator') {
            echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
            wp_nonce_field('kv_assign_client');
            echo '<input type="hidden" name="action" value="kv_assign_client"><input type="hidden" name="client_id" value="' . (int) $client->ID . '">';
            kv_salesperson_select(kv_salesperson_id($client->ID));
            echo '<button class="button">Przypisz opiekuna</button></form>';
        }
        echo '</li>';
    }
    echo '</ul></details>';
    return ob_get_clean();
}

function kv_salesperson_select($selected = 0) {
    echo '<p><label>Handlowiec <select name="salesperson_id"><option value="">Wybierz handlowca</option>';
    foreach (get_users(array('role' => 'editor')) as $sales) {
        echo '<option value="' . (int) $sales->ID . '"' . selected($selected, $sales->ID, false) . '>' . esc_html($sales->display_name . ' — ' . $sales->user_email) . '</option>';
    }
    echo '</select></label> (dla konta klienta)</p>';
}

function kv_create_account() {
    check_admin_referer('kv_create_account');
    $actor_role = kv_get_user_configurator_role();
    $target_role = is_string($_POST['account_role'] ?? null) ? $_POST['account_role'] : '';
    if (!in_array($actor_role, array('administrator', 'handlowiec', 'biuro'), true)
        || !in_array($target_role, array('subscriber', 'editor'), true)
        || ($target_role === 'editor' && $actor_role !== 'administrator')) wp_die('Brak uprawnień.', '', array('response' => 403));
    $sales = $actor_role === 'handlowiec' ? get_current_user_id() : absint($_POST['salesperson_id'] ?? 0);
    if ($target_role === 'subscriber' && (!$sales || kv_get_user_configurator_role($sales) !== 'handlowiec')) wp_die('Wybierz handlowca.');
    $email = is_string($_POST['email'] ?? null) ? sanitize_email(wp_unslash($_POST['email'])) : '';
    $password = is_string($_POST['password'] ?? null) ? wp_unslash($_POST['password']) : '';
    $name = is_string($_POST['display_name'] ?? null) ? sanitize_text_field(wp_unslash($_POST['display_name'])) : '';
    if (!is_email($email) || !$name || strlen($password) < 12) wp_die('Podaj nazwę, poprawny e-mail i hasło o długości co najmniej 12 znaków.');
    $id = wp_insert_user(array('user_login' => $email, 'user_email' => $email, 'user_pass' => $password, 'display_name' => $name, 'role' => $target_role));
    if (is_wp_error($id)) wp_die(esc_html($id->get_error_message()));
    if ($target_role === 'subscriber') update_user_meta($id, 'kv_salesperson_id', $sales);
    // Nie wysyłamy niezamówionych wiadomości ani haseł e-mailem.
    wp_safe_redirect(wp_get_referer() ?: home_url('/moje-konto/'));
    exit;
}
add_action('admin_post_kv_create_account', 'kv_create_account');

function kv_assign_client() {
    check_admin_referer('kv_assign_client');
    $client = absint($_POST['client_id'] ?? 0);
    $sales = absint($_POST['salesperson_id'] ?? 0);
    if (kv_get_user_configurator_role() !== 'administrator' || !kv_can_manage_client($client)
        || !$sales || kv_get_user_configurator_role($sales) !== 'handlowiec') wp_die('Brak uprawnień lub nieprawidłowe konta.', '', array('response' => 403));
    $previous_sales = kv_salesperson_id($client);
    update_user_meta($client, 'kv_salesperson_id', $sales);
    if (kv_salesperson_id($client) !== $sales) wp_die('Nie udało się zapisać przypisania handlowca. Spróbuj ponownie.');
    // Odzyskaj również zlecenia wysłane przed poprawnym przypisaniem opiekuna.
    if ($previous_sales !== $sales) {
        foreach (kv_get_orders() as $row) {
            $order = (object) $row;
            if ((int) $order->user_id !== $client || !empty($order->handed_over_at)
                || !in_array($order->status, array('new', 'submitted'), true)) continue;
            $user = get_userdata($client);
            kv_notify_admin_new_order($order, maybe_unserialize($order->order_data), $user->display_name);
        }
    }
    wp_safe_redirect(wp_get_referer() ?: home_url('/moje-konto/'));
    exit;
}
add_action('admin_post_kv_assign_client', 'kv_assign_client');

function kv_start_client_order() {
    check_admin_referer('kv_start_client_order');
    $client = absint($_POST['client_id'] ?? 0);
    if (!kv_can_manage_client($client)) wp_die('Brak uprawnień.', '', array('response' => 403));
    $_SESSION['kv_configurator'] = array('client_user_id' => $client, 'items' => array());
    kv_save_config_state();
    wp_safe_redirect(home_url('/konfigurator/?step=1'));
    exit;
}
add_action('admin_post_kv_start_client_order', 'kv_start_client_order');
