<?php
if (!defined('VENUX_CORE')) exit;

require_once __DIR__ . '/integrations.php';
require_once __DIR__ . '/auth_limits.php';

const SYSTEM_ACTIONS = [
    'wallet' => ['balance', 'transactions', 'transaction_status', 'deposit', 'withdraw'],
    'invoices' => ['list', 'status', 'create', 'verify'],
    'payments' => ['purchase', 'topup', 'status', 'list'],
];

function systemScopes(): array
{
    $scopes = [];
    foreach (SYSTEM_ACTIONS as $resource => $actions) {
        foreach ($actions as $action) {
            $scopes[] = $resource . '.' . $action;
        }
    }
    return $scopes;
}

function systemClients(): array
{
    return ['system.admin' => []] + array_filter(integrationClients(), static fn($client, $id) =>
        is_array($client) && preg_match('/^[a-z0-9_-]{1,64}$/D', (string)$id)
        && $id !== 'core_wallet' && !empty($client['key_hash']), ARRAY_FILTER_USE_BOTH);
}

function authorizeSystemRequest(PDO $pdo, string $operation, ?int $userId): array
{
    if (!preg_match('/^System (vns_[0-9a-f]{64})$/D', coreAuthorizationHeader(), $match)) {
        apiError(401, 'System key required');
    }
    $query = $pdo->prepare("SELECT k.id, k.client_id, k.scopes FROM core_system_keys k
        JOIN admins a ON a.id=k.owner_id AND a.status='active' AND a.role='super_admin'
        WHERE k.digest=? AND k.revoked_at IS NULL AND k.expires_at>NOW()");
    $query->execute([hash('sha256', $match[1])]);
    $key = $query->fetch();
    if (!$key) apiError(401, 'Invalid or expired system key');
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
    $client = systemClients()[$key['client_id']] ?? null;
    if ($client === null || !in_array($operation, json_decode($key['scopes'], true, 8, JSON_THROW_ON_ERROR), true)) {
        apiError(403, 'System scope required');
    }
    $pdo->prepare('UPDATE core_system_keys SET last_used_at=NOW() WHERE id=?')->execute([$key['id']]);
    return ['id' => $key['client_id']] + $client;
}
