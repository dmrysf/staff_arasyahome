<?php

declare(strict_types=1);

use Arasya\Operations\Audit\PdoAuditLogger;
use Arasya\Operations\Auth\AuthenticationService;
use Arasya\Operations\Auth\PdoLoginRateLimiter;
use Arasya\Operations\Auth\PdoSessionRepository;
use Arasya\Operations\Config\Config;
use Arasya\Operations\Database\Connection;
use Arasya\Operations\Database\MigrationRunner;
use Arasya\Operations\Database\SqlFileRunner;
use Arasya\Operations\Employee\PdoEmployeeRepository;
use Arasya\Operations\Production\PdoProductionWorkflowRepository;
use Arasya\Operations\Security\PasswordHasher;
use Arasya\Operations\Security\SessionTokenManager;
use Arasya\Operations\Security\UsernameNormalizer;
use Arasya\Operations\Support\SystemClock;
use Arasya\Operations\Support\Uuid;

require dirname(__DIR__) . '/bootstrap.php';
require __DIR__.'/HandoffSchemaFixture.php';

if (getenv('ARASYA_TEST_DB_NAME') === false) {
    fwrite(STDOUT, "SKIP MySQL integration test: ARASYA_TEST_DB_NAME is not configured.\n");
    exit(0);
}

$dbName = (string) getenv('ARASYA_TEST_DB_NAME');
if (!str_contains(strtolower($dbName), 'test')) {
    throw new RuntimeException('Integration tests require a database name containing "test".');
}

$config = new Config(
    'test',
    str_repeat('t', 32),
    (string) (getenv('ARASYA_TEST_DB_HOST') ?: '127.0.0.1'),
    (int) (getenv('ARASYA_TEST_DB_PORT') ?: 3306),
    $dbName,
    (string) getenv('ARASYA_TEST_DB_USER'),
    (string) getenv('ARASYA_TEST_DB_PASSWORD'),
    ['http://localhost:5173'],
    36_000,
    300,
    5,
    30,
    900,
    false,
    [],
);
$pdo = Connection::create($config);
$migrationRunner = new MigrationRunner($pdo);
$lockOwner = Connection::create($config);
$lockHeld = (int) $lockOwner->query("SELECT GET_LOCK('arasya_operations_migration', 0)")->fetchColumn() === 1;
if (!$lockHeld) {
    throw new RuntimeException('Could not establish the migration lock test fixture.');
}
try {
    try {
        $migrationRunner->migrate(dirname(__DIR__) . '/database/migrations');
        throw new RuntimeException('A second migration owner unexpectedly acquired the advisory lock.');
    } catch (RuntimeException $error) {
        if (!str_contains($error->getMessage(), 'lock')) {
            throw $error;
        }
    }
} finally {
    $lockOwner->query("SELECT RELEASE_LOCK('arasya_operations_migration')")->fetchColumn();
    $lockOwner = null;
}
$migrationFixture = sys_get_temp_dir() . '/arasya-migration-001-' . bin2hex(random_bytes(6));
mkdir($migrationFixture, 0700, true);
copy(dirname(__DIR__) . '/database/migrations/001_auth_foundation.sql', $migrationFixture . '/001_auth_foundation.sql');
try {
    $migrationRunner->migrate($migrationFixture);
    restorePreHandoffTestSchema($pdo);
    $pdo->exec('DROP TABLE IF EXISTS api_rate_limit_buckets');
    $pdo->exec('DROP TABLE IF EXISTS order_operation_idempotency');
    $pdo->exec('DROP TABLE IF EXISTS order_activity_events');
    $pdo->exec('DROP TABLE IF EXISTS order_qr_references');
    $pdo->exec('DROP TABLE IF EXISTS order_projection_receipts');
    $pdo->exec('DROP TABLE IF EXISTS employee_order_relations');
    $pdo->exec('DROP TABLE IF EXISTS operational_order_items');
    $pdo->exec('DROP TABLE IF EXISTS operational_orders');
    $pdo->exec('DROP TABLE IF EXISTS order_sources');
    $pdo->exec('DROP TABLE IF EXISTS production_stages');
    $pdo->exec('DROP TABLE IF EXISTS production_workflows');
    $pdo->exec("DELETE FROM schema_migrations WHERE migration_name = '002_canonical_production_workflow.sql'");
    $pdo->exec("DELETE FROM schema_migrations WHERE migration_name = '003_operational_orders.sql'");
    $pdo->exec("DELETE FROM schema_migrations WHERE migration_name = '004_staff_operations.sql'");
    // Migration 006 indexes operational_orders, which was dropped above, so it must apply again.
    $pdo->exec("DELETE FROM schema_migrations WHERE migration_name = '006_production_control_indexes.sql'");
    // Migration 007 extends order_activity_events and order_operation_idempotency, also dropped above.
    $pdo->exec("DELETE FROM schema_migrations WHERE migration_name = '007_production_owner_interventions.sql'");
    // Migration 005 only extends 001 tables, so a reused database may already have it recorded.
    $iamApplied = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_name = '005_central_iam.sql'")->fetchColumn() === 1;
    // Migration 008 only inserts catalog rows into 005 tables, so it too may already be recorded.
    $b2bApplied = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_name = '008_b2b_application.sql'")->fetchColumn() === 1;
    // Migration 009 only adds B2B company tables that reference 001 employees, so it may already be recorded.
    $companiesApplied = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_name = '009_b2b_companies.sql'")->fetchColumn() === 1;
    $ordersApplied = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_name = '010_b2b_orders.sql'")->fetchColumn() === 1;
    // Migration 011 only adds current account tables that reference 001 employees and the B2B tables, so it may already be recorded.
    $accountsApplied = (int) $pdo->query("SELECT COUNT(*) FROM schema_migrations WHERE migration_name = '011_b2b_current_account.sql'")->fetchColumn() === 1;
    $applied = $migrationRunner->migrate(dirname(__DIR__) . '/database/migrations');
    $expected = ['002_canonical_production_workflow.sql', '003_operational_orders.sql', '004_staff_operations.sql'];
    if (!$iamApplied) {
        $expected[] = '005_central_iam.sql';
    }
    $expected[] = '006_production_control_indexes.sql';
    $expected[] = '007_production_owner_interventions.sql';
    if (!$b2bApplied) {
        $expected[] = '008_b2b_application.sql';
    }
    if (!$companiesApplied) {
        $expected[] = '009_b2b_companies.sql';
    }
    if (!$ordersApplied) {
        $expected[] = '010_b2b_orders.sql';
    }
    if (!$accountsApplied) {
        $expected[] = '011_b2b_current_account.sql';
    }
    $expected[] = '012_b2b_production_handoff.sql';
    $expected[] = '013_b2b_projects.sql';
    $expected[] = '014_production_exceptions.sql';
    $expected[] = '015_cutting_pool.sql';
    $expected[] = '016_management_analytics.sql';
    $expected[] = '017_production_documents.sql';
    $expected[] = '018_production_authority.sql';
    $expected[] = '019_production_qr_authority.sql';
    $expected[] = '020_production_document_authority.sql';
    $expected[] = '021_document_scopes.sql';
    $expected[] = '022_trendyol_intake.sql';
    $expected[] = '023_source_scoped_stage_authorization.sql';
    $expected[] = '024_tailoring_quality_supervision.sql';
    $expected[] = '025_source_payment_gate.sql';
    $expected[] = '026_trendyol_product_identity.sql';
    $expected[] = '027_employee_staff_locale.sql';
    $expected[] = '028_production_work_units.sql';
    $expected[] = '029_production_manifest_routing.sql';
    $expected[] = '030_production_route_reconciliation.sql';
    $expected[] = '031_production_assisted_checkpoints.sql';
    $expected[] = '033_order_cancellation_control.sql';
    $expected[] = '034_order_cancellation_sync.sql';
    $expected[] = '035_workflow_cohort.sql';
    $expected[] = '036_confirmare_operations.sql';
    $expected[] = '037_confirmare_contacts.sql';
    $expected[] = '038_confirmare_source_access.sql';
    $expected[] = '039_confirmare_finance.sql';
    $expected[] = '041_smartbill_invoicing.sql';
    $expected[] = '042_confirmare_connector_readiness.sql';
    $expected[] = '043_confirmare_dual_store.sql';
    $expected[] = '044_finance_verification_requests.sql';
    $expected[] = '045_invoice_delete.sql';
    $expected[] = '046_finance_application.sql';
    $expected[] = '047_finance_company_onboarding.sql';
    $expected[] = '048_finance_verification_center.sql';
    $expected[] = '049_finance_owner_risk_limit_decisions.sql';
    $expected[] = '050_b2b_order_types.sql';
    $expected[] = '051_trendyol_awb_station.sql';
    $expected[] = '052_finance_collections.sql';
    $expected[] = '053_production_intelligence.sql';
    $expected[] = '054_confirmare_finance_holds.sql';
    $expected[] = '055_product_catalog_categories.sql';
    $expected[] = '056_order_resolver.sql';
    $expected[] = '057_b2b_sold_meters.sql';
    $expected[] = '059_awb_reopened.sql';
    $expected[] = '060_finance_task_amounts.sql';
    $expected[] = '061_finance_payment_corrections.sql';
    $expected[] = '062_finance_display_and_source_timings.sql';
    $expected[] = '063_operation_simplification.sql';
    $expected[] = '064_store_workspace.sql';
    $expected[] = '065_store_auto_invoice.sql';
    $expected[] = '066_advance_exemption_basis.sql';
    if ($applied !== $expected) {
        throw new RuntimeException('An existing 001 schema did not apply exactly the pending migrations in order: ' . implode(', ', $applied));
    }
    if ($migrationRunner->migrate(dirname(__DIR__) . '/database/migrations') !== []) {
        throw new RuntimeException('A second migration run was not idempotent.');
    }
} finally {
    unlink($migrationFixture . '/001_auth_foundation.sql');
    rmdir($migrationFixture);
}

$seedRunner = new SqlFileRunner($pdo);
$seedFiles = glob(dirname(__DIR__) . '/database/seeds/*.sql') ?: [];
sort($seedFiles, SORT_STRING);
foreach ($seedFiles as $seedFile) {
    $seedRunner->run($seedFile);
}

$expectedStages = [
    [1, 'waiting', 'În așteptare'],
    [2, 'material-preparation', 'Tăiere'],
    [3, 'workshop-receiving', 'Primire Croitorie'],
    [4, 'labeling', 'Etichetare'],
    [5, 'material-straightening', 'Îndreptare material'],
    [6, 'bottom-hem', 'Tivul de jos'],
    [7, 'side-hem', 'Tivul lateral'],
    [8, 'ironing', 'Călcare'],
    [9, 'height', 'Înălțime'],
    [10, 'header-tape', 'Rejansă'],
    [11, 'sewing-finishing', 'Finisare coasere'],
    [12, 'quality-control', 'Control calitate'],
    [13, 'packing', 'Împachetare'],
    [14, 'delivery', 'Livrare'],
];
$workflow = (new PdoProductionWorkflowRepository($pdo))->current();
if ($workflow === null || $workflow->id !== 'curtain-production' || $workflow->version !== 1) {
    throw new RuntimeException('Canonical production workflow was not seeded.');
}
if (array_map(static fn ($stage): array => [$stage->ordinal, $stage->id, $stage->label], $workflow->stages) !== $expectedStages) {
    throw new RuntimeException('Canonical production stages do not match the required 14-stage catalog.');
}

$pdo->exec("UPDATE production_stages SET display_name = 'Verificare calitate' WHERE stage_id = 'quality-control'");
$pdo->exec("UPDATE production_workflows SET name = 'Flux administrat' WHERE workflow_key = 'curtain-production'");
$seedRunner->run(dirname(__DIR__) . '/database/seeds/002_production_workflow.sql');
if ($pdo->query("SELECT display_name FROM production_stages WHERE stage_id = 'quality-control'")->fetchColumn() !== 'Verificare calitate'
    || $pdo->query("SELECT name FROM production_workflows WHERE workflow_key = 'curtain-production'")->fetchColumn() !== 'Flux administrat') {
    throw new RuntimeException('Repeated workflow seed execution overwrote mutable catalog data.');
}
$pdo->exec("UPDATE production_stages SET display_name = 'Control calitate' WHERE stage_id = 'quality-control'");
$pdo->exec("UPDATE production_workflows SET name = 'Flux producție Arasya' WHERE workflow_key = 'curtain-production'");

$employees = new PdoEmployeeRepository($pdo);
$sessions = new PdoSessionRepository($pdo);
$passwords = new PasswordHasher();
$tokens = new SessionTokenManager(str_repeat('t', 32));
$clock = new SystemClock();
$suffix = substr(str_replace('-', '', Uuid::v4()), 0, 12);
$employee = $employees->create(
    Uuid::v4(),
    'TEST-' . strtoupper($suffix),
    'integration.' . $suffix,
    'integration.' . $suffix,
    $passwords->hash('integration passphrase 2026'),
    'Integration Employee',
    'pregatire-material',
    'employee',
    ['material-preparation'],
    $clock->now()->format('Y-m-d H:i:s.u'),
);
$auth = new AuthenticationService(
    $employees,
    $sessions,
    new PdoLoginRateLimiter($pdo, 5, 30, 900, str_repeat('t', 32)),
    new PdoAuditLogger($pdo, str_repeat('t', 32)),
    $passwords,
    $tokens,
    new UsernameNormalizer(),
    $clock,
    36_000,
    300,
);
$login = $auth->login($employee->username, 'integration passphrase 2026', '127.0.0.1', 'mysql-integration', 'mysql-login');
if ($auth->authenticate($login->rawToken, '127.0.0.1', 'mysql-integration', 'mysql-session')->employee->employeeUuid !== $employee->employeeUuid) {
    throw new RuntimeException('Session employee mapping failed.');
}
$storedHash = $pdo->prepare('SELECT token_hash FROM auth_sessions WHERE session_id = :session_id');
$storedHash->execute(['session_id' => $login->session->sessionId]);
$databaseToken = $storedHash->fetchColumn();
if (!is_string($databaseToken) || strlen($databaseToken) !== 32 || hash_equals($databaseToken, $login->rawToken)) {
    throw new RuntimeException('Database session token storage is unsafe.');
}
$refresh = $auth->refresh($login->rawToken, '127.0.0.1', 'mysql-integration', 'mysql-refresh');
try {
    $auth->authenticate($login->rawToken, '127.0.0.1', 'mysql-integration', 'mysql-old-token');
    throw new RuntimeException('Old token remained valid after rotation.');
} catch (\Arasya\Operations\Http\ApiException $error) {
    if ($error->errorCode !== 'SESSION_EXPIRED') {
        throw $error;
    }
}
$current = $auth->authenticate($refresh->rawToken, '127.0.0.1', 'mysql-integration', 'mysql-current');
$auth->logout($current, '127.0.0.1', 'mysql-integration', 'mysql-logout');

$pdo->prepare('INSERT IGNORE INTO employee_stage_access (employee_uuid, stage_id, created_at) VALUES (:employee_uuid, :stage_id, UTC_TIMESTAMP(6))')->execute([
    'employee_uuid' => $employee->employeeUuid,
    'stage_id' => 'cutting',
]);
$reloadedEmployee = $employees->findByUuid($employee->employeeUuid);
if ($reloadedEmployee === null || $reloadedEmployee->allowedStageIds !== ['material-preparation']) {
    throw new RuntimeException('Legacy employee stage access was not filtered against the active canonical workflow.');
}

$createDepartment = $pdo->prepare(
    "INSERT INTO departments (department_key, name, status, created_at, updated_at)
     VALUES (:department_key, :department_name, 'active', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
);
$createRole = $pdo->prepare(
    "INSERT INTO roles (role_key, name, status, created_at, updated_at)
     VALUES (:role_key, :role_name, 'active', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))",
);

$roleSuffix = 'role-' . $suffix;
$roleDepartment = 'department-' . $suffix;
$createDepartment->execute([
    'department_key' => $roleDepartment,
    'department_name' => 'Integration Role Department',
]);
$createRole->execute([
    'role_key' => $roleSuffix,
    'role_name' => 'Integration Role',
]);
$roleEmployee = $employees->create(
    Uuid::v4(),
    'ROLE-' . strtoupper($suffix),
    'role.' . $suffix,
    'role.' . $suffix,
    $passwords->hash('integration role passphrase'),
    'Role Status Employee',
    $roleDepartment,
    $roleSuffix,
    [],
    $clock->now()->format('Y-m-d H:i:s.u'),
);
$roleLogin = $auth->login($roleEmployee->username, 'integration role passphrase', '127.0.0.1', 'mysql-integration', 'role-login');
$pdo->prepare('INSERT INTO role_permissions (role_id, permission_id, created_at) SELECT r.role_id, p.permission_id, UTC_TIMESTAMP(6) FROM roles r INNER JOIN permissions p ON p.permission_key = :permission WHERE r.role_key = :key')
    ->execute(['permission' => 'employees.view', 'key' => $roleSuffix]);
$withRole = $auth->authenticate($roleLogin->rawToken, '127.0.0.1', 'mysql-integration', 'role-active');
if (!in_array('employees.view', $withRole->employee->permissions, true)) {
    throw new RuntimeException('An active role did not contribute its permissions.');
}
// Central IAM: an inactive role stops contributing permissions on the next request but does not lock the identity out.
$pdo->prepare("UPDATE roles SET status = 'inactive' WHERE role_key = :key")->execute(['key' => $roleSuffix]);
$withoutRole = $auth->authenticate($roleLogin->rawToken, '127.0.0.1', 'mysql-integration', 'role-inactive');
if (in_array('employees.view', $withoutRole->employee->permissions, true) || !in_array('orders.scan', $withoutRole->employee->permissions, true)) {
    throw new RuntimeException('An inactive role still contributed permissions, or Staff baseline permissions were lost.');
}

$departmentSuffix = 'department-status-' . $suffix;
$departmentRole = 'department-role-' . $suffix;
$createDepartment->execute([
    'department_key' => $departmentSuffix,
    'department_name' => 'Integration Department Status',
]);
$createRole->execute([
    'role_key' => $departmentRole,
    'role_name' => 'Integration Department Role',
]);
$departmentEmployee = $employees->create(
    Uuid::v4(),
    'DEPT-' . strtoupper($suffix),
    'department.' . $suffix,
    'department.' . $suffix,
    $passwords->hash('integration department passphrase'),
    'Department Status Employee',
    $departmentSuffix,
    $departmentRole,
    [],
    $clock->now()->format('Y-m-d H:i:s.u'),
);
$departmentLogin = $auth->login($departmentEmployee->username, 'integration department passphrase', '127.0.0.1', 'mysql-integration', 'department-login');
$pdo->prepare("UPDATE departments SET status = 'inactive' WHERE department_key = :key")->execute(['key' => $departmentSuffix]);
try {
    $auth->authenticate($departmentLogin->rawToken, '127.0.0.1', 'mysql-integration', 'department-inactive');
    throw new RuntimeException('Inactive department retained an authenticated session.');
} catch (\Arasya\Operations\Http\ApiException $error) {
    if ($error->errorCode !== 'ACCOUNT_INACTIVE') {
        throw $error;
    }
}

fwrite(STDOUT, "PASS MySQL ordered migrations, idempotent workflow seed, canonical stage access, authentication and operational-status lifecycles.\n");

function makeOrderSnapshot(
    string $sourceKey = 'trendhome',
    string $sourceOrderId = 'TH100',
    string $sourceEventId = 'ev-101',
    ?DateTimeImmutable $sourceChangedAt = null,
    string $orderNumber = '#100',
    string $productionStageId = 'material-preparation',
    ?string $commerceCode = 'processing',
    ?string $commerceLabel = 'Processing',
    ?string $productionNotes = 'Notes',
    string $operationalStatus = 'in_progress',
    ?DateTimeImmutable $acceptedAt = null,
    ?array $items = null,
): \Arasya\Operations\Order\SourceOrderSnapshot {
    return new \Arasya\Operations\Order\SourceOrderSnapshot(
        $sourceKey,
        $sourceOrderId,
        $sourceEventId,
        1,
        $sourceChangedAt ?? new DateTimeImmutable('2026-08-19T10:00:00.000Z'),
        $orderNumber,
        $productionStageId,
        $commerceCode,
        $commerceLabel,
        $productionNotes,
        $operationalStatus,
        $acceptedAt ?? new DateTimeImmutable('2026-08-19T10:00:00.000Z'),
        $items ?? [
            new \Arasya\Operations\Order\OperationalOrderItem(\Arasya\Operations\Support\Uuid::v4(), 'item-1', 1, 'Item 1', 'P1', null, null, 1.5, 2.5, 'm', 3.0, 2)
        ]
    );
}

$writer = new \Arasya\Operations\Order\OrderProjectionWriter($pdo, $clock);

// 1. First projection (Applied)
$snapshot1 = makeOrderSnapshot();

if ($writer->apply($snapshot1) !== 'applied') {
    throw new RuntimeException('First projection should be applied.');
}

// 2. Duplicate Projection (Duplicate)
if ($writer->apply($snapshot1) !== 'duplicate') {
    throw new RuntimeException('Duplicate projection should return duplicate.');
}

// 3. Different Event ID, Same Payload (Duplicate)
$snapshot3 = makeOrderSnapshot(sourceEventId: 'ev-102');
if ($writer->apply($snapshot3) !== 'duplicate') {
    throw new RuntimeException('Different event same payload should return duplicate.');
}

// 4. Same Event ID, Different Payload (Conflict)
$snapshot4 = makeOrderSnapshot(orderNumber: '#100-changed');
try {
    $writer->apply($snapshot4);
    throw new RuntimeException('Same event different payload should throw SOURCE_EVENT_CONFLICT.');
} catch (\Arasya\Operations\Http\ApiException $e) {
    if ($e->errorCode !== 'SOURCE_EVENT_CONFLICT') throw $e;
}

// 5. Revision Conflict (Same timestamp, different payload)
$snapshot5 = makeOrderSnapshot(sourceEventId: 'ev-103', orderNumber: '#100-changed');
try {
    $writer->apply($snapshot5);
    throw new RuntimeException('Revision conflict should throw SOURCE_REVISION_CONFLICT.');
} catch (\Arasya\Operations\Http\ApiException $e) {
    if ($e->errorCode !== 'SOURCE_REVISION_CONFLICT') throw $e;
}

// 6. Out of Order Update (Older timestamp)
$snapshot6 = makeOrderSnapshot(sourceEventId: 'ev-104', sourceChangedAt: new DateTimeImmutable('2026-08-19T09:00:00.000Z'));
if ($writer->apply($snapshot6) !== 'out_of_order') {
    throw new RuntimeException('Out of order projection should return out_of_order.');
}

// 7. Successful Update preserving Item UUIDs
$snapshot7 = makeOrderSnapshot(
    sourceEventId: 'ev-105',
    sourceChangedAt: new DateTimeImmutable('2026-08-19T11:00:00.000Z'),
    orderNumber: '#100-updated',
    items: [
        new \Arasya\Operations\Order\OperationalOrderItem(\Arasya\Operations\Support\Uuid::v4(), 'item-1', 1, 'Item 1 Updated', 'P1', null, null, 1.5, 2.5, 'm', 3.0, 2),
        new \Arasya\Operations\Order\OperationalOrderItem(\Arasya\Operations\Support\Uuid::v4(), 'item-2', 2, 'Item 2', 'P2', null, null, null, null, null, null, 1)
    ]
);

if ($writer->apply($snapshot7) !== 'applied') {
    throw new RuntimeException('Valid update should be applied.');
}

$stmt = $pdo->prepare('SELECT item_uuid FROM operational_order_items WHERE source_item_id = ?');
$stmt->execute(['item-1']);
if ($stmt->fetchColumn() !== $snapshot1->items[0]->itemUuid) {
    throw new RuntimeException('Item UUID was not preserved across update.');
}

// 8. Projection Receipt Identity Bug (Different Global Order ID with Same Event ID)
$snapshot8 = makeOrderSnapshot(sourceOrderId: 'TH101'); // same sourceEventId: 'ev-101'
try {
    $writer->apply($snapshot8);
    throw new RuntimeException('Different global order id with same event id should throw SOURCE_EVENT_CONFLICT.');
} catch (\Arasya\Operations\Http\ApiException $e) {
    if ($e->errorCode !== 'SOURCE_EVENT_CONFLICT') throw $e;
}

// 9. Active Canonical Stage Validation
$snapshot9 = makeOrderSnapshot(sourceEventId: 'ev-109', sourceOrderId: 'TH109', productionStageId: 'cutting'); // cutting is not in curtain-production
try {
    $writer->apply($snapshot9);
    throw new RuntimeException('Stage not belonging to active canonical workflow should throw SOURCE_STAGE_UNKNOWN.');
} catch (\Arasya\Operations\Http\ApiException $e) {
    if ($e->errorCode !== 'SOURCE_STAGE_UNKNOWN') throw $e;
}

// 10. Commercial Status Must Still Not Move Stage
$snapshot10a = makeOrderSnapshot(sourceOrderId: 'TH110', sourceEventId: 'ev-110a', productionStageId: 'labeling', commerceCode: 'processing');
$writer->apply($snapshot10a);

$snapshot10b = makeOrderSnapshot(sourceOrderId: 'TH110', sourceEventId: 'ev-110b', sourceChangedAt: new DateTimeImmutable('2026-08-19T11:00:00.000Z'), productionStageId: 'labeling', commerceCode: 'completed');
$writer->apply($snapshot10b);

$stmt = $pdo->prepare('SELECT production_stage_id, source_commerce_status_code, version FROM operational_orders WHERE source_key = ? AND source_order_id = ?');
$stmt->execute(['trendhome', 'TH110']);
$row10 = $stmt->fetch(PDO::FETCH_ASSOC);
if ($row10['production_stage_id'] !== 'labeling') {
    throw new RuntimeException('Commercial status change must not move production stage.');
}
if ($row10['source_commerce_status_code'] !== 'completed') {
    throw new RuntimeException('Commercial status was not updated.');
}
if ((int)$row10['version'] !== 2) {
    throw new RuntimeException('Version should increment on commerce status change.');
}

// 11. Explicit Stage Update & 12. Hash Consistency Test
$snapshot11a = makeOrderSnapshot(sourceOrderId: 'TH111', sourceEventId: 'ev-111a', productionStageId: 'labeling', commerceCode: 'processing');
$writer->apply($snapshot11a);

$snapshot11b = makeOrderSnapshot(sourceOrderId: 'TH111', sourceEventId: 'ev-111b', sourceChangedAt: new DateTimeImmutable('2026-08-19T11:00:00.000Z'), productionStageId: 'material-straightening', commerceCode: 'processing');
if ($writer->apply($snapshot11b) !== 'applied') {
    throw new RuntimeException('Valid explicit stage update should be applied.');
}

$stmt = $pdo->prepare('SELECT production_stage_id, version, projection_hash FROM operational_orders WHERE source_key = ? AND source_order_id = ?');
$stmt->execute(['trendhome', 'TH111']);
$row11 = $stmt->fetch(PDO::FETCH_ASSOC);
if ($row11['production_stage_id'] !== 'material-straightening') {
    throw new RuntimeException('Explicit canonical stage projection was not persisted.');
}
if ((int)$row11['version'] !== 2) {
    throw new RuntimeException('Version should increment on semantic stage update.');
}

// Hash Consistency Check
$snapshot11c = makeOrderSnapshot(sourceOrderId: 'TH111', sourceEventId: 'ev-111c', sourceChangedAt: new DateTimeImmutable('2026-08-19T12:00:00.000Z'), productionStageId: 'material-straightening', commerceCode: 'processing');
if ($writer->apply($snapshot11c) !== 'duplicate') { // Same semantic fields should return duplicate
    throw new RuntimeException('Newer identical semantic snapshot should return duplicate.');
}
$stmt->execute(['trendhome', 'TH111']);
$row11c = $stmt->fetch(PDO::FETCH_ASSOC);
if ((int)$row11c['version'] !== 2) {
    throw new RuntimeException('Version must not increment merely because observation time/event ID changed.');
}

// 13. Inactive Stage Test
$pdo->exec("UPDATE production_stages SET status = 'inactive' WHERE stage_id = 'material-straightening'");
try {
    $snapshot13 = makeOrderSnapshot(sourceOrderId: 'TH113', sourceEventId: 'ev-113', productionStageId: 'material-straightening');
    try {
        $writer->apply($snapshot13);
        throw new RuntimeException('Inactive stage must throw SOURCE_STAGE_UNKNOWN.');
    } catch (\Arasya\Operations\Http\ApiException $e) {
        if ($e->errorCode !== 'SOURCE_STAGE_UNKNOWN') throw $e;
    }

    $stmt = $pdo->prepare('SELECT 1 FROM operational_orders WHERE source_key = ? AND source_order_id = ?');
    $stmt->execute(['trendhome', 'TH113']);
    if ($stmt->fetchColumn()) {
        throw new RuntimeException('Order should not be created for inactive stage.');
    }
} finally {
    $pdo->exec("UPDATE production_stages SET status = 'active' WHERE stage_id = 'material-straightening'");
}

// 14. Existing Projection Safety Test
$snapshot14a = makeOrderSnapshot(sourceOrderId: 'TH114', sourceEventId: 'ev-114a', productionStageId: 'labeling');
$writer->apply($snapshot14a);
$stmt = $pdo->prepare('SELECT version, projection_hash FROM operational_orders WHERE source_key = ? AND source_order_id = ?');
$stmt->execute(['trendhome', 'TH114']);
$row14a = $stmt->fetch(PDO::FETCH_ASSOC);

$snapshot14b = makeOrderSnapshot(sourceOrderId: 'TH114', sourceEventId: 'ev-114b', sourceChangedAt: new DateTimeImmutable('2026-08-19T11:00:00.000Z'), productionStageId: 'cutting'); // invalid stage
try {
    $writer->apply($snapshot14b);
    throw new RuntimeException('Existing projection updated with invalid stage should throw SOURCE_STAGE_UNKNOWN.');
} catch (\Arasya\Operations\Http\ApiException $e) {
    if ($e->errorCode !== 'SOURCE_STAGE_UNKNOWN') throw $e;
}

$stmt->execute(['trendhome', 'TH114']);
$row14b = $stmt->fetch(PDO::FETCH_ASSOC);
if ($row14a['version'] !== $row14b['version'] || $row14a['projection_hash'] !== $row14b['projection_hash']) {
    throw new RuntimeException('Existing projection should remain unchanged when rejecting invalid stage.');
}

// 15. Item Persistence Order Hash Test
$item1 = new \Arasya\Operations\Order\OperationalOrderItem(\Arasya\Operations\Support\Uuid::v4(), 'item-1', 1, 'Item 1', 'P1', null, null, 1.5, 2.5, 'm', 3.0, 2);
$item2 = new \Arasya\Operations\Order\OperationalOrderItem(\Arasya\Operations\Support\Uuid::v4(), 'item-2', 2, 'Item 2', 'P2', null, null, null, null, null, null, 1);
$item3 = new \Arasya\Operations\Order\OperationalOrderItem(\Arasya\Operations\Support\Uuid::v4(), 'item-3', 3, 'Item 3', 'P3', null, null, null, null, null, null, 3);

$snapshot15a = makeOrderSnapshot(sourceOrderId: 'TH115', sourceEventId: 'ev-115a', items: [$item1, $item2, $item3]);
$writer->apply($snapshot15a);

// Same semantics, different array order, newer timestamp
$snapshot15b = makeOrderSnapshot(sourceOrderId: 'TH115', sourceEventId: 'ev-115b', sourceChangedAt: new DateTimeImmutable('2026-08-19T11:00:00.000Z'), items: [$item3, $item1, $item2]);
if ($writer->apply($snapshot15b) !== 'duplicate') {
    throw new RuntimeException('Semantically identical items in different array order should have identical hash and return duplicate.');
}

fwrite(STDOUT, "PASS OrderProjectionWriter semantics and item UUID preservation.\n");
