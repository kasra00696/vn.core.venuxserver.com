<?php
require_once __DIR__ . '/../includes/wallet_orders.php';
$before = (int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn();
foreach (['reserve','reserve','capture','capture','refund','refund'] as $action) {
    $result = coreWalletOrder($fresh,'vnserver','order-1',1,50000,$action);
    expect($result['balance_irr']===$before-($action==='refund'?0:50000),'Unexpected available balance');
}
expect((int)$fresh->query("SELECT COUNT(*) FROM wallet_transactions WHERE reference_id='order-1'")->fetchColumn()===2,'Duplicate posting');
coreWalletOrder($fresh,'vnserver','order-2',1,50000,'reserve');
expect(adjustWalletBalance($fresh,['id'=>1,'username'=>'operator'],1,-$before,'test','overdraw',$before)['err']==='insufficient_funds','Reserved money spent');
$fresh->exec("UPDATE core_wallet_orders SET expires_at=NOW() WHERE order_id='order-2'");
coreReleaseExpiredOrders($fresh);
expect((int)$fresh->query("SELECT locked_balance_irr FROM wallets WHERE user_id=1")->fetchColumn()===0,'Hold leaked');
