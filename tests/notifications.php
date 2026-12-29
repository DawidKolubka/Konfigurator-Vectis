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
check($mail === array('u2@example.test'), 'Excluded owner skipped, salesperson notified');
$mail = array();
check(kv_send_order_email('other@example.test', 'Test', 'Test', array()) === true, 'Other mail still sent');
check($mail === array('other@example.test'), 'Only intended recipient sent');
echo 'PASS: ' . ($checks - $before) . " notification exclusion checks.\n";

$users[5]->user_email = 'u5@example.test';
$actor = 5;
check(!kv_add_order_comment(10, 'private') && !kv_get_order_comments(10) && !kv_get_order_comments_count(10), 'Owner blocked from internal comments');
$actor = 2;
check(!kv_add_order_comment(10, 'private', 1), 'Cannot impersonate administrator');
$comment = kv_add_order_comment(10, 'private');
check($comment && $wpdb->rows[$comment]->user_id === 2, 'Actual comment author');
$actor = 4;
check(kv_can_comment_order(10), 'Office can comment after handover');
foreach (array('processing','partially_completed','completed','cancelled') as $status) {
    $mail = array();
    kv_send_order_status_notification(10, 'submitted', $status);
    check($mail === array('u5@example.test','u2@example.test'), 'Delivery recipients ' . $status);
}
check(strpos(kv_get_new_order_admin_email_template($order, array(), 'Test'), 'przekazane do biura') !== false, 'Handover has separate message');
echo "PASS: $checks checks including internal comments and delivery recipients.\n";
