<?php

define('VENUX_CORE', true);
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../core/ModuleManager.php';
require_once __DIR__ . '/../includes/client_auth.php';
require_once __DIR__ . '/../includes/integrations.php';
require_once __DIR__ . '/../includes/kavenegar.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function reserveSmsRequest(PDO $pdo, array $client): bool
{
    $limit = max(1, min(120, (int)($client['sms_per_minute'] ?? 20)));
    $pdo->prepare('INSERT INTO integration_sms_limits (client_id, window_started_at, requests)
        VALUES (?, NOW(), 0) ON DUPLICATE KEY UPDATE requests = requests')
        ->execute([$client['id']]);
    $stmt = $pdo->prepare('UPDATE integration_sms_limits
        SET requests = IF(window_started_at <= DATE_SUB(NOW(), INTERVAL 1 MINUTE), 1, requests + 1),
            window_started_at = IF(window_started_at <= DATE_SUB(NOW(), INTERVAL 1 MINUTE), NOW(), window_started_at)
        WHERE client_id = ? AND (window_started_at <= DATE_SUB(NOW(), INTERVAL 1 MINUTE) OR requests < ?)');
    $stmt->execute([$client['id'], $limit]);
    return $stmt->rowCount() === 1;
}

$pdo = getDBConnection();
$body = json_decode(file_get_contents('php://input'), true);
$data = array_replace($_GET, $_POST, is_array($body) ? $body : []);
$action = $data['action'] ?? '';

try {
    if ($action === 'status') {
        $client = integrationClient('sms.status');
        $userId = activeCoreUserId($pdo, coreBearerToken());
        if (!$client && $userId === null) {
            apiError(401, 'احراز هویت برای استعلام پیامک لازم است.');
        }
        $logId = filter_var($data['id'] ?? null, FILTER_VALIDATE_INT);
        $messageId = is_string($data['message_id'] ?? null) ? trim($data['message_id']) : '';
        if (!$logId && $messageId === '') {
            apiError(400, 'شناسه لاگ یا شناسه پیامک لازم است.');
        }
        $lookup = $logId ? 's.id' : 's.kavenegar_message_id';
        $scope = $client ? 'm.client_id' : 's.user_id';
        $stmt = $pdo->prepare("SELECT s.id, s.receptor, s.type, s.status, s.cost, s.kavenegar_message_id, s.created_at
            FROM sms_logs s LEFT JOIN integration_sms_logs m ON m.sms_log_id = s.id
            WHERE {$lookup} = ? AND {$scope} = ? LIMIT 1");
        $stmt->execute([$logId ?: $messageId, $client ? $client['id'] : $userId]);
        $record = $stmt->fetch();
        if (!$record) {
            apiError(404, 'پیامک یافت نشد.');
        }
        apiResponse(200, ['success' => true] + $record);
    }

    $isCredit = in_array($action, ['account_info', 'credit'], true);
    if (!$isCredit && !in_array($action, ['send', 'send_otp', 'lookup'], true)) {
        apiError(400, 'عملیات پیامک نامعتبر است.');
    }
    $client = integrationClient($isCredit ? 'sms.credit' : 'sms.send');
    if (!$client) {
        apiError(401, 'اعتبارنامه سرویس مجاز لازم است.');
    }
    if (!VenuxModuleManager::isModuleEnabled('sms_kavenegar')) {
        apiError(503, 'سرویس پیامک موقتاً غیرفعال است.');
    }
    if ($isCredit) {
        $apiKey = trim(getSystemSetting($pdo, 'kavenegar_api_key', ''));
        if ($apiKey === '') {
            apiError(503, 'سرویس پیامک تنظیم نشده است.');
        }
        $result = getKavenegarAccountInfo($apiKey);
        apiResponse($result['success'] ? 200 : 502, $result);
    }

    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        header('Allow: POST');
        apiError(405, 'ارسال پیامک با POST انجام می‌شود.');
    }
    $input = array_replace($_POST, is_array($body) ? $body : []);
    foreach (['receptor', 'mobile', 'phone', 'message', 'text', 'code', 'token', 'token2', 'token3', 'template', 'sender'] as $field) {
        if (isset($input[$field]) && !is_string($input[$field])) {
            apiError(400, 'نوع یکی از فیلدهای پیامک نامعتبر است.');
        }
    }
    $receptor = kavenegarNormalizePhone((string)($input['receptor'] ?? $input['mobile'] ?? $input['phone'] ?? ''));
    $message = trim((string)($input['message'] ?? $input['text'] ?? ''));
    $code = trim((string)($input['code'] ?? $input['token'] ?? ''));
    if (!$receptor || ($action === 'send' ? $message === '' : $code === '')) {
        apiError(400, 'گیرنده یا محتوای پیامک نامعتبر است.');
    }
    if (!reserveSmsRequest($pdo, $client)) {
        header('Retry-After: 60');
        apiError(429, 'سهمیه ارسال پیامک این سرویس پر شده است.');
    }

    if ($action === 'send') {
        $result = sendKavenegarSms($pdo, $receptor, $message, trim((string)($input['sender'] ?? '')) ?: null);
    } else {
        $result = sendKavenegarLookup(
            $pdo, $receptor, trim((string)($input['template'] ?? '')), $code,
            trim((string)($input['token2'] ?? '')) ?: null, trim((string)($input['token3'] ?? '')) ?: null
        );
    }
    if (!empty($result['log_id'])) {
        try {
            $pdo->prepare('INSERT INTO integration_sms_logs (sms_log_id, client_id) VALUES (?, ?)')
                ->execute([$result['log_id'], $client['id']]);
        } catch (Throwable $e) {
            error_log('SMS ownership could not be recorded: ' . $e->getMessage());
            $result['log_id'] = null;
        }
    }
    apiResponse($result['success'] ? 200 : 502, $result);
} catch (Throwable $e) {
    error_log('SMS API: ' . $e->getMessage());
    apiError(503, 'سرویس پیامک موقتاً در دسترس نیست.');
}
