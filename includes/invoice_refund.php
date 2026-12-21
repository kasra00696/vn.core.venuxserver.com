<?php
if (!defined('VENUX_CORE')) exit;

// A cancellation settles each paid invoice once, even if a response is lost.
function refundServiceInvoice(PDO $pdo, string $client, string $number, int $user, int $amount, bool $preview = false, ?string $resizeKey = null): array
{
    if ($user <= 0 || $amount <= 0 || $amount % 10 || $number === '') {
        throw new DomainException('INVALID_REFUND');
    }
    if ($resizeKey !== null && !preg_match('/^[a-f0-9]{32}$/D', $resizeKey)) {
        throw new DomainException('INVALID_RESIZE_KEY');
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
        // The invoice lock serializes partial credits and the final cancellation.
        $events = $pdo->prepare("SELECT event, detail FROM invoice_events WHERE invoice_id = ?
            AND event IN ('service_refund', 'resize_refund') FOR UPDATE");
        $events->execute([$invoice['id']]);
        $remaining = (int)$invoice['amount_irr'];
        $prior = null;
        $closed = false;
        foreach ($events->fetchAll(PDO::FETCH_ASSOC) as $event) {
            if ($event['event'] === 'service_refund') {
                $closed = true;
                if ($resizeKey === null) $prior = $event['detail'];
            } else {
                [$key, $credit] = explode(':', $event['detail'], 2);
                $remaining -= (int)$credit;
                if ($key === $resizeKey) $prior = $credit;
            }
        }
        if ($preview && $prior !== null && $resizeKey === null) throw new DomainException('ALREADY_REFUNDED');
        if ($prior !== null && (string)$prior !== (string)$amount) {
            throw new DomainException('REFUND_CONFLICT');
        }
        $result = ['success' => true, 'invoice_num' => $number, 'amount_irr' => $amount, 'user_id' => $user];
        if ($resizeKey !== null) $result['resize_key'] = $resizeKey;
        if ($prior === null) {
            if ($closed || $amount > $remaining) throw new DomainException('REFUND_CONFLICT');
            $wallet = $pdo->prepare('SELECT id, balance_irr FROM wallets WHERE user_id = ? FOR UPDATE');
            $wallet->execute([$user]);
            $row = $wallet->fetch(PDO::FETCH_ASSOC);
            $balance = filter_var($row['balance_irr'] ?? null, FILTER_VALIDATE_INT);
            if ($balance === false || $balance < 0 || $balance > PHP_INT_MAX - $amount) {
                throw new DomainException('WALLET_REVIEW');
            }
            if ($preview) {
                return ['preview' => true] + $result;
            }
            $balance += $amount;
            $pdo->prepare('UPDATE wallets SET balance_irr = ? WHERE id = ?')->execute([$balance, $row['id']]);
            $pdo->prepare("INSERT INTO wallet_transactions
                (wallet_id, amount, balance_after, type, service_source, reference_id, description)
                VALUES (?, ?, ?, 'service_refund', ?, ?, ?)")
                ->execute([$row['id'], $amount, $balance, $client, $number,
                    $resizeKey === null ? 'بازپرداخت لغو سرویس' : 'بازپرداخت کاهش منابع سرویس']);
            recordInvoiceEvent($pdo, (int)$invoice['id'], $resizeKey === null ? 'service_refund' : 'resize_refund',
                $resizeKey === null ? (string)$amount : $resizeKey . ':' . $amount);
        }
        $pdo->commit();
        return $result;
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}
