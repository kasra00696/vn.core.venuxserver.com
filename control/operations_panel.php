<?php
if (!defined('VENUX_CORE') || !hasAdminPermission('settings.manage')) exit;
require_once __DIR__.'/../includes/reports.php';
require_once __DIR__.'/../includes/integrations.php';
try {
$activity=$pdo->query('SELECT client_id,seen_at FROM core_client_activity')->fetchAll(PDO::FETCH_KEY_PAIR);
$runs=$pdo->query('SELECT *,TIMESTAMPDIFF(MINUTE,started_at,NOW()) age FROM core_operation_runs ORDER BY id DESC LIMIT 10')->fetchAll();
$latest=$runs[0] ?? null;
$release=coreReleaseId();
$warning=!$latest || $latest['age']>=15 || $latest['release_id']!==$release || $latest['outcome']!=='ok';
if ($warning && $healthScore!==null) $healthScore=min(89,$healthScore);
$summary=hasAdminPermission('finance.view') ? coreQueueSummary($pdo) : null;
} catch (Throwable $e) {
    $healthScore=null;
    echo '<p role="alert">گزارش عملیات در دسترس نیست. شناسه ' . coreIncident($pdo,'health.operations',$e) . '</p>';
    return;
}
?>
<section class="vn-panel">
    <div class="vn-row"><h2>پردازش پس‌زمینه</h2><strong class="<?= $warning?'vn-warning':'' ?>"><?= $warning?'بررسی اجرا و نسخه لازم است':'آخرین اجرا موفق بود' ?></strong></div>
    <div class="vn-grid">
        <span>نسخهٔ وب <bdi><?= htmlspecialchars(substr($release,0,12)) ?></bdi></span>
        <span>نسخهٔ پردازش <bdi><?= htmlspecialchars(substr($latest['release_id'] ?? '—',0,12)) ?></bdi></span>
        <span>آخرین شروع <bdi><?= htmlspecialchars($latest['started_at'] ?? 'بدون سابقه') ?></bdi></span>
        <?php if ($summary): ?><a href="reconciliation.php">در صف <?= (int)$summary['pending'] ?> · دستی <?= (int)$summary['manual'] ?></a><?php endif; ?>
    </div>
    <details><summary>۱۰ اجرای اخیر و خطاها</summary>
        <?php foreach ($runs as $run): ?>
            <div class="vn-row"><bdi>#<?= (int)$run['id'] ?> · <?= htmlspecialchars($run['started_at']) ?></bdi>
                <span><?= htmlspecialchars($run['outcome']) ?></span>
                <span>بررسی <?= (int)$run['attempts'] ?> · تسویه <?= (int)$run['settled'] ?></span>
                <span>خطای پرداخت <?= (int)$run['errors'] ?> · پیامک <?= (int)$run['sms_errors'] ?></span>
                <bdi><?= (int)$run['duration_ms'] ?> ms</bdi></div>
        <?php endforeach; ?>
    </details>
    <details><summary>آخرین خطاهای ثبت‌شده</summary>
        <?php foreach ($pdo->query('SELECT request_id,component,error_kind,created_at FROM core_incidents ORDER BY id DESC LIMIT 20') as $incident): ?>
            <div class="vn-row"><?php foreach ($incident as $value): ?><bdi><?= htmlspecialchars($value) ?></bdi><?php endforeach; ?></div>
        <?php endforeach; ?>
    </details>
    <details><summary>پیکربندی سرویس‌های متصل</summary>
        <?php foreach (integrationClients() as $clientId=>$client): ?>
            <div class="vn-row"><bdi><?= htmlspecialchars($clientId) ?></bdi>
                <span>آخرین تبادل کد یا صدور فاکتور <bdi><?= htmlspecialchars($activity[$clientId] ?? 'ثبت نشده') ?></bdi></span>
                <span><?= !empty($client['sso_pkce'])?'PKCE فعال':'بدون PKCE' ?></span>
                <bdi><?= htmlspecialchars(implode(' · ',$client['permissions'] ?? [])) ?></bdi></div>
        <?php endforeach; ?>
    </details>
</section>
