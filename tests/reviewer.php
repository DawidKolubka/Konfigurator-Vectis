<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/workflow.php';
$actor = 5;
$wpdb->rows = array(10 => order_fixture());
$mail = array();
unset($meta[5]['kv_salesperson_id']);
check(kv_transition_order(10, 'new') === false, 'Unassigned client must not receive false submission success');
check($wpdb->rows[10]->status === 'draft' && $mail === array(), 'Blocked submission preserves draft and sends no confirmation');
check(kv_update_existing_order(10, array('status'=>'new')) === false, 'Editing save cannot bypass missing reviewer');
check(kv_save_configurator_order(array('status'=>'new')) === false, 'Direct save cannot bypass missing reviewer');
foreach (array(999, 4, 6) as $invalid) {
    $meta[5]['kv_salesperson_id'] = $invalid;
    check(kv_transition_order(10, 'new') === false, 'Deleted or non-sales account cannot review');
}
$meta[5]['kv_salesperson_id'] = 2;
$mail = array();
check(kv_transition_order(10, 'new') === 1, 'Assigned client submits draft');
check(count(array_keys($mail, 'u2@example.test', true)) === 1, 'Assigned salesperson receives exactly one notification');
check(count(array_keys($mail, 'u5@example.test', true)) === 1, 'Customer receives exactly one confirmation');
check(!in_array('u3@example.test', $mail, true) && !in_array('u4@example.test', $mail, true), 'Other salesperson and office receive no mail');
$actor = 2;
check(count(kv_get_orders()) === 1 && kv_get_order_by_id(10) !== null, 'Salesperson sees submitted order in list and detail');
$actor = 3;
check(kv_get_orders() === array(), 'Other salesperson still has no access');
// Older orphaned orders are recovered by assigning their client, without another client confirmation.
unset($meta[5]['kv_salesperson_id']);
$actor = 1; $mail = array();
$_POST = array('client_id'=>5, 'salesperson_id'=>2);
redirected('kv_assign_client', 'Assign owner of stranded order');
check(in_array('u2@example.test', $mail, true), 'Assignment notifies salesperson about waiting order');
check(!in_array('u5@example.test', $mail, true), 'Assignment does not repeat client confirmation');
$mail = array();
redirected('kv_assign_client', 'Repeat same assignment');
check($mail === array(), 'Unchanged assignment does not duplicate notification');
// Draft creation used to reference undefined $new_status; strict error handling catches it.
$actor = 5; $mail = array();
check(kv_save_configurator_order(array('status'=>'draft')) !== false, 'Draft creation succeeds without undefined variable');
check($mail === array(), 'Draft creation sends no email');
check(kv_save_configurator_order(array('status'=>'new')) !== false, 'Direct new order with reviewer succeeds');
check(count(array_keys($mail, 'u2@example.test', true)) === 1, 'Direct new order notifies salesperson once');
echo "PASS: reviewer regression scenarios ($checks total assertions).\n";
