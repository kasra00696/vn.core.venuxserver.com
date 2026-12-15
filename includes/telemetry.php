<?php
if (!defined('VENUX_CORE')) exit;

function coreRequestId(): string
{
    static $id;
    return $id ??= bin2hex(random_bytes(12));
}

function coreIncident(PDO $pdo, string $component, Throwable $error): string
{
    $id=coreRequestId();
    $kind=get_class($error);
    error_log(json_encode(['request'=>$id,'component'=>$component,'error'=>$kind], JSON_UNESCAPED_SLASHES));
    try {
        $pdo->prepare('INSERT INTO core_incidents(request_id,component,error_kind) VALUES (?,?,?)')
            ->execute([$id,substr($component,0,64),substr($kind,0,100)]);
    } catch (Throwable) {
        // Keep the original incident reference when persistence is unavailable.
    }
    return $id;
}

function coreClientSeen(PDO $pdo, string $client): void
{
    try {
        $pdo->prepare("INSERT INTO core_client_activity(client_id,seen_at) VALUES (?,NOW())
            ON DUPLICATE KEY UPDATE seen_at=NOW()")->execute([$client]);
    } catch (Throwable $e) {
        error_log('Client activity unavailable ['.coreRequestId().']');
    }
}
