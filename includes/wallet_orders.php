<?php
if (!defined('VENUX_CORE')) exit;

// The locked amount is a subset of the booked balance. Only capture and refund move money.
function coreWalletOrder(PDO $pdo, string $client, string $order, int $user, int $amount, string $action): array
{
    if (!preg_match('/^[A-Za-z0-9._:-]{1,64}$/D',$order) || $amount<=0 || $amount%10 || $user<1
        || !in_array($action,['reserve','capture','release','refund','deduct'],true)) {
        throw new DomainException('INVALID_ORDER');
    }
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT id,balance_irr,locked_balance_irr FROM wallets WHERE user_id=? FOR UPDATE');
        $stmt->execute([$user]);
        $wallet = $stmt->fetch();
        if (!$wallet) throw new DomainException('WALLET_MISSING');
        $balance = filter_var($wallet['balance_irr'], FILTER_VALIDATE_INT);
        $locked = filter_var($wallet['locked_balance_irr'], FILTER_VALIDATE_INT);
        if ($balance===false || $locked===false || $balance<$locked) throw new DomainException('BALANCE_REVIEW');
        $lookup = $pdo->prepare('SELECT *,expires_at<=NOW() expired FROM core_wallet_orders WHERE client_id=? AND order_id=? FOR UPDATE');
        $lookup->execute([$client,$order]);
        $row = $lookup->fetch();
        if ($row && ((int)$row['wallet_id'] !== (int)$wallet['id'] || (int)$row['amount'] !== $amount)) {
            throw new DomainException('ORDER_MISMATCH');
        }
        $target = ['reserve'=>'reserved','capture'=>'captured','deduct'=>'captured','release'=>'released','refund'=>'refunded'][$action];
        $delta = 0;
        if (!$row) {
            if (!in_array($action,['reserve','deduct'],true)) throw new DomainException('ORDER_MISSING');
            if ($balance-$locked<$amount) throw new DomainException('INSUFFICIENT_BALANCE');
            $pdo->prepare('INSERT INTO core_wallet_orders(client_id,order_id,wallet_id,amount,state,expires_at)
                VALUES (?,?,?,?,?,DATE_ADD(NOW(),INTERVAL 15 MINUTE))')
                ->execute([$client,$order,$wallet['id'],$amount,$target]);
            if ($action==='reserve') $locked += $amount;
            else $delta = -$amount;
        } elseif ($row['state'] !== $target) {
            if ($row['state']==='reserved' && in_array($action,['capture','release'],true)) {
                if ($action==='capture' && $row['expired']) throw new DomainException('RESERVATION_EXPIRED');
                if ($locked<$amount) throw new DomainException('BALANCE_REVIEW');
                $locked -= $amount;
                if ($action==='capture') $delta = -$amount;
            } elseif ($row['state']==='captured' && $action==='refund') {
                if ($balance>PHP_INT_MAX-$amount) throw new DomainException('BALANCE_REVIEW');
                $delta = $amount;
            } else {
                throw new DomainException('ORDER_STATE_CONFLICT');
            }
            $pdo->prepare('UPDATE core_wallet_orders SET state=? WHERE client_id=? AND order_id=?')->execute([$target,$client,$order]);
        } elseif ($target==='reserved' && $row['expired']) {
            throw new DomainException('RESERVATION_EXPIRED');
        }
        $balance += $delta;
        $pdo->prepare('UPDATE wallets SET balance_irr=?,locked_balance_irr=? WHERE id=?')->execute([$balance,$locked,$wallet['id']]);
        if ($delta) {
            $pdo->prepare('INSERT INTO wallet_transactions(wallet_id,amount,balance_after,type,service_source,reference_id,description)
                VALUES (?,?,?,?,?,?,?)')->execute([$wallet['id'],$delta,$balance,$delta>0?'service_refund':'service_purchase',$client,$order,'Wallet order ' . $target]);
        }
        $pdo->commit();
        return ['success'=>true,'status'=>$target,'client_order_id'=>$order,'amount_irr'=>$amount,
            'balance_irr'=>$balance-$locked,'locked_balance_irr'=>$locked];
    } finally {
        if ($pdo->inTransaction()) $pdo->rollBack();
    }
}

function coreReleaseExpiredOrders(PDO $pdo): void
{
    $orders = $pdo->query("SELECT o.*,w.user_id FROM core_wallet_orders o JOIN wallets w ON w.id=o.wallet_id
        WHERE state='reserved' AND expires_at<=NOW() ORDER BY expires_at LIMIT 100")->fetchAll();
    foreach ($orders as $row) {
        coreWalletOrder($pdo,$row['client_id'],$row['order_id'],(int)$row['user_id'],(int)$row['amount'],'release');
    }
}

function coreWalletRequest(PDO $pdo, string $action, array $data): void
{
    if ($_SERVER['REQUEST_METHOD']!=='POST') apiError(405,'POST required');
    $client = integrationClient('wallet.' . $action);
    if (!$client) apiError(403,'Service permission required');
    $user = filter_var($data['user_id'] ?? null,FILTER_VALIDATE_INT);
    $token = $data['user_token'] ?? $data['token'] ?? '';
    if (in_array($action,['deduct','reserve'],true)
        && (!is_string($token) || !$user || activeCoreUserId($pdo,$token)!==$user)) {
        apiError(401,'Active user required');
    }
    $amount = $data['amount_irr'] ?? null;
    $order = $data['client_order_id'] ?? null;
    if ($user===false || $user<=0 || !is_string($order) || !(is_int($amount)||is_string($amount)) || !filter_var($amount,FILTER_VALIDATE_INT)) {
        apiError(400,'Invalid wallet order');
    }
    try {
        apiResponse(200,coreWalletOrder($pdo,$client['id'],$order,$user,(int)$amount,$action));
    } catch (DomainException $e) {
        apiResponse(409,['success'=>false,'error_code'=>$e->getMessage(),'message'=>'عملیات کیف پول تأیید نشد.']);
    }
}
