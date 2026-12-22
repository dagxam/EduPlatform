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
$finishReason = trim((string)($data['finish_reason'] ?? 'student_submit'));
if (!in_array($finishReason, ['student_submit', 'window_closed'], true)) {
    $finishReason = 'student_submit';
}
$pdo = app_db();
$attempt = attempt_for_student($pdo, $attemptId, (int)$user['id']);

if ($attempt['status'] !== 'in_progress') {
    json_response([
        'ok' => true,
        'already_submitted' => true,
        'result' => stored_attempt_result($pdo,$attempt),
    ]);
}

$expiredResult = finalize_expired_attempt($pdo, $attempt);
if ($expiredResult !== null) {
    audit_event('attempt_auto_submitted', 'attempt', $attemptId, ['reason' => 'time_limit'], null, (int)$user['id']);
    json_response(['ok' => true, 'result' => $expiredResult, 'reason' => 'time_limit']);
}

// Persist one final snapshot of every answer from the visible form.
// This prevents a fast submit from racing with individual autosave requests.
$answersSnapshot = is_array($data['answers'] ?? null) ? $data['answers'] : [];
$completion = finalize_student_snapshot($pdo,$attempt,$answersSnapshot,$finishReason);
$savedSnapshotAnswers = $completion['saved'];
$result = $completion['result'];
audit_event('attempt_submitted', 'attempt', $attemptId, [
    'reason' => $finishReason,
    'submitted_answers' => $savedSnapshotAnswers,
], null, (int)$user['id']);

json_response(['ok' => true, 'result' => $result, 'reason' => $finishReason]);
