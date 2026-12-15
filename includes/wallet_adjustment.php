<?php

if (!defined('VENUX_CORE')) {
    exit;
}

function adjustWalletBalance(PDO $pdo, array $admin, int $userId, int $delta, string $reason, string $key, int $expectedBalance): array
{
    $requestKey = hash('sha256', $admin['id'] . ':' . $key);
    $requestHash = hash('sha256', json_encode([$userId, $delta, $reason, $expectedBalance], JSON_THROW_ON_ERROR));
    $pdo->beginTransaction();

    try {
        $pdo->prepare('INSERT INTO wallet_adjustment_requests (request_key, request_hash)
            VALUES (?, ?) ON DUPLICATE KEY UPDATE request_key = request_key')->execute([$requestKey, $requestHash]);
        $lookup = $pdo->prepare('SELECT request_hash, transaction_id FROM wallet_adjustment_requests WHERE request_key = ? FOR UPDATE');
        $lookup->execute([$requestKey]);
        $request = $lookup->fetch();
        if (!hash_equals($request['request_hash'], $requestHash)) {
            return ['err' => 'adjustment_mismatch'];
        }
        $reference = 'ADJ-' . $requestKey;
        if ($request['transaction_id'] !== null) {
            return ['msg' => 'wallet_adjusted', 'ref' => $reference];
        }

        if ($delta > 0) {
            $pdo->prepare('INSERT INTO wallets (user_id, balance_irr) VALUES (?, 0)
                ON DUPLICATE KEY UPDATE user_id = user_id')->execute([$userId]);
        }
        $lookup = $pdo->prepare('SELECT id, balance_irr, locked_balance_irr FROM wallets WHERE user_id = ? FOR UPDATE');
        $lookup->execute([$userId]);
        $wallet = $lookup->fetch();
        if (!$wallet) {
            return ['err' => 'insufficient_funds'];
        }
        $balance = filter_var($wallet['balance_irr'], FILTER_VALIDATE_INT);
        if ($balance === false) {
            return ['err' => 'invalid_data'];
        }
        if ($balance !== $expectedBalance) {
            return ['err' => 'balance_changed', 'wallet_user_id' => $userId];
        }
        if ($delta < 0 && $balance - (int)$wallet['locked_balance_irr'] < -$delta) {
            return ['err' => 'insufficient_funds'];
        }
        if ($delta > 0 && $balance > PHP_INT_MAX - $delta) {
            return ['err' => 'invalid_data'];
        }
        $newBalance = $balance + $delta;
        $pdo->prepare('UPDATE wallets SET balance_irr = ? WHERE id = ?')->execute([$newBalance, $wallet['id']]);
        $description = sprintf('[%s توسط اپراتور @%s] دلیل: %s', $delta > 0 ? 'شارژ دستی' : 'کسر دستی', $admin['username'], $reason);
        $pdo->prepare("INSERT INTO wallet_transactions
            (wallet_id, amount, balance_after, type, service_source, reference_id, description, created_by_admin_id)
            VALUES (?, ?, ?, 'admin_adjustment', 'core', ?, ?, ?)")
            ->execute([$wallet['id'], $delta, $newBalance, $reference, $description, $admin['id']]);
        $pdo->prepare('UPDATE wallet_adjustment_requests SET transaction_id = ? WHERE request_key = ?')
            ->execute([$pdo->lastInsertId(), $requestKey]);
        $pdo->commit();
        return ['msg' => 'wallet_adjusted', 'ref' => $reference];
    } finally {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
    }
}
