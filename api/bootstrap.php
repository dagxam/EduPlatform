<?php
declare(strict_types=1);
ini_set('display_errors','0');
ini_set('log_errors','1');
header_remove('X-Powered-By');
// All database timestamps are UTC; browser converts only for display.
date_default_timezone_set('UTC');

$secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');

ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('urovia_session');

session_set_cookie_params([
    'lifetime' => 0,
    'path' => '/',
    'secure' => $secure,
    'httponly' => true,
    'samesite' => 'Lax',
]);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: same-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
if ($secure) {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains');
}

function enforce_same_origin(): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if (!in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        return;
    }

    $fetchSite = strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''));
    if ($fetchSite === 'cross-site') {
        json_response(['ok' => false, 'error' => 'Запрос отклонён системой безопасности.'], 403);
    }

    $host = strtolower((string)($_SERVER['HTTP_HOST'] ?? ''));
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '') {
        $originHost = strtolower((string)(parse_url($origin, PHP_URL_HOST) ?? ''));
        $originPort = parse_url($origin, PHP_URL_PORT);
        $requestHost = preg_replace('/:\\d+$/', '', $host) ?? $host;
        if ($originHost === '' || $originHost !== $requestHost) {
            json_response(['ok' => false, 'error' => 'Запрос отклонён системой безопасности.'], 403);
        }
        return;
    }

    $referer = (string)($_SERVER['HTTP_REFERER'] ?? '');
    if ($referer !== '') {
        $refererHost = strtolower((string)(parse_url($referer, PHP_URL_HOST) ?? ''));
        $requestHost = preg_replace('/:\\d+$/', '', $host) ?? $host;
        if ($refererHost === '' || $refererHost !== $requestHost) {
            json_response(['ok' => false, 'error' => 'Запрос отклонён системой безопасности.'], 403);
        }
    }
}

enforce_same_origin();

require_once __DIR__ . '/backups/_helpers.php';

function privacy_policy_version(): string
{
    return '2026-11-27';
}

function privacy_consent_version(): string
{
    return '2026-11-27';
}

function privacy_truthy(mixed $value): bool
{
    if (is_bool($value)) return $value;
    if (is_int($value) || is_float($value)) return (int)$value === 1;
    return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
}

function require_privacy_confirmation(
    array $data,
    string $field,
    string $message = 'Необходимо подтвердить законное основание обработки персональных данных.'
): void {
    if (!privacy_truthy($data[$field] ?? null)) {
        json_response([
            'ok' => false,
            'error' => $message,
            'code' => 'PRIVACY_CONFIRMATION_REQUIRED',
        ], 422);
    }
}

function privacy_audit_metadata(string $basis): array
{
    static $hashes = null;
    if ($hashes === null) {
        $root = dirname(__DIR__);
        $policyPath = $root . DIRECTORY_SEPARATOR . 'privacy-policy.html';
        $consentPath = $root . DIRECTORY_SEPARATOR . 'personal-data-consent.html';
        $hashes = [
            'privacy_policy_sha256' => is_file($policyPath) ? (string)hash_file('sha256', $policyPath) : null,
            'privacy_consent_sha256' => is_file($consentPath) ? (string)hash_file('sha256', $consentPath) : null,
        ];
    }

    return [
        'privacy_basis' => $basis,
        'privacy_policy_version' => privacy_policy_version(),
        'privacy_consent_version' => privacy_consent_version(),
        'privacy_policy_sha256' => $hashes['privacy_policy_sha256'],
        'privacy_consent_sha256' => $hashes['privacy_consent_sha256'],
        'privacy_source_path' => (string)($_SERVER['SCRIPT_NAME'] ?? ''),
    ];
}

function json_response(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (PHP_SAPI !== 'cli') {
    set_exception_handler(static function (Throwable $error): void {
        error_log(
            '[UROVIA] Unhandled exception: ' . get_class($error) .
            ' in ' . basename($error->getFile()) . ':' . $error->getLine()
        );

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'error' => 'Внутренняя ошибка сервера. Повторите попытку.',
            'code' => 'INTERNAL_SERVER_ERROR',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    });

    register_shutdown_function(static function (): void {
        $error = error_get_last();
        if (!$error || !in_array((int)$error['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true)) {
            return;
        }

        error_log(
            '[UROVIA] Fatal error type ' . (int)$error['type'] .
            ' in ' . basename((string)($error['file'] ?? '')) . ':' . (int)($error['line'] ?? 0)
        );

        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        http_response_code(500);
        echo json_encode([
            'ok' => false,
            'error' => 'Внутренняя ошибка сервера. Повторите попытку.',
            'code' => 'FATAL_SERVER_ERROR',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    });
}

function maintenance_flag_path(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'maintenance.flag';
}

function enforce_maintenance_mode(): void
{
    if (PHP_SAPI === 'cli' || !is_file(maintenance_flag_path())) {
        return;
    }

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if (
        str_ends_with($script, '/api/database/migrate.php') ||
        str_ends_with($script, '/api/database/migrate-machine.php')
    ) {
        return;
    }

    json_response([
        'ok' => false,
        'error' => 'UROVIA выполняет техническое обслуживание базы данных. Повторите запрос через несколько минут.',
        'code' => 'MAINTENANCE_MODE',
    ], 503);
}

enforce_maintenance_mode();

function read_json_body(int $maxBytes = 8388608): array
{
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($contentLength > $maxBytes) {
        json_response([
            'ok' => false,
            'error' => 'Запрос слишком большой.',
            'code' => 'REQUEST_TOO_LARGE',
        ], 413);
    }

    $raw = file_get_contents('php://input', false, null, 0, $maxBytes + 1);
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    if (strlen($raw) > $maxBytes) {
        json_response([
            'ok' => false,
            'error' => 'Запрос слишком большой.',
            'code' => 'REQUEST_TOO_LARGE',
        ], 413);
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        json_response(['ok' => false, 'error' => 'Некорректный JSON.'], 400);
    }

    return $data;
}

function database_config_path(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'db-config.php';
}

function database_runtime_config(): ?array
{
    $path = database_config_path();
    if (!is_file($path)) {
        return null;
    }

    $config = require $path;
    if (!is_array($config) || ($config['driver'] ?? '') !== 'mysql') {
        return null;
    }

    return $config;
}

function db_driver(PDO $pdo): string
{
    return strtolower((string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME));
}

function db_is_mysql(PDO $pdo): bool
{
    return db_driver($pdo) === 'mysql';
}

function db_insert_ignore_prefix(PDO $pdo): string
{
    return db_is_mysql($pdo) ? 'INSERT IGNORE' : 'INSERT OR IGNORE';
}

function db_upsert_clause(PDO $pdo, array $conflictColumns, array $updateColumns): string
{
    $safe = static function (string $name): string {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
            throw new InvalidArgumentException('Некорректное имя поля базы данных.');
        }
        return $name;
    };

    $conflictColumns = array_values(array_map($safe, $conflictColumns));
    $updateColumns = array_values(array_map($safe, $updateColumns));

    if (db_is_mysql($pdo)) {
        return ' ON DUPLICATE KEY UPDATE ' . implode(', ', array_map(
            static fn(string $column): string => $column . ' = VALUES(' . $column . ')',
            $updateColumns
        ));
    }

    return ' ON CONFLICT(' . implode(', ', $conflictColumns) . ') DO UPDATE SET ' . implode(', ', array_map(
        static fn(string $column): string => $column . ' = excluded.' . $column,
        $updateColumns
    ));
}

function mysql_schema_version(): string
{
    return '2';
}

function mysql_column_exists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1
         FROM information_schema.columns
         WHERE table_schema = DATABASE()
           AND table_name = :table_name
           AND column_name = :column_name
         LIMIT 1'
    );
    $stmt->execute([
        'table_name' => $table,
        'column_name' => $column,
    ]);
    return (bool)$stmt->fetchColumn();
}

function mysql_add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void
{
    $safe = static function (string $name): string {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
            throw new InvalidArgumentException('Некорректное имя поля базы данных.');
        }
        return $name;
    };

    $table = $safe($table);
    $column = $safe($column);
    if (!preg_match('/^[a-zA-Z0-9_ (),]+$/', $definition)) {
        throw new InvalidArgumentException('Некорректное определение поля базы данных.');
    }

    if (!mysql_column_exists($pdo, $table, $column)) {
        $pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
    }
}

function mysql_index_exists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare(
        'SELECT 1
         FROM information_schema.statistics
         WHERE table_schema = DATABASE()
           AND table_name = :table_name
           AND index_name = :index_name
         LIMIT 1'
    );
    $stmt->execute([
        'table_name' => $table,
        'index_name' => $index,
    ]);
    return (bool)$stmt->fetchColumn();
}

function mysql_add_index_if_missing(PDO $pdo, string $table, string $index, string $columns): void
{
    $safe = static function (string $name): string {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $name)) {
            throw new InvalidArgumentException('Некорректное имя индекса базы данных.');
        }
        return $name;
    };

    $table = $safe($table);
    $index = $safe($index);
    if (!preg_match('/^[a-zA-Z0-9_, ()]+$/', $columns)) {
        throw new InvalidArgumentException('Некорректный список полей индекса.');
    }

    if (!mysql_index_exists($pdo, $table, $index)) {
        $pdo->exec('ALTER TABLE ' . $table . ' ADD INDEX ' . $index . ' (' . $columns . ')');
    }
}

function mysql_apply_runtime_migrations(PDO $pdo): void
{
    require_once __DIR__.'/connection/_helpers.php';
    connection_requests_schema($pdo);
    mysql_add_column_if_missing($pdo, 'users', 'recurring_refused_at', 'DATETIME NULL');
    mysql_add_column_if_missing($pdo, 'schools', 'grade_5_min', 'INT NOT NULL DEFAULT 85');
    mysql_add_column_if_missing($pdo, 'schools', 'grade_4_min', 'INT NOT NULL DEFAULT 71');
    mysql_add_column_if_missing($pdo, 'schools', 'grade_3_min', 'INT NOT NULL DEFAULT 50');
    mysql_add_column_if_missing($pdo, 'questions', 'is_active', 'TINYINT NOT NULL DEFAULT 1');
    mysql_add_column_if_missing($pdo, 'questions', 'revision_of_id', 'BIGINT UNSIGNED NULL');

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS assignment_students (
            assignment_id BIGINT UNSIGNED NOT NULL,
            student_id BIGINT UNSIGNED NOT NULL,
            time_limit_minutes INT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (assignment_id, student_id),
            KEY idx_assignment_students_student (student_id, assignment_id),
            CONSTRAINT fk_assignment_students_assignment
                FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
            CONSTRAINT fk_assignment_students_student
                FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    mysql_add_index_if_missing(
        $pdo,
        'questions',
        'idx_questions_assignment_active_position',
        'assignment_id, is_active, position, id'
    );

    mysql_add_index_if_missing(
        $pdo,
        'attempts',
        'idx_attempts_assignment_student_status_id',
        'assignment_id, student_id, status, id'
    );
    mysql_add_index_if_missing(
        $pdo,
        'audit_log',
        'idx_audit_log_entity_event',
        'entity_type, entity_id, event_type, id'
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS library_reactions (
            library_item_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            liked TINYINT NOT NULL DEFAULT 0,
            rating TINYINT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (library_item_id, user_id),
            KEY idx_library_reactions_item (library_item_id, liked, rating),
            CONSTRAINT fk_library_reactions_item
                FOREIGN KEY (library_item_id) REFERENCES library_items(id) ON DELETE CASCADE,
            CONSTRAINT fk_library_reactions_user
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS user_subscriptions (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            plan_code VARCHAR(32) NOT NULL DEFAULT 'basic',
            status VARCHAR(32) NOT NULL DEFAULT 'inactive',
            starts_at DATETIME NULL,
            ends_at DATETIME NULL,
            trial_ends_at DATETIME NULL,
            auto_renew TINYINT NOT NULL DEFAULT 0,
            billing_period VARCHAR(16) NULL,
            payment_provider VARCHAR(64) NULL,
            provider_customer_id VARCHAR(191) NULL,
            provider_payment_method_id VARCHAR(191) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_user_subscriptions_user (user_id),
            CONSTRAINT fk_user_subscriptions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS subscription_usage_monthly (
            user_id BIGINT UNSIGNED NOT NULL,
            period_key CHAR(7) NOT NULL,
            ai_generations INT NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, period_key),
            CONSTRAINT fk_subscription_usage_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS payment_orders (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NOT NULL,
            plan_code VARCHAR(32) NOT NULL,
            billing_period VARCHAR(16) NOT NULL,
            amount_minor BIGINT NOT NULL,
            currency CHAR(3) NOT NULL DEFAULT 'RUB',
            provider VARCHAR(64) NOT NULL,
            provider_payment_id VARCHAR(191) NULL,
            status VARCHAR(32) NOT NULL DEFAULT 'created',
            idempotence_key CHAR(64) NOT NULL,
            checkout_url TEXT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            paid_at DATETIME NULL,
            PRIMARY KEY (id),
            UNIQUE KEY uq_payment_orders_idempotence (idempotence_key),
            KEY idx_payment_orders_user (user_id, created_at),
            CONSTRAINT fk_payment_orders_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );


    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS subscription_admin_grants (
            user_id BIGINT UNSIGNED NOT NULL,
            plan_code VARCHAR(32) NOT NULL,
            starts_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            ends_at DATETIME NULL,
            note VARCHAR(500) NULL,
            assigned_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id),
            KEY idx_subscription_admin_grants_end (ends_at),
            CONSTRAINT fk_subscription_admin_grants_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            CONSTRAINT fk_subscription_admin_grants_admin FOREIGN KEY (assigned_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS site_legal_profile (
            id TINYINT UNSIGNED NOT NULL,
            entity_type VARCHAR(32) NOT NULL DEFAULT 'self_employed',
            legal_name VARCHAR(255) NULL,
            inn VARCHAR(32) NULL,
            ogrn VARCHAR(32) NULL,
            legal_address VARCHAR(500) NULL,
            postal_address VARCHAR(500) NULL,
            phone VARCHAR(64) NULL,
            email VARCHAR(191) NULL,
            support_email VARCHAR(191) NULL,
            tax_note VARCHAR(500) NULL,
            updated_by BIGINT UNSIGNED NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            CONSTRAINT fk_site_legal_profile_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $pdo->exec(
        "INSERT INTO site_legal_profile (id, entity_type, email, support_email)
         VALUES (1, 'self_employed', 'info@urovia.ru', 'info@urovia.ru')
         ON DUPLICATE KEY UPDATE id = VALUES(id)"
    );

    mysql_add_column_if_missing($pdo, 'library_items', 'sale_mode', 'VARCHAR(16) NULL');
    mysql_add_column_if_missing($pdo, 'library_items', 'price_minor', 'BIGINT NOT NULL DEFAULT 0');
    $pdo->exec("UPDATE library_items SET sale_mode = 'free' WHERE sale_mode IS NULL OR sale_mode = ''");
    mysql_add_column_if_missing($pdo, 'payment_orders', 'customer_email', 'VARCHAR(191) NULL');
    mysql_add_column_if_missing($pdo, 'payment_orders', 'receipt_status', 'VARCHAR(32) NULL');
    mysql_add_column_if_missing($pdo, 'payment_orders', 'receipt_reference', 'VARCHAR(500) NULL');
    mysql_add_column_if_missing($pdo, 'payment_orders', 'archived_at', 'DATETIME NULL');
    $pdo->exec("UPDATE payment_orders SET receipt_status = 'pending' WHERE receipt_status IS NULL OR receipt_status = ''");
}

function automatic_backup_allowed_for_request(): bool
{
    if (PHP_SAPI === 'cli') {
        return false;
    }

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    foreach ([
        '/api/teacher/',
        '/api/admin/',
        '/api/school/',
        '/api/assignments/',
        '/api/results/',
        '/api/classes/',
        '/api/subjects/',
        '/api/backups/',
    ] as $prefix) {
        if (str_contains($script, $prefix)) {
            return true;
        }
    }
    return false;
}

function maybe_run_automatic_backup(PDO $pdo): void
{
    if (automatic_backup_allowed_for_request()) {
        backup_maybe_run_daily($pdo);
    }
}

function mysql_apply_schema(PDO $pdo): void
{
    static $applied = false;
    if ($applied) return;

    try {
        $stmt = $pdo->prepare(
            "SELECT meta_value FROM urovia_meta WHERE meta_key = 'schema_version' LIMIT 1"
        );
        $stmt->execute();
        if ((string)($stmt->fetchColumn() ?: '') === mysql_schema_version()) {
            // Keep additive hotfix migrations running even when the base schema version
            // is already current. This lets existing MySQL installations receive
            // newly introduced tables/indexes without a destructive full reimport.
            mysql_apply_runtime_migrations($pdo);
            $applied = true;
            return;
        }
    } catch (Throwable) {
        // First MySQL boot: metadata table does not exist yet.
    }

    $schemaFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.mysql.sql';
    $schema = file_get_contents($schemaFile);
    if ($schema === false) {
        throw new RuntimeException('Не найден файл MySQL-схемы базы данных.');
    }

    $schema = preg_replace('/^\s*--.*$/m', '', $schema) ?? $schema;
    $statements = preg_split('/;\s*(?:\r?\n|$)/', $schema) ?: [];
    foreach ($statements as $statement) {
        $statement = trim($statement);
        if ($statement === '') continue;
        $pdo->exec($statement);
    }

    mysql_apply_runtime_migrations($pdo);

    $stmt = $pdo->prepare(
        "INSERT INTO urovia_meta (meta_key, meta_value, updated_at)
         VALUES ('schema_version', :version, CURRENT_TIMESTAMP)
         ON DUPLICATE KEY UPDATE meta_value = VALUES(meta_value), updated_at = CURRENT_TIMESTAMP"
    );
    $stmt->execute(['version' => mysql_schema_version()]);

    $applied = true;
}

function app_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $storageDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage';
    if (!is_dir($storageDir) && !mkdir($storageDir, 0775, true) && !is_dir($storageDir)) {
        json_response(['ok' => false, 'error' => 'Не удалось создать папку storage.'], 500);
    }

    $runtime = database_runtime_config();
    if ($runtime !== null) {
        if (!extension_loaded('pdo_mysql')) {
            json_response([
                'ok' => false,
                'error' => 'На сервере не включено расширение PDO_MySQL.',
                'code' => 'MYSQL_UNAVAILABLE',
            ], 500);
        }

        $host = trim((string)($runtime['host'] ?? ''));
        $database = trim((string)($runtime['database'] ?? ''));
        $user = (string)($runtime['user'] ?? '');
        $password = (string)($runtime['password'] ?? '');
        $port = max(1, (int)($runtime['port'] ?? 3306));

        if ($host === '' || $database === '' || $user === '') {
            json_response([
                'ok' => false,
                'error' => 'Конфигурация MySQL неполная.',
                'code' => 'MYSQL_CONFIG_INVALID',
            ], 500);
        }

        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';dbname=' . $database . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_TIMEOUT => 15,
        ]);
        $pdo->exec("SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci");
        try {
            $pdo->exec("SET time_zone = '+00:00'");
        } catch (Throwable $e) {
            error_log('[UROVIA] Could not force MySQL UTC timezone: ' . get_class($e));
        }

        mysql_apply_schema($pdo);
        maybe_run_automatic_backup($pdo);
        return $pdo;
    }

    if (!extension_loaded('pdo_sqlite')) {
        json_response([
            'ok' => false,
            'error' => 'На сервере не включено расширение PDO_SQLite.',
            'code' => 'SQLITE_UNAVAILABLE',
        ], 500);
    }

    $databaseFile = $storageDir . DIRECTORY_SEPARATOR . 'eduplatform.sqlite';
    $pdo = new PDO('sqlite:' . $databaseFile, null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    // A whole class can autosave and submit at nearly the same moment.
    // Wait for short-lived write locks instead of failing immediately.
    $pdo->exec('PRAGMA busy_timeout = 15000');
    $pdo->exec('PRAGMA foreign_keys = ON');

    // WAL allows readers and a writer to coexist and is substantially more
    // suitable for classroom concurrency than SQLite's rollback journal.
    try {
        $journalMode = strtolower((string)$pdo->query('PRAGMA journal_mode')->fetchColumn());
        if ($journalMode !== 'wal' && $databaseFile !== ':memory:') {
            $pdo->exec('PRAGMA journal_mode = WAL');
        }
        $pdo->exec('PRAGMA synchronous = NORMAL');
    } catch (Throwable $e) {
        error_log('[UROVIA] SQLite WAL setup skipped: ' . get_class($e));
    }

    $schemaFile = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql';
    $schema = file_get_contents($schemaFile);
    if ($schema === false) {
        json_response(['ok' => false, 'error' => 'Не найден файл схемы базы данных.'], 500);
    }

    $pdo->exec($schema);
    apply_schema_migrations($pdo);
    maybe_run_automatic_backup($pdo);
    return $pdo;
}

function sqlite_column_exists(PDO $pdo, string $table, string $column): bool
{
    $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table) ?? '';
    if ($table === '') {
        return false;
    }

    $rows = $pdo->query('PRAGMA table_info(' . $table . ')')->fetchAll();
    foreach ($rows as $row) {
        if (($row['name'] ?? null) === $column) {
            return true;
        }
    }
    return false;
}

function add_column_if_missing(PDO $pdo, string $table, string $column, string $definition): void
{
    if (sqlite_column_exists($pdo, $table, $column)) {
        return;
    }

    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table) ?? '';
    $safeColumn = preg_replace('/[^a-zA-Z0-9_]/', '', $column) ?? '';
    if ($safeTable === '' || $safeColumn === '') {
        throw new RuntimeException('Некорректная миграция базы данных.');
    }

    $pdo->exec('ALTER TABLE ' . $safeTable . ' ADD COLUMN ' . $safeColumn . ' ' . $definition);
}

function apply_schema_migrations(PDO $pdo): void
{
    require_once __DIR__.'/connection/_helpers.php';
    connection_requests_schema($pdo);
    add_column_if_missing($pdo, 'users', 'is_platform_admin', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'users', 'session_version', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'users', 'recurring_refused_at', 'TEXT');
    add_column_if_missing($pdo, 'users', 'middle_name', 'TEXT');
    add_column_if_missing($pdo, 'users', 'phone', 'TEXT');
    add_column_if_missing($pdo, 'users', 'avatar_name', 'TEXT');
    add_column_if_missing($pdo, 'users', 'login_name', 'TEXT COLLATE NOCASE');
    add_column_if_missing($pdo, 'users', 'must_change_password', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'users', 'credentials_sent_at', 'TEXT');
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_users_login_name
        ON users(login_name)
        WHERE login_name IS NOT NULL");
    add_column_if_missing($pdo, 'school_users', 'can_teach', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'schools', 'theme_color', "TEXT NOT NULL DEFAULT '#1d68f0'");
    add_column_if_missing($pdo, 'schools', 'assignment_review_required', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'schools', 'grade_5_min', 'INTEGER NOT NULL DEFAULT 85');
    add_column_if_missing($pdo, 'schools', 'grade_4_min', 'INTEGER NOT NULL DEFAULT 71');
    add_column_if_missing($pdo, 'schools', 'grade_3_min', 'INTEGER NOT NULL DEFAULT 50');
    $pdo->exec("UPDATE school_users SET can_teach = 1 WHERE role = 'teacher' AND can_teach = 0");
    if ((int)$pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_platform_admin = 1")->fetchColumn() === 0) {
        $pdo->exec("UPDATE users SET is_platform_admin = 1 WHERE id = (SELECT id FROM users WHERE role = 'admin' ORDER BY id LIMIT 1)");
    }
    add_column_if_missing($pdo, 'class_access', 'registration_expires_at', 'TEXT');
    add_column_if_missing($pdo, 'classes', 'school_id', 'INTEGER');
    add_column_if_missing($pdo, 'classes', 'display_name', 'TEXT');
    add_column_if_missing($pdo, 'assignments', 'school_id', 'INTEGER');
    add_column_if_missing($pdo, 'assignments', 'focus_policy', "TEXT NOT NULL DEFAULT 'allow'");
    add_column_if_missing($pdo, 'assignments', 'variant_count', 'INTEGER NOT NULL DEFAULT 1');
    add_column_if_missing($pdo, 'assignments', 'shuffle_questions', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'assignments', 'shuffle_options', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'assignments', 'shuffle_structured', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'assignments', 'workflow_status', "TEXT NOT NULL DEFAULT 'draft'");
    add_column_if_missing($pdo, 'assignments', 'review_submitted_at', 'TEXT');
    add_column_if_missing($pdo, 'assignments', 'reviewed_at', 'TEXT');
    add_column_if_missing($pdo, 'assignments', 'reviewed_by', 'INTEGER');
    add_column_if_missing($pdo, 'assignments', 'review_comment', 'TEXT');
    add_column_if_missing($pdo, 'assignments', 'completed_at', 'TEXT');
    add_column_if_missing($pdo, 'assignment_classes', 'time_limit_minutes', 'INTEGER');
    $pdo->exec("CREATE TABLE IF NOT EXISTS assignment_students (
        assignment_id INTEGER NOT NULL,
        student_id INTEGER NOT NULL,
        time_limit_minutes INTEGER,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (assignment_id, student_id),
        FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
        FOREIGN KEY (student_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_assignment_students_student
        ON assignment_students(student_id, assignment_id)");

    $pdo->exec("UPDATE assignments
        SET workflow_status = 'assigned'
        WHERE status = 'published' AND workflow_status = 'draft'");
    $pdo->exec("UPDATE assignments
        SET workflow_status = 'completed', completed_at = COALESCE(completed_at, updated_at)
        WHERE status = 'closed' AND workflow_status <> 'completed'");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_assignments_workflow_status
        ON assignments(school_id, workflow_status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_attempts_assignment_student_status_id
        ON attempts(assignment_id, student_id, status, id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_audit_log_entity_event
        ON audit_log(entity_type, entity_id, event_type, id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_material_transfers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source_school_id INTEGER NOT NULL,
        target_school_id INTEGER NOT NULL,
        subject_id INTEGER NOT NULL,
        sender_user_id INTEGER,
        status TEXT NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'accepted', 'rejected')),
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        resolved_at TEXT,
        resolved_by INTEGER,
        FOREIGN KEY (source_school_id) REFERENCES schools(id) ON DELETE CASCADE,
        FOREIGN KEY (target_school_id) REFERENCES schools(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE CASCADE,
        FOREIGN KEY (sender_user_id) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (resolved_by) REFERENCES users(id) ON DELETE SET NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS school_material_transfer_assignments (
        transfer_id INTEGER NOT NULL,
        assignment_id INTEGER NOT NULL,
        position INTEGER NOT NULL DEFAULT 0,
        title_snapshot TEXT NOT NULL,
        type_snapshot TEXT,
        questions_count_snapshot INTEGER NOT NULL DEFAULT 0,
        source_format_snapshot TEXT,
        PRIMARY KEY (transfer_id, assignment_id),
        FOREIGN KEY (transfer_id) REFERENCES school_material_transfers(id) ON DELETE CASCADE,
        FOREIGN KEY (assignment_id) REFERENCES assignments(id) ON DELETE CASCADE
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_material_transfers_target
        ON school_material_transfers(target_school_id, status, created_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_material_transfers_source
        ON school_material_transfers(source_school_id, created_at)");
    add_column_if_missing($pdo, 'questions', 'is_active', 'INTEGER NOT NULL DEFAULT 1');
    add_column_if_missing($pdo, 'questions', 'revision_of_id', 'INTEGER');
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_questions_assignment_active_position
        ON questions(assignment_id, is_active, position, id)");

    add_column_if_missing($pdo, 'attempts', 'last_seen_at', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'termination_reason', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'focus_violations', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'attempts', 'attempt_session_hash', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'variant_index', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'attempts', 'variant_label', 'TEXT');
    add_column_if_missing($pdo, 'library_items', 'sale_mode', "TEXT NOT NULL DEFAULT 'free'");
    add_column_if_missing($pdo, 'library_items', 'price_minor', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'payment_orders', 'archived_at', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'question_order_json', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'option_order_json', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'structured_order_json', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'time_limit_snapshot', 'INTEGER');
    add_column_if_missing($pdo, 'attempts', 'manual_score', 'REAL');
    add_column_if_missing($pdo, 'attempts', 'manual_percent', 'REAL');
    add_column_if_missing($pdo, 'attempts', 'manual_grade', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'manual_comment', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'manual_updated_at', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'manual_updated_by', 'INTEGER');
    add_column_if_missing($pdo, 'attempts', 'published_score', 'REAL');
    add_column_if_missing($pdo, 'attempts', 'published_percent', 'REAL');
    add_column_if_missing($pdo, 'attempts', 'published_grade', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'published_comment', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'result_published_at', 'TEXT');
    add_column_if_missing($pdo, 'attempts', 'result_published_by', 'INTEGER');
    add_column_if_missing($pdo, 'attempts', 'result_revision', 'INTEGER NOT NULL DEFAULT 0');
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_attempts_student_status_submitted
        ON attempts(student_id, status, submitted_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_attempts_assignment_status_submitted
        ON attempts(assignment_id, status, submitted_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_assignments_school_status_updated
        ON assignments(school_id, status, updated_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_assignment_classes_class
        ON assignment_classes(class_id, assignment_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS attempt_result_revisions (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        attempt_id INTEGER NOT NULL,
        revision INTEGER NOT NULL,
        score REAL NOT NULL,
        max_score REAL NOT NULL,
        percent REAL NOT NULL,
        grade TEXT NOT NULL,
        comment TEXT,
        published_by INTEGER,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (attempt_id) REFERENCES attempts(id) ON DELETE CASCADE,
        FOREIGN KEY (published_by) REFERENCES users(id) ON DELETE SET NULL,
        UNIQUE (attempt_id, revision)
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_attempt_result_revisions_attempt
        ON attempt_result_revisions(attempt_id, revision)");
    add_column_if_missing($pdo, 'answers', 'updated_at', 'TEXT');
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_answers_attempt_updated
        ON answers(attempt_id, updated_at)");
    add_column_if_missing($pdo, 'questions', 'interaction_type', 'TEXT');
    add_column_if_missing($pdo, 'questions', 'settings_json', 'TEXT');
    add_column_if_missing($pdo, 'assignment_imports', 'parsed_question_count', 'INTEGER NOT NULL DEFAULT 0');
    add_column_if_missing($pdo, 'assignment_imports', 'parser_message', 'TEXT');
    add_column_if_missing($pdo, 'assignments', 'source_school_id', 'INTEGER');
    add_column_if_missing($pdo, 'assignments', 'source_assignment_id', 'INTEGER');
    add_column_if_missing($pdo, 'assignments', 'shared_by_user_id', 'INTEGER');
    $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS idx_assignments_shared_origin
        ON assignments(school_id, source_school_id, source_assignment_id)
        WHERE source_assignment_id IS NOT NULL");
    $pdo->exec("CREATE TABLE IF NOT EXISTS password_reset_tokens (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        user_id INTEGER NOT NULL,
        token_hash TEXT NOT NULL UNIQUE,
        expires_at INTEGER NOT NULL,
        used_at INTEGER,
        created_at INTEGER NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_password_reset_tokens_user
        ON password_reset_tokens(user_id, expires_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS library_items (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        source_school_id INTEGER NOT NULL,
        source_assignment_id INTEGER NOT NULL,
        subject_id INTEGER,
        submitted_by INTEGER,
        approved_by INTEGER,
        status TEXT NOT NULL DEFAULT 'pending',
        title_snapshot TEXT NOT NULL,
        description_snapshot TEXT,
        questions_count_snapshot INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        published_at TEXT,
        FOREIGN KEY (source_school_id) REFERENCES schools(id) ON DELETE CASCADE,
        FOREIGN KEY (source_assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE SET NULL,
        FOREIGN KEY (submitted_by) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
        UNIQUE (source_school_id, source_assignment_id)
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS library_imports (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        library_item_id INTEGER NOT NULL,
        target_school_id INTEGER NOT NULL,
        target_assignment_id INTEGER NOT NULL,
        imported_by INTEGER,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (library_item_id) REFERENCES library_items(id) ON DELETE CASCADE,
        FOREIGN KEY (target_school_id) REFERENCES schools(id) ON DELETE CASCADE,
        FOREIGN KEY (target_assignment_id) REFERENCES assignments(id) ON DELETE CASCADE,
        FOREIGN KEY (imported_by) REFERENCES users(id) ON DELETE SET NULL,
        UNIQUE (library_item_id, target_school_id)
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_library_items_status
        ON library_items(status, published_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_library_items_school
        ON library_items(source_school_id, status)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_library_imports_target
        ON library_imports(target_school_id, created_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS library_reactions (
        library_item_id INTEGER NOT NULL,
        user_id INTEGER NOT NULL,
        liked INTEGER NOT NULL DEFAULT 0,
        rating INTEGER,
        created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (library_item_id, user_id),
        FOREIGN KEY (library_item_id) REFERENCES library_items(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_library_reactions_item
        ON library_reactions(library_item_id, liked, rating)");
}

function audit_event(string $eventType, ?string $entityType = null, ?int $entityId = null, array $metadata = [], ?int $schoolId = null, ?int $userId = null): void
{
    try {
        $stmt = app_db()->prepare(
            'INSERT INTO audit_log (school_id, user_id, event_type, entity_type, entity_id, metadata_json)
             VALUES (:school_id, :user_id, :event_type, :entity_type, :entity_id, :metadata_json)'
        );
        $stmt->execute([
            'school_id' => $schoolId,
            'user_id' => $userId,
            'event_type' => $eventType,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'metadata_json' => $metadata ? json_encode($metadata, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
        ]);
    } catch (Throwable) {
        // Audit logging must not take the main application down.
    }
}

function current_user(): ?array
{
    if (empty($_SESSION['user_id'])) {
        return null;
    }

    $stmt = app_db()->prepare(
        'SELECT id, first_name, last_name, middle_name, phone, avatar_name, email, login_name, role, is_platform_admin,
                session_version, class_name, must_change_password, credentials_sent_at, is_active
         FROM users WHERE id = :id LIMIT 1'
    );
    $stmt->execute(['id' => (int) $_SESSION['user_id']]);
    $user = $stmt->fetch();

    if (!$user || !(int) $user['is_active']) {
        $_SESSION = [];
        return null;
    }

    $version = (int)($user['session_version'] ?? 0);
    if (isset($_SESSION['session_version']) && (int)$_SESSION['session_version'] !== $version) {
        $_SESSION = [];
        return null;
    }
    $_SESSION['session_version'] = $version;

    unset($user['is_active'], $user['session_version']);
    return $user;
}

function school_branding(int $schoolId): array
{
    if ($schoolId < 1) {
        return ['theme_color' => '#1d68f0'];
    }

    $stmt = app_db()->prepare(
        'SELECT theme_color
         FROM schools
         WHERE id = :id AND status = "active"
         LIMIT 1'
    );
    $stmt->execute(['id' => $schoolId]);
    $row = $stmt->fetch();

    if (!$row) {
        return ['theme_color' => '#1d68f0'];
    }

    $color = strtoupper(trim((string)($row['theme_color'] ?? '')));
    if (!preg_match('/^#[0-9A-F]{6}$/', $color)) {
        $color = '#1D68F0';
    }

    return ['theme_color' => strtolower($color)];
}

function current_school_id(): ?int
{
    $value = (int)($_SESSION['active_school_id'] ?? 0);
    return $value > 0 ? $value : null;
}

function is_platform_admin(array $user): bool
{
    return ($user['role'] ?? '') === 'admin' && (int)($user['is_platform_admin'] ?? 0) === 1;
}

function school_membership_role(int $userId, int $schoolId): ?string
{
    $stmt = app_db()->prepare(
        'SELECT role FROM school_users
         WHERE school_id = :school_id AND user_id = :user_id AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute(['school_id' => $schoolId, 'user_id' => $userId]);
    $role = $stmt->fetchColumn();
    return $role !== false ? (string)$role : null;
}

function school_can_teach(int $userId, int $schoolId): bool
{
    $stmt = app_db()->prepare(
        'SELECT can_teach
         FROM school_users
         WHERE school_id = :school_id
           AND user_id = :user_id
           AND is_active = 1
         LIMIT 1'
    );
    $stmt->execute([
        'school_id' => $schoolId,
        'user_id' => $userId,
    ]);
    return (int)($stmt->fetchColumn() ?: 0) === 1;
}

function can_teach_school(array $user, int $schoolId): bool
{
    if ($schoolId < 1 || ($user['role'] ?? '') === 'student') {
        return false;
    }

    return school_can_teach((int)$user['id'], $schoolId);
}

function can_access_school(array $user, int $schoolId): bool
{
    if ($schoolId < 1) {
        return false;
    }

    if (is_platform_admin($user)) {
        $stmt = app_db()->prepare('SELECT 1 FROM schools WHERE id = :id AND status = "active"');
        $stmt->execute(['id' => $schoolId]);
        return (bool)$stmt->fetchColumn();
    }

    return school_membership_role((int)$user['id'], $schoolId) !== null;
}

function can_manage_school(array $user, int $schoolId): bool
{
    if (is_platform_admin($user)) {
        return can_access_school($user, $schoolId);
    }

    if (($user['role'] ?? '') !== 'admin') {
        return false;
    }

    return in_array(school_membership_role((int)$user['id'], $schoolId), ['owner', 'school_admin'], true);
}

function ensure_staff_school_context(array $user): ?int
{
    if (($user['role'] ?? '') === 'student' || is_platform_admin($user)) {
        return current_school_id();
    }

    $current = current_school_id();
    if ($current !== null && can_access_school($user, $current)) {
        return $current;
    }

    $stmt = app_db()->prepare(
        'SELECT s.id
         FROM school_users su
         JOIN schools s ON s.id = su.school_id
         WHERE su.user_id = :user_id
           AND su.is_active = 1
           AND s.status = "active"
         ORDER BY su.created_at ASC, s.id ASC
         LIMIT 1'
    );
    $stmt->execute(['user_id' => (int)$user['id']]);
    $schoolId = (int)($stmt->fetchColumn() ?: 0);

    if ($schoolId > 0) {
        $_SESSION['active_school_id'] = $schoolId;
        return $schoolId;
    }

    unset($_SESSION['active_school_id']);
    return null;
}

function require_active_school(array $user, bool $manage = false): int
{
    $schoolId = current_school_id();
    if ($schoolId === null) {
        json_response(['ok' => false, 'error' => 'Сначала выберите школу.'], 409);
    }

    $allowed = $manage ? can_manage_school($user, $schoolId) : can_access_school($user, $schoolId);
    if (!$allowed) {
        unset($_SESSION['active_school_id']);
        json_response(['ok' => false, 'error' => 'Нет доступа к выбранной школе.'], 403);
    }

    return $schoolId;
}

function subscription_request_is_exempt(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }

    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if ($script === '') {
        return false;
    }

    foreach ([
        '/api/auth/',
        '/api/subscription/',
    ] as $prefix) {
        if (str_contains($script, $prefix)) {
            return true;
        }
    }

    foreach ([
        '/api/schools/list.php',
        '/api/schools/select.php',
        '/api/school/branding/get.php',
    ] as $suffix) {
        if (str_ends_with($script, $suffix)) {
            return true;
        }
    }

    return false;
}

function enforce_staff_subscription_for_request(array $user): void
{
    if (
        ($user['role'] ?? '') === 'student'
        || is_platform_admin($user)
        || subscription_request_is_exempt()
    ) {
        return;
    }

    if (!in_array((string)($user['role'] ?? ''), ['admin', 'teacher'], true)) {
        return;
    }

    $state = subscription_effective_state(app_db(), $user);
    if (!empty($state['access_active'])) {
        return;
    }

    json_response([
        'ok' => false,
        'error' => 'Для работы в UROVIA требуется активная подписка.',
        'code' => 'SUBSCRIPTION_REQUIRED',
        'subscription_required' => true,
    ], 402);
}

function require_user(?array $roles = null): array
{
    $user = current_user();
    if (!$user) {
        json_response(['ok' => false, 'error' => 'Требуется вход в систему.'], 401);
    }

    if ($roles !== null && !in_array($user['role'], $roles, true)) {
        json_response(['ok' => false, 'error' => 'Недостаточно прав.'], 403);
    }

    enforce_staff_subscription_for_request($user);
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    if(in_array($user['role'],['admin','teacher'],true) && str_contains($script,'/api/paper/'))subscription_require_paper(app_db(),$user);
    return $user;
}

function throttle_key(string $scope, string $identifier = ''): string
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    // Do not include User-Agent: an attacker can rotate it on every request
    // and otherwise bypass the brute-force counter.
    return hash('sha256', $scope . '|' . $identifier . '|' . $ip);
}

function throttle_check(string $scope, string $identifier = '', int $maxFailures = 6, int $windowSeconds = 900): void
{
    $pdo = app_db();
    $key = throttle_key($scope, $identifier);
    $now = time();

    $stmt = $pdo->prepare('SELECT failures, window_started, locked_until FROM auth_throttle WHERE key_hash = :key');
    $stmt->execute(['key' => $key]);
    $row = $stmt->fetch();
    if (!$row) {
        return;
    }

    $lockedUntil = (int)($row['locked_until'] ?? 0);
    if ($lockedUntil > $now) {
        json_response([
            'ok' => false,
            'error' => 'Слишком много попыток входа. Попробуйте позже.',
            'code' => 'RATE_LIMITED',
            'retry_after' => $lockedUntil - $now,
        ], 429);
    }

    if (($now - (int)$row['window_started']) > $windowSeconds) {
        $pdo->prepare('DELETE FROM auth_throttle WHERE key_hash = :key')->execute(['key' => $key]);
    }
}

function throttle_failure(string $scope, string $identifier = '', int $maxFailures = 6, int $windowSeconds = 900, int $lockSeconds = 900): void
{
    $pdo = app_db();
    $key = throttle_key($scope, $identifier);
    $now = time();

    $stmt = $pdo->prepare('SELECT failures, window_started FROM auth_throttle WHERE key_hash = :key');
    $stmt->execute(['key' => $key]);
    $row = $stmt->fetch();

    if (!$row || ($now - (int)$row['window_started']) > $windowSeconds) {
        $failures = 1;
        $windowStarted = $now;
    } else {
        $failures = (int)$row['failures'] + 1;
        $windowStarted = (int)$row['window_started'];
    }

    $lockedUntil = $failures >= $maxFailures ? $now + $lockSeconds : null;

    $stmt = $pdo->prepare(
        'INSERT INTO auth_throttle (key_hash, failures, window_started, locked_until, updated_at)
         VALUES (:key, :failures, :window_started, :locked_until, :updated_at)'
        . db_upsert_clause(
            $pdo,
            ['key_hash'],
            ['failures', 'window_started', 'locked_until', 'updated_at']
        )
    );
    $stmt->execute([
        'key' => $key,
        'failures' => $failures,
        'window_started' => $windowStarted,
        'locked_until' => $lockedUntil,
        'updated_at' => $now,
    ]);
}

function throttle_clear(string $scope, string $identifier = ''): void
{
    app_db()->prepare('DELETE FROM auth_throttle WHERE key_hash = :key')
        ->execute(['key' => throttle_key($scope, $identifier)]);
}

function normalize_email(string $email): string
{
    $email = trim($email);
    return function_exists('mb_strtolower') ? mb_strtolower($email) : strtolower($email);
}

function default_grade_scale(): array
{
    return [
        'grade_5_min' => 85,
        'grade_4_min' => 71,
        'grade_3_min' => 50,
    ];
}

function normalize_grade_scale(?array $scale): array
{
    $defaults = default_grade_scale();
    $grade5 = (int)($scale['grade_5_min'] ?? $defaults['grade_5_min']);
    $grade4 = (int)($scale['grade_4_min'] ?? $defaults['grade_4_min']);
    $grade3 = (int)($scale['grade_3_min'] ?? $defaults['grade_3_min']);

    if (
        $grade3 < 1 || $grade3 > 98
        || $grade4 <= $grade3 || $grade4 > 99
        || $grade5 <= $grade4 || $grade5 > 100
    ) {
        return $defaults;
    }

    return [
        'grade_5_min' => $grade5,
        'grade_4_min' => $grade4,
        'grade_3_min' => $grade3,
    ];
}

function school_grade_scale(PDO $pdo, ?int $schoolId): array
{
    if ($schoolId === null || $schoolId < 1) {
        return default_grade_scale();
    }

    static $cache = [];
    if (isset($cache[$schoolId])) {
        return $cache[$schoolId];
    }

    try {
        $stmt = $pdo->prepare(
            'SELECT grade_5_min, grade_4_min, grade_3_min
             FROM schools
             WHERE id = :id
             LIMIT 1'
        );
        $stmt->execute(['id' => $schoolId]);
        $row = $stmt->fetch();
        return $cache[$schoolId] = normalize_grade_scale(is_array($row) ? $row : null);
    } catch (Throwable) {
        return $cache[$schoolId] = default_grade_scale();
    }
}

function site_legal_profile(PDO $pdo): array
{
    $stmt = $pdo->query(
        'SELECT entity_type, legal_name, inn, ogrn, legal_address, postal_address,
                phone, email, support_email, tax_note, updated_at
         FROM site_legal_profile
         WHERE id = 1
         LIMIT 1'
    );
    $row = $stmt->fetch();
    if (!is_array($row)) {
        return [
            'entity_type' => 'self_employed',
            'legal_name' => null,
            'inn' => null,
            'ogrn' => null,
            'legal_address' => null,
            'postal_address' => null,
            'phone' => null,
            'email' => 'info@urovia.ru',
            'support_email' => 'info@urovia.ru',
            'tax_note' => null,
            'updated_at' => null,
        ];
    }
    return $row;
}

function ai_config_path(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'ai-config.php';
}

function ai_runtime_config(): array
{
    $path = ai_config_path();
    if (!is_file($path)) {
        return [];
    }
    $config = require $path;
    return is_array($config) ? $config : [];
}

function ai_config_for_provider(string $provider, ?array $stored=null): array
{
    $stored=$stored??ai_runtime_config();
    if($provider==='openrouter'){
        $key=trim((string)($stored['openrouter_api_key']??''));
        return ['provider'=>'openrouter','api_key'=>$key!==''?$key:trim((string)(getenv('OPENROUTER_API_KEY')?:'')),
            'model'=>'openrouter/free','api_base'=>'https://openrouter.ai/api/v1'];
    }
    $storedKey=($stored['provider']??'')==='groq'?trim((string)($stored['api_key']??'')):'';
    $storedModel=($stored['provider']??'')==='groq'?trim((string)($stored['model']??'')):'';
    return ['provider'=>'groq','api_key'=>$storedKey!==''?$storedKey:trim((string)(getenv('GROQ_API_KEY')?:'')),
        'model'=>$storedModel!==''?$storedModel:(trim((string)(getenv('UROVIA_AI_MODEL')?:'openai/gpt-oss-20b')) ?: 'openai/gpt-oss-20b'),
        'api_base'=>'https://api.groq.com/openai/v1'];
}

function ai_config(): array
{
    $stored=ai_runtime_config();
    return ai_config_for_provider(($stored['active_provider']??'groq')==='openrouter'?'openrouter':'groq',$stored);
}

// Temporarily disabled until a reliable, approved AI provider is available.
function ai_feature_enabled(): bool { return false; }
function ai_require_enabled(): void
{
    if (!ai_feature_enabled()) json_response(['ok'=>false,'code'=>'AI_DISABLED','error'=>'Функция временно недоступна.'],503);
}
function ai_is_configured(): bool
{
    return ai_feature_enabled() && ai_config()['api_key'] !== '';
}

class AiProviderException extends RuntimeException
{
    public function __construct(string $message, public readonly array $diagnostic)
    {
        parent::__construct($message);
    }
}

function ai_safe_provider_detail(string $value,string $key): string
{
    if($key!=='')$value=str_replace($key,'[скрыто]',$value);
    $value=preg_replace('/\b(?:gsk_|sk-or-v1-)[A-Za-z0-9_-]+/i','[скрыто]',$value)??'';
    $value=preg_replace('/[\x00-\x1F\x7F]/u',' ',$value)??'';
    return mb_substr(trim($value),0,500);
}

function ai_chat_payload(array $payload): array
{
    $model=(string)($payload['model']??'');
    $input=$payload['input']??null;
    if(!is_string($input)||trim($input)==='')throw new InvalidArgumentException('Не задан текст для ИИ.');
    $body=[
        'model'=>$model,
        'messages'=>[
            ['role'=>'system','content'=>'Верни только валидный объект JSON с учебными вопросами.'],
            ['role'=>'user','content'=>$input],
        ],
        'response_format'=>['type'=>'json_object'],
        'max_completion_tokens'=>8192,
        'stream'=>false,
    ];
    if($model==='openrouter/free'){
        $body['max_tokens']=$body['max_completion_tokens'];unset($body['max_completion_tokens']);
        $body['provider']=['require_parameters'=>true,'data_collection'=>'deny'];
    }
    if(in_array($model,['openai/gpt-oss-20b','openai/gpt-oss-120b'],true))$body['reasoning_effort']='low';
    return $body;
}

function ai_provider_failure(int $status,int $errno,string $detail='',string $providerCode='',string $key='',string $provider='groq'): AiProviderException
{
    $detail=ai_safe_provider_detail($detail,$key);
    $providerCode=ai_safe_provider_detail($providerCode,$key);
    $message=$errno!==0 ? match($errno){
        6=>'Сервер UROVIA не смог разрешить DNS-имя api.groq.com.',
        7=>'Сервер UROVIA не смог установить соединение с Groq.',
        28=>'Истекло время ожидания ответа Groq.',
        35,51,58,60,77=>'Ошибка TLS/сертификата при подключении к Groq.',
        default=>'Ошибка сетевого подключения к Groq.',
    } : match($status){
        400,422=>'Groq отклонил параметры запроса или формат ответа.',
        401=>'Groq отклонил API-ключ (401). Проверьте ключ в Groq Console.',
        403=>'Groq запретил доступ (403). Проверьте разрешения модели и доступность сервиса для IP хостинга.',
        404=>'Groq не нашёл модель или адрес API (404).',
        429=>'Достигнут лимит запросов или токенов Groq (429).',
        498=>'Groq временно не располагает свободной мощностью.',
        500,502,503,504=>'Сервис Groq временно недоступен.',
        default=>$status>=200&&$status<300?'Groq вернул неожиданный формат ответа.':'Не удалось получить успешный ответ Groq.',
    };
    if($provider==='openrouter')$message=str_replace(['api.groq.com','Groq Console','Groq'],['openrouter.ai','OpenRouter','OpenRouter'],$message);
    return new AiProviderException($message,[
        'http_status'=>$status,'curl_errno'=>$errno,'provider_code'=>$providerCode,
        'detail'=>$detail,'endpoint'=>'/chat/completions','provider'=>$provider,
    ]);
}

function ai_request(array $payload): array
{
    if (!ai_feature_enabled()) throw new RuntimeException('AI_DISABLED');
    $config=ai_config();
    $key=(string)$config['api_key'];
    $provider=(string)$config['provider'];
    if($key==='')throw new AiProviderException('API-ключ выбранного провайдера не настроен.',['provider_code'=>'KEY_MISSING','endpoint'=>'/chat/completions']);
    if(!extension_loaded('curl'))throw new AiProviderException('На сервере отсутствует расширение PHP cURL.',['provider_code'=>'CURL_UNAVAILABLE','endpoint'=>'/chat/completions']);
    $curl=curl_init(rtrim((string)$config['api_base'],'/').'/chat/completions');
    if($curl===false)throw new AiProviderException('Не удалось инициализировать cURL.',['provider_code'=>'CURL_INIT_FAILED','endpoint'=>'/chat/completions']);
    $body=json_encode(ai_chat_payload($payload),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);
    curl_setopt_array($curl,[
        CURLOPT_POST=>true,
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_CONNECTTIMEOUT=>12,
        CURLOPT_TIMEOUT=>55,
        CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,
        CURLOPT_SSL_VERIFYHOST=>2,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$key,'Content-Type: application/json','Accept: application/json'],
        CURLOPT_POSTFIELDS=>$body,
    ]);
    $raw=curl_exec($curl);
    $status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    $errno=curl_errno($curl);
    $curlError=curl_error($curl);
    curl_close($curl);
    if($raw===false||$errno!==0)throw ai_provider_failure($status,$errno?:-1,$curlError,'',$key,$provider);
    $data=json_decode((string)$raw,true);
    if($status<200||$status>=300){
        $error=is_array($data['error']??null)?$data['error']:[];
        $detail=is_string($error['message']??null)?$error['message']:'Groq не вернул структурированное описание ошибки.';
        $code=is_string($error['code']??null)?$error['code']:(is_string($error['type']??null)?$error['type']:'');
        throw ai_provider_failure($status,0,$detail,$code,$key,$provider);
    }
    if(!is_array($data))throw ai_provider_failure($status,0,'Ответ не является JSON.','INVALID_RESPONSE',$key,$provider);
    $choice=$data['choices'][0]??null;
    if(!is_array($choice)||!is_string($choice['message']['content']??null)||trim($choice['message']['content'])===''){
        $reason=is_array($choice)?(string)($choice['finish_reason']??''):'';
        throw ai_provider_failure($status,0,'Нет текста ответа. Причина: '.$reason,'EMPTY_RESPONSE',$key,$provider);
    }
    return $data;
}

function ai_response_text(array $response): string
{
    $chat=$response['choices'][0]['message']['content']??null;
    if(is_string($chat))return trim($chat);
    if(isset($response['output_text'])&&is_string($response['output_text']))return trim($response['output_text']);
    $parts=[];
    foreach((array)($response['output']??[]) as $output){
        if(!is_array($output)||($output['type']??'message')!=='message')continue;
        foreach((array)($output['content']??[]) as $content){
            if(!is_array($content)||($content['type']??'output_text')!=='output_text')continue;
            if(is_string($content['text']??null))$parts[]=$content['text'];
        }
    }
    return trim(implode('',$parts));
}

function subscription_assert_ai_capacity(PDO $pdo, array $user, ?int $schoolId): array
{
    ai_require_enabled();
    $state = subscription_require_staff_access($pdo, $user);
    if (is_platform_admin($user)) {
        return $state;
    }

    $planCode = (string)($state['plan_code'] ?? '');
    if (!in_array($planCode, ['pro', 'premium'], true)) {
        json_response([
            'ok' => false,
            'error' => 'ИИ-создание заданий доступно только на тарифах PRO и Premium.',
            'code' => 'SUBSCRIPTION_UPGRADE_REQUIRED',
        ], 403);
    }

    $limit = (int)($state['plan']['ai_monthly_limit'] ?? 0);
    $usage = subscription_usage_snapshot($pdo, $user, $schoolId);
    $used = (int)($usage['ai_generations'] ?? 0);

    if ($limit > 0 && $used >= $limit) {
        json_response([
            'ok' => false,
            'error' => 'Лимит ИИ-созданий на этот месяц исчерпан: ' . $used . ' из ' . $limit . '.',
            'code' => 'AI_MONTHLY_LIMIT_REACHED',
            'limit' => $limit,
            'used' => $used,
        ], 429);
    }

    return $state;
}

function subscription_record_ai_generation(PDO $pdo, int $userId): void
{
    $periodKey = gmdate('Y-m');
    $stmt = $pdo->prepare(
        'UPDATE subscription_usage_monthly
         SET ai_generations = ai_generations + 1, updated_at = CURRENT_TIMESTAMP
         WHERE user_id = :user_id AND period_key = :period_key'
    );
    $stmt->execute(['user_id' => $userId, 'period_key' => $periodKey]);
    if ($stmt->rowCount() > 0) return;

    $stmt = $pdo->prepare(
        'INSERT INTO subscription_usage_monthly
         (user_id, period_key, ai_generations, created_at, updated_at)
         VALUES (:user_id, :period_key, 1, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
    );
    $stmt->execute(['user_id' => $userId, 'period_key' => $periodKey]);
}

function yookassa_config_path(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'yookassa-config.php';
}

function yookassa_runtime_config(): array
{
    $path = yookassa_config_path();
    if (!is_file($path)) {
        return [];
    }
    $config = require $path;
    return is_array($config) ? $config : [];
}

function yookassa_config(): array
{
    $stored = yookassa_runtime_config();
    $envTestMode = (string)(getenv('YOO_KASSA_TEST_MODE') ?: '1');

    return [
        'shop_id' => trim((string)($stored['shop_id'] ?? getenv('YOO_KASSA_SHOP_ID') ?: '')),
        'secret_key' => trim((string)($stored['secret_key'] ?? getenv('YOO_KASSA_SECRET_KEY') ?: '')),
        'api_base' => rtrim((string)($stored['api_base'] ?? getenv('YOO_KASSA_API_BASE') ?: 'https://api.yookassa.ru/v3'), '/'),
        'test_mode' => array_key_exists('test_mode', $stored)
            ? (bool)$stored['test_mode']
            : filter_var($envTestMode, FILTER_VALIDATE_BOOLEAN),
        'recurring_enabled' => array_key_exists('recurring_enabled', $stored)
            ? (bool)$stored['recurring_enabled']
            : false,
        'cron_secret' => trim((string)($stored['cron_secret'] ?? getenv('SUBSCRIPTION_CRON_SECRET') ?: '')),
    ];
}

function yookassa_is_configured(): bool
{
    $config = yookassa_config();
    return $config['shop_id'] !== '' && $config['secret_key'] !== '';
}

function yookassa_request(string $method, string $path, ?array $payload = null, ?string $idempotenceKey = null): array
{
    $config = yookassa_config();
    if ($config['shop_id'] === '' || $config['secret_key'] === '') {
        throw new RuntimeException('ЮKassa не настроена: отсутствует shopId или секретный ключ.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('На сервере не включён cURL, необходимый для ЮKassa.');
    }

    $url = $config['api_base'] . '/' . ltrim($path, '/');
    $curl = curl_init($url);
    if ($curl === false) {
        throw new RuntimeException('Не удалось инициализировать соединение с ЮKassa.');
    }

    $headers = ['Accept: application/json'];
    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }
    if ($idempotenceKey !== null && $idempotenceKey !== '') {
        $headers[] = 'Idempotence-Key: ' . $idempotenceKey;
    }

    curl_setopt_array($curl, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => strtoupper($method),
        CURLOPT_HTTPAUTH => CURLAUTH_BASIC,
        CURLOPT_USERPWD => $config['shop_id'] . ':' . $config['secret_key'],
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 30,
    ]);
    if ($payload !== null) {
        curl_setopt($curl, CURLOPT_POSTFIELDS, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    $raw = curl_exec($curl);
    $httpCode = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $curlError = curl_error($curl);
    curl_close($curl);

    if ($raw === false || $curlError !== '') {
        throw new RuntimeException('Не удалось связаться с ЮKassa.');
    }

    $data = json_decode((string)$raw, true);
    if (!is_array($data)) {
        throw new RuntimeException('ЮKassa вернула некорректный ответ.');
    }

    if ($httpCode < 200 || $httpCode >= 300) {
        $description = trim((string)($data['description'] ?? $data['message'] ?? ''));
        throw new RuntimeException($description !== '' ? 'ЮKassa: ' . $description : 'ЮKassa отклонила запрос.');
    }

    return $data;
}

// Serialize recurring payment initiation, confirmed payment activation and refusal per account.
// The lock covers the provider request, so a successful refusal cannot race with a new debit.
function subscription_payment_lock(PDO $pdo,int $userId,callable $action): mixed
{
    if($userId<1)throw new InvalidArgumentException('Invalid payment account');
    if(db_is_mysql($pdo)){
        $name=hash('sha256','urovia-payment:'.(string)$pdo->query('SELECT DATABASE()')->fetchColumn().':'.$userId);
        $q=$pdo->prepare('SELECT GET_LOCK(?,15)');$q->execute([$name]);
        if((int)$q->fetchColumn()!==1)throw new RuntimeException('Payment account is busy');
        try{return $action();}
        finally{$q=$pdo->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$name]);}
    }
    $dir=dirname(__DIR__).'/storage';
    if(!is_dir($dir)&&!mkdir($dir,0775,true)&&!is_dir($dir))throw new RuntimeException('Payment lock storage unavailable');
    $handle=fopen($dir.'/payment-lock-'.$userId.'.lock','c');
    if(!$handle)throw new RuntimeException('Payment lock unavailable');
    try{
        $deadline=microtime(true)+15;
        while(!flock($handle,LOCK_EX|LOCK_NB)){
            if(microtime(true)>=$deadline)throw new RuntimeException('Payment account is busy');
            usleep(100000);
        }
        return $action();
    }finally{flock($handle,LOCK_UN);fclose($handle);}
}

function subscription_saved_method_after_payment(PDO $pdo,array $order,array $payment): ?string
{
    $userId=(int)$order['user_id'];
    $q=$pdo->prepare('SELECT recurring_refused_at FROM users WHERE id=?');$q->execute([$userId]);$refused=$q->fetchColumn();
    $created=(string)($order['created_at']??'');
    // An old checkout or recurring notification must never undo a later refusal.
    if(is_string($refused)&&$refused!==''&&($created===''||$created<=$refused))return null;
    $method=$payment['payment_method']??[];
    if(empty($method['saved'])||empty($method['id']))return null;
    $id=(string)$method['id'];$meta=$payment['metadata']??[];
    if((string)($meta['renewal']??'')==='1'){
        $q=$pdo->prepare('SELECT provider_payment_method_id FROM user_subscriptions WHERE user_id=? AND auto_renew=1');$q->execute([$userId]);
        $current=$q->fetchColumn();return is_string($current)&&hash_equals($current,$id)?$id:null;
    }
    // Legacy pending checkouts without proof of consent remain one-time payments.
    return (string)($meta['auto_renew_consent']??'')==='1'?$id:null;
}

function subscription_activate_from_payment(PDO $pdo, array $order, array $payment): void
{
    $userId = (int)$order['user_id'];
    $planCode = (string)$order['plan_code'];
    $period = (string)$order['billing_period'];
    $now = time();
    $startsAt = gmdate('Y-m-d H:i:s', $now);

    $existingStmt = $pdo->prepare(
        'SELECT ends_at FROM user_subscriptions WHERE user_id = :user_id LIMIT 1'
    );
    $existingStmt->execute(['user_id' => $userId]);
    $existingEnds = $existingStmt->fetchColumn();
    $baseTs = $now;
    if (is_string($existingEnds) && $existingEnds !== '') {
        $existingTs = strtotime($existingEnds);
        if ($existingTs !== false && $existingTs > $baseTs) {
            $baseTs = $existingTs;
        }
    }

    $endsTs = $period === 'year'
        ? strtotime('+1 year', $baseTs)
        : strtotime('+1 month', $baseTs);
    if ($endsTs === false) {
        throw new RuntimeException('Не удалось рассчитать срок подписки.');
    }
    $endsAt = gmdate('Y-m-d H:i:s', $endsTs);

    $savedMethod = subscription_saved_method_after_payment($pdo,$order,$payment);

    $autoRenew = $savedMethod !== null ? 1 : 0;

    $stmt = $pdo->prepare(
        'INSERT INTO user_subscriptions
         (user_id, plan_code, status, starts_at, ends_at, trial_ends_at, auto_renew, billing_period,
          payment_provider, provider_payment_method_id, created_at, updated_at)
         VALUES (:user_id, :plan_code, "active", :starts_at, :ends_at, NULL, :auto_renew, :billing_period,
                 "yookassa", :provider_payment_method_id, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP)'
        . db_upsert_clause(
            $pdo,
            ['user_id'],
            ['plan_code', 'status', 'starts_at', 'ends_at', 'trial_ends_at', 'auto_renew', 'billing_period',
             'payment_provider', 'provider_payment_method_id', 'updated_at']
        )
    );
    $stmt->execute([
        'user_id' => $userId,
        'plan_code' => $planCode,
        'starts_at' => $startsAt,
        'ends_at' => $endsAt,
        'auto_renew' => $autoRenew,
        'billing_period' => $period,
        'provider_payment_method_id' => $savedMethod,
    ]);
}

function subscription_plan_catalog(): array
{
    return [
        'free' => [
            'code' => 'free',
            'name' => 'Бесплатный',
            'monthly_price_minor' => 0,
            'yearly_price_minor' => 0,
            'max_classes' => 1,
            'max_students' => 10,
            'max_active_assignments' => 1,
            'ai_monthly_limit' => 0,
            'features' => [
                'paper_tests' => false,
                'manual_assignments' => true,
                'auto_grading' => true,
                'journal' => true,
                'library_access' => false,
                'file_import' => false,
                'advanced_analytics' => false,
                'export_results' => false,
                'marketplace_sell' => false,
                'premium_ai' => false,
                'manual_student_add' => false,
            ],
        ],
        'basic' => [
            'code' => 'basic',
            'name' => 'Базовый',
            'monthly_price_minor' => 10000,
            'yearly_price_minor' => 120000,
            'max_classes' => 2,
            'max_students' => 50,
            'max_active_assignments' => 10,
            'ai_monthly_limit' => 0,
            'features' => [
                'paper_tests' => false,
                'manual_assignments' => true,
                'auto_grading' => true,
                'journal' => true,
                'library_access' => true,
                'file_import' => false,
                'advanced_analytics' => false,
                'export_results' => false,
                'marketplace_sell' => false,
                'premium_ai' => false,
                'manual_student_add' => false,
            ],
        ],
        'pro' => [
            'code' => 'pro',
            'name' => 'PRO',
            'monthly_price_minor' => 44900,
            'yearly_price_minor' => 449000,
            'max_classes' => 7,
            'max_students' => 280,
            'max_active_assignments' => 60,
            'ai_monthly_limit' => 0,
            'features' => [
                'paper_tests' => true,
                'manual_assignments' => true,
                'auto_grading' => true,
                'journal' => true,
                'library_access' => true,
                'file_import' => true,
                'advanced_analytics' => true,
                'export_results' => true,
                'marketplace_sell' => true,
                'premium_ai' => false,
                'manual_student_add' => true,
            ],
        ],
        'premium' => [
            'code' => 'premium',
            'name' => 'Premium',
            'monthly_price_minor' => 89900,
            'yearly_price_minor' => 899000,
            'max_classes' => null,
            'max_students' => null,
            'max_active_assignments' => null,
            'ai_monthly_limit' => 0,
            'features' => [
                'paper_tests' => true,
                'manual_assignments' => true,
                'auto_grading' => true,
                'journal' => true,
                'library_access' => true,
                'file_import' => true,
                'advanced_analytics' => true,
                'export_results' => true,
                'marketplace_sell' => true,
                'premium_ai' => true,
                'manual_student_add' => true,
            ],
        ],
    ];
}

function subscription_effective_state(PDO $pdo, array $user): array
{
    $plans = subscription_plan_catalog();
    $free = $plans['free'];

    if (($user['role'] ?? '') === 'student') {
        return [
            'plan_code' => 'free',
            'plan' => $free,
            'status' => 'student',
            'trial_ends_at' => null,
            'ends_at' => null,
            'auto_renew' => false,
            'billing_period' => null,
            'access_active' => true,
            'enforcement_enabled' => false,
        ];
    }

    if (is_platform_admin($user)) {
        return [
            'plan_code' => 'premium',
            'plan' => $plans['premium'],
            'status' => 'platform_admin',
            'trial_ends_at' => null,
            'ends_at' => null,
            'auto_renew' => false,
            'billing_period' => null,
            'payment_provider' => 'system',
            'access_active' => true,
            'enforcement_enabled' => false,
        ];
    }

    $grantStmt = $pdo->prepare(
        'SELECT plan_code, starts_at, ends_at, note, assigned_by
         FROM subscription_admin_grants
         WHERE user_id = :user_id
           AND starts_at <= CURRENT_TIMESTAMP
           AND (ends_at IS NULL OR ends_at >= CURRENT_TIMESTAMP)
         LIMIT 1'
    );
    $grantStmt->execute(['user_id' => (int)$user['id']]);
    $grant = $grantStmt->fetch();

    if (is_array($grant) && isset($plans[(string)$grant['plan_code']])) {
        $grantCode = (string)$grant['plan_code'];
        return [
            'plan_code' => $grantCode,
            'plan' => $plans[$grantCode],
            'status' => 'admin_grant',
            'trial_ends_at' => null,
            'ends_at' => $grant['ends_at'] ?? null,
            'auto_renew' => false,
            'billing_period' => null,
            'payment_provider' => 'manual_admin',
            'grant_note' => $grant['note'] ?? null,
            'assigned_by' => isset($grant['assigned_by']) ? (int)$grant['assigned_by'] : null,
            'access_active' => true,
            'enforcement_enabled' => true,
        ];
    }

    $stmt = $pdo->prepare(
        'SELECT plan_code, status, starts_at, ends_at, trial_ends_at, auto_renew, billing_period, payment_provider
         FROM user_subscriptions
         WHERE user_id = :user_id
         LIMIT 1'
    );
    $stmt->execute(['user_id' => (int)$user['id']]);
    $row = $stmt->fetch();

    $storedPlanCode = is_array($row) ? (string)($row['plan_code'] ?? '') : '';
    $status = is_array($row) ? (string)($row['status'] ?? 'inactive') : 'inactive';
    $now = time();
    $trialEnds = is_array($row) && !empty($row['trial_ends_at']) ? strtotime((string)$row['trial_ends_at']) : false;
    $endsAt = is_array($row) && !empty($row['ends_at']) ? strtotime((string)$row['ends_at']) : false;

    if ($status === 'trial' && ($trialEnds === false || $trialEnds < $now)) {
        $status = 'expired';
    }
    if ($status === 'active' && ($endsAt === false || $endsAt < $now)) {
        $status = 'expired';
    }

    $accessActive = in_array($status, ['trial', 'active'], true) && isset($plans[$storedPlanCode]);
    if ($accessActive) {
        return [
            'plan_code' => $storedPlanCode,
            'plan' => $plans[$storedPlanCode],
            'status' => $status,
            'trial_ends_at' => is_array($row) ? ($row['trial_ends_at'] ?? null) : null,
            'ends_at' => is_array($row) ? ($row['ends_at'] ?? null) : null,
            'auto_renew' => is_array($row) ? (bool)($row['auto_renew'] ?? 0) : false,
            'billing_period' => is_array($row) ? ($row['billing_period'] ?? null) : null,
            'payment_provider' => is_array($row) ? ($row['payment_provider'] ?? null) : null,
            'access_active' => true,
            'enforcement_enabled' => true,
        ];
    }

    return [
        'plan_code' => 'free',
        'plan' => $free,
        'status' => 'free',
        'trial_ends_at' => null,
        'ends_at' => null,
        'auto_renew' => false,
        'billing_period' => null,
        'payment_provider' => 'free',
        'access_active' => true,
        'enforcement_enabled' => true,
    ];
}

function subscription_feature_allowed(PDO $pdo, array $user, string $feature): bool
{
    if (($user['role'] ?? '') === 'student' || is_platform_admin($user)) return true;
    $state = subscription_effective_state($pdo, $user);
    if (empty($state['access_active']) || !is_array($state['plan'] ?? null)) return false;
    return (bool)($state['plan']['features'][$feature] ?? false);
}

function subscription_require_staff_access(PDO $pdo, array $user): array
{
    if (($user['role'] ?? '') === 'student' || is_platform_admin($user)) {
        return subscription_effective_state($pdo, $user);
    }
    $state = subscription_effective_state($pdo, $user);
    if (empty($state['access_active'])) {
        json_response([
            'ok' => false,
            'error' => 'Для этой функции нужен доступ UROVIA.',
            'code' => 'SUBSCRIPTION_REQUIRED',
        ], 402);
    }
    return $state;
}

function subscription_require_feature(PDO $pdo, array $user, string $feature, string $message): array
{
    $state = subscription_require_staff_access($pdo, $user);
    if (($user['role'] ?? '') === 'student' || is_platform_admin($user)) return $state;
    if (empty($state['plan']['features'][$feature])) {
        json_response([
            'ok' => false,
            'error' => $message,
            'code' => 'SUBSCRIPTION_UPGRADE_REQUIRED',
        ], 403);
    }
    return $state;
}

function subscription_require_paper(PDO $pdo,array $user): array
{
    return subscription_require_feature($pdo,$user,'paper_tests','UROVIA PAPER доступен только на тарифах PRO и Premium.');
}

function subscription_assert_class_capacity(PDO $pdo, array $user, ?int $schoolId, int $additionalClasses = 1): array
{
    $state = subscription_require_staff_access($pdo, $user);
    if (($user['role'] ?? '') === 'student' || is_platform_admin($user)) return $state;
    $limit = $state['plan']['max_classes'] ?? null;
    if ($limit === null) return $state;
    $usage = subscription_usage_snapshot($pdo, $user, $schoolId);
    $current = (int)($usage['classes'] ?? 0);
    $additionalClasses = max(0, $additionalClasses);
    if (($current + $additionalClasses) > (int)$limit) {
        json_response([
            'ok' => false,
            'error' => 'Лимит тарифа: ' . (int)$limit . ' класс(а). Сейчас используется ' . $current . '. Для создания ещё одного класса выберите платный тариф.',
            'code' => 'CLASS_LIMIT_REACHED',
            'limit' => (int)$limit,
            'used' => $current,
        ], 409);
    }
    return $state;
}

function subscription_assert_active_assignment_capacity(PDO $pdo, array $user, ?int $schoolId, int $additionalAssignments = 1): array
{
    $state = subscription_require_staff_access($pdo, $user);
    if (($user['role'] ?? '') === 'student' || is_platform_admin($user)) return $state;
    $limit = $state['plan']['max_active_assignments'] ?? null;
    if ($limit === null) return $state;
    $usage = subscription_usage_snapshot($pdo, $user, $schoolId);
    $current = (int)($usage['active_assignments'] ?? 0);
    $additionalAssignments = max(0, $additionalAssignments);
    if (($current + $additionalAssignments) > (int)$limit) {
        json_response([
            'ok' => false,
            'error' => 'Лимит тарифа: ' . (int)$limit . ' активное задание. Завершите текущее задание или выберите платный тариф.',
            'code' => 'ACTIVE_ASSIGNMENT_LIMIT_REACHED',
            'limit' => (int)$limit,
            'used' => $current,
        ], 409);
    }
    return $state;
}

function subscription_assert_student_capacity(PDO $pdo, array $user, ?int $schoolId, int $additionalStudents = 1): array
{
    $state = subscription_require_staff_access($pdo, $user);
    if (($user['role'] ?? '') === 'student' || is_platform_admin($user)) return $state;
    $limit = $state['plan']['max_students'] ?? null;
    if ($limit === null) return $state;
    $usage = subscription_usage_snapshot($pdo, $user, $schoolId);
    $current = (int)($usage['students'] ?? 0);
    $additionalStudents = max(0, $additionalStudents);
    if (($current + $additionalStudents) > (int)$limit) {
        json_response([
            'ok' => false,
            'error' => 'Лимит тарифа: ' . (int)$limit . ' учеников. Сейчас используется ' . $current . '. Для добавления новых учеников выберите более высокий тариф.',
            'code' => 'STUDENT_LIMIT_REACHED',
            'limit' => (int)$limit,
            'used' => $current,
        ], 409);
    }
    return $state;
}

function subscription_usage_snapshot(PDO $pdo, array $user, ?int $schoolId): array
{
    if (($user['role'] ?? '') === 'student') {
        return ['classes' => 0, 'students' => 0, 'active_assignments' => 0, 'ai_generations' => 0];
    }

    $userId = (int)$user['id'];
    $classes = 0;
    $students = 0;
    $activeAssignments = 0;

    if ($schoolId !== null && $schoolId > 0) {
        if (is_platform_admin($user) || can_manage_school($user, $schoolId)) {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM classes WHERE school_id = :school_id');
            $stmt->execute(['school_id' => $schoolId]);
            $classes = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare(
                'SELECT COUNT(DISTINCT cs.student_id)
                 FROM class_students cs
                 JOIN classes c ON c.id = cs.class_id
                 WHERE c.school_id = :school_id'
            );
            $stmt->execute(['school_id' => $schoolId]);
            $students = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM assignments
                 WHERE school_id = :school_id
                   AND status = "published"
                   AND COALESCE(workflow_status, "assigned") <> "completed"'
            );
            $stmt->execute(['school_id' => $schoolId]);
            $activeAssignments = (int)$stmt->fetchColumn();
        } else {
            $stmt = $pdo->prepare(
                'SELECT COUNT(DISTINCT class_id) FROM teacher_classes
                 WHERE school_id = :school_id AND teacher_id = :teacher_id'
            );
            $stmt->execute(['school_id' => $schoolId, 'teacher_id' => $userId]);
            $classes = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare(
                'SELECT COUNT(DISTINCT cs.student_id)
                 FROM teacher_classes tc
                 JOIN class_students cs ON cs.class_id = tc.class_id
                 WHERE tc.school_id = :school_id AND tc.teacher_id = :teacher_id'
            );
            $stmt->execute(['school_id' => $schoolId, 'teacher_id' => $userId]);
            $students = (int)$stmt->fetchColumn();

            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM assignments
                 WHERE school_id = :school_id
                   AND teacher_id = :teacher_id
                   AND status = "published"
                   AND COALESCE(workflow_status, "assigned") <> "completed"'
            );
            $stmt->execute(['school_id' => $schoolId, 'teacher_id' => $userId]);
            $activeAssignments = (int)$stmt->fetchColumn();
        }
    }

    $periodKey = gmdate('Y-m');
    $stmt = $pdo->prepare(
        'SELECT ai_generations FROM subscription_usage_monthly
         WHERE user_id = :user_id AND period_key = :period_key
         LIMIT 1'
    );
    $stmt->execute(['user_id' => $userId, 'period_key' => $periodKey]);

    return [
        'classes' => $classes,
        'students' => $students,
        'active_assignments' => $activeAssignments,
        'ai_generations' => (int)($stmt->fetchColumn() ?: 0),
    ];
}

function grade_from_percent(float $percent, ?array $scale = null): string
{
    $percent = max(0.0, min(100.0, $percent));
    $scale = normalize_grade_scale($scale);

    if ($percent >= (float)$scale['grade_5_min']) return '5';
    if ($percent >= (float)$scale['grade_4_min']) return '4';
    if ($percent >= (float)$scale['grade_3_min']) return '3';
    return '2';
}

function grade_from_percent_for_school(PDO $pdo, ?int $schoolId, float $percent): string
{
    return grade_from_percent($percent, school_grade_scale($pdo, $schoolId));
}

function grade_from_percent_for_assignment(PDO $pdo, int $assignmentId, float $percent): string
{
    $stmt = $pdo->prepare('SELECT school_id FROM assignments WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $assignmentId]);
    $schoolId = (int)($stmt->fetchColumn() ?: 0);
    return grade_from_percent_for_school($pdo, $schoolId > 0 ? $schoolId : null, $percent);
}

// Do not rewrite historical attempts when a school changes its grading scale.
// Read automatic grades from the preserved percentage (or score/max if missing).
// Existing explicitly published teacher overrides remain authoritative.
function attempt_result_grade(PDO $pdo, array $row, bool $automaticOnly=false): string
{
    $published = !$automaticOnly && ($row['published_score'] ?? null)!==null;
    $stored = (string)($published ? ($row['published_grade']??'') : ($row['grade']??''));
    if ($published && in_array($stored,['2','3','4','5'],true)) return $stored;
    $percent = $published ? ($row['published_percent']??null) : ($row['percent']??null);
    $score = $published ? ($row['published_score']??null) : ($row['score']??null);
    if ($percent===null && $score!==null && (float)($row['max_score']??0)>0) $percent=round((float)$score/(float)$row['max_score']*100,2);
    if ($percent!==null && is_numeric($percent)) {
        // Result lists already join the assignment or restrict it to one school.
        if (array_key_exists('school_id', $row)) {
            return grade_from_percent_for_school($pdo, (int)$row['school_id'], (float)$percent);
        }
        return !empty($row['assignment_id'])
            ? grade_from_percent_for_assignment($pdo,(int)$row['assignment_id'],(float)$percent)
            : grade_from_percent((float)$percent);
    }
    return in_array($stored,['2','3','4','5'],true) ? $stored : '2';
}

// Equivalent SQL projection for aggregates using the normalized current school
// scale; input alias is fixed internally, not request data.
function attempt_result_grade_sql(array $scale, string $alias='at'): string
{
    if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/D',$alias)) throw new InvalidArgumentException('Invalid alias');
    $scale=normalize_grade_scale($scale);
    $percent="COALESCE({$alias}.published_percent, {$alias}.percent, CASE WHEN {$alias}.max_score>0 THEN ROUND(COALESCE({$alias}.published_score,{$alias}.score)*100.0/{$alias}.max_score,2) ELSE NULL END)";
    return "CASE WHEN {$alias}.published_score IS NOT NULL AND {$alias}.published_grade IN ('2','3','4','5') THEN {$alias}.published_grade
        WHEN {$percent} >= {$scale['grade_5_min']} THEN 5
        WHEN {$percent} >= {$scale['grade_4_min']} THEN 4
        WHEN {$percent} >= {$scale['grade_3_min']} THEN 3
        WHEN {$percent} IS NOT NULL THEN 2
        WHEN {$alias}.grade IN ('2','3','4','5') THEN {$alias}.grade ELSE 2 END";
}

function find_user_by_identity(PDO $pdo, string $identity): ?array
{
    $identity = trim($identity);
    if ($identity === '') {
        return null;
    }

    $stmt = $pdo->prepare(
        'SELECT id, first_name, last_name, email, login_name, password_hash,
                role, is_active, is_platform_admin
         FROM users
         WHERE email = :identity_email OR login_name = :identity_login
         LIMIT 1'
    );
    $stmt->execute([
        'identity_email' => $identity,
        'identity_login' => $identity,
    ]);

    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function generate_staff_login(PDO $pdo): string
{
    $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';

    for ($attempt = 0; $attempt < 30; $attempt++) {
        $suffix = '';
        for ($i = 0; $i < 8; $i++) {
            $suffix .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }
        $login = 'uv' . $suffix;

        $stmt = $pdo->prepare('SELECT 1 FROM users WHERE login_name = :login LIMIT 1');
        $stmt->execute(['login' => $login]);
        if (!$stmt->fetchColumn()) {
            return $login;
        }
    }

    throw new RuntimeException('Не удалось создать уникальный логин.');
}

function generate_temporary_password(int $length = 14): string
{
    $length = max(12, min(32, $length));
    $lower = 'abcdefghjkmnpqrstuvwxyz';
    $upper = 'ABCDEFGHJKMNPQRSTUVWXYZ';
    $digits = '23456789';
    $all = $lower . $upper . $digits;

    $chars = [
        $lower[random_int(0, strlen($lower) - 1)],
        $upper[random_int(0, strlen($upper) - 1)],
        $digits[random_int(0, strlen($digits) - 1)],
    ];

    while (count($chars) < $length) {
        $chars[] = $all[random_int(0, strlen($all) - 1)];
    }

    for ($i = count($chars) - 1; $i > 0; $i--) {
        $j = random_int(0, $i);
        [$chars[$i], $chars[$j]] = [$chars[$j], $chars[$i]];
    }

    return implode('', $chars);
}

function uvoria_app_url(): string
{
    $configured = trim((string)(getenv('UVORIA_APP_URL') ?: ''));
    if ($configured !== '') {
        return rtrim($configured, '/');
    }

    return 'https://urovia.ru';
}

function uvoria_mail_from(): string
{
    $from = trim((string)(getenv('UVORIA_MAIL_FROM') ?: 'info@urovia.ru'));
    if (!filter_var($from, FILTER_VALIDATE_EMAIL)) {
        $from = 'info@urovia.ru';
    }
    return $from;
}

function send_uvoria_email(string $to, string $subject, string $body): bool
{
    if (!filter_var($to, FILTER_VALIDATE_EMAIL) || !function_exists('mail')) {
        return false;
    }

    $from = uvoria_mail_from();

    $encodedSubject = function_exists('mb_encode_mimeheader')
        ? mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n")
        : $subject;

    $headers = [
        'MIME-Version: 1.0',
        'Content-Type: text/plain; charset=UTF-8',
        'Content-Transfer-Encoding: 8bit',
        'From: UROVIA <' . $from . '>',
        'Reply-To: ' . $from,
        'Sender: ' . $from,
        'X-Mailer: UROVIA',
    ];

    $headerString = implode("\r\n", $headers);
    $envelopeSender = '-f' . escapeshellarg($from);

    if (@mail($to, $encodedSubject, $body, $headerString, $envelopeSender)) {
        return true;
    }

    return @mail($to, $encodedSubject, $body, $headerString);
}
