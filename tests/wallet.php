<?php
if (PHP_SAPI !== 'cli') exit;

$fresh->beginTransaction();
$fresh->exec('UPDATE wallets SET locked_balance_irr=10000 WHERE user_id=1');
expect(coreWalletBalance($fresh, 1) === 500000, 'Locked funds counted as available');
$fresh->exec('UPDATE wallets SET locked_balance_irr=balance_irr WHERE user_id=1');
expect(coreWalletBalance($fresh, 1) === 0, 'Zero balance treated as missing');
$fresh->rollBack();

// Force two withdrawals to contend for the same funds.
$fresh->beginTransaction();
$fresh->query('SELECT id FROM wallets WHERE user_id=1 FOR UPDATE')->fetchColumn();
$workers = [];
foreach (['first','second'] as $reference) {
    $process = proc_open([...$command, __DIR__.'/database.php', '--withdraw', $reference],
        [1=>['pipe','w'], 2=>['pipe','w']], $pipes);
    expect(is_resource($process), 'Wallet worker did not start');
    $workers[] = [$process, $pipes];
}
usleep(250000);
$fresh->commit();
$outcomes = [];
foreach ($workers as [$process, $pipes]) {
    $result = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    expect(proc_close($process) === 0, 'Wallet worker failed: '.$errors);
    $outcomes[] = json_decode($result, true, flags: JSON_THROW_ON_ERROR)['error_code'] ?? 'OK';
}
sort($outcomes);
expect($outcomes === ['INSUFFICIENT_BALANCE','OK'], 'Concurrent withdrawals exceeded available funds');
expect((int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn() === 210000, 'Bad debit');

$fresh->exec("CREATE TRIGGER test_failure BEFORE INSERT ON wallet_transactions FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test failure'");
try {
    coreWalletTransfer($fresh, 'test', 'deposit', 1, 300000, 'restore', 'test');
    throw new RuntimeException('Expected posting failure');
} catch (PDOException $e) {
    expect($e->getCode() === '45000', 'Unexpected ledger failure');
} finally {
    $fresh->exec('DROP TRIGGER test_failure');
}
expect((int)$fresh->query('SELECT balance_irr FROM wallets WHERE user_id=1')->fetchColumn() === 210000, 'Failed credit persisted');
$credit = coreWalletTransfer($fresh, 'test', 'deposit', 1, 300000, 'restore', 'test');
expect($credit['balance_after'] === 510000, 'Credit retry failed');
