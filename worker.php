#!/usr/bin/env php
<?php
// ════════════════════════════════════════════════════════════════════════════
// TASJIL BOT — BACKGROUND WORKER
// ════════════════════════════════════════════════════════════════════════════
// عملية CLI تعمل بشكل دائم، تقرأ الأحداث من طابور SQLite (الذي يملؤه webhook.php)
// وتعالجها فعلياً (تفعيل عروض، بروكسيات، تيليجرام...). لا علاقة لها بـ PHP-FPM
// ولا بـ nginx إطلاقاً، لذلك مهما استغرقت معالجة رسالة من الوقت، لن يتأثر أي
// مستخدم آخر ولن يظهر 502 أبداً.
//
// شغّلها عبر systemd (راجع ملف tasjil-worker.service المرفق). يمكن تشغيل عدة
// نسخ متوازية من هذا السكربت (مثلاً 5-10) لزيادة سرعة المعالجة تحت الضغط.
// ════════════════════════════════════════════════════════════════════════════

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/core.php';

$BATCH_SIZE   = 10;   // كم حدث يحجز الواحد في كل دورة
$IDLE_SLEEP   = 500000; // 0.5 ثانية عند عدم وجود عمل (microseconds)
$running      = true;

// إيقاف نظيف عند systemctl stop / restart
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGTERM, function () use (&$running) { $running = false; });
    pcntl_signal(SIGINT,  function () use (&$running) { $running = false; });
}

function workerLog(string $msg): void
{
    file_put_contents(WORKER_LOG, date('Y-m-d H:i:s') . " [pid=" . getmypid() . "] $msg\n", FILE_APPEND);
}

workerLog("=== Worker started ===");

while ($running) {
    $items = claimQueueBatch($GLOBALS['BATCH_SIZE'] ?? 10);

    if (!$items) {
        usleep($IDLE_SLEEP);
        continue;
    }

    foreach ($items as $item) {
        $id      = (int)$item['id'];
        $kind    = $item['kind'];
        $psid    = $item['psid'];
        $payload = json_decode($item['payload'], true) ?: [];

        try {
            if ($kind === 'tg') {
                handleTelegramUpdate($payload);
                deleteQueueItem($id);
                continue;
            }

            // kind === 'fb'
            if (!$psid) { deleteQueueItem($id); continue; }

            // قفل لكل مستخدم — يمنع معالجة رسالتين لنفس الشخص في نفس اللحظة
            // من عاملين مختلفين (لو شغّلت عدة نسخ worker.php بالتوازي)
            if (!tryLockUser($psid)) {
                // المستخدم مشغول حالياً برسالة سابقة — أعد الحدث للطابور ليُعاد تجربته
                requeueItem($id);
                continue;
            }

            try {
                processEvent($psid, $payload);
                deleteQueueItem($id);
            } finally {
                unlockUser($psid);
            }
        } catch (Throwable $e) {
            workerLog("[ERR] id={$id} kind={$kind} psid={$psid} " . $e->getMessage());
            // لا نحذف الحدث الفاشل نهائياً بل نتركه — يمكن مراجعته لاحقاً.
            // إن كنت تفضل عدم إعادة محاولة الأحداث الفاشلة تلقائياً، فعّل السطر التالي:
            // deleteQueueItem($id);
        }
    }
}

workerLog("=== Worker stopped (signal received) ===");
