<?php
/**
 * Venux Core - Printable & PDF Document Exporter
 * موتور تولید خروجی قابل چاپ و کتابچه PDF استاندارد برای انسان و مدل‌های هوش مصنوعی (AI Agents)
 */

define('VENUX_CORE', true);
require_once __DIR__ . '/../includes/auth.php';
requireAdminAuth('../login.php');

$docType = trim($_GET['doc'] ?? 'api'); // 'api' or 'code'

if ($docType === 'code') {
    $docFile = dirname(__DIR__) . '/docs/VENUX_CORE_CODE_ARCHITECTURE.md';
    $title = 'کتابچه معماری و تشریح کدهای هسته ونوکس | Venux Core Code Architecture';
    $docSubtitle = 'مرجع جامع فنی، ساختار پایگاه داده و تشریح سورس‌کدها برای برنامه‌نویسان و هوش مصنوعی';
    $badgeText = 'Venux Core Architecture Reference v2.0';
    $filename = 'venux_core_code_architecture';
} else {
    $docFile = dirname(__DIR__) . '/docs/VENUX_CORE_API_SPECIFICATION.md';
    $title = 'کتابچه جامع مستندات فنی و APIهای هسته ونوکس | Venux Core API Specification';
    $docSubtitle = 'راهنمای کامل وب‌سرویس‌های RESTful، اندپوینت‌ها و شیوه‌نامه یکپارچه‌سازی انسان و هوش مصنوعی';
    $badgeText = 'Venux Core REST API Specification v2.0';
    $filename = 'venux_core_api_specification';
}

$rawMarkdown = file_exists($docFile) ? file_get_contents($docFile) : 'مستندات یافت نشد.';

// دانلود مستقیم نسخه مارک‌داون
if (isset($_GET['download']) && $_GET['download'] === 'md') {
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '.md"');
    echo $rawMarkdown;
    exit;
}

// پارسر مارک‌داون به HTML در سمت سرور
function renderMarkdownToHtml(string $md): string {
    $codeBlocks = [];
    $md = preg_replace_callback('/```([a-zA-Z0-9_-]*)\n([\s\S]*?)```/', function($matches) use (&$codeBlocks) {
        $id = '___CODE_BLOCK_' . count($codeBlocks) . '___';
        $lang = htmlspecialchars($matches[1] ?: 'text');
        $code = htmlspecialchars($matches[2]);
        $codeBlocks[] = '<pre class="code-block"><div class="code-header">' . $lang . '</div><code>' . $code . '</code></pre>';
        return $id;
    }, $md);

    // اینلاین کد
    $md = preg_replace_callback('/`([^`]+)`/', function($matches) {
        return '<code>' . htmlspecialchars($matches[1]) . '</code>';
    }, $md);

    // تیترها
    $md = preg_replace('/^#### (.*$)/m', '<h4>$1</h4>', $md);
    $md = preg_replace('/^### (.*$)/m', '<h3>$1</h3>', $md);
    $md = preg_replace('/^## (.*$)/m', '<h2>$1</h2>', $md);
    $md = preg_replace('/^# (.*$)/m', '<h1>$1</h1>', $md);

    // خط افقی
    $md = preg_replace('/^\s*[-*_]{3,}\s*$/m', '<hr>', $md);

    // ضخیم و مورب
    $md = preg_replace('/\*\*(.*?)\*\*/', '<b>$1</b>', $md);
    $md = preg_replace('/\*(.*?)\*/', '<i>$1</i>', $md);

    // نقل قول
    $md = preg_replace('/^> (.*$)/m', '<blockquote>$1</blockquote>', $md);

    // جدول ساده
    $md = preg_replace_callback('/(\|.+?\|\n\|[-:\s|]+?\|\n(?:\|.+?\|\n?)+)/', function($matches) {
        $lines = explode("\n", trim($matches[0]));
        if (count($lines) < 2) return $matches[0];
        
        $html = '<div class="table-container"><table><thead><tr>';
        $headers = array_filter(array_map('trim', explode('|', $lines[0])));
        foreach ($headers as $h) {
            $html .= '<th>' . htmlspecialchars($h) . '</th>';
        }
        $html .= '</tr></thead><tbody>';

        for ($i = 2; $i < count($lines); $i++) {
            if (empty(trim($lines[$i]))) continue;
            $html .= '<tr>';
            $cells = array_filter(array_map('trim', explode('|', $lines[$i])));
            foreach ($cells as $c) {
                $html .= '<td>' . htmlspecialchars($c) . '</td>';
            }
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>';
        return $html;
    }, $md);

    // لیست‌ها
    $md = preg_replace('/^\s*[-*]\s+(.*$)/m', '<li>$1</li>', $md);

    // پاراگراف‌ها
    $paragraphs = explode("\n\n", $md);
    $finalHtml = '';
    foreach ($paragraphs as $para) {
        $para = trim($para);
        if (empty($para)) continue;
        if (strpos($para, '<h') === 0 || strpos($para, '<pre') === 0 || strpos($para, '<hr') === 0 || strpos($para, '<blockquote') === 0 || strpos($para, '<div class="table') === 0) {
            $finalHtml .= $para . "\n";
        } elseif (strpos($para, '<li>') !== false) {
            $finalHtml .= "<ul>\n" . $para . "\n</ul>\n";
        } else {
            $finalHtml .= "<p>" . nl2br($para) . "</p>\n";
        }
    }

    // بازگردانی کدبلاک‌ها
    foreach ($codeBlocks as $idx => $block) {
        $finalHtml = str_replace('___CODE_BLOCK_' . $idx . '___', $block, $finalHtml);
    }

    return $finalHtml;
}

$renderedHtml = renderMarkdownToHtml($rawMarkdown);
?>
<!DOCTYPE html>
<html lang="fa" dir="rtl">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?= htmlspecialchars($title); ?></title>
    <style>
        :root {
            --primary: #0284c7;
            --text-main: #1e293b;
            --text-heading: #0f172a;
            --text-dim: #64748b;
            --border: #e2e8f0;
            --bg-code: #0f172a;
            --bg-card: #f8fafc;
        }

        * { box-sizing: border-box; }
        body {
            font-family: 'IRANSans', Tahoma, 'Segoe UI', sans-serif;
            margin: 0;
            padding: 0;
            background: #f1f5f9;
            color: var(--text-main);
            line-height: 1.8;
            font-size: 13.5px;
        }

        /* نوار ابزار بالای صفحه ویژه چاپ و خروجی */
        .toolbar {
            position: sticky;
            top: 0;
            background: #0f172a;
            color: #fff;
            padding: 12px 24px;
            display: flex;
            flex-wrap: wrap;
            gap: 12px;
            justify-content: space-between;
            align-items: center;
            z-index: 1000;
            box-shadow: 0 4px 12px rgba(0,0,0,0.15);
        }
        .toolbar-title {
            display: flex;
            align-items: center;
            gap: 10px;
            font-size: 14px;
            font-weight: 700;
        }
        .toolbar-actions {
            display: flex;
            flex-wrap: wrap;
            gap: 10px;
        }
        .btn {
            background: #1e293b;
            color: #fff;
            border: 1px solid rgba(255,255,255,0.2);
            padding: 7px 16px;
            border-radius: 8px;
            font-size: 12px;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            gap: 6px;
            font-family: inherit;
        }
        .btn-primary {
            background: #0284c7;
            border-color: #0284c7;
            font-weight: 700;
        }
        .btn:hover { opacity: 0.9; }

        /* بدنه کتابچه مستندات */
        .document-wrapper {
            max-width: 900px;
            margin: 30px auto;
            background: #fff;
            padding: 50px 60px;
            border-radius: 12px;
            box-shadow: 0 10px 30px rgba(0,0,0,0.06);
            border: 1px solid var(--border);
            overflow-wrap: anywhere;
        }

        /* صفحه جلد مدرن */
        .cover-page {
            border-bottom: 2px solid var(--border);
            padding-bottom: 30px;
            margin-bottom: 36px;
        }
        .cover-badge {
            display: inline-block;
            background: rgba(2, 132, 199, 0.1);
            color: var(--primary);
            font-size: 11px;
            font-weight: 800;
            padding: 4px 12px;
            border-radius: 20px;
            margin-bottom: 14px;
        }
        .cover-title {
            font-size: 24px;
            font-weight: 900;
            color: var(--text-heading);
            margin: 0 0 10px;
            line-height: 1.4;
        }
        .cover-subtitle {
            font-size: 14px;
            color: var(--text-dim);
            margin: 0 0 20px;
            line-height: 1.6;
        }
        .cover-meta {
            display: flex;
            gap: 20px;
            font-size: 11.5px;
            color: var(--text-dim);
            background: var(--bg-card);
            padding: 12px 18px;
            border-radius: 8px;
            border: 1px solid var(--border);
        }

        /* تایپوگرافی متن اصلی */
        h1 { font-size: 20px; font-weight: 800; color: var(--text-heading); margin: 30px 0 14px; border-bottom: 2px solid var(--border); padding-bottom: 8px; }
        h2 { font-size: 17px; font-weight: 800; color: var(--primary); margin: 26px 0 12px; border-bottom: 1px solid var(--border); padding-bottom: 6px; }
        h3 { font-size: 15px; font-weight: 700; color: var(--text-heading); margin: 20px 0 10px; }
        h4 { font-size: 13.5px; font-weight: 700; color: var(--text-heading); margin: 16px 0 8px; }
        p { margin-bottom: 14px; text-align: justify; }

        /* جداول */
        .table-container { overflow-x: auto; margin: 18px 0; }
        table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
        th, td { border: 1px solid var(--border); padding: 10px 14px; text-align: right; }
        th { background: var(--bg-card); font-weight: 700; color: var(--text-heading); }
        tr:nth-child(even) td { background: #fafafa; }

        /* کدها */
        code { font-family: Consolas, 'Courier New', monospace; font-size: 12px; color: #0369a1; background: #e0f2fe; padding: 2px 6px; border-radius: 4px; direction: ltr; display: inline-block; }
        .code-block {
            background: var(--bg-code);
            border-radius: 8px;
            margin: 18px 0;
            overflow: hidden;
            border: 1px solid #334155;
            direction: ltr;
            text-align: left;
        }
        .code-header {
            background: #1e293b;
            color: #94a3b8;
            font-size: 10.5px;
            padding: 6px 14px;
            text-transform: uppercase;
            font-weight: 700;
            font-family: monospace;
            border-bottom: 1px solid #334155;
        }
        .code-block code {
            display: block;
            background: none;
            color: #f8fafc;
            padding: 14px 18px;
            font-size: 12px;
            line-height: 1.6;
            overflow-x: auto;
        }

        blockquote {
            margin: 18px 0;
            padding: 14px 20px;
            background: rgba(2, 132, 199, 0.05);
            border-right: 4px solid var(--primary);
            border-radius: 0 8px 8px 0;
            color: #0369a1;
            font-size: 13px;
        }

        ul, ol { padding-right: 24px; margin-bottom: 16px; }
        li { margin-bottom: 6px; }

        @media screen and (max-width: 640px) {
            .toolbar { padding: 12px 16px; }
            .document-wrapper { margin: 16px 12px; padding: 24px 16px; }
            .cover-meta { flex-wrap: wrap; gap: 8px; }
            code { max-width: 100%; }
        }

        /* ========================================================= */
        /* استایل مخصوص چاپ و تبدیل به PDF (Print / PDF Styles) */
        /* ========================================================= */
        @media print {
            body { background: #fff !important; color: #000 !important; font-size: 11pt !important; }
            .toolbar { display: none !important; }
            .document-wrapper {
                max-width: 100% !important;
                margin: 0 !important;
                padding: 0 !important;
                box-shadow: none !important;
                border: none !important;
            }
            @page {
                size: A4 portrait;
                margin: 18mm 15mm 18mm 15mm;
            }
            .code-block {
                background: #f8fafc !important;
                border: 1px solid #cbd5e1 !important;
                page-break-inside: avoid;
            }
            .code-block code { color: #0f172a !important; }
            .code-header { background: #e2e8f0 !important; color: #475569 !important; border-bottom: 1px solid #cbd5e1 !important; }
            h1, h2, h3 { page-break-after: avoid; }
            table { page-break-inside: avoid; }
            blockquote { background: #f0fdf4 !important; border-right-color: #16a34a !important; color: #166534 !important; }
        }
    </style>
</head>
<body>

    <!-- نوار ابزار عملیاتی چاپ و دانلود -->
    <div class="toolbar">
        <div class="toolbar-title">
            <svg style="width: 18px; height: 18px; flex-shrink: 0;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            <span><?= htmlspecialchars($title); ?></span>
        </div>
        <div class="toolbar-actions">
            <button type="button" class="btn btn-primary" onclick="window.print()">
                <svg style="width: 14px; height: 14px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
                چاپ و دریافت PDF
            </button>
            <button type="button" class="btn" onclick="copyDocumentMarkdown()">
                <svg style="width: 14px; height: 14px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 5H6a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2v-1M8 5a2 2 0 002 2h2a2 2 0 002-2M8 5a2 2 0 012-2h2a2 2 0 012 2m0 0h2a2 2 0 012 2v3m2 4H10m0 0l3-3m-3 3l3 3"/></svg>
                کپی کل متن برای AI
            </button>
            <a href="export_pdf.php?doc=<?= urlencode($docType); ?>&download=md" class="btn">
                <svg style="width: 14px; height: 14px;" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
                دانلود سورس مارک‌داون
            </a>
            <a href="api_docs.php" class="btn">
                بازگشت به پنل
            </a>
        </div>
    </div>

    <!-- بدنه چاپ و محتوا -->
    <div class="document-wrapper">
        
        <!-- صفحه جلد سند رسمی -->
        <div class="cover-page">
            <div class="cover-badge"><?= htmlspecialchars($badgeText); ?></div>
            <h1 class="cover-title"><?= htmlspecialchars($title); ?></h1>
            <p class="cover-subtitle"><?= htmlspecialchars($docSubtitle); ?></p>

            <div class="cover-meta">
                <div>تاریخ تولید سند: <b><?= date('Y/m/d H:i'); ?></b></div>
                <div>دامنه رسمی هسته: <b>core.venuxserver.com</b></div>
                <div>توسعه و معمار: <b>Venux Core Engineering Team</b></div>
            </div>
        </div>

        <!-- محتوای رندرشده سند -->
        <div class="document-body">
            <?= $renderedHtml; ?>
        </div>

    </div>

    <script>
        const rawMarkdownText = <?= json_encode($rawMarkdown, JSON_UNESCAPED_UNICODE); ?>;

        function copyDocumentMarkdown() {
            navigator.clipboard.writeText(rawMarkdownText).then(() => {
                alert('کل متن مستندات کپی شد! می‌توانید این متن را مستقیماً به مدل‌های هوش مصنوعی (AI) یا ابزارهای کدنویسی بدهید.');
            });
        }

        // اگر پارامتر print=1 در آدرس باشد، پنجره پرینت به شکل خودکار باز شود
        const urlParams = new URLSearchParams(window.location.search);
        if (urlParams.get('print') === '1') {
            window.addEventListener('load', () => {
                setTimeout(() => { window.print(); }, 500);
            });
        }
    </script>
</body>
</html>
