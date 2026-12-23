<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/api/bootstrap.php';
require dirname(__DIR__, 2) . '/api/attempts/_helpers.php';

function stale_assert(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "Stale attempt recovery smoke failed: {$message}\n");
    exit(1);
}

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('PRAGMA foreign_keys = ON');
$schema = file_get_contents(dirname(__DIR__, 2) . '/database/schema.sql');
stale_assert($schema !== false, 'schema.sql missing');
$pdo->exec($schema);
apply_schema_migrations($pdo);

$pdo->exec(
    "INSERT INTO users (id, first_name, last_name, email, password_hash, role)
     VALUES
     (9201, 'Teacher', 'Stale', 'stale-teacher@example.test', 'x', 'teacher'),
     (9202, 'Student', 'Old', 'stale-old@example.test', 'x', 'student'),
     (9203, 'Student', 'Fresh', 'stale-fresh@example.test', 'x', 'student')"
);
$pdo->exec("INSERT INTO subjects (id, name) VALUES (9201, 'Stale Test Subject')");
$pdo->exec(
    "INSERT INTO assignments
     (id, teacher_id, subject_id, title, status, workflow_status, max_attempts)
     VALUES (9201, 9201, 9201, 'Draft restored assignment', 'draft', 'draft', 3)"
);
$pdo->exec(
    "INSERT INTO questions
     (id, assignment_id, type, text, points, position, interaction_type, is_active)
     VALUES (9201, 9201, 'single', 'Question', 1, 1, 'single', 1)"
);
$pdo->exec(
    "INSERT INTO question_options (id, question_id, text, is_correct, position)
     VALUES (9201, 9201, 'Correct', 1, 1), (9202, 9201, 'Wrong', 0, 2)"
);

$pdo->exec(
    "INSERT INTO attempts
     (id, assignment_id, student_id, status, started_at, last_seen_at, question_order_json)
     VALUES
     (9201, 9201, 9202, 'in_progress', '2000-01-01 00:00:00', '2000-01-01 00:00:00', '[9201]'),
     (9202, 9201, 9203, 'in_progress', CURRENT_TIMESTAMP, CURRENT_TIMESTAMP, '[9201]')"
);

stale_assert(attempt_is_stale([
    'status' => 'in_progress',
    'started_at' => '2000-01-01 00:00:00',
    'last_seen_at' => '2000-01-01 00:00:00',
], 120), 'old heartbeat is not considered stale');

stale_assert(!attempt_is_stale([
    'status' => 'in_progress',
    'started_at' => gmdate('Y-m-d H:i:s'),
    'last_seen_at' => gmdate('Y-m-d H:i:s'),
], 120), 'fresh heartbeat is incorrectly considered stale');

$pdo->prepare('UPDATE attempts SET last_seen_at=? WHERE id=9202')->execute([gmdate('Y-m-d H:i:s',time()-180)]);
$finalized = finalize_stale_attempts($pdo, 9201, null, null, 120);
stale_assert($finalized === 1, 'expected exactly one stale attempt to be finalized');

$old = $pdo->query('SELECT status, termination_reason FROM attempts WHERE id = 9201')->fetch();
$fresh = $pdo->query('SELECT status, termination_reason FROM attempts WHERE id = 9202')->fetch();

stale_assert(($old['status'] ?? '') !== 'in_progress', 'stale attempt stayed in_progress');
stale_assert(($old['termination_reason'] ?? '') === 'connection_lost', 'stale attempt reason was not connection_lost');
stale_assert(($fresh['status'] ?? '') === 'in_progress', 'temporary disconnect was finalized by mistake');
$pdo->exec('UPDATE attempts SET time_limit_snapshot=1 WHERE id=9202');
$pdo->prepare('UPDATE attempts SET started_at=? WHERE id=9202')->execute([gmdate('Y-m-d H:i:s',time()-180)]);
stale_assert(finalize_stale_attempts($pdo,9201,null,null,600)===1,'expired deadline not finalized');
$timed=$pdo->query('SELECT termination_reason,started_at,submitted_at FROM attempts WHERE id=9202')->fetch();
stale_assert($timed['termination_reason']==='time_limit','deadline incorrectly labeled as disconnect');
stale_assert(strtotime($timed['submitted_at'].' UTC')-strtotime($timed['started_at'].' UTC')===60,'deadline timestamp incorrect');

$startSource = file_get_contents(dirname(__DIR__, 2) . '/api/attempts/start.php');
$helperSource = file_get_contents(dirname(__DIR__, 2) . '/api/questions/_helpers.php');
stale_assert(is_string($startSource) && str_contains($startSource, 'finalize_stale_attempts'), 'attempt start does not clean stale sessions');
stale_assert(is_string($helperSource) && !str_contains($helperSource, '$activeAttemptsCount === 0'), 'question editor is still blocked by active attempts');
stale_assert(!str_contains($helperSource, 'ASSIGNMENT_HAS_ACTIVE_ATTEMPT'), 'obsolete active-attempt edit lock still exists');

// Strict background: server sees hidden_pending and terminates without an unload.
$pdo->exec("UPDATE assignments SET focus_policy='strict' WHERE id=9201");
$pdo->exec("INSERT INTO attempts (id,assignment_id,student_id,status,started_at,last_seen_at,question_order_json) VALUES(9203,9201,9202,'in_progress',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,'[9201]')");
$pdo->prepare("INSERT INTO attempt_security_events (attempt_id,event_type,created_at) VALUES(9203,'hidden_pending',?)")->execute([gmdate('Y-m-d H:i:s',time()-12)]);
$attempt=$pdo->query("SELECT *, 'strict' AS focus_policy, NULL AS time_limit_minutes FROM attempts WHERE id=9203")->fetch();
$saved=finalize_student_snapshot($pdo,$attempt,[['question_id'=>9201,'payload'=>['option_ids'=>[9201]]]],'page_closed');
stale_assert($saved['result']['score']===1.0, 'final snapshot lost answer');
$duplicate=finalize_student_snapshot($pdo,$attempt,[['question_id'=>9201,'payload'=>['option_ids'=>[9202]]]],'page_closed');
stale_assert($duplicate['saved']===0 && $duplicate['result']['score']===1.0,'duplicate close overwrote score');
$pdo->exec("INSERT INTO attempts (id,assignment_id,student_id,status,started_at,last_seen_at,question_order_json) VALUES(9204,9201,9203,'in_progress',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,'[9201]')");
$pdo->prepare("INSERT INTO attempt_security_events (attempt_id,event_type,created_at) VALUES(9204,'hidden_pending',?)")->execute([gmdate('Y-m-d H:i:s',time()-12)]);
stale_assert(finalize_stale_attempts($pdo,9201,null,null)===1,'strict background absence must finalize even with recent heartbeat');
stale_assert($pdo->query("SELECT termination_reason FROM attempts WHERE id=9204")->fetchColumn()==='page_hidden','background reason wrong');
$pdo->exec("INSERT INTO attempts (id,assignment_id,student_id,status,started_at,last_seen_at,question_order_json) VALUES(9205,9201,9203,'in_progress',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,'[9201]')");
$pdo->prepare("UPDATE attempts SET last_seen_at=? WHERE id=9205")->execute([gmdate('Y-m-d H:i:s',time()-130)]);
stale_assert(finalize_stale_attempts($pdo,9201,null,null)===1,'strict heartbeat timeout must end orphan attempt');
// New terminal events are sticky even if a visible notification arrives later.
foreach (['hidden_exit'=>'page_hidden','blur_exit'=>'window_blur','fullscreen_exit'=>'fullscreen_exit','page_exit'=>'page_closed'] as $event=>$reason) {
    $id=9300+array_search($event,['hidden_exit','blur_exit','fullscreen_exit','page_exit']);
    $pdo->prepare("INSERT INTO attempts (id,assignment_id,student_id,status,started_at,last_seen_at,question_order_json) VALUES(?,9201,9203,'in_progress',CURRENT_TIMESTAMP,CURRENT_TIMESTAMP,'[9201]')")->execute([$id]);
    $pdo->prepare("INSERT INTO attempt_security_events (attempt_id,event_type,created_at) VALUES(?,?,?)")->execute([$id,$event,gmdate('Y-m-d H:i:s',time()-10)]);
    $pdo->prepare("INSERT INTO attempt_security_events (attempt_id,event_type) VALUES(?,'visible')")->execute([$id]);
    $attempt=$pdo->query("SELECT *, 'strict' AS focus_policy FROM attempts WHERE id=".$id)->fetch();
    stale_assert(attempt_exit_reason($pdo,$attempt,0)===$reason,'terminal signal must remain sticky: '.$reason);
    stale_assert(finalize_stale_attempts($pdo,9201,null,null)===1,'server fallback did not close: '.$reason);
    stale_assert($pdo->query("SELECT termination_reason FROM attempts WHERE id=".$id)->fetchColumn()===$reason,'incorrect reason: '.$reason);
}
// Healthy rows used to consume the entire cleanup batch ahead of a deadline.
$pdo->beginTransaction();
$insert = $pdo->prepare("INSERT INTO attempts (id,assignment_id,student_id,status,started_at,last_seen_at)
    VALUES(?,9201,9202,'in_progress',datetime('now','-90 seconds'),datetime('now','-30 seconds'))");
for ($id = 10001; $id <= 10500; $id++) $insert->execute([$id]);
$pdo->exec("INSERT INTO attempts (id,assignment_id,student_id,status,started_at,last_seen_at,time_limit_snapshot)
    VALUES(10501,9201,9203,'in_progress',datetime('now','-90 seconds'),CURRENT_TIMESTAMP,1)");
$pdo->exec("INSERT INTO attempt_security_events (attempt_id,event_type,created_at)
    VALUES(10001,'hidden_pending',datetime('now','-10 seconds')),(10001,'visible',CURRENT_TIMESTAMP),
          (10002,'hidden_exit',CURRENT_TIMESTAMP)");
$pdo->commit();
stale_assert(finalize_stale_attempts($pdo,9201)===1,'fresh attempts hid an expired deadline or closed prematurely');
stale_assert($pdo->query('SELECT termination_reason FROM attempts WHERE id=10501')->fetchColumn()==='time_limit',
    'deadline beyond first batch was missed');
echo "Stale attempt recovery smoke OK\n";
