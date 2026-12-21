<?php
if (!defined('VENUX_CORE')) exit;

function coreWalletBalance(PDO $pdo, int $userId): int
{
    $query = $pdo->prepare("SELECT w.balance_irr - w.locked_balance_irr
        FROM wallets w JOIN users u ON u.id = w.user_id
        WHERE w.user_id = ? AND u.status = 'active'");
    $query->execute([$userId]);
    $balance = $query->fetchColumn();
    if ($balance === false) throw new DomainException('WALLET_NOT_FOUND');
    if (filter_var($balance, FILTER_VALIDATE_INT) === false) throw new DomainException('WALLET_UNAVAILABLE');
    return (int)$balance;
}

function coreWalletReceipt(PDO $pdo, string $client, string $reference): ?array
{
    $query = $pdo->prepare('SELECT t.id, w.user_id, t.amount, t.balance_after, t.type, t.created_at
        FROM core_wallet_requests r JOIN wallet_transactions t ON t.id = r.transaction_id
        JOIN wallets w ON w.id = t.wallet_id
        WHERE r.client_id = ? AND r.reference_id = ?');
    $query->execute([$client, $reference]);
    $row = $query->fetch();
    if (!$row) {
        return null;
    }
    return [
        'transaction_id' => (int)$row['id'],
        'user_id' => (int)$row['user_id'],
        'reference_id' => $reference,
        'action' => $row['type'],
        'status' => 'posted',
        'amount_irr' => abs((int)$row['amount']),
        'balance_before' => (int)$row['balance_after'] - (int)$row['amount'],
        'balance_after' => (int)$row['balance_after'],
        'created_at' => $row['created_at'],
    ];
}

function coreWalletHistory(PDO $pdo, int $userId, ?string $clientId, ?int $beforeId, int $limit, array $filters): array
{
    $scope = '';
    $params = [];
    if ($clientId !== null) {
        $scope = 'JOIN core_wallet_requests r ON r.transaction_id = t.id AND r.client_id = ?';
        $params[] = $clientId;
    }
    $where = ['w.user_id = ?'];
    $params[] = $userId;
    if ($beforeId !== null) {
        $where[] = 't.id < ?';
        $params[] = $beforeId;
    }
    foreach (['type' => 't.type = ?', 'from' => 't.created_at >= ?', 'to' => 't.created_at < ?'] as $key => $condition) {
        if (isset($filters[$key])) {
            $where[] = $condition;
            $params[] = $filters[$key];
        }
    }
    $predicates = implode(' AND ', $where);
    $fetchCount = $limit + 1;
    $query = $pdo->prepare("SELECT t.id, t.amount, t.balance_after, t.type, t.service_source, t.reference_id, t.created_at
        FROM wallets w JOIN wallet_transactions t ON t.wallet_id = w.id
        {$scope} WHERE {$predicates} ORDER BY t.id DESC LIMIT {$fetchCount}");
    $query->execute($params);
    [$rows, $next] = apiCursorPage($query->fetchAll(), $limit);
    $transactions = array_map(static fn(array $row): array => [
        'transaction_id' => (int)$row['id'],
        'amount_irr' => (int)$row['amount'],
        'balance_after' => (int)$row['balance_after'],
        'type' => $row['type'],
        'service_source' => $row['service_source'],
        'reference_id' => $row['reference_id'],
        'created_at' => $row['created_at'],
    ], $rows);
    return ['user_id' => $userId, 'transactions' => $transactions, 'next_before_id' => $next];
}

// Caller holds the wallet row lock inside the same transaction as the receipt.
function corePostWalletEntry(PDO $pdo, array $wallet, int $delta, string $type, string $client,
    string $reference, string $description, ?string $authority = null): int
{
    $before = filter_var($wallet['balance_irr'], FILTER_VALIDATE_INT);
    if (!$pdo->inTransaction() || $before === false || $before < 0 || $delta > PHP_INT_MAX - $before || $delta < -$before) {
        throw new OverflowException('Invalid wallet posting');
    }
    $after = $before + $delta;
    if ($delta !== 0) {
        $pdo->prepare('UPDATE wallets SET balance_irr = ? WHERE id = ?')->execute([$after, $wallet['id']]);
    }
    $pdo->prepare('INSERT INTO wallet_transactions
        (wallet_id, amount, balance_after, type, service_source, reference_id, authority_code, description)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
        ->execute([$wallet['id'], $delta, $after, $type, $client, $reference, $authority, $description]);
    return (int)$pdo->lastInsertId();
}

function coreWalletTransfer(PDO $pdo, string $client, string $action, int $user, int $amount,
    string $reference, string $description): array
{
    if (!in_array($action, ['deposit', 'withdraw'], true) || $amount <= 0 || $user <= 0
        || !preg_match('/^[A-Za-z0-9_.:-]{1,100}$/D', $reference)
        || trim($description) === '' || !mb_check_encoding($description, 'UTF-8') || mb_strlen($description) > 250) {
        throw new DomainException('INVALID_REQUEST');
    }
    $delta = $action === 'deposit' ? $amount : -$amount;
    $key = [$client, $reference];
    $pdo->beginTransaction();
    try {
        // Serialize even requests that reuse the same reference across different users.
        $pdo->prepare('INSERT INTO core_wallet_requests (client_id, reference_id) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE reference_id = reference_id')->execute($key);
        $lookup = $pdo->prepare('SELECT t.* FROM core_wallet_requests r JOIN wallet_transactions t ON t.id=r.transaction_id
            WHERE r.client_id=? AND r.reference_id=?');
        $lookup->execute($key);
        $receipt = $lookup->fetch();
        $query = $pdo->prepare("SELECT w.id,w.balance_irr,w.locked_balance_irr FROM wallets w JOIN users u ON u.id=w.user_id
            WHERE u.id=? AND u.status='active' FOR UPDATE");
        $query->execute([$user]);
        $wallet = $query->fetch();
        if (!$wallet) throw new DomainException('WALLET_NOT_FOUND');
        if ($receipt) {
            if ((int)$receipt['wallet_id'] !== (int)$wallet['id'] || (int)$receipt['amount'] !== $delta
                || $receipt['type'] !== $action || $receipt['description'] !== $description) {
                throw new DomainException('REFERENCE_CONFLICT');
            }
            $id = (int)$receipt['id'];
            $before = (int)$receipt['balance_after'] - $delta;
        } else {
            $before = filter_var($wallet['balance_irr'], FILTER_VALIDATE_INT);
            if ($before === false || $wallet['locked_balance_irr'] != 0) throw new DomainException('WALLET_UNAVAILABLE');
            if ($delta < -$before) {
                $pdo->rollBack();
                return ['success'=>false, 'error_code'=>'INSUFFICIENT_BALANCE', 'message'=>'موجودی کیف پول کافی نیست.',
                    'balance_irr'=>$before, 'required_irr'=>$amount];
            }
            if ($delta > PHP_INT_MAX - $before) throw new DomainException('BALANCE_LIMIT');
            $id = corePostWalletEntry($pdo, $wallet, $delta, $action, $client, $reference, $description);
            $pdo->prepare('UPDATE core_wallet_requests SET transaction_id=? WHERE client_id=? AND reference_id=?')
                ->execute([$id, ...$key]);
        }
        $pdo->commit();
        return ['success'=>true, 'transaction_id'=>$id, 'user_id'=>$user, 'amount_irr'=>$amount,
            'balance_before'=>$before, 'balance_after'=>$before + $delta, 'reference_id'=>$reference];
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}
