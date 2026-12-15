<?php
require_once __DIR__.'/../includes/reports.php';
expect(!coreBalanceExceptions($fresh) && !coreMissingPostings($fresh),'False positive in reconciliation');
$fresh->beginTransaction();
$fresh->exec('UPDATE wallets SET balance_irr=balance_irr+1 WHERE user_id=1');
expect(count(coreBalanceExceptions($fresh))===1,'Balance mismatch was missed');
$fresh->rollBack();
foreach (['paid','pending','expired','failed','review','canceled'] as $state) {
    $fresh->query('SELECT COUNT(*) FROM invoices i WHERE '.coreInvoiceFilter($state));
}
