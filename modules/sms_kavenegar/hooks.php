<?php
/**
 * Venux Core - Module: SMS Kavenegar Event Hooks
 * شنونده رویدادهای سیستمی (ارسال خودکار پیامک تایید پرداخت فاکتور و...)
 */

return function (string $eventName, array $payload, PDO $pdo) {
    if ($eventName === 'on_payment_success') {
        $notifyPay = (getSystemSetting($pdo, 'sms_notify_payment', '1') === '1');
        if (!$notifyPay) {
            return ['notified' => false, 'reason' => 'notification_disabled'];
        }

        $userId = $payload['user_id'] ?? null;
        $customerPhone = $payload['customer_phone'] ?? null;
        $invoiceNum = $payload['invoice_num'] ?? '';
        $amountIrr = $payload['amount_irr'] ?? 0;
        $refId = $payload['ref_id'] ?? '';

        if (empty($customerPhone) && $userId) {
            $uPhoneStmt = $pdo->prepare("SELECT phone FROM users WHERE id = ?");
            $uPhoneStmt->execute([$userId]);
            $customerPhone = $uPhoneStmt->fetchColumn();
        }

        if (!empty($customerPhone)) {
            require_once __DIR__ . '/service.php';
            $smsText = "پرداخت موفق در اکوسیستم ونوکس\nفاکتور: {$invoiceNum}\nمبلغ: " . number_format($amountIrr) . " ریال\nکد رهگیری: {$refId}";
            $res = sendKavenegarSms($pdo, $customerPhone, $smsText, null, $userId ? (int)$userId : null,
                localId: isset($payload['provider_local_id']) ? (int)$payload['provider_local_id'] : null);
            return ['notified' => true, 'result' => $res];
        }
    }

    return null;
};
