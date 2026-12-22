<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/_helpers.php';

$user = require_user(['student']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Метод не поддерживается.'], 405);
}

$data = read_json_body();
$attemptId = (int)($data['attempt_id'] ?? 0);
$eventType = trim((string)($data['event_type'] ?? ''));
if ($attemptId < 1 || !in_array($eventType, ['hidden', 'hidden_pending', 'hidden_exit', 'blur_exit', 'fullscreen_exit', 'page_exit', 'visible', 'blur', 'focus'], true)) {
    json_response(['ok' => false, 'error' => 'Некорректное событие безопасности.'], 422);
}

$pdo = app_db();
$attempt = attempt_for_student($pdo, $attemptId, (int)$user['id']);
if ($attempt['status'] !== 'in_progress') {
    json_response([
        'ok' => true,
        'terminated' => true,
        'status' => (string)$attempt['status'],
        'reason' => $attempt['termination_reason'] ?? null,
        'result' => stored_attempt_result($pdo,$attempt),
    ]);
}

$stmt = $pdo->prepare(
    'INSERT INTO attempt_security_events (attempt_id, event_type, details)
     VALUES (:attempt_id, :event_type, :details)'
);
$stmt->execute([
    'attempt_id' => $attemptId,
    'event_type' => $eventType,
    'details' => match ($eventType) {
        'hidden' => 'document.visibilityState=hidden',
        'hidden_pending' => 'document.visibilityState=hidden; awaiting grace period',
        'hidden_exit' => 'confirmed visibility exit',
        'blur_exit' => 'confirmed sustained focus loss',
        'fullscreen_exit' => 'left an active fullscreen document',
        'page_exit' => 'pagehide event',
        'visible' => 'document.visibilityState=visible',
        'blur' => 'window focus lost',
        'focus' => 'window focus restored',
        default => $eventType,
    },
]);

if (in_array($eventType, ['hidden', 'blur', 'hidden_exit','blur_exit','fullscreen_exit','page_exit'], true)) {
    if (($attempt['focus_policy'] ?? 'allow') === 'strict') {
        $pdo->prepare(
            'UPDATE attempts
             SET focus_violations = focus_violations + 1, last_seen_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = "in_progress"'
        )->execute(['id' => $attemptId]);
    } else {
        $pdo->prepare(
            'UPDATE attempts
             SET last_seen_at = CURRENT_TIMESTAMP
             WHERE id = :id AND status = "in_progress"'
        )->execute(['id' => $attemptId]);
    }

    audit_event(
        in_array($eventType,['blur','blur_exit'],true) ? 'attempt_window_blurred' : 'attempt_page_hidden',
        'attempt',
        $attemptId,
        [
            'focus_policy' => (string)($attempt['focus_policy'] ?? 'allow'),
            'event_type' => $eventType,
        ],
        null,
        (int)$user['id']
    );
}

// Finalization is handled by close.php with a snapshot of the visible form.
// This endpoint only records visibility/security events, so it cannot race
// ahead and finish the attempt before the latest selected answer is saved.
json_response(['ok' => true, 'terminated' => false]);
