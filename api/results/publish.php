<?php
declare(strict_types=1);

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__ . '/_helpers.php';

$user = require_user(['admin', 'teacher']);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    json_response(['ok' => false, 'error' => 'Метод не поддерживается.'], 405);
}

$data = read_json_body();
$attemptId = (int)($data['attempt_id'] ?? 0);
if ($attemptId < 1) {
    json_response(['ok' => false, 'error' => 'Не указан результат.'], 422);
}

$pdo = app_db();
$schoolId = require_active_school($user, false);
$attempt = result_attempt_for_staff($pdo, $user, $schoolId, $attemptId);

if ($attempt['manual_score'] === null || !result_has_unpublished_draft($attempt)) {
    json_response(['ok' => false, 'error' => 'Сначала сохраните изменения результата.'], 409);
}

$revision = (int)($attempt['result_revision'] ?? 0) + 1;
$score = (float)$attempt['manual_score'];
$maxScore = (float)($attempt['max_score'] ?? 0);
$percent = (float)($attempt['manual_percent'] ?? 0);
$grade = in_array((string)($attempt['manual_grade'] ?? ''), ['2', '3', '4', '5'], true)
    ? (string)$attempt['manual_grade']
    : grade_from_percent_for_school($pdo, $schoolId, $percent);
$comment = trim((string)($attempt['manual_comment'] ?? ''));

// Current clients confirm the draft they just saved. Older clients only send
// the attempt ID. Both paths still publish exclusively from the database.
$conflict = ['ok' => false, 'error' => 'Результат уже изменён. Обновите список и проверьте оценку.'];
if (isset($data['draft'])) {
    $draft = $data['draft'];
    if (!is_array($draft) || (int)($data['revision'] ?? -1) !== $revision - 1
        || (float)($draft['score'] ?? -1) !== $score
        || ($draft['grade'] ?? null) !== $grade
        || ($draft['comment'] ?? null) !== $comment) {
        json_response($conflict, 409);
    }
}

$pdo->beginTransaction();
try {
    // Never overwrite a newer draft or create two revisions for one confirmation.
    if (!db_is_mysql($pdo)) {
        // Take SQLite's writer lock before reading, as in attempt_write_transaction.
        $pdo->prepare('UPDATE attempts SET result_revision = result_revision WHERE id = ?')->execute([$attemptId]);
    }
    $lock = $pdo->prepare(
        'SELECT result_revision, manual_score, manual_percent, manual_grade, manual_comment,
                manual_updated_by, manual_updated_at, max_score
         FROM attempts WHERE id = ?' . (db_is_mysql($pdo) ? ' FOR UPDATE' : '')
    );
    $lock->execute([$attemptId]);
    $fresh = $lock->fetch();
    if (!$fresh || array_diff_assoc($fresh, $attempt)) {
        $pdo->rollBack();
        json_response($conflict, 409);
    }
    $stmt = $pdo->prepare(
        'UPDATE attempts
         SET published_score = :score,
             published_percent = :percent,
             published_grade = :grade,
             manual_grade = :manual_grade,
             published_comment = :comment,
             result_published_at = CURRENT_TIMESTAMP,
             result_published_by = :user_id,
             result_revision = :revision,
             status = "submitted"
         WHERE id = :attempt_id'
    );
    $stmt->execute([
        'score' => $score,
        'percent' => $percent,
        'grade' => $grade,
        'manual_grade' => $grade,
        'comment' => $comment !== '' ? $comment : null,
        'user_id' => (int)$user['id'],
        'revision' => $revision,
        'attempt_id' => $attemptId,
    ]);

    $stmt = $pdo->prepare(
        'INSERT INTO attempt_result_revisions
            (attempt_id, revision, score, max_score, percent, grade, comment, published_by)
         VALUES
            (:attempt_id, :revision, :score, :max_score, :percent, :grade, :comment, :published_by)'
    );
    $stmt->execute([
        'attempt_id' => $attemptId,
        'revision' => $revision,
        'score' => $score,
        'max_score' => $maxScore,
        'percent' => $percent,
        'grade' => $grade,
        'comment' => $comment !== '' ? $comment : null,
        'published_by' => (int)$user['id'],
    ]);

    $pdo->commit();
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    throw $e;
}

audit_event('attempt_result_published', 'attempt', $attemptId, [
    'student_id' => (int)$attempt['student_id'],
    'assignment_id' => (int)$attempt['assignment_id'],
    'revision' => $revision,
    'score' => $score,
    'max_score' => $maxScore,
    'percent' => $percent,
    'grade' => $grade,
], $schoolId, (int)$user['id']);

json_response([
    'ok' => true,
    'published' => [
        'revision' => $revision,
        'score' => $score,
        'max_score' => $maxScore,
        'percent' => $percent,
        'grade' => $grade,
        'comment' => $comment,
    ],
    'message' => 'Обновлённая оценка опубликована ученику.',
]);
