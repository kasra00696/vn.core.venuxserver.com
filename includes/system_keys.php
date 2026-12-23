<?php
if (!defined('VENUX_CORE')) exit;

require_once __DIR__ . '/integrations.php';
require_once __DIR__ . '/auth_limits.php';

const SYSTEM_ACTIONS = [
    'wallet' => ['balance', 'transactions', 'transaction_status', 'deposit', 'withdraw'],
    'invoices' => ['list', 'status', 'create', 'verify'],
    'payments' => ['purchase', 'topup', 'status', 'list'],
];

function systemClients(): array
{
    return ['system.admin' => [], 'vnserver' => paymentIntegrationClient('vnserver')] + array_filter(integrationClients(), static fn($client, $id) =>
        is_array($client) && preg_match('/^[a-z0-9_-]{1,64}$/D', (string)$id)
        && $id !== 'core_wallet' && !empty($client['key_hash']), ARRAY_FILTER_USE_BOTH);
}

function changeSystemMasterKey(PDO $pdo, int $adminId, string $action, ?int $expectedId): ?string
{
    $pdo->beginTransaction();
    try {
        if ($action !== 'create') {
            $revoke = $pdo->prepare('UPDATE core_system_keys SET revoked_at=NOW(), revoked_by=?
                WHERE active_master=1 AND id=?');
            $revoke->execute([$adminId, $expectedId]);
            if ($revoke->rowCount() !== 1) {
                throw new DomainException('The master key changed');
            }
        }

        $secret = null;
        if ($action !== 'revoke') {
            $secret = 'vns_' . bin2hex(random_bytes(32));
            $pdo->prepare("INSERT INTO core_system_keys (owner_id,label,client_id,digest,scopes,expires_at)
                VALUES (?,'master','system.admin',?,NULL,NULL)")
                ->execute([$adminId, hash('sha256', $secret)]);
        }
        $pdo->commit();
        return $secret;
    } catch (Throwable $error) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        if ($error instanceof PDOException && ($error->errorInfo[1] ?? null) === 1062) {
            throw new DomainException('A master key already exists', 0, $error);
        }
        throw $error;
    }
}

function authorizeSystemRequest(PDO $pdo, string $operation, ?int $userId, mixed $requestedClient = null): array
{
    if (!preg_match('/^System (vns_[0-9a-f]{64})$/D', coreAuthorizationHeader(), $match)) {
        apiError(401, 'System key required');
    }
    $query = $pdo->prepare("SELECT k.id, k.client_id, k.scopes FROM core_system_keys k
        JOIN admins a ON a.id=k.owner_id AND a.status='active' AND a.role='super_admin'
        WHERE k.digest=? AND k.active_master=1");
    $query->execute([hash('sha256', $match[1])]);
    $key = $query->fetch();
    if (!$key) apiError(401, 'Invalid or revoked system key');
    if (!reserveCoreAttempt($pdo, 'system-key', (string)$key['id'], 120, 60)) {
        apiError(429, 'Request limit reached');
    }
    $pdo->prepare('INSERT INTO core_system_audit (key_id,operation,user_id) VALUES (?,?,?)')
        ->execute([$key['id'], $operation, $userId]);
    $auditId = $pdo->lastInsertId();
    register_shutdown_function(static function () use ($pdo, $auditId) {
        $status = http_response_code() ?: 200;
        try {
            $pdo->prepare('UPDATE core_system_audit SET response_code=? WHERE id=?')->execute([$status, $auditId]);
        } catch (Throwable $error) {
            error_log('System audit completion failed for ' . $auditId);
        }
    });
    $clientId = $key['client_id'];
    if ($key['scopes'] === null && $requestedClient !== null && $requestedClient !== '') {
        if (!is_string($requestedClient)) apiError(400, 'Invalid client_id');
        $clientId = $requestedClient;
    }
    $client = systemClients()[$clientId] ?? null;
    if ($client === null || ($key['scopes'] !== null
        && !in_array($operation, json_decode($key['scopes'], true, 8, JSON_THROW_ON_ERROR), true))) {
        apiError(403, 'System scope required');
    }
    $pdo->prepare('UPDATE core_system_keys SET last_used_at=NOW() WHERE id=?')->execute([$key['id']]);
    return ['id' => $clientId] + $client;
}
