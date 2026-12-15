<?php
require_once __DIR__ . '/../includes/operations.php';
foreach (['invoice-test' => 'Wallet test', 'invoice-retry' => 'Retry test'] as $key => $description) {
    $fresh->prepare('UPDATE invoices SET expires_at=DATE_SUB(NOW(), INTERVAL 1 HOUR) WHERE description=?')->execute([$description]);
    [$status, $reply] = issueInvoice($fresh, CORE_WALLET_CLIENT, 1, 500000, $description, '', '', $key, 'wallet_topup');
    expect($status === 200 && $reply['reused'] && !$reply['payable'] && $reply['payment_url'] === null
        && $reply['remaining_seconds'] === 0 && $reply['status'] === ($key === 'invoice-test' ? 'paid' : 'expired'), 'Stale checkout link');
}
CoreExternalTransport::useTestAdapters(static function (string $url) {
    $data = str_ends_with($url,'request.json')
        ? ['code'=>100,'authority'=>str_repeat('C',36)]
        : ['code'=>100,'ref_id'=>654321];
    return [json_encode(['data'=>$data]),'',200];
});
[, $order] = issueInvoice($fresh,'vnserver',1,250000,'Direct purchase','https://new.venuxserver.com/order/callback','buy','buy','order');
$before = $fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn();
expect(verifyInvoicePayment($fresh,findInvoice($fresh,$order['invoice_num']))['status']==='paid','Direct purchase failed');
expect($fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn()===$before,'Direct purchase changed wallet');
$week = coreWeeklyReceipts($fresh);
expect((int)array_sum(array_column($week,'topups'))===500000 && (int)array_sum(array_column($week,'orders'))===250000,'Incorrect checkout totals');
$insert = $fresh->prepare("INSERT INTO invoices(invoice_num,amount_irr,description,callback_url,authority,expires_at)
    VALUES (?,100000,'queue','',?,DATE_SUB(NOW(),INTERVAL 2 HOUR))");
for ($i=0; $i<12; $i++) {
    $insert->execute(["queue-$i", "auth-$i"]);
}
CoreExternalTransport::useTestAdapters(static fn() => [false,'offline',0]);
$batch = coreReviewPayments($fresh);
expect($batch['errors'] === 5 && $batch['attempts'] === 5, 'Provider outage missed');
$fresh->exec("UPDATE core_payment_reviews SET next_check=DATE_SUB(NOW(), INTERVAL 1 MINUTE)");
coreReviewPayments($fresh);
expect((int)$fresh->query('SELECT COUNT(*) FROM core_payment_reviews')->fetchColumn() === 10, 'Unseen invoices starved');
