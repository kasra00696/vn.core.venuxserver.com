<?php if (!defined('VENUX_CORE')) exit; ?>
<nav class="space-y-1.5 text-xs font-semibold">
    <span class="text-[10px] text-[var(--text-muted)] font-bold block px-2 mb-1">هسته مرکزی ونوکس</span>

    <a href="index.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'index.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('dashboard'); ?>
        <span>داشبورد مرکزی</span>
    </a>

    <?php if (hasAdminPermission('users.view')): ?>
    <a href="users.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'users.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('users'); ?>
        <span>مدیریت کاربران</span>
    </a>
    <?php endif; ?>

    <?php if (hasAdminPermission('finance.view')): ?>
    <a href="finance.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'finance.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('finance'); ?>
        <span>میز مالی و کیف پول</span>
    </a>
    <a href="reconciliation.php" <?= $currentPage === 'reconciliation.php' ? 'aria-current="page"' : '' ?> class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'reconciliation.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('invoices'); ?>
        <span>تطبیق مالی</span>
    </a>
    <?php endif; ?>

    <?php if ((getCurrentAdmin()['role'] ?? '') === 'super_admin'): ?>
    <a href="sso.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'sso.php' ? 'bg-[var(--accent-vivid)] text-white font-bold' : 'hover:bg-[var(--bg-surface)]' ?>">
        <?= getVenuxNavSvg('admins'); ?>
        <span>مدیریت SSO</span>
    </a>
    <a href="system_keys.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'system_keys.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('admins'); ?>
        <span>کلیدهای سیستم · Admin API Key</span>
    </a>
    <?php endif; ?>
    <?php if (hasAdminPermission('admins.view')): ?>
    <a href="admins.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'admins.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('admins'); ?>
        <span>مدیران و سطوح دسترسی</span>
    </a>
    <?php endif; ?>

    <!-- ماژول‌های فعال اکوسیستم -->
    <span class="text-[10px] text-[var(--text-muted)] font-bold block px-2 pt-3 mb-1 border-t border-[var(--border-subtle)]">ماژول‌ها و درگاه‌ها</span>

    <?php if ($canManageSettings): ?>
    <a href="modules.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'modules.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('modules'); ?>
        <span>مدیریت ماژول‌ها</span>
    </a>
    <?php endif; ?>

    <?php if (hasAdminPermission('finance.view')): ?>
    <a href="invoices.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'invoices.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('invoices'); ?>
        <span>فاکتورها و پرداخت‌ها</span>
    </a>
    <?php endif; ?>
    <?php if ($showGatewaySettings): ?>
    <a href="settings.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'settings.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('settings'); ?>
        <span>تنظیمات درگاه زرین‌پال</span>
    </a>
    <?php endif; ?>

    <?php if ($showSms): ?>
    <a href="sms.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'sms.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('sms'); ?>
        <span>پیامک و لاگ‌ها (کاوه‌نگار)</span>
    </a>
    <?php endif; ?>

    <?php if ($canManageSettings && VenuxModuleManager::isModuleEnabled('password_reset')): ?>
    <a href="password_reset_settings.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'password_reset_settings.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('key'); ?>
        <span>تنظیمات بازیابی رمز عبور</span>
    </a>
    <?php endif; ?>

    <!-- پایش و کتابچه -->
    <span class="text-[10px] text-[var(--text-muted)] font-bold block px-2 pt-3 mb-1 border-t border-[var(--border-subtle)]">پیکربندی و سیستم</span>

    <?php if ($canManageSettings): ?>
    <a href="health.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'health.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('health'); ?>
        <span>سلامت سرور و پایگاه داده</span>
    </a>
    <?php endif; ?>

    <a href="account_security.php" <?= $currentPage === 'account_security.php' ? 'aria-current="page"' : '' ?> class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'account_security.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('key'); ?>
        <span>امنیت حساب مدیر</span>
    </a>

    <a href="api_docs.php" class="flex items-center gap-3 p-3 rounded-2xl <?= $currentPage === 'api_docs.php' ? 'bg-[var(--accent-vivid)] text-white font-bold shadow-sm' : 'hover:bg-[var(--bg-surface)] text-[var(--text-secondary)]'; ?>">
        <?= getVenuxNavSvg('docs'); ?>
        <span>مستندات و کتابچه API</span>
    </a>
</nav>
