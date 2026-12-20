<?php
if (!defined('VENUX_CORE')) exit;

function coreWalletRenewalKey(string $client, int $service, string $date): string
{
    return hash('sha256', "wallet-renewal\0" . $client . ':' . $service . ':' . $date);
}

function coreWalletRenewalReceipt(PDO $pdo, string $key): ?array
{
    $query = $pdo->prepare("SELECT i.invoice_num, i.user_id, i.amount_irr, i.status, m.request_hash
        FROM invoice_integrations m JOIN invoices i ON i.id = m.invoice_id
        WHERE m.request_key = ? AND i.status = 'paid'
        AND EXISTS (SELECT 1 FROM wallet_transactions t JOIN wallets w ON w.id = t.wallet_id
            WHERE t.reference_id = i.invoice_num AND t.service_source = i.client_id
            AND w.user_id = i.user_id AND t.amount = -CAST(i.amount_irr AS SIGNED) AND t.type = 'service_purchase')");
    $query->execute([$key]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
}

function coreWalletRenewalCharge(PDO $pdo, string $client, int $service, int $user, int $amount, string $date, int $leadDays): array
{
    $order = 'AUTO-REN-' . $service . '-' . str_replace('-', '', $date);
    $key = coreWalletRenewalKey($client, $service, $date);
    $hash = hash('sha256', $user . ':' . $amount);
    $pdo->beginTransaction();
    try {
        $grant = $pdo->prepare('SELECT * FROM core_wallet_renewals
            WHERE client_id = ? AND service_id = ? AND user_id = ? FOR UPDATE');
        $grant->execute([$client, $service, $user]);
        $mandate = $grant->fetch(PDO::FETCH_ASSOC);

        // Confirm a previously committed charge even when the customer has since disabled renewal.
        $prior = coreWalletRenewalReceipt($pdo, $key);
        if ($prior) {
            if (!hash_equals($prior['request_hash'], $hash)) throw new DomainException('RENEWAL_MISMATCH');
            $pdo->commit();
            return ['success' => true, 'invoice_num' => $prior['invoice_num'], 'amount_irr' => $amount];
        }
        if ($date > (new DateTimeImmutable('today'))->modify("+$leadDays days")->format('Y-m-d')) {
            throw new DomainException('RENEWAL_TOO_EARLY');
        }
        if (!$mandate || !$mandate['enabled']) throw new DomainException('RENEWAL_DISABLED');
        if ($date < $mandate['first_due_date'] || ($mandate['last_due_date']
            && $date < (new DateTimeImmutable($mandate['last_due_date']))->modify('+28 days')->format('Y-m-d'))) {
            throw new DomainException('RENEWAL_PERIOD');
        }
        if ($amount > (int)$mandate['max_amount_irr']) throw new DomainException('RENEWAL_LIMIT');

        $walletQuery = $pdo->prepare("SELECT w.id, w.balance_irr, w.locked_balance_irr FROM wallets w
            JOIN users u ON u.id = w.user_id WHERE u.id = ? AND u.status = 'active' FOR UPDATE");
        $walletQuery->execute([$user]);
        $wallet = $walletQuery->fetch(PDO::FETCH_ASSOC);
        if (!$wallet || (int)$wallet['balance_irr'] - (int)$wallet['locked_balance_irr'] < $amount) {
            throw new DomainException('INSUFFICIENT_BALANCE');
        }
        $balance = (int)$wallet['balance_irr'] - $amount;
        $number = 'INV-' . bin2hex(random_bytes(16));
        $pdo->prepare("INSERT INTO invoices
            (invoice_num, user_id, client_id, client_order_id, amount_irr, description, callback_url, status, expires_at, paid_at)
            VALUES (?, ?, ?, ?, ?, ?, '', 'paid', NOW(), NOW())")
            ->execute([$number, $user, $client, $order, $amount, "تمدید خودکار سرویس #$service"]);
        $invoiceId = (int)$pdo->lastInsertId();
        $pdo->prepare("INSERT INTO invoice_integrations (invoice_id, payment_kind, merchant_id, sandbox, request_key, request_hash)
            VALUES (?, 'order', '', 0, ?, ?)")->execute([$invoiceId, $key, $hash]);
        $pdo->prepare('UPDATE wallets SET balance_irr = ? WHERE id = ?')->execute([$balance, $wallet['id']]);
        $pdo->prepare("INSERT INTO wallet_transactions (wallet_id, amount, balance_after, type, service_source, reference_id, description)
            VALUES (?, ?, ?, 'service_purchase', ?, ?, ?)")
            ->execute([$wallet['id'], -$amount, $balance, $client, $number, "تمدید خودکار سرویس #$service"]);
        $pdo->prepare('UPDATE core_wallet_renewals SET last_due_date = ? WHERE client_id = ? AND service_id = ? AND user_id = ?')
            ->execute([$date, $client, $service, $user]);
        recordInvoiceEvent($pdo, $invoiceId, 'settled', 'wallet_renewal');
        $pdo->commit();
        return ['success' => true, 'invoice_num' => $number, 'amount_irr' => $amount];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

function coreWalletRenewalRequest(PDO $pdo, string $action, array $input): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') apiError(405, 'POST required');
    $client = integrationClient('wallet.renewal');
    if (!$client) apiResponse(403, ['success' => false, 'error_code' => 'RENEWAL_PERMISSION_REQUIRED']);
    $user = filter_var($input['user_id'] ?? null, FILTER_VALIDATE_INT);
    $service = filter_var($input['service_id'] ?? null, FILTER_VALIDATE_INT);
    if ($user < 1 || $service < 1) apiError(400, 'Invalid renewal account or service');

    if (in_array($action, ['enable', 'disable'], true)) {
        $token = $input['user_token'] ?? '';
        if (!is_string($token) || activeCoreUserId($pdo, $token) !== $user) {
            apiResponse(401, ['success' => false, 'error_code' => 'RENEWAL_SESSION_REQUIRED']);
        }
    }
    if ($action === 'disable') {
        $pdo->prepare('UPDATE core_wallet_renewals SET enabled = 0 WHERE client_id = ? AND service_id = ? AND user_id = ?')
            ->execute([$client['id'], $service, $user]);
        apiResponse(200, ['success' => true, 'enabled' => false]);
    }

    $amount = filter_var($input['amount_irr'] ?? null, FILTER_VALIDATE_INT);
    $date = $input['due_date'] ?? '';
    $parsed = is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)
        ? DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
    if ($amount < 10000 || $amount % 10 !== 0 || !$parsed || $parsed->format('Y-m-d') !== $date) {
        apiError(400, 'Invalid renewal amount or date');
    }
    if ($action === 'enable') {
        $pdo->prepare('INSERT INTO core_wallet_renewals (client_id, service_id, user_id, max_amount_irr, first_due_date, enabled)
            VALUES (?, ?, ?, ?, ?, 1) ON DUPLICATE KEY UPDATE max_amount_irr = VALUES(max_amount_irr),
            first_due_date = VALUES(first_due_date), enabled = 1')
            ->execute([$client['id'], $service, $user, $amount, $date]);
        apiResponse(200, ['success' => true, 'enabled' => true]);
    }
    if ($action === 'verify') {
        $receipt = coreWalletRenewalReceipt($pdo, coreWalletRenewalKey($client['id'], $service, $date));
        if (!$receipt) apiResponse(404, ['success' => false, 'error_code' => 'RENEWAL_NOT_FOUND']);
        if ((int)$receipt['user_id'] !== $user || (int)$receipt['amount_irr'] !== $amount) {
            apiResponse(409, ['success' => false, 'error_code' => 'RENEWAL_MISMATCH']);
        }
        apiResponse(200, ['success' => true, 'status' => 'paid', 'invoice_num' => $receipt['invoice_num'],
            'user_id' => $user, 'service_id' => $service, 'amount_irr' => $amount, 'due_date' => $date]);
    }
    $leadDays = filter_var($input['lead_days'] ?? 0, FILTER_VALIDATE_INT, [
        'options' => ['min_range' => 0, 'max_range' => 365],
    ]);
    if ($leadDays === false) apiError(400, 'Invalid renewal window');
    try {
        apiResponse(200, coreWalletRenewalCharge($pdo, $client['id'], $service, $user, $amount, $date, $leadDays));
    } catch (DomainException $error) {
        apiResponse(409, ['success' => false, 'error_code' => $error->getMessage()]);
    }
}
