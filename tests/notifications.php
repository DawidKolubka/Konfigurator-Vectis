<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/workflow.php';
function apply_filters($tag, $value) { return $value; }
$before = $checks;
$excluded = 'patrik.bielek@isdvectis.pl';
// Ten sam adres może pochodzić z każdej roli, ustawień lub przypisania.
foreach (array(1, 2, 4) as $id) {
    $original = $users[$id]->user_email;
    $users[$id]->user_email = ' PATRIK.BIELEK@ISDVECTIS.PL ';
    foreach (array(null, '2026-12-07 10:00:00') as $handover) {
        $order = order_fixture('new', 5, $handover);
        $recipients = kv_workflow_notification_emails($order);
        check(!in_array($users[$id]->user_email, $recipients, true), 'Excluded role recipient');
        $mail = array();
        kv_notify_admin_new_order($order, array(), 'Klient');
        check(!in_array($users[$id]->user_email, $mail, true), 'Excluded from actual dispatch');
        check(in_array('u3@example.test', $mail, true) === false, 'Unrelated salesperson still excluded');
    }
    $users[$id]->user_email = $original;
}
$options['admin_email'] = $excluded;
check(!in_array($excluded, kv_get_admin_notification_emails(), true), 'Legacy admin email excluded');
$order = order_fixture('new', 5);
check(kv_workflow_notification_emails($order) === array('u1@example.test', 'u2@example.test'), 'Existing recipients preserved before handover');
$order->handed_over_at = '2026-12-07 10:00:00';
check(kv_workflow_notification_emails($order) === array('u1@example.test', 'u4@example.test', 'u2@example.test'), 'Existing recipients preserved after handover');
$mail = array();
kv_notify_customer_order_confirmation($order, array(), $excluded, 'Patrik');
check($mail === array(), 'Customer confirmation excluded');
$users[5]->user_email = $excluded;
$wpdb->rows[10] = $order;
$actor = 1;
kv_send_order_status_notification(10, 'submitted', 'processing');
check($mail === array(), 'Status notification excluded');
check(kv_send_order_email('other@example.test', 'Test', 'Test', array()) === true, 'Other mail still sent');
check($mail === array('other@example.test'), 'Only intended recipient sent');
echo 'PASS: ' . ($checks - $before) . " notification exclusion checks.\n";
