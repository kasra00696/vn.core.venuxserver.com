<?php
if (!defined('VENUX_CORE')) exit;

// A cancellation settles each paid invoice once, even if a response is lost.
function refundServiceInvoice(PDO $pdo, string $client, string $number, int $user, int $amount, bool $preview = false): array
{
    if ($user <= 0 || $amount <= 0 || $amount % 10 || $number === '') {
        throw new DomainException('INVALID_REFUND');
    }
    $pdo->beginTransaction();
    try {
        $query = $pdo->prepare("SELECT i.id, i.amount_irr FROM invoices i
            JOIN invoice_integrations m ON m.invoice_id = i.id
            WHERE i.invoice_num = ? AND BINARY i.client_id = ? AND i.user_id = ?
            AND i.status = 'paid' AND m.payment_kind = 'order' FOR UPDATE");
        $query->execute([$number, $client, $user]);
        $invoice = $query->fetch(PDO::FETCH_ASSOC);
        if (!$invoice || $amount > (int)$invoice['amount_irr']) {
            throw new DomainException('INVOICE_MISMATCH');
        }
        $event = $pdo->prepare("SELECT detail FROM invoice_events WHERE invoice_id = ? AND event = 'service_refund' FOR UPDATE");
        $event->execute([$invoice['id']]);
        $prior = $event->fetchColumn();
        if ($preview && $prior !== false) throw new DomainException('ALREADY_REFUNDED');
        if ($prior !== false && (string)$prior !== (string)$amount) {
            throw new DomainException('REFUND_CONFLICT');
        }
        if ($prior === false) {
            $wallet = $pdo->prepare('SELECT id, balance_irr FROM wallets WHERE user_id = ? FOR UPDATE');
            $wallet->execute([$user]);
            $row = $wallet->fetch(PDO::FETCH_ASSOC);
            $balance = filter_var($row['balance_irr'] ?? null, FILTER_VALIDATE_INT);
            if ($balance === false || $balance < 0 || $balance > PHP_INT_MAX - $amount) {
                throw new DomainException('WALLET_REVIEW');
            }
            if ($preview) {
                return ['success' => true, 'preview' => true, 'invoice_num' => $number, 'amount_irr' => $amount, 'user_id' => $user];
            }
            $balance += $amount;
            $pdo->prepare('UPDATE wallets SET balance_irr = ? WHERE id = ?')->execute([$balance, $row['id']]);
            $pdo->prepare("INSERT INTO wallet_transactions
                (wallet_id, amount, balance_after, type, service_source, reference_id, description)
                VALUES (?, ?, ?, 'service_refund', ?, ?, 'بازپرداخت لغو سرویس')")
                ->execute([$row['id'], $amount, $balance, $client, $number]);
            recordInvoiceEvent($pdo, (int)$invoice['id'], 'service_refund', (string)$amount);
        }
        $pdo->commit();
        return ['success' => true, 'invoice_num' => $number, 'amount_irr' => $amount, 'user_id' => $user];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
