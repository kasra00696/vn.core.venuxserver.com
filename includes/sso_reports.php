<?php
if (!defined('VENUX_CORE')) exit;

function ssoReportPage(PDO $pdo, string $tab, string $client, string $query, string $status, int $cursor, bool $back): array
{
    $where = [];
    $params = [];
    if ($tab === 'sessions') {
        $select = 'SELECT t.id,t.user_id,t.last_used_at,t.expires_at,a.client_id,a.scopes,u.username
            FROM sso_access a JOIN user_tokens t ON t.id=a.token_id JOIN users u ON u.id=t.user_id';
        $id = 'a.token_id';
        $where[] = "t.expires_at>NOW() AND u.status='active'";
        $clientColumn = 'a.client_id';
    } elseif ($tab === 'events') {
        $select = 'SELECT id,request_id,client_id,user_id,event,outcome,created_at FROM sso_events';
        $clientColumn = 'client_id';
        $id = 'id';
        if ($status === 'failed') {
            $where[] = "outcome IN ('failed','invalid_code','invalid_handoff','limited','temporarily_unavailable',
                'service_unauthorized','disabled','gateway_unavailable','invalid_phone','account_unavailable',
                'contact_unverified','delivery_failed','service_limited','ip_limited','account_limited','resend_limited')";
        } elseif ($status === 'ok') {
            $where[] = "outcome IN ('ok','accepted')";
        }
    } else {
        $select = 'SELECT id,client_id,subject,event,attempts,created_at,sent_at FROM sso_deliveries';
        $clientColumn = 'client_id';
        $id = 'id';
        if ($status === 'failed') $where[] = 'sent_at IS NULL AND attempts>=6';
        if ($status === 'ok') $where[] = 'sent_at IS NOT NULL';
        if ($status === 'pending') $where[] = 'sent_at IS NULL AND attempts<6';
    }
    if ($client !== '') {
        $where[] = "$clientColumn=?";
        $params[] = $client;
    }
    if ($query !== '') {
        $numeric = ctype_digit($query) && strlen($query)<=19;
        $where[] = match ($tab) {
            'sessions' => $numeric ? 't.user_id=?' : 'u.username=?',
            'events' => $numeric ? 'user_id=?' : 'request_id=?',
            'hooks' => $numeric ? 'id=?' : 'subject=?',
        };
        $params[] = $query;
    }
    if ($cursor>0) {
        $where[] = $id.($back ? '>?' : '<?');
        $params[] = $cursor;
    }
    $filter = $where ? ' WHERE '.implode(' AND ',$where) : '';
    $order = $back ? 'ASC' : 'DESC';
    $stmt = $pdo->prepare("$select $filter ORDER BY $id $order LIMIT 26");
    $stmt->execute($params);
    $rows = $stmt->fetchAll();
    $more = count($rows)>25;
    if ($more) array_pop($rows);
    if ($back) $rows = array_reverse($rows);
    return [$rows, $back ? $more : $cursor>0, $back ? $cursor>0 : $more];
}
