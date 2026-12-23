<?php
if (!defined('VENUX_CORE')) exit;

$canAccessSystem = ($currentAdmin['role'] ?? '') === 'super_admin';
$canAccessFinance = hasAdminPermission('finance.view');
$navGroups = [
    '' => [
        ['index.php', 'dashboard', 'داشبورد', true],
        ['users.php', 'users', 'کاربران', hasAdminPermission('users.view'), ['user_detail.php']],
        ['finance.php', 'finance', 'کیف پول و تراکنش‌ها', $canAccessFinance],
        ['invoices.php', 'invoices', 'فاکتورها', $canAccessFinance, ['invoice_detail.php']],
    ],
    'عملیات و سرویس‌ها' => [
        ['reconciliation.php', 'invoices', 'تطبیق مالی', $canAccessFinance],
        ['sms.php', 'sms', 'پیامک‌ها', $showSms],
        ['sso.php', 'admins', 'مدیریت SSO', $canAccessSystem],
    ],
    'تنظیمات و راهنما' => [
        ['admins.php', 'admins', 'مدیران و دسترسی‌ها', hasAdminPermission('admins.view')],
        ['modules.php', 'modules', 'ماژول‌ها', $canManageSettings],
        ['settings.php', 'settings', 'درگاه زرین‌پال', $showGatewaySettings],
        ['password_reset_settings.php', 'key', 'بازیابی رمز عبور', $canManageSettings && VenuxModuleManager::isModuleEnabled('password_reset')],
        ['system_keys.php', 'key', 'کلیدهای سیستم', $canAccessSystem],
        ['health.php', 'health', 'سلامت سیستم', $canManageSettings],
        ['account_security.php', 'key', 'امنیت حساب مدیر', true],
        ['api_docs.php', 'docs', 'مستندات API', true],
    ],
];
?>
<nav aria-label="منوی پنل مدیریت" class="space-y-2 text-sm font-semibold">
    <?php foreach ($navGroups as $groupLabel => $groupLinks): ?>
        <?php
        $visibleLinks = array_filter($groupLinks, static fn(array $link): bool => $link[3]);
        if (!$visibleLinks) continue;

        $groupIsCurrent = false;
        foreach ($visibleLinks as $link) {
            if ($currentPage === $link[0] || in_array($currentPage, $link[4] ?? [], true)) {
                $groupIsCurrent = true;
                break;
            }
        }
        ?>
        <?php if ($groupLabel !== ''): ?>
            <details class="vn-nav-group border-t border-[var(--border-subtle)] pt-2" <?= ($persistentNav || $groupIsCurrent) ? 'open' : '' ?>>
                <summary class="cursor-pointer rounded-xl px-3 py-3 hover:bg-[var(--bg-surface)]"><?= $groupLabel ?></summary>
        <?php endif; ?>
        <ul class="space-y-1">
            <?php foreach ($visibleLinks as $link): ?>
                <?php
                [$url, $icon, $label] = $link;
                $isCurrent = $currentPage === $url;
                $inCurrentSection = $isCurrent || in_array($currentPage, $link[4] ?? [], true);
                ?>
                <li>
                    <a href="<?= $url ?>" <?= $isCurrent ? 'aria-current="page"' : ($inCurrentSection ? 'aria-current="location"' : '') ?>
                       <?= $persistentNav ? 'title="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '"' : '' ?>
                       class="vn-nav-link flex items-center gap-3 rounded-xl px-3 py-3 <?= $inCurrentSection ? 'bg-[var(--bg-surface)] font-extrabold text-[var(--vn-action)]' : 'text-[var(--text-secondary)] hover:bg-[var(--bg-surface)]' ?>">
                        <span class="shrink-0" aria-hidden="true"><?= getVenuxNavSvg($icon) ?></span>
                        <span class="vn-nav-label"><?= $label ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($groupLabel !== ''): ?>
            </details>
        <?php endif; ?>
    <?php endforeach; ?>
</nav>
