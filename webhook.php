<?php
// ════════════════════════════════════════════════════════════════════════════
// TASJIL BOT — WEBHOOK ENTRY POINT
// ════════════════════════════════════════════════════════════════════════════
// هذا هو الملف الذي تضعه كعنوان الويبهوك عند فيسبوك وتيليجرام (بدّل bot1.php بهذا
// الملف). وظيفته الوحيدة: التحقق من فيسبوك (GET) + استقبال الحدث، وضعه في طابور
// SQLite، والرد فوراً. لا يقوم بأي اتصال ببروكسي أو API خارجي إطلاقاً، لذلك
// سيبقى سريعاً جداً (أقل من 50ms) حتى لو كان عندك آلاف الرسائل في نفس الوقت.
// المعالجة الفعلية (تفعيل العروض، البروكسيات...) تتم في worker.php بشكل منفصل.
// ════════════════════════════════════════════════════════════════════════════

require_once __DIR__ . '/core.php';

// ── Facebook Webhook Verification (GET) ──────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    if (isset($_GET['hub_mode'], $_GET['hub_verify_token'], $_GET['hub_challenge'])
        && $_GET['hub_mode'] === 'subscribe'
        && $_GET['hub_verify_token'] === VERIFY_TOKEN) {
        http_response_code(200);
        echo $_GET['hub_challenge'];
    } else {
        http_response_code(403);
        echo 'Forbidden';
    }
    exit;
}

// ── استقبال الأحداث (POST) ───────────────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $rawInput = file_get_contents('php://input');
    $data     = json_decode($rawInput, true);

    // رد فوري — قبل أي معالجة — لضمان عدم إعادة إرسال فيسبوك/تيليجرام للحدث
    http_response_code(200);
    header('Content-Type: text/plain');
    echo 'EVENT_RECEIVED';
    if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
    }
    // من هنا فصاعداً: الاتصال مع العميل (فيسبوك/تيليجرام) مغلق فعلياً،
    // لكن يجب ألا نقوم بأي عمل بطيء هنا — فقط كتابة سريعة في SQLite ثم exit،
    // لأن عامل PHP-FPM يبقى "مشغولاً" طالما السكربت يعمل حتى بعد إغلاق الاتصال.

    if (!$data) exit;

    // ── تحديثات تيليجرام ──────────────────────────────────────────────────────
    if (isset($data['update_id'])) {
        enqueueEvent('tg', null, $data);
        exit;
    }

    // ── تحديثات فيسبوك ────────────────────────────────────────────────────────
    if (($data['object'] ?? '') !== 'page') exit;

    foreach ($data['entry'] ?? [] as $entry) {
        foreach ($entry['messaging'] ?? [] as $event) {
            $psid = $event['sender']['id'] ?? null;
            if (!$psid) continue;

            $eid = buildEventId($psid, $event);
            // الفحص المبكر لمنع تكرار نفس الحدث في الطابور (فيسبوك أحياناً يرسل نفس
            // الحدث أكثر من مرة). المعالجة الفعلية للقفل على المستخدم تتم في العامل.
            if (!tryMarkEvent($eid)) { dbg("[DUP] $psid $eid"); continue; }

            enqueueEvent('fb', $psid, $event);
        }
    }
    exit;
}

http_response_code(200);
echo 'OK';
exit;
