<?php
declare(strict_types=1);

function attempt_for_student(PDO $pdo, int $attemptId, int $studentId, bool $closing = false): array
{
    $stmt = $pdo->prepare(
        'SELECT a.*,
                ass.focus_policy,
                COALESCE(a.time_limit_snapshot, ast.time_limit_minutes, ac.time_limit_minutes, ass.time_limit_minutes) AS time_limit_minutes,
                ass.max_attempts,
                ass.status AS assignment_status
         FROM attempts a
         JOIN assignments ass ON ass.id = a.assignment_id
         LEFT JOIN class_students cs ON cs.student_id = a.student_id
         LEFT JOIN assignment_classes ac
           ON ac.assignment_id = a.assignment_id
          AND ac.class_id = cs.class_id
         LEFT JOIN assignment_students ast
           ON ast.assignment_id = a.assignment_id
          AND ast.student_id = a.student_id
         WHERE a.id = :attempt_id AND a.student_id = :student_id
         LIMIT 1'
    );
    $stmt->execute(['attempt_id' => $attemptId, 'student_id' => $studentId]);
    $attempt = $stmt->fetch();
    if (!$attempt) {
        json_response(['ok' => false, 'error' => 'Попытка не найдена.'], 404);
    }

    $sessionHash = hash('sha256', session_id());
    if (!empty($attempt['attempt_session_hash']) && !hash_equals((string)$attempt['attempt_session_hash'], $sessionHash)) {
        json_response([
            'ok' => false,
            'error' => 'Эта попытка открыта в другой сессии или на другом устройстве.',
            'code' => 'ATTEMPT_SESSION_MISMATCH',
        ], 409);
    }

    if (!$closing && attempt_exit_reason($pdo,$attempt,0)!==null && !attempt_time_expired($attempt)) {
        // A terminal signal disables every subsequent student read/write immediately.
        // Leave a bounded window only for close.php to persist its final snapshot,
        // preventing a late autosave or heartbeat from prematurely grading the attempt.
        $reason=attempt_exit_reason($pdo,$attempt);
        if ($reason===null) json_response(['ok'=>false,'error'=>'Попытка завершается. Продолжение невозможно.','code'=>'ATTEMPT_CLOSING'],409);
        finalize_attempt($pdo,(int)$attempt['id'],$reason,null,null,true);
        $stmt->execute(['attempt_id'=>$attemptId,'student_id'=>$studentId]);
        $attempt=$stmt->fetch() ?: $attempt;
    }
    // Before any student endpoint can refresh last_seen or return questions,
    // retire a disconnected or expired attempt, even if close never arrived.
    if (attempt_time_expired($attempt) || attempt_is_stale($attempt, attempt_disconnect_grace($attempt))) {
        finalize_stale_attempts($pdo, (int)$attempt['assignment_id'], $studentId);
        $stmt->execute(['attempt_id'=>$attemptId, 'student_id'=>$studentId]);
        $attempt = $stmt->fetch() ?: $attempt;
    }
    return $attempt;
}

function attempt_time_expired(array $attempt): bool
{
    if ((string)($attempt['status'] ?? '') !== 'in_progress') return false;

    $limit = (int)($attempt['time_limit_minutes'] ?? 0);
    if ($limit <= 0) return false;

    $startedRaw = trim((string)($attempt['started_at'] ?? ''));
    if ($startedRaw === '') return false;
    $startedAt = strtotime($startedRaw . ' UTC');
    if ($startedAt === false) return false;

    return time() >= ($startedAt + ($limit * 60));
}

function finalize_expired_attempt(PDO $pdo, array $attempt): ?array
{
    if (!attempt_time_expired($attempt)) return null;
    $deadline=attempt_activity_timestamp(['started_at'=>$attempt['started_at']])+((int)$attempt['time_limit_minutes']*60);
    return finalize_attempt($pdo, (int)$attempt['id'], 'time_limit', gmdate('Y-m-d H:i:s',$deadline), null, true);
}

function attempt_activity_timestamp(array $attempt): ?int
{
    $lastSeenRaw = trim((string)($attempt['last_seen_at'] ?? ''));
    $startedRaw = trim((string)($attempt['started_at'] ?? ''));
    $activityRaw = $lastSeenRaw !== '' ? $lastSeenRaw : $startedRaw;
    if ($activityRaw === '') return null;

    $timestamp = strtotime($activityRaw . ' UTC');
    return $timestamp === false ? null : $timestamp;
}

function attempt_is_stale(array $attempt, int $staleSeconds = 120): bool
{
    if ((string)($attempt['status'] ?? 'in_progress') !== 'in_progress') return false;
    $timestamp = attempt_activity_timestamp($attempt);
    if ($timestamp === null) return false;
    return (time() - $timestamp) > max(60, $staleSeconds);
}

function attempt_exit_reason(PDO $pdo, array $attempt, int $terminalGrace=8): ?string
{
    if (($attempt['status'] ?? '') !== 'in_progress' || ($attempt['focus_policy'] ?? 'allow') !== 'strict') return null;
    // Explicit terminal signals are sticky. A returning visible/focus event cannot reopen the attempt.
    $stmt=$pdo->prepare("SELECT event_type,created_at FROM attempt_security_events WHERE attempt_id=? AND event_type IN ('hidden_exit','blur_exit','fullscreen_exit','page_exit') ORDER BY id ASC LIMIT 1");
    $stmt->execute([(int)$attempt['id']]);
    $event=$stmt->fetch();
    if ($event) {
        if (strtotime($event['created_at'].' UTC')>time()-$terminalGrace) return null;
        return match($event['event_type']) {
            'blur_exit'=>'window_blur','fullscreen_exit'=>'fullscreen_exit','page_exit'=>'page_closed',default=>'page_hidden'
        };
    }
    // Compatibility for already-open older clients with a reversible pending hidden notification.
    $stmt=$pdo->prepare("SELECT event_type,created_at FROM attempt_security_events WHERE attempt_id=? AND event_type IN ('hidden_pending','hidden','visible') ORDER BY id DESC LIMIT 1");
    $stmt->execute([(int)$attempt['id']]);
    $event=$stmt->fetch();
    return $event && $event['event_type']!=='visible' && strtotime($event['created_at'].' UTC')<=time()-8 ? 'page_hidden' : null;
}

function attempt_disconnect_grace(array $attempt): int
{
    return ($attempt['focus_policy'] ?? 'allow') === 'strict' ? 120 : 600;
}

function finalize_stale_attempts(
    PDO $pdo,
    ?int $assignmentId = null,
    ?int $studentId = null,
    ?int $schoolId = null,
    int $staleSeconds = 600
): int {
    $sql =
        'SELECT at.id, at.student_id, at.status, at.started_at, at.last_seen_at, ass.focus_policy,
                COALESCE(at.time_limit_snapshot,ass.time_limit_minutes) AS time_limit_minutes
         FROM attempts at
         JOIN assignments ass ON ass.id = at.assignment_id
         WHERE at.status = "in_progress"';
    $params = [];

    if ($assignmentId !== null) {
        $sql .= ' AND at.assignment_id = :assignment_id';
        $params['assignment_id'] = $assignmentId;
    }
    if ($studentId !== null) {
        $sql .= ' AND at.student_id = :student_id';
        $params['student_id'] = $studentId;
    }
    if ($schoolId !== null) {
        $sql .= ' AND ass.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }

    // Apply the batch limit to candidates, not to the first 500 healthy sessions.
    // Match attempt_exit_reason: the first terminal event wins, otherwise only
    // the latest legacy visibility signal matters. Recheck before writing below.
    $now = time();
    $params['now_utc'] = gmdate('Y-m-d H:i:s', $now);
    $params['strict_cutoff'] = gmdate('Y-m-d H:i:s', $now - attempt_disconnect_grace(['focus_policy' => 'strict']));
    $params['normal_cutoff'] = gmdate('Y-m-d H:i:s', $now - attempt_disconnect_grace([]));
    $params['exit_cutoff'] = gmdate('Y-m-d H:i:s', $now - 8);
    $elapsed = db_is_mysql($pdo)
        ? 'TIMESTAMPDIFF(SECOND, at.started_at, :now_utc)'
        : "(strftime('%s', :now_utc) - strftime('%s', at.started_at))";
    $sql .= " AND (
        (COALESCE(at.time_limit_snapshot, ass.time_limit_minutes) > 0
         AND $elapsed >= 60 * COALESCE(at.time_limit_snapshot, ass.time_limit_minutes))
        OR COALESCE(at.last_seen_at, at.started_at) <
           CASE WHEN ass.focus_policy = 'strict' THEN :strict_cutoff ELSE :normal_cutoff END
        OR (ass.focus_policy = 'strict' AND COALESCE(
            (SELECT ev.created_at FROM attempt_security_events ev
             WHERE ev.attempt_id = at.id AND ev.event_type IN ('hidden_exit','blur_exit','fullscreen_exit','page_exit')
             ORDER BY ev.id ASC LIMIT 1),
            (SELECT CASE WHEN ev.event_type <> 'visible' THEN ev.created_at END
             FROM attempt_security_events ev
             WHERE ev.attempt_id = at.id AND ev.event_type IN ('hidden_pending','hidden','visible')
             ORDER BY ev.id DESC LIMIT 1)
        ) <= :exit_cutoff)
    ) ORDER BY COALESCE(at.last_seen_at, at.started_at), at.id LIMIT 500";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $finalized = 0;
    foreach ($rows as $row) {
        // Unconfirmed disconnection is not cheating; allow reconnects in ordinary mode.
        $grace=attempt_disconnect_grace($row);
        $check=$pdo->prepare('SELECT id,status,started_at,last_seen_at FROM attempts WHERE id=?');$check->execute([(int)$row['id']]);$fresh=$check->fetch();
        if(!$fresh||$fresh['status']!=='in_progress')continue;
        $fresh['time_limit_minutes']=$row['time_limit_minutes'];
        $fresh['focus_policy']=$row['focus_policy'];
        $expired=attempt_time_expired($fresh);
        $exitReason=attempt_exit_reason($pdo,$fresh);
        $hidden=$exitReason!==null;
        if(!$expired&&!$hidden&&!attempt_is_stale($fresh,$grace))continue;
        $deadline=$expired?gmdate('Y-m-d H:i:s',attempt_activity_timestamp(['started_at'=>$fresh['started_at']])+((int)$fresh['time_limit_minutes']*60)):null;
        $result=finalize_attempt($pdo,(int)$row['id'],$expired?'time_limit':($exitReason??'connection_lost'),$deadline,($expired||$hidden)?null:gmdate('Y-m-d H:i:s',time()-$grace),true);
        if(!empty($result['finalized_now']))$finalized++;
    }

    return $finalized;
}

function normalize_answer_text(string $value): string
{
    $value = trim($value);
    $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    $value = str_replace(['«', '»', '“', '”', '„', '’'], ['"', '"', '"', '"', '"', "'"], $value);
    $value = preg_replace('/[.!?;,]+$/u', '', $value) ?? $value;
    $value = trim($value);
    $value = function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    return str_replace('ё', 'е', $value);
}

function correct_option_ids(PDO $pdo, int $questionId): array
{
    $stmt = $pdo->prepare(
        'SELECT id FROM question_options
         WHERE question_id = :question_id AND is_correct = 1
         ORDER BY id'
    );
    $stmt->execute(['question_id' => $questionId]);
    return array_map('intval', array_column($stmt->fetchAll(), 'id'));
}

function valid_choice_answer_key(string $interaction, array $correctIds): bool
{
    $count = count($correctIds);
    if (in_array($interaction, ['single', 'true_false'], true)) {
        return $count === 1;
    }
    if ($interaction === 'multiple') {
        return $count >= 1;
    }
    return false;
}

function expected_choice_option_ids(PDO $pdo, int $questionId, string $interaction): array
{
    static $cache = [];
    $cacheKey = $questionId . ':' . $interaction;
    if (isset($cache[$cacheKey])) {
        return $cache[$cacheKey];
    }

    $current = correct_option_ids($pdo, $questionId);
    sort($current, SORT_NUMERIC);

    // Manual constructor edits are authoritative.
    if (question_answer_key_edited($pdo, $questionId)) {
        return $cache[$cacheKey] = $current;
    }

    // Imported questions must be checked against the original ANSWER field,
    // even when the database already contains a valid-looking correct flag.
    // Cache the verified key for the rest of this request because submit.php
    // grades the final snapshot and then recalculates the attempt again.
    try {
        $source = repair_missing_correct_options($pdo, $questionId);
    } catch (Throwable $e) {
        $source = [];
    }
    if (valid_choice_answer_key($interaction, $source)) {
        sort($source, SORT_NUMERIC);
        return $cache[$cacheKey] = $source;
    }

    return $cache[$cacheKey] = $current;
}

function question_answer_key_edited(PDO $pdo, int $questionId): bool
{
    try {
        $stmt = $pdo->prepare(
            'SELECT 1
             FROM audit_log
             WHERE entity_type = "question"
               AND entity_id = :question_id
               AND event_type IN ("question_updated", "question_revised")
             ORDER BY id DESC
             LIMIT 1'
        );
        $stmt->execute(['question_id' => $questionId]);
        return (bool)$stmt->fetchColumn();
    } catch (Throwable $e) {
        // Tiny in-memory smoke databases may not include audit_log.
        return false;
    }
}

function repair_missing_correct_options(PDO $pdo, int $questionId): array
{
    $stmt = $pdo->prepare(
        'SELECT q.id, q.assignment_id, q.position, q.text, q.type, q.interaction_type,
                ai.extracted_text
         FROM questions q
         LEFT JOIN assignment_imports ai ON ai.assignment_id = q.assignment_id
         WHERE q.id = :question_id
         LIMIT 1'
    );
    $stmt->execute(['question_id' => $questionId]);
    $row = $stmt->fetch();

    if (!$row || trim((string)($row['extracted_text'] ?? '')) === '') {
        return [];
    }

    $interaction = (string)($row['interaction_type'] ?: $row['type']);
    if (!in_array($interaction, ['single', 'multiple', 'true_false'], true)) {
        return [];
    }

    // For imported questions, the source file is the repair authority unless
    // the teacher explicitly edited this question in the constructor.
    $existingCorrect = correct_option_ids($pdo, $questionId);
    if (
        valid_choice_answer_key($interaction, $existingCorrect)
        && question_answer_key_edited($pdo, $questionId)
    ) {
        sort($existingCorrect, SORT_NUMERIC);
        return $existingCorrect;
    }

    require_once dirname(__DIR__) . '/assignments/_import_parser.php';

    $parsed = import_parse_questions((string)$row['extracted_text']);
    if (!$parsed) return [];

    $normalize = static function (string $value): string {
        $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    };

    $target = null;
    $position = max(1, (int)($row['position'] ?? 1));
    $candidate = $parsed[$position - 1] ?? null;
    if (is_array($candidate)) {
        $candidateInteraction = (string)($candidate['interaction_type'] ?? '');
        $sameText = $normalize((string)($candidate['text'] ?? '')) === $normalize((string)$row['text']);
        $sameKind = $candidateInteraction === $interaction;
        if ($sameText || $sameKind) {
            $target = $candidate;
        }
    }

    if ($target === null) {
        foreach ($parsed as $candidate) {
            if (!is_array($candidate)) continue;
            if ($normalize((string)($candidate['text'] ?? '')) === $normalize((string)$row['text'])) {
                $target = $candidate;
                break;
            }
        }
    }

    if ($target === null || !is_array($target['options'] ?? null)) {
        return [];
    }

    $stmt = $pdo->prepare(
        'SELECT id, text, position
         FROM question_options
         WHERE question_id = :question_id
         ORDER BY position, id'
    );
    $stmt->execute(['question_id' => $questionId]);
    $dbOptions = $stmt->fetchAll();
    $parsedOptions = array_values($target['options']);

    if (count($dbOptions) < 2 || count($dbOptions) !== count($parsedOptions)) {
        return [];
    }

    $dbByText = [];
    foreach ($dbOptions as $dbOption) {
        $key = $normalize((string)($dbOption['text'] ?? ''));
        if ($key !== '' && !isset($dbByText[$key])) {
            $dbByText[$key] = (int)$dbOption['id'];
        }
    }

    $correctIds = [];
    foreach ($parsedOptions as $index => $parsedOption) {
        if (empty($parsedOption['is_correct'])) continue;

        $optionTextKey = $normalize((string)($parsedOption['text'] ?? ''));
        $optionId = $optionTextKey !== '' && isset($dbByText[$optionTextKey])
            ? (int)$dbByText[$optionTextKey]
            : (int)($dbOptions[$index]['id'] ?? 0);

        if ($optionId > 0) $correctIds[] = $optionId;
    }

    $correctIds = array_values(array_unique(array_map('intval', $correctIds)));
    sort($correctIds, SORT_NUMERIC);
    if (!$correctIds) return [];

    $current = $existingCorrect;
    sort($current, SORT_NUMERIC);
    if ($current === $correctIds) {
        return $correctIds;
    }

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        $reset = $pdo->prepare('UPDATE question_options SET is_correct = 0 WHERE question_id = :question_id');
        $reset->execute(['question_id' => $questionId]);

        $mark = $pdo->prepare('UPDATE question_options SET is_correct = 1 WHERE id = :id AND question_id = :question_id');
        foreach ($correctIds as $optionId) {
            $mark->execute(['id' => $optionId, 'question_id' => $questionId]);
        }
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        if (!$ownsTransaction) throw $e;
        return [];
    }

    return $correctIds;
}

function repair_imported_answer_keys_and_scores(PDO $pdo, ?int $studentId = null, ?int $schoolId = null): int
{
    $sql =
        'SELECT DISTINCT q.id
         FROM questions q
         JOIN assignments ass ON ass.id = q.assignment_id
         JOIN assignment_imports ai ON ai.assignment_id = ass.id
         WHERE (
             q.type IN ("single", "multiple", "true_false")
             OR q.interaction_type IN ("single", "multiple", "true_false")
           )
           AND trim(COALESCE(ai.extracted_text, "")) <> ""';
    $params = [];

    if ($schoolId !== null) {
        $sql .= ' AND ass.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }
    if ($studentId !== null) {
        $sql .= ' AND EXISTS (
          SELECT 1 FROM attempts at
          WHERE at.assignment_id = ass.id AND at.student_id = :student_id
        )';
        $params['student_id'] = $studentId;
    }
    $sql .= ' ORDER BY q.id LIMIT 500';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $questionIds = array_map('intval', array_column($stmt->fetchAll(), 'id'));
    if (!$questionIds) return 0;

    $affectedAttempts = [];
    $repairedQuestions = 0;

    foreach ($questionIds as $questionId) {
        $typeStmt = $pdo->prepare(
            'SELECT type, interaction_type FROM questions WHERE id = :id LIMIT 1'
        );
        $typeStmt->execute(['id' => $questionId]);
        $typeRow = $typeStmt->fetch();
        if (!$typeRow) continue;

        $interaction = (string)($typeRow['interaction_type'] ?: $typeRow['type']);
        $currentCorrect = correct_option_ids($pdo, $questionId);
        if (
            valid_choice_answer_key($interaction, $currentCorrect)
            && question_answer_key_edited($pdo, $questionId)
        ) {
            continue;
        }

        $correctIds = repair_missing_correct_options($pdo, $questionId);
        if (!$correctIds) continue;

        $beforeIds = $currentCorrect;
        sort($beforeIds, SORT_NUMERIC);
        $afterIds = $correctIds;
        sort($afterIds, SORT_NUMERIC);
        if ($beforeIds !== $afterIds) {
            $repairedQuestions++;
        }

        // Regrade stored answers even when the key itself did not change.
        // Older versions could save a correct selection with score=0.
        $stmt = $pdo->prepare(
            'SELECT a.id, a.attempt_id, a.answer_text, q.points
             FROM answers a
             JOIN questions q ON q.id = a.question_id
             JOIN attempts paper_guard ON paper_guard.id = a.attempt_id
             WHERE a.question_id = :question_id
               AND COALESCE(paper_guard.termination_reason, "") <> "paper"'
        );
        $stmt->execute(['question_id' => $questionId]);

        $update = $pdo->prepare(
            'UPDATE answers
             SET score = :score,
                 is_correct = :is_correct,
                 needs_review = 0,
                 updated_at = CURRENT_TIMESTAMP
             WHERE id = :id'
        );

        foreach ($stmt->fetchAll() as $answer) {
            $selected = json_decode((string)($answer['answer_text'] ?? '[]'), true);
            $selected = is_array($selected)
                ? array_values(array_unique(array_map('intval', $selected)))
                : [];
            sort($selected, SORT_NUMERIC);

            $correct = $correctIds;
            sort($correct, SORT_NUMERIC);
            $isCorrect = ($selected && $selected === $correct) ? 1 : 0;

            $update->execute([
                'score' => $isCorrect ? (float)$answer['points'] : 0.0,
                'is_correct' => $isCorrect,
                'id' => (int)$answer['id'],
            ]);
            $affectedAttempts[(int)$answer['attempt_id']] = true;
        }
    }

    foreach (array_keys($affectedAttempts) as $attemptId) {
        $stmt = $pdo->prepare('SELECT status, termination_reason FROM attempts WHERE id = :id LIMIT 1');
        $stmt->execute(['id' => $attemptId]);
        $attempt = $stmt->fetch();
        if (!$attempt || (string)$attempt['status'] === 'in_progress') continue;
        finalize_attempt(
            $pdo,
            (int)$attemptId,
            trim((string)($attempt['termination_reason'] ?? '')) !== ''
                ? (string)$attempt['termination_reason']
                : null
        );
    }

    return $repairedQuestions;
}

function grade_question_answer(PDO $pdo, int $questionId, array $payload): array
{
    $stmt = $pdo->prepare('SELECT id, type, points, correct_text, interaction_type, settings_json FROM questions WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $questionId]);
    $question = $stmt->fetch();
    if (!$question) {
        json_response(['ok' => false, 'error' => 'Вопрос не найден.'], 404);
    }

    $type = (string)$question['type'];
    $interaction = (string)($question['interaction_type'] ?: $type);
    if ($interaction === 'ordering') $interaction = 'order';
    if ($interaction === 'short_answer' || $interaction === 'image_answer') $interaction = 'text';

    $points = (float)$question['points'];
    $answerText = '';
    $score = 0.0;
    $isCorrect = 0;
    $needsReview = 0;

    // interaction_type is the authoritative UI/grading type. Older imported
    // questions can legitimately have type="text" with a choice interaction.
    if (in_array($interaction, ['single', 'multiple', 'true_false'], true)) {
        $selected = array_values(array_unique(array_map('intval', (array)($payload['option_ids'] ?? []))));
        sort($selected, SORT_NUMERIC);

        $correct = expected_choice_option_ids($pdo, $questionId, $interaction);

        $answerText = json_encode($selected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
        $isCorrect = ($selected === $correct && count($selected) > 0) ? 1 : 0;
        $score = $isCorrect ? $points : 0.0;
    } elseif (in_array($interaction, ['text', 'order', 'matching', 'correction'], true)) {
        if ($interaction === 'order') {
            $selected = array_values(array_map('strval', (array)($payload['order'] ?? [])));
            $expected = json_decode((string)($question['correct_text'] ?? ''), true);
            $expected = is_array($expected) ? array_values(array_map('strval', $expected)) : [];

            $answerText = json_encode($selected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '[]';
            $isCorrect = ($expected && $selected === $expected) ? 1 : 0;
            $score = $isCorrect ? $points : 0.0;
        } elseif ($interaction === 'matching') {
            $selected = (array)($payload['matches'] ?? []);
            $selected = array_map('strval', $selected);
            ksort($selected, SORT_NATURAL);

            $expected = json_decode((string)($question['correct_text'] ?? ''), true);
            $expected = is_array($expected) ? array_map('strval', $expected) : [];
            ksort($expected, SORT_NATURAL);

            $answerText = json_encode($selected, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '{}';
            $isCorrect = ($expected && $selected === $expected) ? 1 : 0;
            $score = $isCorrect ? $points : 0.0;
        } else {
            $answerText = trim((string)($payload['answer_text'] ?? ''));
            $actual = normalize_answer_text($answerText);
            $rawExpected = trim((string)($question['correct_text'] ?? ''));

            $alternatives = array_values(array_filter(array_map(
                static fn(string $value): string => normalize_answer_text($value),
                preg_split('/\\s*\\|\\s*/u', $rawExpected) ?: []
            )));

            if ($alternatives) {
                $isCorrect = in_array($actual, $alternatives, true) ? 1 : 0;
                $score = $isCorrect ? $points : 0.0;
            } else {
                $needsReview = $answerText !== '' ? 1 : 0;
                $score = 0.0;
                $isCorrect = 0;
            }
        }
    } elseif ($interaction === 'number') {
        $answerText = trim((string)($payload['answer_text'] ?? ''));
        $expected = trim((string)($question['correct_text'] ?? ''));
        if (is_numeric($answerText) && is_numeric($expected)) {
            $isCorrect = abs((float)$answerText - (float)$expected) < 0.0000001 ? 1 : 0;
        }
        $score = $isCorrect ? $points : 0.0;
    } else {
        $answerText = trim((string)($payload['answer_text'] ?? ''));
        $needsReview = $answerText !== '' ? 1 : 0;
        $score = 0.0;
        $isCorrect = 0;
    }

    return [
        'answer_text' => $answerText,
        'score' => $score,
        'is_correct' => $isCorrect,
        'needs_review' => $needsReview,
    ];
}

function attempt_question_ids(PDO $pdo, int $attemptId): array
{
    $stmt = $pdo->prepare(
        'SELECT assignment_id, question_order_json
         FROM attempts
         WHERE id = :attempt_id
         LIMIT 1'
    );
    $stmt->execute(['attempt_id' => $attemptId]);
    $attempt = $stmt->fetch();
    if (!$attempt) return [];

    $ids = array_values(array_unique(array_filter(
        array_map('intval', decoded_json_array($attempt['question_order_json'] ?? null)),
        static fn(int $id): bool => $id > 0
    )));
    if ($ids) {
        return $ids;
    }

    $stmt = $pdo->prepare(
        'SELECT id
         FROM questions
         WHERE assignment_id = :assignment_id
           AND is_active = 1
         ORDER BY position, id'
    );
    $stmt->execute(['assignment_id' => (int)$attempt['assignment_id']]);
    return array_map('intval', array_column($stmt->fetchAll(), 'id'));
}

function save_attempt_answers_snapshot(PDO $pdo, int $attemptId, array $answersSnapshot): int
{
    if (!$answersSnapshot) return 0;

    $validIds = array_fill_keys(attempt_question_ids($pdo, $attemptId), true);
    if (!$validIds) return 0;

    // Grade first, before opening the write transaction. Imported-key repair
    // may itself need a short write, and nested transactions are not allowed.
    $gradedRows = [];
    foreach ($answersSnapshot as $answer) {
        if (!is_array($answer)) continue;
        $questionId = (int)($answer['question_id'] ?? 0);
        if ($questionId < 1 || !isset($validIds[$questionId])) continue;

        $payload = is_array($answer['payload'] ?? null) ? $answer['payload'] : [];
        $gradedRows[$questionId] = grade_question_answer($pdo, $questionId, $payload);
    }
    if (!$gradedRows) return 0;

    $upsert = $pdo->prepare(
        'INSERT INTO answers
         (attempt_id, question_id, answer_text, score, is_correct, needs_review, updated_at)
         VALUES
         (:attempt_id, :question_id, :answer_text, :score, :is_correct, :needs_review, CURRENT_TIMESTAMP)'
        . db_upsert_clause(
            $pdo,
            ['attempt_id', 'question_id'],
            ['answer_text', 'score', 'is_correct', 'needs_review', 'updated_at']
        )
    );

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        foreach ($gradedRows as $questionId => $graded) {
            $upsert->execute([
                'attempt_id' => $attemptId,
                'question_id' => (int)$questionId,
                'answer_text' => $graded['answer_text'],
                'score' => $graded['score'],
                'is_correct' => $graded['is_correct'],
                'needs_review' => $graded['needs_review'],
            ]);
        }

        $pdo->prepare('UPDATE attempts SET last_seen_at = CURRENT_TIMESTAMP WHERE id = :id')
            ->execute(['id' => $attemptId]);
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }

    return count($gradedRows);
}

function save_attempt_answer(PDO $pdo, int $attemptId, int $questionId, array $payload): array
{
    $validIds = array_fill_keys(attempt_question_ids($pdo, $attemptId), true);
    if (!isset($validIds[$questionId])) {
        json_response(['ok' => false, 'error' => 'Вопрос не относится к этой версии попытки.'], 422);
    }

    $graded = grade_question_answer($pdo, $questionId, $payload);
    $stmt = $pdo->prepare(
        'INSERT INTO answers (attempt_id, question_id, answer_text, score, is_correct, needs_review, updated_at)
         VALUES (:attempt_id, :question_id, :answer_text, :score, :is_correct, :needs_review, CURRENT_TIMESTAMP)'
        . db_upsert_clause(
            $pdo,
            ['attempt_id', 'question_id'],
            ['answer_text', 'score', 'is_correct', 'needs_review', 'updated_at']
        )
    );
    $stmt->execute([
        'attempt_id' => $attemptId,
        'question_id' => $questionId,
        'answer_text' => $graded['answer_text'],
        'score' => $graded['score'],
        'is_correct' => $graded['is_correct'],
        'needs_review' => $graded['needs_review'],
    ]);

    $pdo->prepare('UPDATE attempts SET last_seen_at = CURRENT_TIMESTAMP WHERE id = :id')
        ->execute(['id' => $attemptId]);

    return $graded;
}

function regrade_attempt_answers(PDO $pdo, int $attemptId): void
{
    // Paper scores were confirmed against a printed snapshot, including manual points.
    $paperGuard = $pdo->prepare('SELECT termination_reason FROM attempts WHERE id = ?');
    $paperGuard->execute([$attemptId]);
    if ((string)$paperGuard->fetchColumn() === 'paper') return;
    $stmt = $pdo->prepare(
        'SELECT a.id, a.question_id, a.answer_text,
                q.type, q.interaction_type
         FROM answers a
         JOIN questions q ON q.id = a.question_id
         WHERE a.attempt_id = :attempt_id
         ORDER BY a.id'
    );
    $stmt->execute(['attempt_id' => $attemptId]);
    $rows = $stmt->fetchAll();
    if (!$rows) return;

    // Grade outside the transaction. This keeps the SQLite write lock short.
    $updates = [];
    foreach ($rows as $row) {
        $interaction = (string)($row['interaction_type'] ?: $row['type']);
        if ($interaction === 'ordering') $interaction = 'order';
        if ($interaction === 'short_answer' || $interaction === 'image_answer') $interaction = 'text';

        $raw = (string)($row['answer_text'] ?? '');
        if (in_array($interaction, ['single', 'multiple', 'true_false'], true)) {
            $decoded = json_decode($raw, true);
            $payload = ['option_ids' => is_array($decoded) ? $decoded : []];
        } elseif ($interaction === 'order') {
            $decoded = json_decode($raw, true);
            $payload = ['order' => is_array($decoded) ? $decoded : []];
        } elseif ($interaction === 'matching') {
            $decoded = json_decode($raw, true);
            $payload = ['matches' => is_array($decoded) ? $decoded : []];
        } else {
            $payload = ['answer_text' => $raw];
        }

        $updates[] = [
            'id' => (int)$row['id'],
            'graded' => grade_question_answer($pdo, (int)$row['question_id'], $payload),
        ];
    }

    $update = $pdo->prepare(
        'UPDATE answers
         SET score = :score,
             is_correct = :is_correct,
             needs_review = :needs_review,
             updated_at = CURRENT_TIMESTAMP
         WHERE id = :id'
    );

    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        foreach ($updates as $item) {
            $graded = $item['graded'];
            $update->execute([
                'score' => (float)$graded['score'],
                'is_correct' => (int)$graded['is_correct'],
                'needs_review' => (int)$graded['needs_review'],
                'id' => (int)$item['id'],
            ]);
        }
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

function repair_zero_total_attempts(PDO $pdo, ?int $studentId = null, ?int $schoolId = null): int
{
    $sql =
        'SELECT DISTINCT at.id
         FROM attempts at
         JOIN assignments ass ON ass.id = at.assignment_id
         WHERE at.status <> "in_progress"
           AND COALESCE(at.score, 0) = 0
           AND COALESCE(at.termination_reason, "") <> "paper"
           AND EXISTS (
             SELECT 1 FROM answers ans WHERE ans.attempt_id = at.id
           )';
    $params = [];

    if ($studentId !== null) {
        $sql .= ' AND at.student_id = :student_id';
        $params['student_id'] = $studentId;
    }
    if ($schoolId !== null) {
        $sql .= ' AND ass.school_id = :school_id';
        $params['school_id'] = $schoolId;
    }

    $sql .= ' ORDER BY at.id DESC LIMIT 500';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $attemptIds = array_map('intval', array_column($stmt->fetchAll(), 'id'));

    $repaired = 0;
    foreach ($attemptIds as $attemptId) {
        $stmt = $pdo->prepare(
            'SELECT termination_reason FROM attempts WHERE id = :id LIMIT 1'
        );
        $stmt->execute(['id' => $attemptId]);
        $row = $stmt->fetch();
        if (!$row) continue;

        $before = $pdo->prepare('SELECT COALESCE(score, 0) FROM attempts WHERE id = :id');
        $before->execute(['id' => $attemptId]);
        $beforeScore = (float)$before->fetchColumn();

        finalize_attempt(
            $pdo,
            $attemptId,
            trim((string)($row['termination_reason'] ?? '')) !== ''
                ? (string)$row['termination_reason']
                : null
        );

        $after = $pdo->prepare('SELECT COALESCE(score, 0) FROM attempts WHERE id = :id');
        $after->execute(['id' => $attemptId]);
        $afterScore = (float)$after->fetchColumn();

        if (abs($afterScore - $beforeScore) > 0.000001) {
            $repaired++;
        }
    }

    return $repaired;
}

// Use a parent-row write lock before reading or changing an attempt. The
// no-op UPDATE also takes the SQLite write lock; on MySQL it locks the row.
function attempt_write_transaction(PDO $pdo, int $attemptId, callable $work): array
{
    $owns = !$pdo->inTransaction();
    if ($owns) $pdo->beginTransaction();
    try {
        $pdo->prepare('UPDATE attempts SET status=status WHERE id=?')->execute([$attemptId]);
        $stmt = $pdo->prepare('SELECT * FROM attempts WHERE id=?');
        $stmt->execute([$attemptId]);
        $row = $stmt->fetch();
        if (!$row) throw new RuntimeException('Попытка не найдена.');
        $result = $work($row);
        if ($owns) $pdo->commit();
        return $result;
    } catch (Throwable $error) {
        if ($owns && $pdo->inTransaction()) $pdo->rollBack();
        throw $error;
    }
}

function stored_attempt_result(PDO $pdo,array $row): array
{
    return ['finalized_now'=>false,'attempt_id'=>(int)$row['id'],
        'score'=>(float)($row['published_score']??$row['score']),'max_score'=>(float)$row['max_score'],
        'percent'=>(float)($row['published_percent']??$row['percent']),'grade'=>attempt_result_grade($pdo,$row),
        'status'=>$row['status'],'termination_reason'=>$row['termination_reason']];
}

function finalize_student_snapshot(PDO $pdo, array $attempt, array $answers, string $reason): array
{
    return attempt_write_transaction($pdo, (int)$attempt['id'], function(array $fresh) use ($pdo,$attempt,$answers,$reason) {
        if ($fresh['status'] !== 'in_progress') return ['result'=>stored_attempt_result($pdo,$fresh),'saved'=>0];
        $fresh['time_limit_minutes'] = $attempt['time_limit_minutes'];
        $expired = finalize_expired_attempt($pdo,$fresh);
        if ($expired !== null) return ['result'=>$expired,'saved'=>0];
        $saved = save_attempt_answers_snapshot($pdo,(int)$fresh['id'],$answers);
        $result = finalize_attempt($pdo,(int)$fresh['id'],$reason,null,null,true);
        return ['result'=>$result,'saved'=>$saved];
    });
}

function finalize_attempt(PDO $pdo, int $attemptId, ?string $reason = null, ?string $finishedAt=null, ?string $staleCutoff=null, bool $onlyInProgress=false): array
{
    if ($onlyInProgress && !$pdo->inTransaction()) {
        return attempt_write_transaction($pdo, $attemptId, fn(array $row) => finalize_attempt($pdo,$attemptId,$reason,$finishedAt,$staleCutoff,true));
    }
    if ($onlyInProgress) {
        $stmt=$pdo->prepare('SELECT * FROM attempts WHERE id=?');
        $stmt->execute([$attemptId]);
        $fresh=$stmt->fetch();
        if (!$fresh) return ['attempt_id'=>$attemptId,'finalized_now'=>false];
        if ($fresh['status'] !== 'in_progress' || ($staleCutoff!==null && (string)($fresh['last_seen_at'] ?: $fresh['started_at']) >= $staleCutoff)) {
            return stored_attempt_result($pdo,$fresh);
        }
    }
    // Never trust a stale score stored by an older grading implementation.
    // Recalculate every saved answer from its actual value before the total.
    regrade_attempt_answers($pdo, $attemptId);

    $attemptQuestionIds = attempt_question_ids($pdo, $attemptId);
    if ($attemptQuestionIds) {
        $placeholders = implode(',', array_fill(0, count($attemptQuestionIds), '?'));
        $stmt = $pdo->prepare(
            'SELECT COALESCE(SUM(points), 0)
             FROM questions
             WHERE id IN (' . $placeholders . ')'
        );
        $stmt->execute($attemptQuestionIds);
        $maxScore = (float)$stmt->fetchColumn();
    } else {
        $maxScore = 0.0;
    }

    $stmt = $pdo->prepare(
        'SELECT COALESCE(SUM(score), 0) AS total_score,
                COALESCE(MAX(needs_review), 0) AS needs_review
         FROM answers
         WHERE attempt_id = :attempt_id'
    );
    $stmt->execute(['attempt_id' => $attemptId]);
    $row = $stmt->fetch();
    $score = (float)($row['total_score'] ?? 0);
    $needsReview = (int)($row['needs_review'] ?? 0);

    $percent = $maxScore > 0 ? round(($score / $maxScore) * 100, 2) : 0.0;
    $assignmentStmt = $pdo->prepare('SELECT assignment_id FROM attempts WHERE id = :attempt_id LIMIT 1');
    $assignmentStmt->execute(['attempt_id' => $attemptId]);
    $assignmentId = (int)($assignmentStmt->fetchColumn() ?: 0);
    $grade = $assignmentId > 0
        ? grade_from_percent_for_assignment($pdo, $assignmentId, $percent)
        : grade_from_percent($percent);
    $status = $needsReview ? 'needs_review' : 'submitted';

    $guard=$onlyInProgress ? ' AND status = \'in_progress\'' : '';
    if($staleCutoff!==null)$guard.=' AND COALESCE(last_seen_at,started_at) < :stale_cutoff';
    $stmt = $pdo->prepare(
        'UPDATE attempts
         SET submitted_at = COALESCE(submitted_at, :finished_at, CURRENT_TIMESTAMP),
             score = :score,
             max_score = :max_score,
             percent = :percent,
             grade = :grade,
             status = :status,
             termination_reason = COALESCE(:termination_reason, termination_reason),
             last_seen_at = CURRENT_TIMESTAMP
         WHERE id = :attempt_id'.$guard
    );
    $params=[
        'finished_at'=>$finishedAt,
        'score' => $score,
        'max_score' => $maxScore,
        'percent' => $percent,
        'grade' => $grade,
        'status' => $status,
        'termination_reason' => $reason,
        'attempt_id' => $attemptId,
    ];
    if($staleCutoff!==null)$params['stale_cutoff']=$staleCutoff;
    $stmt->execute($params);
    if($onlyInProgress&&$stmt->rowCount()===0)return ['attempt_id'=>$attemptId,'finalized_now'=>false];

    return [
        'finalized_now'=>true,
        'attempt_id' => $attemptId,
        'score' => $score,
        'max_score' => $maxScore,
        'percent' => $percent,
        'grade' => $grade,
        'status' => $status,
        'termination_reason' => $reason,
    ];
}


function variant_label_from_index(int $index): string
{
    $labels = ['A', 'B', 'C', 'D'];
    return $labels[max(0, min(3, $index))] ?? 'A';
}

function deterministic_variant_order(array $values, string $seed): array
{
    $decorated = [];
    foreach (array_values($values) as $position => $value) {
        $decorated[] = [
            'value' => $value,
            'hash' => hash('sha256', $seed . '|' . (string)$position . '|' . (string)$value),
        ];
    }

    usort($decorated, static fn(array $a, array $b): int => strcmp($a['hash'], $b['hash']));
    return array_values(array_map(static fn(array $row) => $row['value'], $decorated));
}

function variant_permutation(array $values, string $seed, int $variantIndex): array
{
    $base = deterministic_variant_order($values, $seed);
    $count = count($base);
    if ($count <= 1 || $variantIndex <= 0) {
        return $base;
    }

    $round = intdiv($variantIndex, $count);
    $shift = $variantIndex % $count;
    if ($shift > 0) {
        $base = array_merge(array_slice($base, $shift), array_slice($base, 0, $shift));
    }
    if ($round % 2 === 1) {
        $base = array_reverse($base);
    }

    return array_values($base);
}

function variant_scrambled_order(array $values, string $seed, bool $avoidOriginal = false): array
{
    $original = array_values($values);
    if (count($original) <= 1) return $original;

    $shuffled = deterministic_variant_order($original, $seed);

    // For chronology/order questions the initial state must never accidentally
    // equal the correct answer. If the deterministic shuffle lands on the
    // original order, rotate it by one position.
    if ($avoidOriginal && $shuffled === $original) {
        $shuffled = array_merge(array_slice($shuffled, 1), array_slice($shuffled, 0, 1));
    }

    return array_values($shuffled);
}


function matching_alignment_count(array $leftOrder, array $rightOrder, array $pairs): int
{
    $count = min(count($leftOrder), count($rightOrder));
    $aligned = 0;

    for ($index = 0; $index < $count; $index++) {
        $leftKey = (string)$leftOrder[$index];
        $rightKey = (string)$rightOrder[$index];
        if (isset($pairs[$leftKey]) && (string)$pairs[$leftKey] === $rightKey) {
            $aligned++;
        }
    }

    return $aligned;
}

function matching_misaligned_right_order(
    array $leftOrder,
    array $rightValues,
    array $pairs,
    string $seed
): array {
    $rightValues = array_values(array_map('strval', $rightValues));
    if (count($rightValues) <= 1) return $rightValues;

    $base = variant_scrambled_order($rightValues, $seed, false);
    $count = count($base);
    $best = $base;
    $bestScore = matching_alignment_count($leftOrder, $best, $pairs);
    $bestIsOriginal = ($best === $rightValues);
    $bestTie = hash('sha256', $seed . '|base|' . implode('|', $best));

    foreach ([false, true] as $reverse) {
        $source = $reverse ? array_reverse($base) : $base;
        for ($shift = 0; $shift < $count; $shift++) {
            $candidate = $shift > 0
                ? array_merge(array_slice($source, $shift), array_slice($source, 0, $shift))
                : $source;
            $score = matching_alignment_count($leftOrder, $candidate, $pairs);
            $candidateIsOriginal = ($candidate === $rightValues);
            $tie = hash('sha256', $seed . '|' . ($reverse ? 'r' : 'f') . '|' . $shift . '|' . implode('|', $candidate));

            $preferCandidate =
                $score < $bestScore
                || (
                    $score === $bestScore
                    && $bestIsOriginal
                    && !$candidateIsOriginal
                )
                || (
                    $score === $bestScore
                    && $bestIsOriginal === $candidateIsOriginal
                    && strcmp($tie, $bestTie) < 0
                );

            if ($preferCandidate) {
                $best = array_values($candidate);
                $bestScore = $score;
                $bestIsOriginal = $candidateIsOriginal;
                $bestTie = $tie;
            }
        }
    }

    return array_values($best);
}

function build_attempt_variant(PDO $pdo, int $assignmentId, int $studentId): array
{
    // A student's variant is deterministic for the assignment, so reconnects
    // and retries keep the same order while neighbouring students receive a
    // different sequence. This reduces copying without making recovery unsafe.
    $seed = 'assignment:' . $assignmentId . '|student:' . $studentId;

    $stmt = $pdo->prepare(
        'SELECT id, type, interaction_type, settings_json
         FROM questions
         WHERE assignment_id = :assignment_id
           AND is_active = 1
         ORDER BY position, id'
    );
    $stmt->execute(['assignment_id' => $assignmentId]);
    $questionRows = $stmt->fetchAll();

    $canonicalQuestionOrder = array_map('intval', array_column($questionRows, 'id'));
    $questionOrder = variant_scrambled_order(
        $canonicalQuestionOrder,
        $seed . '|questions',
        count($canonicalQuestionOrder) > 1
    );

    $questionMeta = [];
    foreach ($questionRows as $row) {
        $questionId = (int)$row['id'];
        $interaction = (string)($row['interaction_type'] ?: $row['type']);
        if ($interaction === 'ordering') $interaction = 'order';
        if ($interaction === 'short_answer' || $interaction === 'image_answer') $interaction = 'text';

        $settings = json_decode((string)($row['settings_json'] ?? ''), true);
        $questionMeta[$questionId] = [
            'interaction' => $interaction,
            'settings' => is_array($settings) ? $settings : [],
        ];
    }

    $optionOrder = [];
    if ($canonicalQuestionOrder) {
        $stmt = $pdo->prepare(
            'SELECT qo.question_id, qo.id
             FROM question_options qo
             JOIN questions q ON q.id = qo.question_id
             WHERE q.assignment_id = :assignment_id
               AND q.is_active = 1
             ORDER BY q.position, q.id, qo.position, qo.id'
        );
        $stmt->execute(['assignment_id' => $assignmentId]);
        foreach ($stmt->fetchAll() as $row) {
            $questionId = (string)(int)$row['question_id'];
            if (!isset($optionOrder[$questionId])) {
                $optionOrder[$questionId] = [];
            }
            $optionOrder[$questionId][] = (int)$row['id'];
        }

        foreach ($optionOrder as $questionId => $optionIds) {
            $optionOrder[$questionId] = variant_scrambled_order(
                $optionIds,
                $seed . '|options:' . $questionId,
                count($optionIds) > 1
            );
        }
    }

    $structuredOrder = [];
    foreach ($questionMeta as $questionId => $meta) {
        $interaction = (string)$meta['interaction'];
        $settings = (array)$meta['settings'];
        $key = (string)$questionId;

        if ($interaction === 'order' && is_array($settings['items'] ?? null)) {
            $itemKeys = array_map('strval', array_keys($settings['items']));
            $structuredOrder[$key] = [
                'items' => variant_scrambled_order(
                    $itemKeys,
                    $seed . '|order:' . $questionId,
                    true
                ),
            ];
        } elseif ($interaction === 'matching') {
            $left = is_array($settings['left'] ?? null) ? array_map('strval', array_keys($settings['left'])) : [];
            $right = is_array($settings['right'] ?? null) ? array_map('strval', array_keys($settings['right'])) : [];
            $pairs = is_array($settings['pairs'] ?? null) ? $settings['pairs'] : [];
            $leftOrder = variant_scrambled_order(
                $left,
                $seed . '|matching-left:' . $questionId,
                count($left) > 1
            );
            $rightOrder = matching_misaligned_right_order(
                $leftOrder,
                $right,
                $pairs,
                $seed . '|matching-right:' . $questionId
            );
            $structuredOrder[$key] = [
                'left' => $leftOrder,
                'right' => $rightOrder,
            ];
        }
    }

    $variantIndex = (int)(hexdec(substr(hash('sha256', $seed), 0, 8)) % 4);

    return [
        'variant_index' => $variantIndex,
        'variant_label' => variant_label_from_index($variantIndex),
        'question_order_json' => json_encode($questionOrder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'option_order_json' => json_encode($optionOrder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'structured_order_json' => json_encode($structuredOrder, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
}
function decoded_json_array(?string $json): array
{
    if ($json === null || trim($json) === '') {
        return [];
    }
    $decoded = json_decode($json, true);
    return is_array($decoded) ? $decoded : [];
}
