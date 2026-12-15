<?php
if (!defined('VENUX_CORE')) exit;
require_once __DIR__ . '/invoice_payment.php';

function coreWeeklyReceipts(PDO $pdo): array
{
    return $pdo->query("SELECT DATE(COALESCE(i.paid_at,i.created_at)) day_date, COUNT(*) cnt,
            SUM(i.amount_irr) sum_irr,
            SUM(CASE WHEN m.payment_kind='wallet_topup' THEN i.amount_irr ELSE 0 END) topups,
            SUM(CASE WHEN m.payment_kind='order' THEN i.amount_irr ELSE 0 END) orders,
            SUM(CASE WHEN m.payment_kind IS NULL THEN i.amount_irr ELSE 0 END) legacy
        FROM invoices i LEFT JOIN invoice_integrations m ON m.invoice_id=i.id
        WHERE i.status='paid' AND (i.paid_at >= CURDATE() - INTERVAL 6 DAY
            OR (i.paid_at IS NULL AND i.created_at >= CURDATE() - INTERVAL 6 DAY))
        GROUP BY DATE(COALESCE(i.paid_at,i.created_at))")->fetchAll();
}

function coreReviewPayments(PDO $pdo): array
{
    $batch = ['attempts'=>0,'errors'=>0,'settled'=>0];
    $rows = $pdo->query("SELECT i.id,i.invoice_num,COALESCE(r.attempts,0) tries
        FROM invoices i LEFT JOIN core_payment_reviews r ON i.id=r.invoice_id
        WHERE i.status='pending' AND i.authority IS NOT NULL AND i.expires_at<=NOW()
          AND i.expires_at>=NOW()-INTERVAL 3 DAY
          AND (r.invoice_id IS NULL OR (r.manual=0 AND r.next_check<=NOW()))
        ORDER BY COALESCE(r.next_check,i.expires_at),i.id LIMIT 5")->fetchAll();
    foreach ($rows as $row) {
        $batch['attempts']++;
        $attempt = 1 + (int)$row['tries'];
        $outcome = 'error';
        try {
            $last = $pdo->prepare('SELECT COALESCE(MAX(id),0) FROM invoice_events WHERE invoice_id=?');
            $last->execute([$row['id']]);
            $previous = (int)$last->fetchColumn();
            $invoice = findInvoice($pdo, $row['invoice_num']);
            if ($invoice && verifyInvoicePayment($pdo, $invoice)) {
                $outcome = 'settled';
                $batch['settled']++;
            } else {
                $event = $pdo->prepare("SELECT event FROM invoice_events WHERE invoice_id=? AND id>?
                    AND event IN ('not_confirmed','gateway_review','gateway_unavailable') ORDER BY id DESC LIMIT 1");
                $event->execute([$row['id'],$previous]);
                $outcome = $event->fetchColumn() ?: 'error';
            }
        } catch (Throwable $e) {
            error_log('Payment review failed for invoice ID ' . $row['id']);
        }
        if (!in_array($outcome,['settled','not_confirmed'],true)) $batch['errors']++;
        $delay = min(360, 30 * (2 ** min(4,$attempt-1)));
        $pdo->prepare("INSERT INTO core_payment_reviews(invoice_id,attempts,next_check,outcome,manual)
            VALUES (?,?,DATE_ADD(NOW(),INTERVAL ? MINUTE),?,?) ON DUPLICATE KEY UPDATE
            attempts=VALUES(attempts),next_check=VALUES(next_check),outcome=VALUES(outcome),manual=VALUES(manual)")
            ->execute([$row['id'],$attempt,$delay,$outcome,(int)($attempt>=10 && $outcome!=='settled')]);
    }
    return $batch;
}
