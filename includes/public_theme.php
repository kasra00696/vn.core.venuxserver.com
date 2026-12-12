<?php

$savedThemeCookie = in_array($_COOKIE['venux_theme'] ?? 'navy', ['cream', 'light'], true) ? 'cream' : 'navy';
$isDarkTheme = ($savedThemeCookie === 'navy');
$themeClass = $isDarkTheme ? 'dark' : 'cream';

if (!function_exists('getVenuxThemeToggleSvg')) {
    function getVenuxThemeToggleSvg($isDark) {
        if ($isDark) {
            return '<svg class="w-4 h-4 text-amber-400 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><circle cx="12" cy="12" r="4"></circle><path d="M12 2v2M12 20v2M4.93 4.93l1.41 1.41M17.66 17.66l1.41 1.41M2 12h2M20 12h2M6.34 17.66l-1.41 1.41M19.07 4.93l-1.41 1.41"></path></svg>';
        }
        return '<svg class="w-4 h-4 text-slate-700 dark:text-slate-300 pointer-events-none" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24"><path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path></svg>';
    }
}
