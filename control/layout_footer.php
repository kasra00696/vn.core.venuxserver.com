        </main>

        <!-- فوتر مدرن با استایل شیشه‌ای -->
        <footer class="mt-auto border-t border-[var(--border-subtle)] bg-[var(--bg-card)] apple-glass py-4 px-6 sm:px-8 text-center text-xs text-[var(--text-muted)] flex flex-col sm:flex-row items-center justify-between gap-2">
            <div>
                &copy; <?= date('Y'); ?> <b class="text-[var(--text-primary)]">Venux Core · <?= htmlspecialchars(substr(coreReleaseId(),0,8)) ?></b> &bull; طراحی‌شده بر اساس مشخصات فنی سند جامع سیستم طراحی ونوکس
            </div>
            <div class="flex items-center gap-3 text-[11px] font-mono">
                <?php if ($canManageSettings): ?>
                <a href="health.php" class="flex items-center gap-1 text-emerald-600 hover:underline" title="مشاهده سلامت هسته">
                    <span class="w-1.5 h-1.5 rounded-full bg-emerald-500 animate-pulse"></span>
                    <span>گزارش سلامت</span>
                </a>
                <span>&bull;</span>
                <?php endif; ?>
                <?php
                    $renderTime = isset($_SERVER['REQUEST_TIME_FLOAT']) ? round((microtime(true) - $_SERVER['REQUEST_TIME_FLOAT']) * 1000, 1) : 0;
                ?>
                <span title="زمان رندر پردازشگر هسته">Render: <?= $renderTime > 0 ? $renderTime : '—'; ?>ms</span>
            </div>
        </footer>

    </div>

<script src="../assets/js/app.js"></script>
</body>
</html>
