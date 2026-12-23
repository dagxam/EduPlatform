<?php
declare(strict_types=1);

$root = dirname(__DIR__, 2);

function security_assert(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "Security smoke failed: {$message}\n");
    exit(1);
}

function security_read(string $path): string
{
    $content = file_get_contents($path);
    security_assert(is_string($content), 'cannot read ' . $path);
    return $content;
}

$attemptQuestions = security_read($root . '/api/attempts/questions.php');
security_assert(
    str_contains($attemptQuestions, "(string)\$attempt['status'] !== 'in_progress'"),
    'students must not retrieve completed test questions'
);

$resultReview = security_read($root . '/api/results/review.php');
security_assert(
    str_contains($resultReview, "require_user(['admin', 'teacher'])")
        && !str_contains($resultReview, "require_user(['admin', 'teacher', 'student'])"),
    'completed answer review must remain staff-only'
);

$bootstrap = security_read($root . '/api/bootstrap.php');
security_assert(
    !str_contains($bootstrap, "HTTP_USER_AGENT") || !preg_match(
        '/function\s+throttle_key[\s\S]*?HTTP_USER_AGENT[\s\S]*?\}/',
        $bootstrap
    ),
    'login throttle must not be bypassable by rotating User-Agent'
);

security_assert(
    str_contains($bootstrap, 'REQUEST_TOO_LARGE')
        && str_contains($bootstrap, 'CONTENT_LENGTH')
        && str_contains($bootstrap, '8388608'),
    'JSON request bodies must remain size-limited'
);
security_assert(
    str_contains($bootstrap, 'automatic_backup_allowed_for_request')
        && str_contains($bootstrap, "'/api/teacher/'")
        && str_contains($bootstrap, "'/api/assignments/'")
        && !preg_match(
            '/automatic_backup_allowed_for_request[\s\S]*?\/api\/attempts\//',
            $bootstrap
        ),
    'automatic backups must only be allowed on staff-side request paths'
);

$attemptStart = security_read($root . '/api/attempts/start.php');
security_assert(
    str_contains($attemptStart, 'FOR UPDATE')
        && str_contains($attemptStart, 'beginTransaction'),
    'attempt start must serialize concurrent sessions for the same student'
);

$health = security_read($root . '/api/health.php');
security_assert(
    !str_contains($health, 'PHP_VERSION'),
    'public health endpoint must not disclose exact PHP version'
);

$resetRequest = security_read($root . '/api/auth/request-password-reset.php');
security_assert(
    str_contains($resetRequest, "/login.html#reset="),
    'password reset token must be placed in URL fragment'
);

$importFile = security_read($root . '/api/assignments/import-file.php');
security_assert(
    str_contains($importFile, '$signatureValid = match ($extension)'),
    'assignment uploads must validate real file signatures'
);

$importParser = security_read($root . '/api/assignments/_import_parser.php');
security_assert(
    str_contains($importParser, '@gzuncompress((string)$stream, 8 * 1024 * 1024)')
        && str_contains($importParser, '$inflatedBytes'),
    'PDF decompression must be bounded'
);

$htaccess = security_read($root . '/.htaccess');
security_assert(
    str_contains($htaccess, 'Content-Security-Policy')
        && str_contains($htaccess, 'X-Frame-Options')
        && str_contains($htaccess, 'X-Content-Type-Options'),
    'browser hardening headers must remain configured'
);



$liveExecution = security_read($root . '/api/attempts/live.php');
security_assert(
    str_contains($liveExecution, "require_user(['admin', 'teacher'])")
        && !str_contains($liveExecution, "require_user(['admin', 'teacher', 'student'])"),
    'live execution monitor must remain staff-only'
);
security_assert(
    str_contains($liveExecution, 'at.status = "in_progress"')
        && str_contains($liveExecution, '$activeWindowSeconds = 90'),
    'live execution monitor must show only fresh active attempts'
);

$appJs = security_read($root . '/app.js');
security_assert(
    str_contains($appJs, "const studentViews = new Set(['student-dashboard', 'student-tasks', 'student-results'])")
        && str_contains($appJs, "currentUser?.role === 'student' && !studentViews.has(id)")
        && str_contains($appJs, "document.body.classList.toggle('student-session', student)"),
    'student UI must not navigate into staff/admin views'
);

$styles = security_read($root . '/styles.css');
security_assert(
    str_contains($styles, 'body.student-session .student-forbidden-view')
        && str_contains($styles, 'body.student-session .admin-only')
        && str_contains($styles, 'body.student-session .platform-admin-only'),
    'student session must hide administrative controls defensively'
);

foreach (['storage','database'] as $dir) {
    $rules = security_read($root.'/'.$dir.'/.htaccess');
    security_assert(preg_match('/^\s*Require all denied\s*$/m', $rules) === 1,
        'private directory must have a standalone deny rule: '.$dir);
}


$assignmentCreate = security_read($root . '/api/assignments/create.php');
security_assert(
    str_contains($assignmentCreate, "require_user(['admin', 'teacher'])"),
    'student assignment creation must stay blocked on the server'
);

$assignmentImport = security_read($root . '/api/assignments/import-file.php');
security_assert(
    str_contains($assignmentImport, "require_user(['admin', 'teacher'])"),
    'student assignment file import must stay blocked on the server'
);

security_assert(str_contains(security_read($root.'/api/auth/login.php'),"throttle_check('staff_login_ip'"),'staff IP-wide throttle missing');
security_assert(str_contains(security_read($root.'/api/student/login.php'),"throttle_check('student_login_ip'"),'student IP-wide throttle missing');
security_assert(str_contains(security_read($root.'/api/profile/upload-avatar.php'),'16000000'),'avatar pixel limit missing');
security_assert(str_contains(security_read($root.'/api/subscription/yookassa-webhook.php'),'$claim->rowCount()===1'),'payment activation must be atomically claimed');

require_once $root.'/api/backups/_helpers.php';
foreach (['ai-config.php','yookassa-config.php','db-config.php.tmp','mysql-migration.json',
          'backups/old.zip','eduplatform.sqlite','avatars/.htaccess','question-assets/file.php'] as $name) {
    security_assert(!backup_is_asset_path($name), 'non-asset selected by backup');
}
foreach (['avatars/a.png','question-assets/b.jpg','assignment-imports/test.docx'] as $name) {
    security_assert(backup_is_asset_path($name), 'user asset missing from backup');
}

echo "UROVIA security smoke OK\n";
