<?php
if (!defined('VENUX_CORE')) {
    exit;
}

$smsTrace = $_GET['sms_request_trace'] ?? '';
$smsTrace = is_string($smsTrace) && preg_match('/^[a-f0-9]{24}$/D', $smsTrace) ? $smsTrace : '';
$smsBefore = filter_var($_GET['sms_request_before'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
$accountSms = readControlData('sms-account-requests', static function () use ($pdo, $smsTrace, $smsBefore): array {
    $filter = '';
    $params = [];
    if ($smsTrace !== '') {
        $filter .= ' AND e.request_id = ?';
        $params[] = $smsTrace;
    }
    if ($smsBefore !== false) {
        $filter .= ' AND e.id < ?';
        $params[] = $smsBefore;
    }

    $stmt = $pdo->prepare("SELECT e.id, e.request_id, e.client_id, e.user_id, e.event, e.outcome, e.created_at,
            u.username, s.id AS sms_id, s.status AS sms_status, s.kavenegar_message_id
        FROM sso_events e
        LEFT JOIN users u ON u.id = e.user_id
        LEFT JOIN sso_events l ON l.id = (
            SELECT log_event.id FROM sso_events log_event
            WHERE log_event.request_id = e.request_id AND log_event.event = 'sms.log'
            ORDER BY log_event.id DESC LIMIT 1
        )
        LEFT JOIN sms_logs s ON s.id = CAST(l.outcome AS UNSIGNED)
        WHERE e.event IN ('sms_request', 'sms.request', 'sms.delivery', 'recovery.sms_request', 'recovery.request')
            {$filter}
        ORDER BY e.id DESC LIMIT 21");
    $stmt->execute($params);
    return $stmt->fetchAll();
});
$olderSmsRequests = count($accountSms ?? []) > 20;
if ($olderSmsRequests) {
    array_pop($accountSms);
}
$requestOutcomes = [
    'accepted' => 'پذیرفته شد',
    'failed' => 'خطا در ارسال',
    'delivery_failed' => 'خطا در ارسال',
    'disabled' => 'ورود پیامکی غیرفعال است',
    'gateway_unavailable' => 'درگاه پیامک آماده نیست',
    'service_unauthorized' => 'سرویس مجاز نیست',
    'invalid_phone' => 'شماره نامعتبر است',
    'account_unavailable' => 'حساب فعال پیدا نشد',
    'contact_unverified' => 'راه تماس تأیید نشده است',
    'service_limited' => 'سقف درخواست سرویس',
    'ip_limited' => 'سقف درخواست نشانی شبکه',
    'account_limited' => 'سقف درخواست حساب یا شماره',
    'resend_limited' => 'درخواست مجدد زودهنگام',
];
?>
<section id="sms-account-requests" class="p-6 rounded-3xl border border-[var(--border-subtle)] bg-[var(--bg-card)] shadow-sm space-y-4">
    <h3 class="text-sm font-bold text-[var(--text-primary)]">درخواست‌های ورود پیامکی و بازیابی رمز</h3>
    <form method="get" action="sms.php#sms-account-requests" class="flex flex-wrap gap-2">
        <input type="search" dir="ltr" name="sms_request_trace" maxlength="24" pattern="[a-f0-9]{24}"
            aria-label="شناسهٔ پیگیری Core" placeholder="شناسهٔ پیگیری Core" value="<?= htmlspecialchars($smsTrace) ?>"
            class="rounded-xl border border-[var(--border-subtle)] bg-[var(--bg-surface)] p-2 text-xs">
        <button type="submit" class="rounded-xl border border-[var(--border-subtle)] px-3 py-2 text-xs">جست‌وجو</button>
    </form>
    <div class="overflow-x-auto">
        <table class="w-full text-xs text-right whitespace-nowrap">
            <thead class="text-[var(--text-muted)] border-b border-[var(--border-subtle)]">
                <tr>
                    <th scope="col" class="px-2 pb-3">درخواست و کاربر</th>
                    <th scope="col" class="px-2 pb-3">نتیجهٔ درخواست</th>
                    <th scope="col" class="px-2 pb-3">وضعیت کاوه‌نگار</th>
                    <th scope="col" class="px-2 pb-3">شناسهٔ پیگیری Core</th>
                    <th scope="col" class="px-2 pb-3">زمان درخواست</th>
                </tr>
            </thead>
            <tbody class="divide-y divide-[var(--border-subtle)]">
                <?php if ($accountSms === null): ?>
                    <tr><td colspan="5" class="p-4" role="status"><?= htmlspecialchars(controlDataUnavailable('sms-account-requests')) ?></td></tr>
                <?php elseif (!$accountSms): ?>
                    <tr><td colspan="5" class="p-4">درخواستی ثبت نشده است.</td></tr>
                <?php endif; ?>
                <?php foreach ($accountSms ?? [] as $smsRequest):
                    $legacyRecovery = $smsRequest['event'] === 'recovery.request' && $smsRequest['sms_id'] === null;
                    $requestType = match (true) {
                        $legacyRecovery => 'بازیابی رمز (کانال نامشخص)',
                        str_starts_with($smsRequest['event'], 'recovery.') => 'بازیابی رمز با پیامک',
                        default => 'ورود پیامکی',
                    };
                    $gatewayStatus = match ($smsRequest['sms_status']) {
                        'delivered' => 'تحویل‌شده',
                        'sent' => 'پذیرفته‌شده، تحویل هنوز تأیید نشده',
                        'queued' => 'در صف ارسال',
                        'undelivered' => 'تحویل نشد',
                        'failed' => 'ارسال ناموفق',
                        default => match (true) {
                            $legacyRecovery => 'رسید پیامک ثبت نشده',
                            $smsRequest['outcome'] === 'accepted' => 'پذیرفته‌شده، رسید تحویل ثبت نشده',
                            in_array($smsRequest['outcome'], ['failed', 'delivery_failed'], true) => 'ارسال ناموفق، رسید ثبت نشده',
                            default => 'به کاوه‌نگار ارسال نشد',
                        },
                    };
                    ?>
                    <tr>
                        <td class="px-2 py-3">
                            <?= $requestType ?>
                            <?php if ($smsRequest['username'] !== null): ?>
                                <bdi class="block text-[var(--text-muted)]">@<?= htmlspecialchars($smsRequest['username']) ?></bdi>
                            <?php elseif ($smsRequest['user_id'] !== null): ?>
                                <bdi class="block text-[var(--text-muted)]">#<?= (int)$smsRequest['user_id'] ?></bdi>
                            <?php endif; ?>
                            <?php if ($smsRequest['client_id'] !== ''): ?>
                                <bdi class="block text-[var(--text-muted)]"><?= htmlspecialchars($smsRequest['client_id']) ?></bdi>
                            <?php endif; ?>
                        </td>
                        <td class="px-2 py-3"><?= htmlspecialchars($requestOutcomes[$smsRequest['outcome']] ?? $smsRequest['outcome']) ?></td>
                        <td class="px-2 py-3">
                            <?= $gatewayStatus ?>
                            <?php if ($smsRequest['sms_id'] !== null): ?>
                                <a class="block text-[var(--accent-vivid)]" href="?sms_log=<?= (int)$smsRequest['sms_id'] ?>#sms-ledger">
                                    <bdi><?= htmlspecialchars($smsRequest['kavenegar_message_id'] ?: '#' . $smsRequest['sms_id']) ?></bdi>
                                </a>
                            <?php endif; ?>
                        </td>
                        <td class="px-2 py-3 font-mono">
                            <a class="text-[var(--accent-vivid)]" href="?sms_request_trace=<?= urlencode($smsRequest['request_id']) ?>#sms-account-requests">
                                <bdi><?= htmlspecialchars($smsRequest['request_id']) ?></bdi>
                            </a>
                        </td>
                        <td class="px-2 py-3 font-mono"><bdi><?= htmlspecialchars($smsRequest['created_at']) ?></bdi></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($smsBefore !== false || $smsTrace !== '' || $olderSmsRequests): ?>
        <nav class="flex gap-4 text-xs text-[var(--accent-vivid)]" aria-label="صفحه‌بندی درخواست‌های پیامکی">
            <?php if ($smsBefore !== false || $smsTrace !== ''): ?>
                <a href="sms.php#sms-account-requests">آخرین درخواست‌ها</a>
            <?php endif; ?>
            <?php if ($olderSmsRequests): ?>
                <a href="?<?= htmlspecialchars(http_build_query(['sms_request_before' => end($accountSms)['id'], 'sms_request_trace' => $smsTrace])) ?>#sms-account-requests">درخواست‌های قدیمی‌تر</a>
            <?php endif; ?>
        </nav>
    <?php endif; ?>
</section>
