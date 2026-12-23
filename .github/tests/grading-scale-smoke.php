<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/api/bootstrap.php';

function grading_scale_assert(bool $condition, string $message): void
{
    if ($condition) return;
    fwrite(STDERR, "Grading scale smoke failed: {$message}\n");
    exit(1);
}

$defaults = default_grade_scale();
grading_scale_assert($defaults === [
    'grade_5_min' => 85,
    'grade_4_min' => 71,
    'grade_3_min' => 50,
], 'default thresholds are not 85/71/50');

$cases = [
    [0, '2'],
    [49.99, '2'],
    [50, '3'],
    [70.99, '3'],
    [71, '4'],
    [84.99, '4'],
    [85, '5'],
    [100, '5'],
];
foreach ($cases as [$percent, $expected]) {
    grading_scale_assert(
        grade_from_percent((float)$percent) === $expected,
        "default grade mismatch at {$percent}%"
    );
}

$custom = ['grade_5_min' => 92, 'grade_4_min' => 78, 'grade_3_min' => 60];
grading_scale_assert(grade_from_percent(59.9, $custom) === '2', 'custom 2 boundary broken');
grading_scale_assert(grade_from_percent(60, $custom) === '3', 'custom 3 boundary broken');
grading_scale_assert(grade_from_percent(78, $custom) === '4', 'custom 4 boundary broken');
grading_scale_assert(grade_from_percent(92, $custom) === '5', 'custom 5 boundary broken');

require dirname(__DIR__,2).'/api/results/_helpers.php';
$pdo=new PDO('sqlite::memory:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec('CREATE TABLE schools(id INTEGER PRIMARY KEY,grade_5_min INTEGER,grade_4_min INTEGER,grade_3_min INTEGER);CREATE TABLE assignments(id INTEGER PRIMARY KEY, school_id INTEGER);CREATE TABLE attempts (grade TEXT,published_grade TEXT,score REAL,max_score REAL,percent REAL,published_score REAL,published_percent REAL);INSERT INTO schools VALUES(123,92,78,60);INSERT INTO assignments VALUES(1,123)');
$stored = ['assignment_id'=>1,'score'=>8.5,'max_score'=>10,'percent'=>85,'grade'=>'5','published_score'=>null];
grading_scale_assert(result_display_payload($stored,$pdo)['grade']==='4','historical automatic grade must use current school scale');
$pdo->exec("INSERT INTO attempts VALUES('5',NULL,8.5,10,85,NULL,NULL),('2','3',8.5,10,85,9.5,95)");
$projection=attempt_result_grade_sql($custom);
$grades=$pdo->query("SELECT $projection AS grade FROM attempts AS at ORDER BY rowid")->fetchAll(PDO::FETCH_COLUMN);
grading_scale_assert(array_map('strval',$grades)===['4','3'],'aggregate SQL must match individual historical/override grades');
$stored['published_score']=9.5; $stored['published_percent']=95; $stored['published_grade']='3';
grading_scale_assert(result_display_payload($stored,$pdo)['grade']==='3','published teacher correction must prevail identically in all views');
$stored['school_id']=123;
grading_scale_assert(attempt_result_grade($pdo,$stored,true)==='4','joined scale must grade the original result independently');
grading_scale_assert(attempt_result_grade($pdo,$stored)==='3','joined scale lost explicit correction');
$sameSecond = [
    'manual_score'=>9.5, 'manual_grade'=>'3', 'manual_comment'=>'',
    'published_score'=>9.5, 'published_grade'=>'3', 'published_comment'=>null,
    'manual_updated_at'=>'2026-01-01 10:00:00', 'result_published_at'=>'2026-01-01 10:00:00',
];
grading_scale_assert(!result_has_unpublished_draft($sameSecond),'published draft reappeared');
$sameSecond['manual_grade']='4';
grading_scale_assert(result_has_unpublished_draft($sameSecond),'same-second edit lost');

$root = dirname(__DIR__, 2);
$settings = file_get_contents($root . '/api/school/settings.php');
$scaleApi = file_get_contents($root . '/api/school/grading-scale.php');
$app = file_get_contents($root . '/app.js');
$index = file_get_contents($root . '/index.html');
$analytics = file_get_contents($root . '/api/results/analytics.php');
$dashboard = file_get_contents($root . '/api/teacher/dashboard.php');

foreach ([
    'settings' => $settings,
    'scaleApi' => $scaleApi,
    'app' => $app,
    'index' => $index,
    'analytics' => $analytics,
    'dashboard' => $dashboard,
] as $name => $source) {
    grading_scale_assert(is_string($source), "cannot read {$name}");
}

grading_scale_assert(
    str_contains($settings, 'INVALID_GRADE_SCALE')
        && str_contains($settings, 'grade_5_min')
        && str_contains($settings, 'grade_4_min')
        && str_contains($settings, 'grade_3_min'),
    'school settings do not validate configurable grade thresholds'
);
grading_scale_assert(
    str_contains($scaleApi, "require_user(['admin', 'teacher', 'student'])")
        && str_contains($scaleApi, 'school_grade_scale'),
    'read-only school grade scale endpoint is missing'
);
grading_scale_assert(
    str_contains($index, 'id="gradeScaleSettingsForm"')
        && str_contains($index, 'id="gradeScale5Min"')
        && str_contains($index, 'id="gradeScale4Min"')
        && str_contains($index, 'id="gradeScale3Min"'),
    'grade scale admin controls are missing'
);
grading_scale_assert(
    str_contains($app, 'currentGradeScale.grade_5_min')
        && str_contains($app, 'currentGradeScale.grade_4_min')
        && str_contains($app, 'currentGradeScale.grade_3_min')
        && str_contains($app, './api/school/grading-scale.php'),
    'frontend does not use the current school grade scale'
);
grading_scale_assert(
    str_contains($analytics, 'attempt_result_grade_sql(')
        && !str_contains($analytics, '>= 90 THEN 5')
        && !str_contains($analytics, '>= 75 THEN 4'),
    'leaderboard analytics still uses the old hard-coded scale'
);
grading_scale_assert(
    str_contains($dashboard, 'attempt_result_grade_sql(')
        && !str_contains($dashboard, '>= 90 THEN 5')
        && !str_contains($dashboard, '>= 75 THEN 4'),
    'teacher dashboard still uses the old hard-coded scale'
);

echo "Configurable grading scale smoke OK\n";
