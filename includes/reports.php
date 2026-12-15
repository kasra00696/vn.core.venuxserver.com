<?php
if (!defined('VENUX_CORE')) exit;

// Reconstruct the opening balance from the first recorded entry for legacy wallets.
function coreBalanceExceptions(PDO $pdo): array
{
    return $pdo->query("SELECT w.user_id,w.balance_irr,w.locked_balance_irr,
        CAST(first_tx.balance_after AS DECIMAL(24,0))-first_tx.amount+t.net expected,
        COALESCE(h.total,0) reserved
        FROM wallets w LEFT JOIN (
            SELECT wallet_id,MIN(id) first_id,SUM(amount) net FROM wallet_transactions GROUP BY wallet_id
        ) t ON t.wallet_id=w.id
        LEFT JOIN wallet_transactions first_tx ON first_tx.id=t.first_id
        LEFT JOIN (SELECT wallet_id,SUM(amount) total FROM core_wallet_orders WHERE state='reserved' GROUP BY wallet_id) h ON h.wallet_id=w.id
        HAVING expected<>balance_irr OR reserved<>locked_balance_irr OR (expected IS NULL AND balance_irr<>0)
        ORDER BY w.user_id LIMIT 101")->fetchAll();
}

function coreMissingPostings(PDO $pdo): array
{
    return $pdo->query("SELECT i.invoice_num,i.amount_irr,i.user_id FROM invoices i
        JOIN invoice_integrations m ON m.invoice_id=i.id AND m.payment_kind='wallet_topup'
        LEFT JOIN wallets w ON w.user_id=i.user_id
        WHERE i.status='paid' AND NOT EXISTS (SELECT 1 FROM wallet_transactions t
              WHERE t.wallet_id=w.id AND t.authority_code=i.authority AND t.amount=i.amount_irr AND t.type='gateway_deposit')
        ORDER BY i.id LIMIT 101")->fetchAll();
}

function coreQueueSummary(PDO $pdo): array
{
    return $pdo->query("SELECT COUNT(*) pending,MIN(i.expires_at) oldest,
        COALESCE(SUM(i.expires_at<NOW()-INTERVAL 3 DAY OR COALESCE(r.manual,0)=1),0) manual
        FROM invoices i LEFT JOIN core_payment_reviews r ON r.invoice_id=i.id
        WHERE i.status='pending' AND i.authority IS NOT NULL AND i.expires_at<=NOW()")->fetch();
}
