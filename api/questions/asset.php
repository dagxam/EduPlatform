<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/attempts/_helpers.php';

$user = require_user(['admin', 'teacher', 'student']);
$assetId = (int)($_GET['id'] ?? 0);
if ($assetId < 1) {
    json_response(['ok' => false, 'error' => 'Изображение не указано.'], 422);
}

$pdo = app_db();
$stmt = $pdo->prepare(
    'SELECT qa.id, qa.stored_name, qa.mime_type, q.id AS question_id,
            a.id AS assignment_id, a.teacher_id, a.school_id, a.status, a.type
     FROM question_assets qa
     JOIN questions q ON q.id = qa.question_id
     JOIN assignments a ON a.id = q.assignment_id
     WHERE qa.id = :id
     LIMIT 1'
);
$stmt->execute(['id' => $assetId]);
$row = $stmt->fetch();

if (!$row) {
    json_response(['ok' => false, 'error' => 'Изображение не найдено.'], 404);
}

$allowed = false;
if (($user['role'] ?? '') === 'student') {
    // No pre-test access to predictable asset IDs; require the student's live
    // session and a question from the assigned variant, including personal work.
    $stmt = $pdo->prepare("SELECT id FROM attempts WHERE assignment_id=? AND student_id=? AND status='in_progress' ORDER BY id DESC LIMIT 1");
    $stmt->execute([(int)$row['assignment_id'],(int)$user['id']]);
    $attemptId=(int)$stmt->fetchColumn();
    if ($attemptId>0 && $row['status']==='published' && $row['type']!=='paper') {
        $attempt=attempt_for_student($pdo,$attemptId,(int)$user['id']);
        $allowed=$attempt['status']==='in_progress' && in_array((int)$row['question_id'],attempt_question_ids($pdo,$attemptId),true);
    }
} else {
    $schoolId = current_school_id();
    if ($schoolId !== null && (int)$row['school_id'] === $schoolId) {
        $allowed = can_manage_school($user, $schoolId) || (int)$row['teacher_id'] === (int)$user['id'];
    }
}

if (!$allowed) {
    json_response(['ok' => false, 'error' => 'Нет доступа к изображению.'], 403);
}

if(($row['type']??'')==='paper'&&in_array($user['role'],['admin','teacher'],true))subscription_require_paper($pdo,$user);
$storedName = basename((string)$row['stored_name']);
$path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'question-assets' . DIRECTORY_SEPARATOR . $storedName;
if (!is_file($path)) {
    json_response(['ok' => false, 'error' => 'Файл изображения отсутствует.'], 404);
}

$mime = (string)($row['mime_type'] ?: 'application/octet-stream');
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)filesize($path));
header('Content-Disposition: inline');
readfile($path);
exit;
