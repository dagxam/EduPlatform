<?php
declare(strict_types=1);
require dirname(__DIR__) . '/bootstrap.php';
require dirname(__DIR__) . '/attempts/_helpers.php';

$user = require_user(['student']);
$pdo = app_db();
finalize_stale_attempts($pdo, null, (int)$user['id']);

$stmt = $pdo->prepare(
    'SELECT a.id, a.title, a.description, a.type, a.status, a.max_attempts,
            COALESCE(ast.time_limit_minutes, ac.time_limit_minutes, a.time_limit_minutes) AS time_limit_minutes,
            a.focus_policy, a.starts_at, a.due_at,
            a.variant_count, a.shuffle_questions, a.shuffle_options, a.shuffle_structured,
            s.name AS subject_name,
            COALESCE(c.display_name, c.name) AS class_name,
            COUNT(DISTINCT q.id) AS questions_count,
            MAX(CASE WHEN at.status = "in_progress" THEN at.id END) AS active_attempt_id,
            MAX(CASE WHEN at.status = "in_progress" THEN at.variant_label END) AS active_variant_label,
            COUNT(DISTINCT CASE WHEN at.status <> "in_progress" THEN at.id END) AS completed_attempts,
            (SELECT lat.id FROM attempts lat WHERE lat.assignment_id=a.id AND lat.student_id=:student_latest_attempt AND lat.status<>"in_progress"
             ORDER BY COALESCE(lat.submitted_at,lat.started_at) DESC,lat.id DESC LIMIT 1) AS latest_attempt_id,
            CASE WHEN ast.student_id IS NOT NULL THEN 1 ELSE 0 END AS assigned_personally
     FROM assignments a
     LEFT JOIN subjects s ON s.id = a.subject_id
     LEFT JOIN class_students cs ON cs.student_id = :student_id_class
     LEFT JOIN classes c ON c.id = cs.class_id
     LEFT JOIN assignment_classes ac
       ON ac.assignment_id = a.id
      AND ac.class_id = cs.class_id
     LEFT JOIN assignment_students ast
       ON ast.assignment_id = a.id
      AND ast.student_id = :student_id_personal
     LEFT JOIN questions q ON q.assignment_id = a.id
     LEFT JOIN attempts at ON at.assignment_id = a.id AND at.student_id = :student_id_attempt
     WHERE a.status = "published" AND a.type <> "paper"
       AND (a.starts_at IS NULL OR a.starts_at <= CURRENT_TIMESTAMP)
       AND (ac.assignment_id IS NOT NULL OR ast.assignment_id IS NOT NULL)
     GROUP BY a.id
     ORDER BY
       CASE WHEN a.due_at IS NULL THEN 1 ELSE 0 END,
       a.due_at,
       a.id DESC'
);
$stmt->execute([
    'student_id_class' => (int)$user['id'],
    'student_id_personal' => (int)$user['id'],
    'student_id_attempt' => (int)$user['id'],
    'student_latest_attempt' => (int)$user['id'],
]);
$assignments = $stmt->fetchAll();

// Fetch only the latest finished results for this student, in bounded batches.
$latestResults = [];
$latestIds = array_filter(array_column($assignments, 'latest_attempt_id'));
foreach (array_chunk($latestIds, 500) as $ids) {
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $latest = $pdo->prepare(
        "SELECT at.id, a.school_id, at.score, at.max_score, at.percent, at.grade,
                at.published_score, at.published_percent, at.published_grade
         FROM attempts at JOIN assignments a ON a.id = at.assignment_id
         WHERE at.student_id = ? AND at.status <> 'in_progress' AND at.id IN ($marks)"
    );
    $latest->execute(array_merge([(int)$user['id']], $ids));
    foreach ($latest as $row) {
        $latestResults[(int)$row['id']] = $row;
    }
}

foreach ($assignments as &$assignment) {
    $assignment['id'] = (int)$assignment['id'];
    $assignment['max_attempts'] = (int)$assignment['max_attempts'];
    $assignment['time_limit_minutes'] = $assignment['time_limit_minutes'] !== null
        ? (int)$assignment['time_limit_minutes']
        : null;
    $assignment['variant_count'] = max(1, min(4, (int)($assignment['variant_count'] ?? 1)));
    $assignment['questions_count'] = (int)$assignment['questions_count'];
    $assignment['active_attempt_id'] = $assignment['active_attempt_id'] !== null
        ? (int)$assignment['active_attempt_id']
        : null;
    $assignment['completed_attempts'] = (int)($assignment['completed_attempts'] ?? 0);
    $assignment['assigned_personally'] = (int)($assignment['assigned_personally'] ?? 0);
    $assignment['last_percent'] = null;
    $assignment['last_grade'] = null;
    $row = $latestResults[(int)$assignment['latest_attempt_id']] ?? null;
    if ($row) {
        $assignment['last_percent'] = (float)($row['published_percent'] ?? $row['percent'] ?? 0);
        $assignment['last_grade'] = attempt_result_grade($pdo, $row);
    }
    unset($assignment['latest_attempt_id']);
}
unset($assignment);

$stmt = $pdo->prepare(
    'SELECT c.id, COALESCE(c.display_name, c.name) AS name
     FROM class_students cs
     JOIN classes c ON c.id = cs.class_id
     WHERE cs.student_id = :student_id
     LIMIT 1'
);
$stmt->execute(['student_id' => (int)$user['id']]);
$class = $stmt->fetch();

json_response([
    'ok' => true,
    'class' => $class ?: null,
    'assignments' => $assignments,
]);
