<?php
require_once __DIR__ . '/../includes/invoice_refund.php';
$before = (int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn();
foreach ([['other',1,190000], ['vnserver',2,190000], ['vnserver',1,310000]] as [$client,$user,$amount]) {
    try {
        refundServiceInvoice($fresh, $client, $order['invoice_num'], $user, $amount);
        throw new RuntimeException('Invalid cancellation credit accepted');
    } catch (DomainException $error) {
        expect($error->getMessage() === 'INVOICE_MISMATCH', 'Incorrect refund rejection');
    }
}
refundServiceInvoice($fresh, 'vnserver', $order['invoice_num'], 1, 190000, true);
expect((int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn() === $before,
    'Preview changed balance');
for ($attempt = 0; $attempt < 2; $attempt++) {
    refundServiceInvoice($fresh, 'vnserver', $order['invoice_num'], 1, 190000);
}
expect((int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn() === $before + 190000,
    'Cancellation must credit the wallet exactly once');
try {
    refundServiceInvoice($fresh, 'vnserver', $order['invoice_num'], 1, 200000);
    throw new RuntimeException('Conflicting refund accepted');
} catch (DomainException $error) {
    expect($error->getMessage() === 'REFUND_CONFLICT', 'Incorrect replay rejection');
}
