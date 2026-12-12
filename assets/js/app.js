/**
 * Venux Universal Design System v2.6 - Core Interactive Scripts
 * پالت دوگانه: کرمی (cream) و دارک سرمه‌ای (navy)
 * قانون تک‌آیکون تغییر تم با آیکون‌های وکتور خطی مونوکروم SVG بدون ایموجی متنی
 * مدیریت بدون فلش رندر تم (Zero Flash of White) و دراور موبایل
 */

// آیکون‌های وکتور خطی مونوکروم تغییر تم (جایگزین ایموجی متنی)
const VENUX_SUN_SVG = '<svg class="w-4 h-4 text-amber-400 pointer-events-none transition-transform duration-300" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"></path></svg>';
const VENUX_MOON_SVG = '<svg class="w-4 h-4 text-slate-700 dark:text-slate-200 pointer-events-none transition-transform duration-300" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>';

// ۱. مدیریت وضعیت تم (Theme Management)
function getVenuxTheme() {
    let saved;
    try {
        saved = localStorage.getItem('venux_theme');
    } catch (e) {}
    saved ||= document.cookie.match(/(?:^|;\s*)venux_theme=([^;]+)/)?.[1];
    saved ||= document.documentElement.dataset.theme || 'cream';
    if (saved === 'light') saved = 'cream';
    if (saved === 'dark') saved = 'navy';
    return (saved === 'navy') ? 'navy' : 'cream';
}

function applyTheme(theme) {
    const isDark = (theme === 'navy' || theme === 'dark');
    const normalized = isDark ? 'navy' : 'cream';

    // تنظیم اتریبیوت‌ها و کلاس‌ها روی html و body
    document.documentElement.setAttribute('data-theme', normalized);
    document.documentElement.classList.toggle('dark', isDark);
    document.documentElement.classList.toggle('cream', !isDark);

    if (document.body) {
        document.body.setAttribute('data-theme', normalized);
        document.body.classList.toggle('dark', isDark);
        document.body.classList.toggle('cream', !isDark);
    }

    try {
        localStorage.setItem('venux_theme', normalized);
        // ست کردن کوکی سراسری جهت جلوگیری قطعی از پرش صفحه در ناوبری پی‌اچ‌پی
        document.cookie = "venux_theme=" + normalized + ";path=/;max-age=31536000;SameSite=Lax";
    } catch (e) {}

    updateThemeToggleUI(normalized);
}

function initTheme() {
    const theme = getVenuxTheme();
    applyTheme(theme);
}

// دبانس تغییر تم جهت جلوگیری از دابل کلیک یا تداخل
let isThemeToggling = false;
function toggleTheme() {
    if (isThemeToggling) return;
    isThemeToggling = true;
    setTimeout(() => { isThemeToggling = false; }, 250);

    const current = document.documentElement.getAttribute('data-theme') || getVenuxTheme();
    const next = (current === 'cream' || current === 'light') ? 'navy' : 'cream';
    applyTheme(next);
}

function updateThemeToggleUI(theme) {
    const isDark = (theme === 'navy' || theme === 'dark');
    
    // دکمه‌های آیکونی وکتور SVG کاملاً بدون متن و بدون ایموجی متنی
    document.querySelectorAll('.btn-theme-toggle').forEach(btn => {
        btn.innerHTML = isDark ? VENUX_SUN_SVG : VENUX_MOON_SVG;
        btn.setAttribute('title', isDark ? 'تغییر به تم کرمی لوکس' : 'تغییر به تم دارک سرمه‌ای');
        btn.setAttribute('aria-label', isDark ? 'تغییر به تم کرمی' : 'تغییر به تم دارک');
    });
}

// ۲. مدیریت منوی کشویی موبایل (Off-Canvas Drawer RTL)
let isDrawerToggling = false;

function openAdminDrawer() {
    const drawer = document.getElementById('sideDrawer') || document.querySelector('.admin-sidebar');
    const backdrop = document.getElementById('drawerBackdrop') || document.getElementById('sidebarBackdrop');
    if (!drawer) return;

    if (backdrop) {
        backdrop.classList.remove('hidden');
        // فورس ریفلو جهت اعمال انیمیشن نرم اپاسیتی
        void backdrop.offsetWidth;
        backdrop.classList.remove('opacity-0');
        backdrop.classList.add('opacity-100');
    }

    drawer.classList.remove('translate-x-full');
    drawer.classList.add('translate-x-0', 'active');
    drawer.inert = false;
    document.getElementById('btnSidebarToggle')?.setAttribute('aria-expanded', 'true');
    document.getElementById('sidebarCloseBtn')?.focus();
    document.body.style.overflow = 'hidden';
}

function closeAdminDrawer() {
    const drawer = document.getElementById('sideDrawer') || document.querySelector('.admin-sidebar');
    const backdrop = document.getElementById('drawerBackdrop') || document.getElementById('sidebarBackdrop');
    if (!drawer) return;

    drawer.classList.remove('translate-x-0', 'active');
    drawer.classList.add('translate-x-full');
    drawer.inert = true;
    const toggle = document.getElementById('btnSidebarToggle');
    toggle?.setAttribute('aria-expanded', 'false');
    toggle?.focus();

    if (backdrop) {
        backdrop.classList.remove('opacity-100');
        backdrop.classList.add('opacity-0');
        setTimeout(() => {
            if (drawer.classList.contains('translate-x-full')) {
                backdrop.classList.add('hidden');
            }
        }, 300);
    }
    document.body.style.overflow = '';
}

function toggleAdminDrawer() {
    if (isDrawerToggling) return;
    isDrawerToggling = true;
    setTimeout(() => { isDrawerToggling = false; }, 250);

    const drawer = document.getElementById('sideDrawer') || document.querySelector('.admin-sidebar');
    if (!drawer) return;

    const isOpen = drawer.classList.contains('translate-x-0') || drawer.classList.contains('active');
    if (isOpen) {
        closeAdminDrawer();
    } else {
        openAdminDrawer();
    }
}

function toggleUserDrawer() {
    toggleAdminDrawer();
}

// ۳. مدیریت مودال‌ها
function openModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal instanceof HTMLDialogElement && !modal.open) {
        modal.showModal();
    }
}

function closeModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal instanceof HTMLDialogElement && modal.open) {
        modal.close();
    }
}

// ۴. کپی در کلیپ‌بورد با فیدبک تیک سبز SVG
function copyToClipboard(text, element) {
    if (!navigator.clipboard) {
        const textarea = document.createElement('textarea');
        textarea.value = text;
        document.body.appendChild(textarea);
        textarea.select();
        try {
            document.execCommand('copy');
            showCopyFeedback(element);
        } catch (e) {}
        document.body.removeChild(textarea);
        return;
    }
    navigator.clipboard.writeText(text).then(() => {
        showCopyFeedback(element);
    }).catch(err => {
        console.error('Clipboard copy error:', err);
    });
}

function showCopyFeedback(element) {
    if (!element) return;
    const originalHtml = element.innerHTML;
    element.innerHTML = '<svg class="w-4 h-4 text-emerald-500 inline-block align-middle" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M5 13l4 4L19 7"></path></svg>';
    setTimeout(() => {
        element.innerHTML = originalHtml;
    }, 2000);
}

// ۵. شنونده‌های رویدادها به شیوه متمرکز Event Delegation
document.addEventListener('DOMContentLoaded', () => {
    initTheme();

    const desktop = window.matchMedia('(min-width: 1024px)');
    desktop.addEventListener('change', (event) => {
        if (event.matches && document.getElementById('sideDrawer')?.classList.contains('active')) {
            closeAdminDrawer();
        }
    });

    // بستن با Escape
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') {
            if (document.querySelector('dialog[open]')) return;
            const drawer = document.getElementById('sideDrawer') || document.querySelector('.admin-sidebar.active');
            if (drawer && (drawer.classList.contains('active') || drawer.classList.contains('translate-x-0'))) {
                closeAdminDrawer();
            }
            document.body.style.overflow = '';
        }
    });

    // مدیریت متمرکز کلیک‌ها با Event Delegation (جلوگیری از اتصال تکراری و تداخل)
    document.addEventListener('click', (e) => {
        // تغییر تم
        const themeBtn = e.target.closest('.btn-theme-toggle');
        if (themeBtn) {
            e.preventDefault();
            toggleTheme();
            return;
        }

        // دکمه باز کردن دراور موبایل
        const toggleBtn = e.target.closest('#btnSidebarToggle, [data-drawer-toggle]');
        if (toggleBtn) {
            e.preventDefault();
            toggleAdminDrawer();
            return;
        }

        // دکمه بستن دراور موبایل یا کلیک روی بک‌دراپ
        const closeBtn = e.target.closest('#sidebarCloseBtn, [data-drawer-close], #drawerBackdrop');
        if (closeBtn) {
            e.preventDefault();
            closeAdminDrawer();
            return;
        }

        // بستن مودال با کلیک روی پس‌زمینه تیره
        if (e.target.matches('dialog.modal-box')) {
            const rect = e.target.getBoundingClientRect();
            if (e.clientX < rect.left || e.clientX > rect.right || e.clientY < rect.top || e.clientY > rect.bottom) {
                e.target.close();
            }
        }

        const details = e.target.closest('.row-details-toggle');
        if (details) {
            const open = details.closest('tr').classList.toggle('show-row-details');
            details.setAttribute('aria-expanded', String(open));
            details.textContent = open ? 'بستن جزئیات' : 'نمایش جزئیات';
        }
    });

    // نمایش/مخفی‌سازی رمز عبور
    document.querySelectorAll('[data-toggle-password]').forEach(btn => {
        btn.addEventListener('click', () => {
            const targetId = btn.getAttribute('data-toggle-password');
            const input = document.getElementById(targetId);
            if (!input) return;
            const isPassword = input.type === 'password';
            input.type = isPassword ? 'text' : 'password';
            btn.setAttribute('aria-pressed', String(isPassword));
            btn.innerHTML = isPassword 
                ? '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M13.875 18.825A10.05 10.05 0 0112 19c-4.478 0-8.268-2.943-9.543-7a9.97 9.97 0 011.563-3.029m5.858.908a3 3 0 114.243 4.243M9.878 9.878l4.242 4.242M9.88 9.88l-3.29-3.29m7.532 7.532l3.29 3.29M3 3l18 18"></path></svg>'
                : '<svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"></path><path d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"></path></svg>';
        });
    });
});

// اجرای آنی برای جلوگیری از پرش تصویر
initTheme();
