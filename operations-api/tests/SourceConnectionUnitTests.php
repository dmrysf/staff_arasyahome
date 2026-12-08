<?php

declare(strict_types=1);

// Signed source connection foundation (no database). Included by run.php.

use Arasya\Operations\Config\Config;
use Arasya\Operations\Config\ConfigLoader;
use Arasya\Operations\Config\FinanceConfigGuard;
use Arasya\Operations\Http\ApiException;
use Arasya\Operations\Http\Request;
use Arasya\Operations\Http\Response;
use Arasya\Operations\Integration\SourceAuthorityQueries;
use Arasya\Operations\Integration\SourceIngestionController;
use Arasya\Operations\Integration\SourceMode;
use Arasya\Operations\Integration\SourceRegistry;
use Arasya\Operations\Integration\SourceSignatureVerifier;
use Arasya\Operations\Order\OrderProjectionWriter;
use Arasya\Operations\Production\CanonicalProductionWorkflowContract;
use Arasya\Operations\Production\ProductionAuthorityMode;
use Arasya\Operations\Production\ProductionAuthorityModes;
use Arasya\Operations\Production\QrAuthorityMode;
use Arasya\Operations\Security\ApiRateLimiter;
use Arasya\Operations\Tests\MutableClock;

const SOURCE_TEST_NOW = 1_790_000_000;
const SOURCE_TEST_TRENDHOME_SECRET = 'trendhome-unit-secret-000000000000000000000000';
const SOURCE_TEST_OUTLET_SECRET = 'outletperdele-unit-secret-11111111111111111111';
const SOURCE_TEST_FUTURE_SECRET = 'perdele-noi-unit-secret-2222222222222222222222';

/** @param array<string, array<string, string>> $settings @param array<string, string>|null $secrets @param list<string> $keys */
function sourceTestConfig(array $settings, ?array $secrets = null, array $keys = []): Config
{
    return new Config(
        'test', str_repeat('t', 32), 'localhost', 3306, 'db', 'u', 'p', ['https://staff.arasyahome.ro'], 3600, 300, 5, 30, 900, false, [],
        sourceSecrets: $secrets ?? ['trendhome' => SOURCE_TEST_TRENDHOME_SECRET, 'outletperdele' => SOURCE_TEST_OUTLET_SECRET],
        sourceKeys: $keys,
        sourceSettings: $settings,
    );
}

/** Records every statement so a test can prove that no database call happened at all. */
function sourceRecordingPdo(): PDO
{
    return new class ('sqlite::memory:') extends PDO {
        /** @var list<string> */
        public array $statements = [];

        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            $this->statements[] = $query;
            return parent::prepare($query, $options);
        }

        public function exec(string $statement): int|false
        {
            $this->statements[] = $statement;
            return parent::exec($statement);
        }

        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
        {
            $this->statements[] = $query;
            return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
        }

        public function beginTransaction(): bool
        {
            $this->statements[] = 'BEGIN';
            return parent::beginTransaction();
        }
    };
}

/** @return array{controller: SourceIngestionController, pdo: PDO, limiter: object} */
function sourceTestController(Config $config): array
{
    $pdo = sourceRecordingPdo();
    $clock = new MutableClock(new DateTimeImmutable('@' . SOURCE_TEST_NOW));
    $limiter = new class implements ApiRateLimiter {
        /** @var list<string> */
        public array $hits = [];

        public function hit(string $scope, string $subject, int $limit, int $windowSeconds): bool
        {
            $this->hits[] = "{$scope}/{$subject}";
            return true;
        }
    };
    $controller = new SourceIngestionController(new SourceSignatureVerifier($config->sourceSecrets), new OrderProjectionWriter($pdo, $clock), $limiter, $clock, SourceRegistry::fromConfig($config), new SourceAuthorityQueries($pdo));
    return ['controller' => $controller, 'pdo' => $pdo, 'limiter' => $limiter];
}

/** @param array<string, mixed>|string $payload */
function sourceSignedRequest(array|string $payload, string $secret, ?int $timestamp = null, ?string $signature = null): Request
{
    $body = is_string($payload) ? $payload : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $timestamp ??= SOURCE_TEST_NOW;
    return new Request('POST', '/integrations/sources/test', [
        'content-type' => 'application/json',
        'x-arasya-timestamp' => (string) $timestamp,
        'x-arasya-signature' => $signature ?? SourceSignatureVerifier::sign($secret, (string) $timestamp, $body),
    ], [], $body, '127.0.0.1', 'test', 'req-source', []);
}

/** @return array<string, mixed> */
function sourceTestPayload(?array $production = null, array $orderOverrides = []): array
{
    $payload = [
        'schemaVersion' => 1,
        'eventId' => 'wc-61833-20261007100000',
        'changedAt' => '2026-10-07T10:00:00Z',
        'order' => [
            'id' => 61833,
            'number' => 'TH-61833',
            'status' => ['code' => 'processing', 'label' => 'Se procesează'],
            'availability' => 'active',
            'notes' => 'Confidential note',
            'acceptedAt' => '2026-10-07T09:00:00Z',
            'items' => [[
                'id' => 981, 'line' => 1, 'name' => 'Draperie Secret Velvet', 'sku' => 'SKU-SECRET-302', 'variant' => 'Wave', 'color' => 'Bej',
                'width' => 300, 'height' => 260, 'unit' => 'cm', 'meters' => 8.4, 'quantity' => 1,
                'options' => [['label' => 'Confecționare', 'value' => '2 bucăți']],
            ]],
            'delivery' => ['name' => 'Ion Clientescu', 'street' => 'Str. Privată 7', 'city' => 'Cluj-Napoca', 'postalCode' => '400000', 'country' => 'RO', 'phone' => '0722000111'],
            ...$orderOverrides,
        ],
    ];
    if ($production !== null) {
        $payload['production'] = $production;
    }
    return $payload;
}

function sourceExpectApi(string $code, int $status, Closure $callback): ApiException
{
    try {
        $callback();
    } catch (ApiException $error) {
        expect($error->errorCode === $code && $error->status === $status, "Expected {$status} {$code}, received {$error->status} {$error->errorCode}.");
        foreach ([SOURCE_TEST_TRENDHOME_SECRET, SOURCE_TEST_OUTLET_SECRET, SOURCE_TEST_FUTURE_SECRET] as $secret) {
            expect(!str_contains($error->getMessage(), $secret) && !str_contains(json_encode($error->details, JSON_THROW_ON_ERROR), $secret), 'An error must never carry a source secret.');
        }
        return $error;
    }
    throw new RuntimeException("Expected API error {$code}.");
}

function sourceJson(Response $response): string
{
    return json_encode($response->payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function sourceResponseHasNoSecret(Response $response): bool
{
    foreach ([SOURCE_TEST_TRENDHOME_SECRET, SOURCE_TEST_OUTLET_SECRET, SOURCE_TEST_FUTURE_SECRET] as $secret) {
        if (str_contains(sourceJson($response), $secret) || str_contains(json_encode($response->headers, JSON_THROW_ON_ERROR), $secret)) {
            return false;
        }
    }
    return true;
}

test('canonical curtain-production@1 keeps exactly 14 stages in their exact order', function (): void {
    expect(CanonicalProductionWorkflowContract::WORKFLOW_ID === 'curtain-production' && CanonicalProductionWorkflowContract::VERSION === 1);
    expect(CanonicalProductionWorkflowContract::STAGES === [
        'waiting' => 1, 'material-preparation' => 2, 'workshop-receiving' => 3, 'labeling' => 4, 'material-straightening' => 5,
        'bottom-hem' => 6, 'side-hem' => 7, 'ironing' => 8, 'height' => 9, 'header-tape' => 10, 'sewing-finishing' => 11,
        'quality-control' => 12, 'packing' => 13, 'delivery' => 14,
    ], 'The canonical 14-stage structure changed.');
});

test('source registry recognizes configured sites, defaults to validation and fails closed on bad configuration', function (): void {
    $registry = SourceRegistry::fromConfig(sourceTestConfig(
        ['trendhome' => ['mode' => 'active'], 'outletperdele' => [], 'perdele-noi' => ['mode' => 'validation', 'displayName' => 'Perdele Noi']],
        ['trendhome' => SOURCE_TEST_TRENDHOME_SECRET, 'outletperdele' => SOURCE_TEST_OUTLET_SECRET, 'perdele-noi' => SOURCE_TEST_FUTURE_SECRET],
    ));
    expect($registry->find('trendhome')?->toArray() === ['sourceKey' => 'trendhome', 'displayName' => 'Trendhome', 'integrationType' => 'yd-soft-woocommerce', 'enabled' => true, 'mode' => 'active']);
    expect($registry->find('outletperdele')?->toArray() === ['sourceKey' => 'outletperdele', 'displayName' => 'OutletPerdele', 'integrationType' => 'yd-soft-woocommerce', 'enabled' => true, 'mode' => 'validation'], 'A source without a mode must default to validation.');
    expect($registry->find('perdele-noi')?->displayName === 'Perdele Noi' && $registry->find('perdele-noi')?->mode === SourceMode::Validation, 'A future configured site needs no new code.');
    expect($registry->find('unknown-site') === null && $registry->issues() === []);
    expect($registry->find('trendhome')->canIngest() && !$registry->find('outletperdele')->canIngest());

    $disabled = SourceRegistry::fromConfig(sourceTestConfig(['trendhome' => ['mode' => 'active', 'enabled' => 'false'], 'outletperdele' => []]));
    expect($disabled->find('trendhome')?->enabled === false && !$disabled->find('trendhome')->canIngest(), 'A disabled active source can never ingest.');

    $broken = SourceRegistry::fromConfig(sourceTestConfig(
        ['trendhome' => ['mode' => 'live'], 'outletperdele' => ['enabled' => 'maybe'], 'nosecret' => [], 'typed' => ['integrationType' => 'shopify']],
        ['trendhome' => SOURCE_TEST_TRENDHOME_SECRET, 'outletperdele' => SOURCE_TEST_OUTLET_SECRET, 'typed' => SOURCE_TEST_FUTURE_SECRET, 'b2b' => SOURCE_TEST_FUTURE_SECRET],
        ['trendhome', 'outletperdele', 'nosecret', 'typed', 'b2b', 'trendyol', 'dup', 'dup', 'a-b', 'a_b', 'Not Valid ' . SOURCE_TEST_FUTURE_SECRET],
    ));
    expect($broken->all() === [], 'Every misconfigured source must fail closed.');
    $codes = array_map(static fn (array $issue): string => $issue['code'] . ':' . ($issue['sourceKey'] ?? '-'), $broken->issues());
    sort($codes);
    $expected = ['duplicate_key:dup', 'environment_collision:a-b', 'environment_collision:a_b', 'invalid_enabled:outletperdele', 'invalid_key:-', 'invalid_mode:trendhome', 'invalid_type:typed', 'missing_secret:nosecret', 'reserved_key:b2b', 'reserved_key:trendyol'];
    sort($expected);
    expect($codes === $expected, 'Unexpected registry issues: ' . implode(',', $codes));
    expect(!str_contains(var_export($broken, true), SOURCE_TEST_FUTURE_SECRET) && !str_contains(var_export($broken->issues(), true), 'Not Valid'), 'Registry diagnostics never carry secrets or raw invalid values.');
});

test('source configuration loads one secret and mode per site from the environment and private file', function (): void {
    $home = sys_get_temp_dir() . '/arasya-source-config-' . bin2hex(random_bytes(6));
    mkdir($home . '/arasya-config', 0700, true);
    try {
        $base = ['HOME' => $home, 'ARASYA_APP_SECRET' => str_repeat('s', 32), 'ARASYA_DB_NAME' => 'db', 'ARASYA_DB_USER' => 'u', 'ARASYA_DB_PASSWORD' => 'p', 'ARASYA_ALLOWED_ORIGINS' => 'https://staff.arasyahome.ro'];
        $default = Config::fromEnvironment(new ConfigLoader($base));
        expect($default->sourceKeys === ['trendhome', 'outletperdele'] && $default->sourceSecrets === [], 'Both first-party sources stay declared by default.');
        expect(array_column(SourceRegistry::fromConfig($default)->issues(), 'code') === ['missing_secret', 'missing_secret']);
        // API 2.82.0: the operator decisions (and their automation) are off unless the reviewed switch says exactly `enabled`.
        expect($default->confirmareDecisionsEnabled() === false, 'API 2.82.0: Operation Simplification V1 is off by default.');
        expect(Config::fromEnvironment(new ConfigLoader([...$base, 'ARASYA_CONFIRMARE_DECISIONS' => 'enabled']))->confirmareDecisionsEnabled() === true, 'API 2.82.0: the switch is read from the configuration.');
        expect(Config::fromEnvironment(new ConfigLoader([...$base, 'ARASYA_CONFIRMARE_DECISIONS' => 'Enabled']))->confirmareDecisionsEnabled() === false, 'API 2.82.0: any other value keeps it off.');

        $config = Config::fromEnvironment(new ConfigLoader([
            ...$base,
            'ARASYA_SOURCE_KEYS' => 'trendhome, outletperdele, perdele-noi',
            'ARASYA_SOURCE_SECRET_TRENDHOME' => SOURCE_TEST_TRENDHOME_SECRET,
            'ARASYA_SOURCE_MODE_TRENDHOME' => 'active',
            'ARASYA_SOURCE_SECRET_OUTLETPERDELE' => SOURCE_TEST_OUTLET_SECRET,
            'ARASYA_SOURCE_SECRET_PERDELE_NOI' => SOURCE_TEST_FUTURE_SECRET,
            'ARASYA_SOURCE_NAME_PERDELE_NOI' => 'Perdele Noi',
            'ARASYA_SOURCE_ENABLED_PERDELE_NOI' => 'false',
            'ARASYA_SOURCE_SECRET_NOT_DECLARED' => SOURCE_TEST_FUTURE_SECRET,
        ]));
        expect($config->sourceSecrets === ['trendhome' => SOURCE_TEST_TRENDHOME_SECRET, 'outletperdele' => SOURCE_TEST_OUTLET_SECRET, 'perdele-noi' => SOURCE_TEST_FUTURE_SECRET], 'Only declared sources load a secret.');
        $registry = SourceRegistry::fromConfig($config);
        expect($registry->find('trendhome')?->mode === SourceMode::Active && $registry->find('outletperdele')?->mode === SourceMode::Validation);
        expect($registry->find('perdele-noi')?->enabled === false && $registry->find('perdele-noi')?->displayName === 'Perdele Noi' && $registry->issues() === []);

        // The preferred private secrets.json carries the same per-source keys.
        file_put_contents($home . '/arasya-config/secrets.json', json_encode([
            'ARASYA_APP_SECRET' => str_repeat('j', 32), 'DB_NAME' => 'db', 'DB_USER_NAME' => 'u', 'DB_USER_PASSWORD' => 'p', 'ARASYA_ALLOWED_ORIGINS' => ['https://staff.arasyahome.ro'],
            'ARASYA_SOURCE_SECRET_OUTLETPERDELE' => SOURCE_TEST_OUTLET_SECRET, 'ARASYA_SOURCE_MODE_OUTLETPERDELE' => 'active',
        ], JSON_THROW_ON_ERROR));
        chmod($home . '/arasya-config/secrets.json', 0600);
        $file = SourceRegistry::fromConfig(Config::fromEnvironment(new ConfigLoader(['HOME' => $home])));
        expect($file->find('outletperdele')?->canIngest() === true && $file->find('trendhome') === null);

        expectRuntime(fn () => Config::fromEnvironment(new ConfigLoader([...$base, 'ARASYA_SOURCE_SECRET_TRENDHOME' => 'CHANGE_ME' . str_repeat('x', 40)])));
        expectRuntime(fn () => Config::fromEnvironment(new ConfigLoader([...$base, 'ARASYA_SOURCE_SECRET_TRENDHOME' => 'short'])));
    } finally {
        @unlink($home . '/arasya-config/secrets.json');
        @rmdir($home . '/arasya-config');
        @rmdir($home);
    }
});

test('source HMAC secrets are isolated per site and bound to timestamp, body and source key', function (): void {
    $config = sourceTestConfig(['trendhome' => ['mode' => 'active'], 'outletperdele' => ['mode' => 'active']]);
    ['controller' => $controller, 'limiter' => $limiter] = sourceTestController($config);
    $payload = sourceTestPayload();
    $trendhome = $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome');
    expect($trendhome->status === 200 && $trendhome->payload['sourceKey'] === 'trendhome');
    $outlet = $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_OUTLET_SECRET), 'outletperdele');
    expect($outlet->status === 200 && $outlet->payload['sourceKey'] === 'outletperdele');
    expect($limiter->hits === ['source-ingestion/trendhome', 'source-ingestion/outletperdele'], 'Each source has its own rate-limit identity.');

    foreach (['validateOrder', 'ingestOrder', 'heartbeat'] as $operation) {
        sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'outletperdele'));
        sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_OUTLET_SECRET), 'trendhome'));
    }
    // A captured valid trendhome request replayed under another source key is rejected.
    $captured = sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET);
    sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->validateOrder($captured, 'outletperdele'));

    sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET, null, 'v1=' . str_repeat('g', 64)), 'trendhome'));
    sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET, null, 'v2=' . hash_hmac('sha256', SOURCE_TEST_NOW . '.x', SOURCE_TEST_TRENDHOME_SECRET)), 'trendhome'));
    sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET, null, strtoupper(SourceSignatureVerifier::sign(SOURCE_TEST_TRENDHOME_SECRET, (string) SOURCE_TEST_NOW, json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)))), 'trendhome'));
    sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET, SOURCE_TEST_NOW - 301), 'trendhome'));
    sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET, SOURCE_TEST_NOW + 301), 'trendhome'));
    expect($controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET, SOURCE_TEST_NOW - 300), 'trendhome')->status === 200, 'The 300 second skew boundary is accepted.');
    expect($controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET, SOURCE_TEST_NOW + 300), 'trendhome')->status === 200);
});

test('order validation parses schemaVersion 1 strictly and answers a contract summary without echoing data', function (): void {
    ['controller' => $controller] = sourceTestController(sourceTestConfig(['trendhome' => [], 'outletperdele' => []]));
    $response = $controller->validateOrder(sourceSignedRequest(sourceTestPayload(['workflowKey' => 'curtain-production', 'workflowVersion' => 1, 'stageId' => 'waiting', 'stageLabel' => 'În așteptare']), SOURCE_TEST_TRENDHOME_SECRET), 'trendhome');
    expect($response->status === 200 && $response->headers['Cache-Control'] === 'no-store');
    expect($response->payload === [
        'ok' => true,
        'schemaVersion' => 1,
        'sourceKey' => 'trendhome',
        'mode' => 'validation',
        'workflow' => ['id' => 'curtain-production', 'version' => 1, 'stageCount' => 14],
        'itemCount' => 1,
    ], 'Unexpected validation summary: ' . sourceJson($response));
    foreach (['Ion Clientescu', 'Privată', '0722', 'Confidential', 'SKU-SECRET', 'Draperie', 'TH-61833', '61833', 'wc-61833', 'bucăți', '8.4', '300'] as $private) {
        expect(!str_contains(sourceJson($response), $private), "Validation echoed a payload value: {$private}");
    }

    $valid = sourceTestPayload();
    $invalid = [
        'SOURCE_SCHEMA_UNSUPPORTED' => [...$valid, 'schemaVersion' => 2],
        'SOURCE_PAYLOAD_INVALID' => [...$valid, 'customer' => ['email' => 'x@example.com']],
    ];
    foreach ($invalid as $code => $payload) {
        sourceExpectApi($code, 422, fn () => $controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    }
    $unknownItemField = $valid;
    $unknownItemField['order']['items'][0]['price'] = 120;
    sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->validateOrder(sourceSignedRequest($unknownItemField, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    $email = $valid;
    $email['order']['delivery']['email'] = 'client@example.com';
    $emailError = sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->validateOrder(sourceSignedRequest($email, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    expect(!str_contains($emailError->getMessage(), 'client@example.com'), 'Errors name fields, never values.');
    $tooMany = $valid;
    $tooMany['order']['items'] = array_map(static fn (int $line): array => ['id' => $line, 'line' => $line, 'name' => 'Draperie', 'quantity' => 1], range(1, 201));
    sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->validateOrder(sourceSignedRequest($tooMany, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    $maxItems = $valid;
    $maxItems['order']['items'] = array_slice($tooMany['order']['items'], 0, 200);
    expect($controller->validateOrder(sourceSignedRequest($maxItems, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome')->payload['itemCount'] === 200, 'Exactly 200 items stay valid.');
    $options = $valid;
    $options['order']['items'][0]['options'] = [['label' => 'Confecționare', 'value' => '1 buc.', 'meaning' => 'pieces']];
    sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->validateOrder(sourceSignedRequest($options, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));

    // Only explicit canonical stage IDs are accepted; labels, old 8-stage names and other workflows never map.
    // Malformed IDs (labels, diacritics, spaces, upper case) fail like real ingestion: as an invalid payload.
    foreach (['', 'Tăiere', 'In productie', 'MATERIAL-PREPARATION', 'În așteptare'] as $stageId) {
        sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->validateOrder(sourceSignedRequest(sourceTestPayload(['workflowKey' => 'curtain-production', 'workflowVersion' => 1, 'stageId' => $stageId]), SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    }
    foreach (['cutting', 'taiere', 'croitorie', 'in-productie', 'finalizat', 'sewing'] as $stageId) {
        sourceExpectApi('SOURCE_STAGE_UNKNOWN', 422, fn () => $controller->validateOrder(sourceSignedRequest(sourceTestPayload(['workflowKey' => 'curtain-production', 'workflowVersion' => 1, 'stageId' => $stageId]), SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    }
    sourceExpectApi('SOURCE_STAGE_UNKNOWN', 422, fn () => $controller->validateOrder(sourceSignedRequest(sourceTestPayload(['workflowKey' => 'yd-soft', 'workflowVersion' => 1, 'stageId' => 'waiting']), SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    sourceExpectApi('SOURCE_STAGE_UNKNOWN', 422, fn () => $controller->validateOrder(sourceSignedRequest(sourceTestPayload(['workflowKey' => 'curtain-production', 'workflowVersion' => 2, 'stageId' => 'waiting']), SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    foreach (array_keys(CanonicalProductionWorkflowContract::STAGES) as $stageId) {
        expect($controller->validateOrder(sourceSignedRequest(sourceTestPayload(['workflowKey' => 'curtain-production', 'workflowVersion' => 1, 'stageId' => $stageId]), SOURCE_TEST_TRENDHOME_SECRET), 'trendhome')->status === 200);
    }
    sourceExpectApi('REQUEST_TOO_LARGE', 413, fn () => $controller->validateOrder(sourceSignedRequest(str_repeat(' ', SourceIngestionController::MAX_BODY_BYTES + 1), SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
});

test('order validation and the mode guard perform zero database statements', function (): void {
    ['controller' => $controller, 'pdo' => $pdo] = sourceTestController(sourceTestConfig(['trendhome' => ['mode' => 'validation'], 'outletperdele' => ['mode' => 'active']]));
    $payload = sourceTestPayload(['workflowKey' => 'curtain-production', 'workflowVersion' => 1, 'stageId' => 'material-preparation']);
    for ($i = 0; $i < 3; $i++) {
        expect($controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome')->status === 200);
        expect($controller->validateOrder(sourceSignedRequest($payload, SOURCE_TEST_OUTLET_SECRET), 'outletperdele')->status === 200, 'An active source may also validate.');
    }
    expect($pdo->statements === [], 'Validation touched the database: ' . implode(' | ', $pdo->statements));

    sourceExpectApi('SOURCE_NOT_ACTIVE', 403, fn () => $controller->ingestOrder(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    expect($pdo->statements === [], 'A validation source reached the projection writer.');
});

test('unknown, reserved and disabled sources fail closed on every signed route', function (): void {
    $config = sourceTestConfig(
        ['trendhome' => ['mode' => 'active', 'enabled' => 'false'], 'outletperdele' => ['mode' => 'validation', 'enabled' => 'false']],
    );
    ['controller' => $controller, 'pdo' => $pdo, 'limiter' => $limiter] = sourceTestController($config);
    $payload = sourceTestPayload();
    foreach (['validateOrder', 'ingestOrder', 'heartbeat'] as $operation) {
        sourceExpectApi('SOURCE_NOT_CONFIGURED', 503, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
        sourceExpectApi('SOURCE_NOT_CONFIGURED', 503, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_OUTLET_SECRET), 'outletperdele'));
        sourceExpectApi('SOURCE_NOT_CONFIGURED', 503, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'unknown-site'));
        sourceExpectApi('SOURCE_NOT_CONFIGURED', 503, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'b2b'));
        sourceExpectApi('SOURCE_NOT_CONFIGURED', 503, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'trendyol'));
        sourceExpectApi('NOT_FOUND', 404, fn () => $controller->{$operation}(sourceSignedRequest($payload, SOURCE_TEST_TRENDHOME_SECRET), 'Trendhome'));
    }
    expect($pdo->statements === [] && $limiter->hits === [], 'Rejected sources must not reach storage or consume a rate-limit identity.');

    // A secret configured for a reserved key never makes it usable.
    $reserved = sourceTestController(sourceTestConfig(['b2b' => ['mode' => 'active']], ['b2b' => SOURCE_TEST_FUTURE_SECRET]));
    sourceExpectApi('SOURCE_NOT_CONFIGURED', 503, fn () => $reserved['controller']->ingestOrder(sourceSignedRequest($payload, SOURCE_TEST_FUTURE_SECRET), 'b2b'));
});

test('signed heartbeat reports mode and contract only, for validation and active sources', function (): void {
    ['controller' => $controller, 'pdo' => $pdo] = sourceTestController(sourceTestConfig(['trendhome' => ['mode' => 'active'], 'outletperdele' => []]));
    $pdo->exec("CREATE TABLE order_sources (source_key TEXT PRIMARY KEY, status TEXT NOT NULL, last_contact_at TEXT NULL, updated_at TEXT NULL)");
    $pdo->exec("INSERT INTO order_sources (source_key, status) VALUES ('trendhome', 'active'), ('outletperdele', 'active')");
    $pdo->exec("CREATE TABLE workflow_cohort_activations (source_key TEXT NOT NULL, action TEXT NOT NULL, effective_at TEXT NOT NULL, recorded_at TEXT NOT NULL)");
    foreach (['trendhome' => [SOURCE_TEST_TRENDHOME_SECRET, 'active'], 'outletperdele' => [SOURCE_TEST_OUTLET_SECRET, 'validation']] as $key => [$secret, $mode]) {
        $response = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], $secret), $key);
        expect($response->payload === ['ok' => true, 'sourceKey' => $key, 'mode' => $mode, 'productionAuthorityMode' => 'legacy', 'qrAuthorityMode' => 'legacy', 'documentAuthorityMode' => 'legacy', 'trackingAuthorityMode' => 'legacy', 'paymentGateMode' => 'off', 'cancellationSyncMode' => 'disabled', 'confirmare' => ['state' => 'inactive', 'activatedAt' => null], 'orderFacts' => ['pricing', 'dueDate', 'financial', 'contact', 'financialAttention', 'financeTasks', 'paymentFinancing', 'meterBasis', 'productCategory'], 'connectorReadiness' => 1, 'contract' => ['schemaVersion' => 1, 'workflowId' => 'curtain-production', 'workflowVersion' => 1, 'stageCount' => 14]], 'Unexpected heartbeat: ' . sourceJson($response));
        expect(sourceResponseHasNoSecret($response));
    }
    $contacts = $pdo->query('SELECT COUNT(*) FROM order_sources WHERE last_contact_at IS NOT NULL')->fetchColumn();
    expect((int) $contacts === 2, 'Heartbeat keeps recording source contact.');
    sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z', 'secret' => 'x'], SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    // API 2.45.0: the optional connectorReadiness field is strict; a loose report is refused, never half stored.
    sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z', 'connectorReadiness' => ['version' => '2.19.0']], SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
});

test('signed source routes dispatch validate, ingest and heartbeat without browser CORS', function (): void {
    [$auth] = authFixture();
    $config = sourceTestConfig(['trendhome' => ['mode' => 'validation'], 'outletperdele' => ['mode' => 'validation']]);
    $context = new \Arasya\Operations\Http\RequestContext();
    $cookies = new \Arasya\Operations\Security\CookiePolicy($config);
    ['controller' => $controller, 'pdo' => $pdo] = sourceTestController($config);
    $kernel = new \Arasya\Operations\Http\ApiKernel(
        new \Arasya\Operations\Http\AuthController($auth, new \Arasya\Operations\Security\CsrfGuard(new \Arasya\Operations\Security\SessionTokenManager(str_repeat('p', 32))), $cookies, $config, new \Arasya\Operations\Authorization\AuthorizationService(), $context),
        new \Arasya\Operations\Http\HealthController(new PDO('sqlite::memory:'), new \Arasya\Operations\Support\SystemClock()),
        new \Arasya\Operations\Http\CorsPolicy($config->allowedOrigins),
        new \Arasya\Operations\Support\StructuredLogger(static fn (string $line): null => null),
        $cookies,
        $context,
        sources: $controller,
    );
    $send = static function (string $method, string $path, array|string $payload, string $secret) use ($kernel): Response {
        $signed = sourceSignedRequest($payload, $secret);
        return $kernel->handle(new Request($method, $path, $signed->headers, [], $signed->body, '127.0.0.1', 'test', 'req-route', []));
    };
    $payload = sourceTestPayload();
    $valid = $send('POST', '/integrations/sources/trendhome/orders/validate', $payload, SOURCE_TEST_TRENDHOME_SECRET);
    expect($valid->status === 200 && $valid->payload['ok'] === true && $valid->payload['mode'] === 'validation');
    expect(!isset($valid->headers['Access-Control-Allow-Origin']) && sourceResponseHasNoSecret($valid));
    $guarded = $send('POST', '/integrations/sources/trendhome/orders', $payload, SOURCE_TEST_TRENDHOME_SECRET);
    expect($guarded->status === 403 && $guarded->payload['error']['code'] === 'SOURCE_NOT_ACTIVE' && sourceResponseHasNoSecret($guarded));
    expect($send('POST', '/integrations/sources/trendhome/orders/validate/x', $payload, SOURCE_TEST_TRENDHOME_SECRET)->status === 404);
    expect($send('GET', '/integrations/sources/trendhome/orders/validate', $payload, SOURCE_TEST_TRENDHOME_SECRET)->status === 404);
    expect($send('POST', '/integrations/sources/trendhome/validate', $payload, SOURCE_TEST_TRENDHOME_SECRET)->status === 404);
    expect($pdo->statements === [], 'Validation-mode routes never reached the database.');
});

/** A PDOException shaped like a real MySQL failure, whose message deliberately carries SQL, a value and an email. */
function sourceMysqlStylePdoException(string $sqlState, int $driverCode): PDOException
{
    $error = new PDOException("SQLSTATE[{$sqlState}]: Integrity constraint violation: {$driverCode} Duplicate entry 'ion.clientescu@example.com-SKU-SECRET-302' for key 'uq_secret_marker' while running INSERT INTO operational_orders (secret_sql_marker) VALUES ('Ion Clientescu')");
    $error->errorInfo = [$sqlState, $driverCode, "Duplicate entry 'ion.clientescu@example.com-SKU-SECRET-302' for key 'uq_secret_marker'"];
    // Real PDO query errors carry the SQLSTATE string as their code.
    (new ReflectionProperty(Exception::class, 'code'))->setValue($error, $sqlState);
    return $error;
}

/** @return array{kernel: \Arasya\Operations\Http\ApiKernel, lines: ArrayObject<int, string>} */
function sourceKernelWithFailingDatabase(PDOException $failure): array
{
    [$auth] = authFixture();
    $config = sourceTestConfig(['trendhome' => ['mode' => 'active'], 'outletperdele' => ['mode' => 'validation']]);
    $failing = new class ('sqlite::memory:') extends PDO {
        public ?PDOException $failure = null;
        public function prepare(string $query, array $options = []): PDOStatement|false { throw $this->failure; }
        public function exec(string $statement): int|false { throw $this->failure; }
        public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false { throw $this->failure; }
        public function beginTransaction(): bool { throw $this->failure; }
    };
    $failing->failure = $failure;
    $clock = new MutableClock(new DateTimeImmutable('@' . SOURCE_TEST_NOW));
    $limiter = new class implements ApiRateLimiter {
        public function hit(string $scope, string $subject, int $limit, int $windowSeconds): bool { return true; }
    };
    $controller = new SourceIngestionController(new SourceSignatureVerifier($config->sourceSecrets), new OrderProjectionWriter($failing, $clock), $limiter, $clock, SourceRegistry::fromConfig($config));
    $context = new \Arasya\Operations\Http\RequestContext();
    $cookies = new \Arasya\Operations\Security\CookiePolicy($config);
    $lines = new ArrayObject();
    $kernel = new \Arasya\Operations\Http\ApiKernel(
        new \Arasya\Operations\Http\AuthController($auth, new \Arasya\Operations\Security\CsrfGuard(new \Arasya\Operations\Security\SessionTokenManager(str_repeat('p', 32))), $cookies, $config, new \Arasya\Operations\Authorization\AuthorizationService(), $context),
        new \Arasya\Operations\Http\HealthController(new PDO('sqlite::memory:'), new \Arasya\Operations\Support\SystemClock()),
        new \Arasya\Operations\Http\CorsPolicy($config->allowedOrigins),
        new \Arasya\Operations\Support\StructuredLogger(static function (string $line) use ($lines): void { $lines[] = $line; }),
        $cookies,
        $context,
        sources: $controller,
    );
    return ['kernel' => $kernel, 'lines' => $lines];
}

function sourceSendSigned(\Arasya\Operations\Http\ApiKernel $kernel, string $path, array $payload, string $secret): Response
{
    $signed = sourceSignedRequest($payload, $secret);
    return $kernel->handle(new Request('POST', $path, $signed->headers, [], $signed->body, '127.0.0.1', 'test', 'req-pdo-diagnostics', []));
}

test('an ingestion database failure logs only safe SQLSTATE and driver code and answers a generic 500', function (): void {
    ['kernel' => $kernel, 'lines' => $lines] = sourceKernelWithFailingDatabase(sourceMysqlStylePdoException('23000', 1062));
    $response = sourceSendSigned($kernel, '/integrations/sources/trendhome/orders', sourceTestPayload(), SOURCE_TEST_TRENDHOME_SECRET);

    // The caller sees exactly the generic contract, nothing from the database.
    expect($response->status === 500);
    expect($response->payload === ['error' => ['code' => 'INTERNAL_ERROR', 'message' => 'The service could not complete the request.', 'requestId' => 'req-pdo-diagnostics']]);
    $body = sourceJson($response);
    foreach (['23000', '1062', 'sqlstate', 'driver_code', 'PDOException', 'Duplicate', 'INSERT', 'operational_orders'] as $hidden) {
        expect(!str_contains($body, $hidden), "The public 500 response must not carry {$hidden}.");
    }

    expect(count($lines) === 1);
    $line = $lines[0];
    $logged = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
    expect($logged['event'] === 'internal_error' && $logged['level'] === 'error' && $logged['status'] === 500);
    expect($logged['route'] === '/integrations/sources/trendhome/orders' && $logged['method'] === 'POST' && $logged['request_id'] === 'req-pdo-diagnostics');
    expect($logged['exception'] === 'PDOException' && $logged['sqlstate'] === '23000' && $logged['driver_code'] === 1062);
    expect(!array_key_exists('cause', $logged));
    // Neither the driver message, the SQL text, its parameters nor any payload value reaches the log.
    foreach (['Duplicate entry', 'Integrity constraint', 'uq_secret_marker', 'INSERT INTO', 'secret_sql_marker', 'VALUES', 'ion.clientescu@example.com', '@', 'Ion Clientescu', 'Draperie Secret Velvet', 'SKU-SECRET-302', 'Confidential note', 'Str. Privată', '0722000111', 'trace', '.php', SOURCE_TEST_TRENDHOME_SECRET] as $forbidden) {
        expect(!str_contains($line, $forbidden), "The internal_error log line must not contain {$forbidden}.");
    }
});

test('a real driver failure through the projection writer is logged with its SQLSTATE only', function (): void {
    // A schema-less SQLite database makes the real writer fail inside PDO itself (no such table).
    [$auth] = authFixture();
    $config = sourceTestConfig(['trendhome' => ['mode' => 'active'], 'outletperdele' => ['mode' => 'validation']]);
    $pdo = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $clock = new MutableClock(new DateTimeImmutable('@' . SOURCE_TEST_NOW));
    $limiter = new class implements ApiRateLimiter {
        public function hit(string $scope, string $subject, int $limit, int $windowSeconds): bool { return true; }
    };
    $controller = new SourceIngestionController(new SourceSignatureVerifier($config->sourceSecrets), new OrderProjectionWriter($pdo, $clock), $limiter, $clock, SourceRegistry::fromConfig($config), new SourceAuthorityQueries($pdo));
    $context = new \Arasya\Operations\Http\RequestContext();
    $cookies = new \Arasya\Operations\Security\CookiePolicy($config);
    $lines = [];
    $kernel = new \Arasya\Operations\Http\ApiKernel(
        new \Arasya\Operations\Http\AuthController($auth, new \Arasya\Operations\Security\CsrfGuard(new \Arasya\Operations\Security\SessionTokenManager(str_repeat('p', 32))), $cookies, $config, new \Arasya\Operations\Authorization\AuthorizationService(), $context),
        new \Arasya\Operations\Http\HealthController(new PDO('sqlite::memory:'), new \Arasya\Operations\Support\SystemClock()),
        new \Arasya\Operations\Http\CorsPolicy($config->allowedOrigins),
        new \Arasya\Operations\Support\StructuredLogger(static function (string $line) use (&$lines): void { $lines[] = $line; }),
        $cookies,
        $context,
        sources: $controller,
    );
    $response = sourceSendSigned($kernel, '/integrations/sources/trendhome/orders', sourceTestPayload(), SOURCE_TEST_TRENDHOME_SECRET);
    expect($response->status === 500 && $response->payload['error']['code'] === 'INTERNAL_ERROR');
    $logged = json_decode($lines[0] ?? '{}', true, flags: JSON_THROW_ON_ERROR);
    expect(($logged['exception'] ?? null) === 'PDOException' && ($logged['sqlstate'] ?? null) === 'HY000' && is_int($logged['driver_code'] ?? null));
    expect(!str_contains($lines[0], 'no such table') && !str_contains($lines[0], 'SELECT') && !str_contains($lines[0], 'operational_orders'));
});

test('safe exception context keeps only validated structured PDO fields', function (): void {
    $of = static fn (Throwable $error): array => \Arasya\Operations\Support\SafeExceptionContext::of($error);

    // Non-PDO exceptions keep the previous behaviour: the class only.
    expect($of(new RuntimeException('Secret detail for customer@example.com')) === ['exception' => 'RuntimeException']);

    // A connection failure carries no errorInfo; its integer code is the driver code (MySQL 2002).
    $connection = new PDOException('SQLSTATE[HY000] [2002] Resource temporarily unavailable (host db.internal user arasya_app)', 2002);
    expect($of($connection) === ['exception' => 'PDOException', 'driver_code' => 2002]);

    // A wrapped PDO failure names the cause and its safe fields, never the wrapper's message.
    $wrapped = new RuntimeException('Writer failed for Ion Clientescu', 0, sourceMysqlStylePdoException('40001', 1213));
    expect($of($wrapped) === ['exception' => 'RuntimeException', 'cause' => 'PDOException', 'sqlstate' => '40001', 'driver_code' => 1213]);

    // Anything that is not a well-formed SQLSTATE or a bounded positive integer is dropped.
    $malformed = new PDOException('ignored');
    $malformed->errorInfo = ["23000'; DROP TABLE x;--", '1062 Duplicate entry customer@example.com', 'driver message'];
    expect($of($malformed) === ['exception' => 'PDOException']);
    $hostile = new PDOException('ignored');
    $hostile->errorInfo = ['00000', 999_999_999, 'driver message'];
    expect($of($hostile) === ['exception' => 'PDOException']);

    // The logger's redactor keeps these keys (they are diagnostics, not secrets).
    $sanitized = \Arasya\Operations\Support\SensitiveDataRedactor::sanitize($of(sourceMysqlStylePdoException('23000', 1062)));
    expect($sanitized === ['exception' => 'PDOException', 'sqlstate' => '23000', 'driver_code' => 1062]);
});

test('expected API errors and validation are unchanged by the PDO diagnostics', function (): void {
    ['kernel' => $kernel, 'lines' => $lines] = sourceKernelWithFailingDatabase(sourceMysqlStylePdoException('23000', 1062));
    // A validation-mode source is still refused before any database access, as a normal API error.
    $guarded = sourceSendSigned($kernel, '/integrations/sources/outletperdele/orders', sourceTestPayload(), SOURCE_TEST_OUTLET_SECRET);
    expect($guarded->status === 403 && $guarded->payload['error']['code'] === 'SOURCE_NOT_ACTIVE');
    // Zero-write validation never touches the (failing) database and still succeeds.
    $valid = sourceSendSigned($kernel, '/integrations/sources/trendhome/orders/validate', sourceTestPayload(), SOURCE_TEST_TRENDHOME_SECRET);
    expect($valid->status === 200 && $valid->payload['ok'] === true);
    $warning = json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR);
    expect($warning['event'] === 'api_error' && $warning['code'] === 'SOURCE_NOT_ACTIVE' && $warning['status'] === 403);
    expect(!array_key_exists('exception', $warning) && !array_key_exists('sqlstate', $warning) && !array_key_exists('driver_code', $warning));
});

test('migrations stay ordered through 051 (040 reserved) and the canonical workflow keeps its 14 stages', function (): void {
    $migrations = array_map('basename', glob(dirname(__DIR__) . '/database/migrations/*.sql') ?: []);
    // 032-034 are reserved by open pull requests (line readiness, cancellation control and sync); 035 follows them.
    // 040 is reserved for unrelated work; 041 is the SmartBill invoicing schema (owner closure 2026-10-25); 042 stores
    // each shop's Confirmare readiness report (security integration 2026-10-25). 044: finance verification requests (2.50.0).
    // 063: Operation Simplification V1 (2.82.0): the yellow mark, the decision follow-ups and the desk display copy (additive).
    // 053: Production Intelligence V2 sold-meter facts, ledger and exclusions (2.70.0, additive, ungranted). 056: the order resolver permission and role template (2.75.0, assigned to nobody).
    // 045: the shop employee deletes the order's invoice (2.54.0). 046: ungranted Finance read-only app. 047: Finance V0.3 company onboarding (ungranted). 048: Finance V0.3.1 verification centre (ungranted). 049: Finance V0.4.0 owner-direct colour and limit decisions (ungranted). 050: B2B order types and service route (applied after 051 on the live schema; the two are independent). 051: Trendyol AWB station (one table, ungranted template).
    expect(count($migrations) === 63 && $migrations[62] === '066_advance_exemption_basis.sql' && $migrations[61] === '065_store_auto_invoice.sql' && $migrations[60] === '064_store_workspace.sql' && $migrations[59] === '063_operation_simplification.sql' && $migrations[58] === '062_finance_display_and_source_timings.sql' && $migrations[57] === '061_finance_payment_corrections.sql' && $migrations[56] === '060_finance_task_amounts.sql' && $migrations[55] === '059_awb_reopened.sql' && $migrations[54] === '057_b2b_sold_meters.sql' && $migrations[53] === '056_order_resolver.sql' && $migrations[52] === '055_product_catalog_categories.sql' && $migrations[51] === '054_confirmare_finance_holds.sql' && $migrations[50] === '053_production_intelligence.sql' && $migrations[49] === '052_finance_collections.sql' && $migrations[48] === '051_trendyol_awb_station.sql' && $migrations[47] === '050_b2b_order_types.sql' && $migrations[46] === '049_finance_owner_risk_limit_decisions.sql' && $migrations[45] === '048_finance_verification_center.sql' && $migrations[44] === '047_finance_company_onboarding.sql' && $migrations[43] === '046_finance_application.sql' && $migrations[42] === '045_invoice_delete.sql' && $migrations[41] === '044_finance_verification_requests.sql' && $migrations[40] === '043_confirmare_dual_store.sql' && $migrations[39] === '042_confirmare_connector_readiness.sql' && $migrations[38] === '041_smartbill_invoicing.sql' && !in_array('040', array_map(static fn (string $name): string => substr($name, 0, 3), $migrations), true) && $migrations[37] === '039_confirmare_finance.sql' && $migrations[36] === '038_confirmare_source_access.sql' && $migrations[35] === '037_confirmare_contacts.sql' && $migrations[34] === '036_confirmare_operations.sql' && $migrations[33] === '035_workflow_cohort.sql' && $migrations[32] === '034_order_cancellation_sync.sql' && $migrations[31] === '033_order_cancellation_control.sql' && $migrations[30] === '031_production_assisted_checkpoints.sql' && $migrations[29] === '030_production_route_reconciliation.sql' && $migrations[28] === '029_production_manifest_routing.sql' && $migrations[27] === '028_production_work_units.sql' && $migrations[23] === '024_tailoring_quality_supervision.sql' && $migrations[24] === '025_source_payment_gate.sql' && $migrations[25] === '026_trendyol_product_identity.sql' && $migrations[26] === '027_employee_staff_locale.sql' && str_starts_with($migrations[0], '001_') && str_starts_with($migrations[16], '017_') && $migrations[17] === '018_production_authority.sql' && $migrations[18] === '019_production_qr_authority.sql' && $migrations[19] === '020_production_document_authority.sql' && $migrations[20] === '021_document_scopes.sql' && $migrations[21] === '022_trendyol_intake.sql' && $migrations[22] === '023_source_scoped_stage_authorization.sql');
    expect(count(CanonicalProductionWorkflowContract::STAGES) === 14);
    expect(array_keys(CanonicalProductionWorkflowContract::STAGES) === ['waiting', 'material-preparation', 'workshop-receiving', 'labeling', 'material-straightening', 'bottom-hem', 'side-hem', 'ironing', 'height', 'header-tape', 'sewing-finishing', 'quality-control', 'packing', 'delivery']);
    // 018 is additive: it never converts the authority of existing orders.
    $sql = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/018_production_authority.sql');
    expect(preg_match('/UPDATE\s+operational_orders|DELETE\s+FROM|DROP\s+TABLE|production_authority\s*=/i', $sql) === 0, '018 must not rewrite orders or drop data.');
    // 023 is additive: one new table, no change to existing grants, employees or orders.
    $scopes = (string) file_get_contents(dirname(__DIR__) . '/database/migrations/023_source_scoped_stage_authorization.sql');
    $statements = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/'], '', $scopes);
    expect(preg_match('/\b(UPDATE|DELETE|DROP|ALTER|INSERT|TRUNCATE|RENAME)\b/i', $statements) === 0 && substr_count($statements, 'CREATE TABLE IF NOT EXISTS employee_stage_source_scopes') === 1, '023 must only create the scope table.');
    // 024 is additive: it widens constraints and adds nullable columns; the only data change is the new
    // reasons and the attributable flag of the existing material-defect reason. No drop, delete or rename.
    $supervision = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/', '/DROP CONSTRAINT chk_[a-z_]+;/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/024_tailoring_quality_supervision.sql'));
    expect(preg_match('/\b(DELETE|DROP|TRUNCATE|RENAME)\b/i', $supervision) === 0, '024 must not delete or drop anything except re-created CHECK constraints.');
    expect(preg_match_all('/\bUPDATE\s+([a-z_]+)/i', $supervision, $updates) === 1 && $updates[1] === ['production_fault_reasons'], '024 updates only the material-defect reason flag.');
    // 025 is additive: nullable payment gate columns and their CHECKs on operational_orders. No row is rewritten.
    $gate = preg_replace(['/^\s*--.*$/m'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/025_source_payment_gate.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|INSERT)\b/i', $gate) === 0 && substr_count($gate, 'ALTER TABLE operational_orders') === 1 && substr_count($gate, 'NOT NULL') === 0, '025 must only add nullable columns.');
    // 026 is additive: two nullable line columns, two new tables and one re-created CHECK (a new event action). No row is rewritten.
    $identity = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/', '/DROP CONSTRAINT chk_trendyol_intake_events_action;/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/026_trendyol_product_identity.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|INSERT)\b/i', $identity) === 0 && substr_count($identity, 'CREATE TABLE IF NOT EXISTS') === 2 && substr_count($identity, "'production_identity_corrected'") === 1, '026 must only add columns, tables and the correction event action.');
    // 027 is additive: one nullable Staff language column with its CHECK on employees. No row is rewritten and no
    // grant, role, stage, session or password column is touched.
    $locale = preg_replace(['/^\s*--.*$/m'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/027_employee_staff_locale.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|INSERT|NOT NULL|DEFAULT)\b/i', $locale) === 0 && substr_count($locale, 'ALTER TABLE employees') === 1 && substr_count($locale, 'ADD COLUMN') === 1 && str_contains($locale, "staff_locale IN ('ro', 'tr', 'en', 'si')") && preg_match('/password|authorization_version|status|role_id|department_id/', $locale) === 0, '027 must only add the nullable staff_locale column.');
    // 028 is additive and re-runnable: only CREATE TABLE IF NOT EXISTS and one INSERT IGNORE of the disabled flag.
    // No existing table is altered, no row rewritten, no grant or role touched.
    $units = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/028_production_work_units.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|ALTER)\b/i', $units) === 0 && substr_count($units, 'CREATE TABLE IF NOT EXISTS') === 8 && substr_count($units, 'INSERT IGNORE INTO production_feature_flags') === 1
        && preg_match('/role_permissions|employee_role_assignments|INTO\s+operational_/i', $units) === 0, '028 must only create its tables and the disabled flag.');
    // 029 is additive and re-runnable: CREATE TABLE IF NOT EXISTS, one INSERT IGNORE of the disabled piece_routing flag
    // and one idempotent MODIFY that only relaxes production_tracks.origin_exception_uuid to NULL. No row is rewritten,
    // no grant, role, order or item is touched, and 028 itself is unchanged.
    $manifest = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/029_production_manifest_routing.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME)\b/i', $manifest) === 0 && substr_count($manifest, 'CREATE TABLE IF NOT EXISTS') === 15
        && preg_match_all('/ALTER TABLE ([a-z_]+)/i', $manifest, $alters) === 1 && $alters[1] === ['production_tracks'] && str_contains($manifest, 'MODIFY origin_exception_uuid CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL;')
        && substr_count($manifest, "VALUES ('piece_routing', 0,") === 1
        && preg_match('/role_permissions|employee_role_assignments|INTO\s+operational_/i', $manifest) === 0, '029 must only create its tables, the disabled flag and relax one column.');
    expect(hash_file('sha256', dirname(__DIR__) . '/database/migrations/028_production_work_units.sql') === 'e147e1149628120a83d0f084273084c07e3e71b3989c394cb92d17cfb708ed91', 'the applied definition of 028 is never edited');    // 035 is additive and re-runnable: two CREATE TABLE IF NOT EXISTS, one guarded ALTER that only adds nullable cohort
    // columns, a key and checks to operational_orders; it never writes a row and never touches an existing order.
    $cohort = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/035_workflow_cohort.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|INSERT|MODIFY|CHANGE)\b/i', $cohort) === 0 && substr_count($cohort, 'CREATE TABLE IF NOT EXISTS') === 3
        && preg_match_all('/ALTER TABLE ([a-z_]+)/i', $cohort, $cohortAlters) === 1 && $cohortAlters[1] === ['operational_orders']
        && str_contains($cohort, "column_name = 'workflow_cohort'") && substr_count($cohort, 'ADD COLUMN') === 5 && str_contains($cohort, "'DO 0'"), '035 must only add its tables and nullable columns, guarded.');
    // 036 is additive and re-runnable too: its new tables and three guarded ALTERs that add nullable columns (assignment and
    // clearance to order_confirmations; source facts and the financial clearance to operational_orders); no row is written, no scope is granted and no existing order or confirmation is touched.
    $operations = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/036_confirmare_operations.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|INSERT|MODIFY|CHANGE)\b/i', $operations) === 0 && substr_count($operations, 'CREATE TABLE IF NOT EXISTS') === 5
        && preg_match_all('/ALTER TABLE ([a-z_]+)/i', $operations, $operationsAlters) === 3 && $operationsAlters[1] === ['order_confirmations', 'operational_orders', 'operational_orders']
        && str_contains($operations, "column_name = 'assigned_employee_uuid'") && str_contains($operations, "column_name = 'source_pricing_fingerprint'") && str_contains($operations, "column_name = 'source_financial_state'")
        && substr_count($operations, 'ADD COLUMN') === 15 && substr_count($operations, "'DO 0'") === 3, '036 must only add its tables and nullable or defaulted columns, guarded.');
    // 037 is one append-only table: no ALTER, no row written, no scope granted, no order or confirmation touched.
    $contacts = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/037_confirmare_contacts.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|INSERT|MODIFY|CHANGE|ALTER)\b/i', $contacts) === 0 && substr_count($contacts, 'CREATE TABLE IF NOT EXISTS') === 1
        && str_contains($contacts, 'order_confirmation_contacts') && str_contains($contacts, "CHECK (outcome IN ('confirmed', 'no_answer', 'callback', 'needs_correction'))")
        && preg_match('/duration|recording|phone|email|note|comment|text/i', $contacts) === 0, '037 must only create the append-only contact table, without customer data or free text.');
    // 038 adds two append-only audit tables and three nullable columns (guarded): no row written, nothing granted, no
    // order touched, and no column that could hold a telephone number or an amount.
    $access = preg_replace(['/^\s*--.*$/m', '/ON (UPDATE|DELETE) RESTRICT/'], '', (string) file_get_contents(dirname(__DIR__) . '/database/migrations/038_confirmare_source_access.sql'));
    expect(preg_match('/\b(UPDATE|DELETE|DROP|TRUNCATE|RENAME|INSERT|MODIFY|CHANGE)\b/i', $access) === 0 && substr_count($access, 'CREATE TABLE IF NOT EXISTS') === 2
        && preg_match_all('/ALTER TABLE ([a-z_]+)/i', $access, $accessAlters) === 1 && $accessAlters[1] === ['operational_orders'] && substr_count($access, 'ADD COLUMN') === 2
        && str_contains($access, "column_name = 'source_contact_phone'") && substr_count($access, "'DO 0'") === 1
        && preg_match('/phone_number|amount|price|total|email|address|body|payload/i', $access) === 0, '038 must only add its audit tables and the nullable contact and attention facts, guarded, without customer data.');
});

test('payment gate mode is per source, defaults to off and an unreadable value falls back to off', function (): void {
    $registry = SourceRegistry::fromConfig(sourceTestConfig([
        'trendhome' => ['mode' => 'active', 'paymentGate' => 'Enforce'],
        'outletperdele' => ['mode' => 'active', 'paymentGate' => 'sometimes'],
    ]));
    expect($registry->find('trendhome')?->paymentGateMode === \Arasya\Operations\Production\PaymentGateMode::Enforce);
    expect($registry->find('outletperdele')?->paymentGateMode === \Arasya\Operations\Production\PaymentGateMode::Off);
    expect(in_array(['code' => 'invalid_payment_gate_mode', 'sourceKey' => 'outletperdele'], $registry->issues(), true));
    $modes = \Arasya\Operations\Production\ProductionAuthorityModes::fromRegistry($registry);
    expect($modes->paymentGateModeFor('trendhome') === \Arasya\Operations\Production\PaymentGateMode::Enforce && $modes->paymentGateModeFor('b2b') === \Arasya\Operations\Production\PaymentGateMode::Off && $modes->paymentGateModeFor('trendyol') === \Arasya\Operations\Production\PaymentGateMode::Off);
    $gate = \Arasya\Operations\Production\PaymentGate::class;
    expect($gate::state(null, null) === 'unknown' && $gate::state('online', 'not_required') === 'online' && $gate::state('cod', 'confirmed') === 'confirmed' && $gate::state('cod', 'partial') === 'partial' && $gate::state('cod', 'waiting') === 'waiting' && $gate::state('cod', 'not_required') === 'not_required' && $gate::state('unverified', 'waiting') === 'unverified');
    expect($gate::blocksStart($modes, 'trendhome', 'cod', 'waiting') && $gate::blocksStart($modes, 'trendhome', null, null) && !$gate::blocksStart($modes, 'trendhome', 'cod', 'confirmed') && !$gate::blocksStart($modes, 'trendhome', 'online', 'not_required') && $gate::blocksStart($modes, 'trendhome', 'unverified', 'waiting'));
    expect(!$gate::blocksStart($modes, 'outletperdele', 'cod', 'waiting') && !$gate::blocksStart($modes, 'b2b', null, null) && !$gate::blocksStart($modes, 'trendyol', null, null), 'only an enforced source gate blocks; B2B and Trendyol never');
    expect($gate::view($modes, 'outletperdele', 'cod', 'waiting', 'waiting', null) === null, 'an off gate adds nothing to the order view');
});

test('document authority mode is per source, defaults to legacy and enforces only with QR authority enforce', function (): void {
    $registry = SourceRegistry::fromConfig(sourceTestConfig([
        'trendhome' => ['mode' => 'active', 'authority' => 'enforce', 'qrAuthority' => 'enforce', 'documentAuthority' => 'Enforce'],
        'outletperdele' => ['mode' => 'active', 'authority' => 'enforce', 'qrAuthority' => 'observe', 'documentAuthority' => 'enforce'],
    ]));
    expect($registry->find('trendhome')?->documentAuthorityMode === \Arasya\Operations\Production\DocumentAuthorityMode::Enforce);
    expect($registry->find('outletperdele')?->documentAuthorityMode === \Arasya\Operations\Production\DocumentAuthorityMode::Observe, 'Document enforce without QR enforce runs as observe.');
    expect(in_array(['code' => 'document_authority_requires_qr_enforce', 'sourceKey' => 'outletperdele'], $registry->issues(), true));
    $modes = ProductionAuthorityModes::fromRegistry($registry);
    expect($modes->documentModeFor('trendhome') === \Arasya\Operations\Production\DocumentAuthorityMode::Enforce && $modes->documentModeFor('b2b') === \Arasya\Operations\Production\DocumentAuthorityMode::Legacy);
    expect(\Arasya\Operations\Document\DocumentService::documentAuthorityOf($modes, 'trendhome', 'operations') === 'arasya');
    expect(\Arasya\Operations\Document\DocumentService::documentAuthorityOf($modes, 'trendhome', 'source') === 'source', 'Orders the source still manages keep the source ticket.');
    expect(\Arasya\Operations\Document\DocumentService::documentAuthorityOf($modes, 'b2b', 'operations') === 'arasya' && \Arasya\Operations\Document\DocumentService::documentAuthorityOf($modes, 'trendyol', 'source') === 'arasya', 'Internal and unmanaged sources are unchanged.');
    $unset = SourceRegistry::fromConfig(sourceTestConfig(['trendhome' => ['mode' => 'active', 'documentAuthority' => 'on']]));
    expect($unset->find('trendhome')?->documentAuthorityMode === \Arasya\Operations\Production\DocumentAuthorityMode::Legacy && $unset->find('trendhome')?->canIngest() === true);
    expect(in_array(['code' => 'invalid_document_authority_mode', 'sourceKey' => 'trendhome'], $unset->issues(), true));
    expect(\Arasya\Operations\Document\DocumentService::documentAuthorityOf(ProductionAuthorityModes::fromRegistry($unset), 'trendhome', 'operations') === 'source', 'Legacy: the source ticket stays.');
});

test('production authority mode is per source, defaults to legacy and never disables a source', function (): void {
    $registry = SourceRegistry::fromConfig(sourceTestConfig(['trendhome' => ['mode' => 'active', 'authority' => 'Enforce'], 'outletperdele' => ['mode' => 'active']]));
    expect($registry->find('trendhome')?->authorityMode === ProductionAuthorityMode::Enforce);
    expect($registry->find('outletperdele')?->authorityMode === ProductionAuthorityMode::Legacy, 'Unset authority mode is legacy.');
    $modes = ProductionAuthorityModes::fromRegistry($registry);
    expect($modes->modeFor('trendhome') === ProductionAuthorityMode::Enforce && $modes->modeFor('outletperdele') === ProductionAuthorityMode::Legacy);
    expect($modes->modeFor('b2b') === ProductionAuthorityMode::Legacy && !$modes->isManagedSource('b2b') && $modes->modeFor('trendyol') === ProductionAuthorityMode::Legacy);

    $invalid = SourceRegistry::fromConfig(sourceTestConfig(['trendhome' => ['mode' => 'active', 'authority' => 'on'], 'outletperdele' => ['authority' => 'observe']]));
    expect($invalid->find('trendhome')?->authorityMode === ProductionAuthorityMode::Legacy && $invalid->find('trendhome')?->canIngest() === true, 'An unreadable authority mode falls back to legacy and keeps ingestion working.');
    expect(in_array(['code' => 'invalid_authority_mode', 'sourceKey' => 'trendhome'], $invalid->issues(), true));
    expect($invalid->find('outletperdele')?->authorityMode === ProductionAuthorityMode::Observe);

    $home = sys_get_temp_dir() . '/arasya-authority-config-' . bin2hex(random_bytes(6));
    mkdir($home . '/arasya-config', 0700, true);
    try {
        file_put_contents($home . '/arasya-config/secrets.json', json_encode([
            'ARASYA_APP_SECRET' => str_repeat('j', 32), 'DB_NAME' => 'db', 'DB_USER_NAME' => 'u', 'DB_USER_PASSWORD' => 'p', 'ARASYA_ALLOWED_ORIGINS' => ['https://staff.arasyahome.ro'],
            'ARASYA_SOURCE_SECRET_TRENDHOME' => SOURCE_TEST_TRENDHOME_SECRET, 'ARASYA_SOURCE_MODE_TRENDHOME' => 'active', 'ARASYA_SOURCE_AUTHORITY_TRENDHOME' => 'observe',
            'ARASYA_SOURCE_SECRET_OUTLETPERDELE' => SOURCE_TEST_OUTLET_SECRET, 'ARASYA_SOURCE_MODE_OUTLETPERDELE' => 'active',
        ], JSON_THROW_ON_ERROR));
        chmod($home . '/arasya-config/secrets.json', 0600);
        $file = SourceRegistry::fromConfig(Config::fromEnvironment(new ConfigLoader(['HOME' => $home])));
        expect($file->find('trendhome')?->authorityMode === ProductionAuthorityMode::Observe, 'ARASYA_SOURCE_AUTHORITY_<SOURCE> is read from the private configuration file.');
        expect($file->find('outletperdele')?->authorityMode === ProductionAuthorityMode::Legacy && $file->issues() === []);
    } finally {
        @unlink($home . '/arasya-config/secrets.json');
        @rmdir($home . '/arasya-config');
        @rmdir($home);
    }
});

test('QR authority mode is per source, defaults to legacy and enforce requires production authority enforce', function (): void {
    $registry = SourceRegistry::fromConfig(sourceTestConfig([
        'trendhome' => ['mode' => 'active', 'authority' => 'enforce', 'qrAuthority' => 'Enforce'],
        'outletperdele' => ['mode' => 'active', 'authority' => 'enforce'],
    ]));
    expect($registry->find('trendhome')?->qrAuthorityMode === QrAuthorityMode::Enforce && $registry->issues() === []);
    expect($registry->find('outletperdele')?->qrAuthorityMode === QrAuthorityMode::Legacy, 'Unset QR authority mode is legacy.');
    $modes = ProductionAuthorityModes::fromRegistry($registry);
    expect($modes->qrModeFor('trendhome') === QrAuthorityMode::Enforce && $modes->qrModeFor('outletperdele') === QrAuthorityMode::Legacy && $modes->qrModeFor('b2b') === QrAuthorityMode::Legacy);
    expect($modes->modeFor('trendhome') === ProductionAuthorityMode::Enforce, 'The QR mode never changes the production authority mode.');

    $guarded = SourceRegistry::fromConfig(sourceTestConfig([
        'trendhome' => ['mode' => 'active', 'authority' => 'observe', 'qrAuthority' => 'enforce'],
        'outletperdele' => ['mode' => 'active', 'qrAuthority' => 'sometimes'],
    ]));
    expect($guarded->find('trendhome')?->qrAuthorityMode === QrAuthorityMode::Observe && $guarded->find('trendhome')?->canIngest() === true, 'QR enforce without production enforce runs as observe and keeps ingestion working.');
    expect(in_array(['code' => 'qr_authority_requires_production_enforce', 'sourceKey' => 'trendhome'], $guarded->issues(), true));
    expect($guarded->find('outletperdele')?->qrAuthorityMode === QrAuthorityMode::Legacy && in_array(['code' => 'invalid_qr_authority_mode', 'sourceKey' => 'outletperdele'], $guarded->issues(), true), 'An unreadable QR mode falls back to legacy.');

    $home = sys_get_temp_dir() . '/arasya-qr-config-' . bin2hex(random_bytes(6));
    mkdir($home . '/arasya-config', 0700, true);
    try {
        file_put_contents($home . '/arasya-config/secrets.json', json_encode([
            'ARASYA_APP_SECRET' => str_repeat('j', 32), 'DB_NAME' => 'db', 'DB_USER_NAME' => 'u', 'DB_USER_PASSWORD' => 'p', 'ARASYA_ALLOWED_ORIGINS' => ['https://staff.arasyahome.ro'],
            'ARASYA_SOURCE_SECRET_TRENDHOME' => SOURCE_TEST_TRENDHOME_SECRET, 'ARASYA_SOURCE_MODE_TRENDHOME' => 'active', 'ARASYA_SOURCE_AUTHORITY_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_QR_AUTHORITY_TRENDHOME' => 'observe',
            'ARASYA_SOURCE_SECRET_OUTLETPERDELE' => SOURCE_TEST_OUTLET_SECRET, 'ARASYA_SOURCE_MODE_OUTLETPERDELE' => 'active',
        ], JSON_THROW_ON_ERROR));
        chmod($home . '/arasya-config/secrets.json', 0600);
        $file = SourceRegistry::fromConfig(Config::fromEnvironment(new ConfigLoader(['HOME' => $home])));
        expect($file->find('trendhome')?->qrAuthorityMode === QrAuthorityMode::Observe && $file->find('trendhome')?->authorityMode === ProductionAuthorityMode::Enforce, 'ARASYA_SOURCE_QR_AUTHORITY_<SOURCE> is read from the private configuration file.');
        expect($file->find('outletperdele')?->qrAuthorityMode === QrAuthorityMode::Legacy && $file->issues() === []);
    } finally {
        @unlink($home . '/arasya-config/secrets.json');
        @rmdir($home . '/arasya-config');
        @rmdir($home);
    }
});

test('heartbeat reports the source authority mode without changing the contract', function (): void {
    ['controller' => $controller, 'pdo' => $pdo] = sourceTestController(sourceTestConfig(['trendhome' => ['mode' => 'active', 'authority' => 'enforce'], 'outletperdele' => ['authority' => 'observe']]));
    $pdo->exec("CREATE TABLE order_sources (source_key TEXT PRIMARY KEY, status TEXT NOT NULL, last_contact_at TEXT NULL, updated_at TEXT NULL)");
    $pdo->exec("INSERT INTO order_sources (source_key, status) VALUES ('trendhome', 'active'), ('outletperdele', 'active')");
    $pdo->exec("CREATE TABLE workflow_cohort_activations (source_key TEXT NOT NULL, action TEXT NOT NULL, effective_at TEXT NOT NULL, recorded_at TEXT NOT NULL)");
    $home = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], SOURCE_TEST_TRENDHOME_SECRET), 'trendhome');
    $outlet = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], SOURCE_TEST_OUTLET_SECRET), 'outletperdele');
    expect($home->payload['productionAuthorityMode'] === 'enforce' && $home->payload['mode'] === 'active' && $home->payload['contract']['stageCount'] === 14);
    expect($outlet->payload['productionAuthorityMode'] === 'observe' && $outlet->payload['mode'] === 'validation');
    expect($home->payload['qrAuthorityMode'] === 'legacy' && $outlet->payload['qrAuthorityMode'] === 'legacy', 'The heartbeat also reports the QR authority mode (legacy by default).');
    // API 2.37.0: the Confirmare activation comes from the recorded activation history only, never from configuration.
    expect($home->payload['confirmare'] === ['state' => 'inactive', 'activatedAt' => null], 'No recorded activation: inactive.');
    $pdo->exec("INSERT INTO workflow_cohort_activations (source_key, action, effective_at, recorded_at) VALUES ('trendhome', 'activated', '2026-09-01 01:00:00.123456', '2026-09-01 00:40:00.000000')");
    $home = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], SOURCE_TEST_TRENDHOME_SECRET), 'trendhome');
    $outlet = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], SOURCE_TEST_OUTLET_SECRET), 'outletperdele');
    expect($home->payload['confirmare'] === ['state' => 'active', 'activatedAt' => '2026-09-01T01:00:00.123456Z'] && $outlet->payload['confirmare']['state'] === 'inactive', 'Activation is per source: ' . sourceJson($home));
    $pdo->exec("INSERT INTO workflow_cohort_activations (source_key, action, effective_at, recorded_at) VALUES ('trendhome', 'suspended', '2026-09-02 02:00:00.000000', '2026-09-02 02:00:00.000000')");
    $home = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], SOURCE_TEST_TRENDHOME_SECRET), 'trendhome');
    expect($home->payload['confirmare'] === ['state' => 'suspended', 'activatedAt' => '2026-09-01T01:00:00.123456Z'], 'A suspension keeps the first activation instant (the protection instant): ' . sourceJson($home));
    // A scheduled first activation is announced before its instant, so the source arms its fence in time.
    $pdo->exec("INSERT INTO workflow_cohort_activations (source_key, action, effective_at, recorded_at) VALUES ('outletperdele', 'scheduled', '2099-01-01 00:00:00.000000', '2026-09-02 02:00:00.000000')");
    $outlet = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], SOURCE_TEST_OUTLET_SECRET), 'outletperdele');
    expect($outlet->payload['confirmare'] === ['state' => 'scheduled', 'activatedAt' => '2099-01-01T00:00:00.000000Z'], 'Scheduled: ' . sourceJson($outlet));
    $pdo->exec("INSERT INTO workflow_cohort_activations (source_key, action, effective_at, recorded_at) VALUES ('outletperdele', 'cancelled', '2026-09-02 03:00:00.000000', '2026-09-02 03:00:00.000000')");
    $outlet = $controller->heartbeat(sourceSignedRequest(['sentAt' => '2026-10-07T10:00:00Z'], SOURCE_TEST_OUTLET_SECRET), 'outletperdele');
    expect($outlet->payload['confirmare'] === ['state' => 'inactive', 'activatedAt' => null], 'A cancelled schedule announces nothing.');
    foreach ([['sentAt' => 'x', 'confirmareArmedAt' => '2026-10-22T01:00:00Z'], ['sentAt' => 'x', 'confirmareArmedAt' => null], ['sentAt' => 'x', 'confirmareArmedAt' => 5], ['sentAt' => 'x', 'confirmare' => 'active']] as $bad) {
        sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->heartbeat(sourceSignedRequest($bad, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    }
});

test('signed order authority answers production facts only and rejects malformed requests without storage', function (): void {
    ['controller' => $controller, 'pdo' => $pdo] = sourceTestController(sourceTestConfig(['trendhome' => ['mode' => 'validation', 'authority' => 'observe'], 'outletperdele' => []]));
    foreach ([['orderIds' => []], ['orderIds' => array_map('strval', range(1, 51))], ['orderIds' => ['1', '1']], ['orderIds' => ['bad id']], ['orderIds' => [63366]], ['orderIds' => ['1'], 'x' => 1], ['ids' => ['1']]] as $bad) {
        sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => $controller->orderAuthority(sourceSignedRequest($bad, SOURCE_TEST_TRENDHOME_SECRET), 'trendhome'));
    }
    sourceExpectApi('SOURCE_SIGNATURE_INVALID', 401, fn () => $controller->orderAuthority(sourceSignedRequest(['orderIds' => ['1']], SOURCE_TEST_OUTLET_SECRET), 'trendhome'));
    expect($pdo->statements === [], 'Rejected authority requests never reach storage.');

    $pdo->exec("CREATE TABLE operational_orders (global_order_id TEXT PRIMARY KEY, source_key TEXT NOT NULL, production_authority TEXT NOT NULL, production_stage_id TEXT NOT NULL, production_version INTEGER NOT NULL, operational_status TEXT NOT NULL, production_completed_at TEXT NULL)");
    $pdo->exec("INSERT INTO operational_orders VALUES ('trendhome:63366', 'trendhome', 'operations', 'ironing', 4, 'in_progress', NULL), ('trendhome:63360', 'trendhome', 'source', 'waiting', 1, 'unavailable', NULL), ('outletperdele:63366', 'outletperdele', 'operations', 'delivery', 9, 'in_progress', '2026-10-07 10:00:00')");
    $before = count($pdo->statements);
    // Validation-mode sources may ask: the call is read-only.
    $response = $controller->orderAuthority(sourceSignedRequest(['orderIds' => ['63366', '63360', '1']], SOURCE_TEST_TRENDHOME_SECRET), 'trendhome');
    expect($response->status === 200 && $response->payload['ok'] === true && $response->payload['sourceKey'] === 'trendhome' && $response->payload['productionAuthorityMode'] === 'observe');
    expect($response->payload['orders'] === [
        ['orderId' => '63366', 'globalOrderId' => 'trendhome:63366', 'exists' => true, 'productionAuthority' => 'operations', 'productionStageId' => 'ironing', 'productionVersion' => 4, 'operationalStatus' => 'in_progress', 'productionCompleted' => false],
        ['orderId' => '63360', 'globalOrderId' => 'trendhome:63360', 'exists' => true, 'productionAuthority' => 'source', 'productionStageId' => 'waiting', 'productionVersion' => 1, 'operationalStatus' => 'unavailable', 'productionCompleted' => false],
        ['orderId' => '1', 'globalOrderId' => 'trendhome:1', 'exists' => false, 'productionAuthority' => null, 'productionStageId' => null, 'productionVersion' => null, 'operationalStatus' => null, 'productionCompleted' => false],
    ], 'Unexpected authority answer: ' . sourceJson($response));
    $writes = array_filter(array_slice($pdo->statements, $before), static fn (string $sql): bool => preg_match('/^\s*(INSERT|UPDATE|DELETE|BEGIN)/i', $sql) === 1);
    expect($writes === [], 'The authority answer never writes, not even the contact time.');
    expect(sourceResponseHasNoSecret($response) && !str_contains(sourceJson($response), 'ARASYA:Q1'), 'No secret and no QR value is returned.');
});

test('Confirmare cohort: Bucharest cutover boundaries, activation instant, evidence kinds and the order-bound gate', function (): void {
    $w = \Arasya\Operations\Production\WorkflowCohort::class;
    $bucharest = new DateTimeZone('Europe/Bucharest');
    $at = static fn (string $local): DateTimeImmutable => (new DateTimeImmutable($local, $bucharest))->setTimezone(new DateTimeZone('UTC'));
    // The business transition date is 2026-10-22 00:00 in Bucharest (EEST, UTC+3; DST ends on 25 October).
    expect($w::cutover() == $at('2026-10-22 00:00:00') && $at('2026-10-22 00:00:00')->format('Y-m-d\TH:i:s\Z') === '2026-10-21T21:00:00Z');
    $now = $at('2026-10-23 12:00:00');
    $active = static fn (string $local): DateTimeImmutable => $at($local);
    $submitted = static fn (string $local, string $kind = 'store_api'): array => ['submittedAt' => $at($local), 'evidence' => $kind];
    // Activated exactly at the business transition date: the three seconds around midnight.
    $midnight = $active('2026-10-22 00:00:00');
    expect($w::classify($midnight, $submitted('2026-10-21 23:59:59'), $now) === ['cohort' => 'legacy', 'reason' => 'submitted_before_activation']);
    expect($w::classify($midnight, $submitted('2026-10-22 00:00:00'), $now) === ['cohort' => 'confirmare', 'reason' => 'submitted_after_activation']);
    expect($w::classify($midnight, $submitted('2026-10-22 00:00:01'), $now) === ['cohort' => 'confirmare', 'reason' => 'submitted_after_activation']);
    // Microsecond precision at the activation instant.
    $precise = new DateTimeImmutable('2026-10-22T06:00:00.500000Z');
    expect($w::classify($precise, ['submittedAt' => new DateTimeImmutable('2026-10-22T06:00:00.499999Z'), 'evidence' => 'checkout'], $now)['cohort'] === 'legacy');
    expect($w::classify($precise, ['submittedAt' => new DateTimeImmutable('2026-10-22T06:00:00.500000Z'), 'evidence' => 'checkout'], $now)['cohort'] === 'confirmare');
    // The actual activation, not the business date, decides: an order created on 22 October before the activation stays legacy.
    $late = $active('2026-10-24 09:30:00');
    expect($w::classify($late, $submitted('2026-10-23 10:00:00'), $now) === ['cohort' => 'legacy', 'reason' => 'submitted_before_activation']);
    // The same instant written with another source-local offset is the same instant.
    $offset = ['submittedAt' => new DateTimeImmutable('2026-10-22T02:00:00+05:00'), 'evidence' => 'checkout']; // 21:00Z on the 21st
    expect($w::classify($midnight, $offset, $now)['cohort'] === 'confirmare');
    $offsetEarly = ['submittedAt' => new DateTimeImmutable('2026-10-21T22:59:59-00:00'), 'evidence' => 'checkout']; // 01:59:59 Bucharest on the 22nd
    expect($w::classify($midnight, $offsetEarly, $now)['cohort'] === 'confirmare' && $w::classify($active('2026-10-22 02:00:00'), $offsetEarly, $now)['cohort'] === 'legacy');
    // No activation, suspension, missing / unknown / future / inconsistent evidence.
    expect($w::classify(null, $submitted('2026-10-23 10:00:00'), $now) === ['cohort' => 'legacy', 'reason' => 'not_activated']);
    // Owner decision: the first activation instant decides for good; a later suspension or reactivation never makes an
    // order submitted since then legacy (classify() only takes the first activation instant).
    expect((new ReflectionMethod($w, 'classify'))->getParameters()[0]->getName() === 'firstActivatedAt');
    expect($w::classify($midnight, null, $now) === ['cohort' => 'undetermined', 'reason' => 'submission_evidence_missing']);
    expect($w::classify($midnight, $submitted('2026-10-23 10:00:00', 'guess'), $now) === ['cohort' => 'undetermined', 'reason' => 'submission_evidence_missing']);
    expect($w::classify($midnight, $submitted('2026-10-23 12:05:01'), $now) === ['cohort' => 'undetermined', 'reason' => 'submission_evidence_future']);
    expect($w::classify($midnight, $submitted('2026-10-23 12:04:59'), $now)['cohort'] === 'confirmare', 'Five minutes of source clock skew are tolerated.');
    expect($w::classify($midnight, $submitted('2026-10-23 10:00:00', 'predates_recorder'), $now) === ['cohort' => 'undetermined', 'reason' => 'submission_evidence_inconsistent']);
    expect($w::classify($midnight, $submitted('2026-10-21 10:00:00', 'predates_recorder'), $now)['cohort'] === 'legacy');

    // The gate follows the persisted cohort and the stage only.
    $g = \Arasya\Operations\Production\ConfirmationGate::class;
    // API 2.38.0: the production clearance (approval, call, lines, price, sync, payment) opens it, never `approved` alone.
    expect($g::blocksStart('confirmare', false, 'waiting') && $g::blocksStart('confirmare', null, 'waiting'));
    expect(!$g::blocksStart('confirmare', true, 'waiting') && $g::blocksStart('undetermined', true, 'waiting'));
    expect(!$g::blocksStart(null, null, 'waiting') && !$g::blocksStart('legacy', null, 'waiting') && !$g::blocksStart('confirmare', false, 'material-preparation'));
    $clearance = \Arasya\Operations\Confirmare\ConfirmationClearance::class;
    // Owner rule 2026-10-22: the source's financial clearance on the CURRENT total, whatever the payment gate mode.
    $p1 = 'sha256:' . str_repeat('a', 64);
    $p2 = 'sha256:' . str_repeat('b', 64);
    expect($clearance::financialOpen('cleared', 'online_payment', $p1, $p1, 'online') && $clearance::financialOpen('cleared', 'advance_collected', $p1, $p1, 'cod') && $clearance::financialOpen('cleared', 'zero_total', $p1, $p1, 'cod'));
    expect($clearance::financialOpen('cleared', 'advance_collected', $p1, $p1, null), 'Without advance payment facts the financial clearance decides alone.');
    expect(!$clearance::financialOpen('waiting', null, $p1, $p1, 'cod') && !$clearance::financialOpen('partial', null, $p1, $p1, 'cod') && !$clearance::financialOpen('unknown', null, null, $p1, 'cod') && !$clearance::financialOpen(null, null, null, $p1, 'cod'), 'Waiting, partial, unknown or missing stays closed.');
    expect(!$clearance::financialOpen('cleared', 'advance_collected', $p1, $p2, 'cod') && !$clearance::financialOpen('cleared', 'zero_total', $p1, null, 'cod'), 'A clearance evaluated on another total never carries over.');
    expect(!$clearance::financialOpen('cleared', 'online_payment', $p1, $p1, 'cod') && !$clearance::financialOpen('cleared', 'online_payment', $p1, $p1, 'unverified') && !$clearance::financialOpen('cleared', 'zero_total', $p1, $p1, 'online'), 'An inconsistent basis stays closed.');
    // API 2.86.0: the owner's per-order advance exemption clears a cash-on-delivery order only, on its own prices.
    expect($clearance::financialOpen('cleared', 'advance_exempt', $p1, $p1, 'cod') && !$clearance::financialOpen('cleared', 'advance_exempt', $p1, $p1, 'online') && !$clearance::financialOpen('cleared', 'advance_exempt', $p1, $p2, 'cod'), 'An advance exemption clears cash on delivery on the same prices only.');
    expect(\Arasya\Operations\Intelligence\PaymentEvidence::classify(['pay_state' => 'cleared', 'pay_basis' => 'advance_exempt']) === 'unverified', 'An exempted order is never counted as proven money.');
    expect(!$clearance::financialOpen('cleared', 'exemption', $p1, $p1, 'cod') && !$clearance::financialOpen('cleared', null, $p1, $p1, 'cod'), 'No exemption basis exists.');
    expect($g::WORKFLOW_READY === true, 'API 2.45.0: the workflow exists; activation is decided per source by ConfirmareReadiness.');
});

test('Confirmare financial clearance is strict, optional and carries no amount', function (): void {
    $mapper = \Arasya\Operations\Integration\SourceOrderPayloadMapper::class;
    $base = ['schemaVersion' => 1, 'eventId' => 'wc-fin-1', 'changedAt' => '2026-10-22T10:00:00Z', 'order' => ['id' => '63600', 'number' => '63600', 'availability' => 'active', 'status' => ['code' => 'processing'], 'items' => [['id' => 1, 'line' => 1, 'name' => 'Draperie', 'quantity' => 1]]]];
    expect($mapper::map('trendhome', $base)->financial === null, 'Absent clearance stays absent.');
    $p = 'sha256:' . str_repeat('c', 64);
    $with = static function (mixed $financial) use ($base): array { $b = $base; $b['order']['financial'] = $financial; return $b; };
    foreach ([['cleared', 'online_payment', $p], ['cleared', 'zero_total', $p], ['cleared', 'advance_collected', $p], ['cleared', 'advance_exempt', $p], ['waiting', null, $p], ['partial', null, $p], ['unknown', null, null]] as [$state, $basis, $pricing]) {
        expect($mapper::map('trendhome', $with(['state' => $state, 'basis' => $basis, 'pricingFingerprint' => $pricing]))->financial === ['state' => $state, 'basis' => $basis, 'pricingFingerprint' => $pricing], "{$state} is accepted.");
    }
    $refused = [
        'an exemption basis' => ['state' => 'cleared', 'basis' => 'exemption', 'pricingFingerprint' => $p],
        'cleared without a basis' => ['state' => 'cleared', 'basis' => null, 'pricingFingerprint' => $p],
        'cleared without the evaluated pricing' => ['state' => 'cleared', 'basis' => 'zero_total', 'pricingFingerprint' => null],
        'a basis on a waiting state' => ['state' => 'waiting', 'basis' => 'advance_collected', 'pricingFingerprint' => $p],
        'an unknown state' => ['state' => 'not_required', 'basis' => null, 'pricingFingerprint' => $p],
        'an amount' => ['state' => 'cleared', 'basis' => 'advance_collected', 'pricingFingerprint' => $p, 'amount' => 450],
        'a missing key' => ['state' => 'waiting', 'pricingFingerprint' => $p],
        'a malformed fingerprint' => ['state' => 'waiting', 'basis' => null, 'pricingFingerprint' => 'sha256:ABC'],
        'a list' => ['cleared'],
    ];
    foreach ($refused as $label => $financial) {
        try {
            $mapper::map('trendhome', $with($financial));
            expect(false, "Refuses {$label}.");
        } catch (\Arasya\Operations\Http\ApiException $e) {
            expect($e->status === 422 && $e->errorCode === 'SOURCE_PAYLOAD_INVALID', "Refuses {$label}.");
        }
    }
});

test('Confirmare submission evidence is strict, optional and never changes older payloads', function (): void {
    $base = ['schemaVersion' => 1, 'eventId' => 'wc-cf-1', 'changedAt' => '2026-10-22T10:00:00Z', 'order' => ['id' => '63500', 'number' => '63500', 'availability' => 'active', 'status' => ['code' => 'pending'], 'items' => [['id' => 1, 'line' => 1, 'name' => 'Draperie', 'quantity' => 1]]]];
    expect(\Arasya\Operations\Integration\SourceOrderPayloadMapper::map('trendhome', $base)->submission === null, 'Absent evidence stays absent.');
    $with = $base;
    $with['order']['submission'] = ['submittedAt' => '2026-10-22T02:00:00+03:00', 'evidence' => 'store_api'];
    $snapshot = \Arasya\Operations\Integration\SourceOrderPayloadMapper::map('trendhome', $with);
    expect($snapshot->submission['evidence'] === 'store_api' && $snapshot->submission['submittedAt']->format('Y-m-d\TH:i:s\Z') === '2026-10-21T23:00:00Z', 'Stored in UTC.');
    foreach ([
        ['submittedAt' => '2026-10-22T02:00:00', 'evidence' => 'checkout'],
        ['submittedAt' => '2026-10-22 02:00:00Z', 'evidence' => 'checkout'],
        ['submittedAt' => '2026-10-22T02:00:00Z', 'evidence' => 'created'],
        ['submittedAt' => '2026-10-22T02:00:00Z'],
        ['evidence' => 'checkout'],
        ['submittedAt' => '2026-10-22T02:00:00Z', 'evidence' => 'checkout', 'createdAt' => '2026-10-21T20:00:00Z'],
        ['submittedAt' => null, 'evidence' => 'checkout'],
        '2026-10-22T02:00:00Z',
    ] as $bad) {
        $payload = $base;
        $payload['order']['submission'] = $bad;
        sourceExpectApi('SOURCE_PAYLOAD_INVALID', 422, fn () => \Arasya\Operations\Integration\SourceOrderPayloadMapper::map('trendhome', $payload));
    }
});

test('Confirmare is permitted per source, off by default, and only with every production authority enforced', function (): void {
    $full = ['mode' => 'active', 'authority' => 'enforce', 'qrAuthority' => 'enforce', 'documentAuthority' => 'enforce'];
    $registry = SourceRegistry::fromConfig(sourceTestConfig(['trendhome' => $full + ['confirmare' => 'ON'], 'outletperdele' => $full]));
    expect($registry->find('trendhome')?->confirmarePermitted === true && $registry->find('outletperdele')?->confirmarePermitted === false && $registry->issues() === []);
    $registry = SourceRegistry::fromConfig(sourceTestConfig(['trendhome' => ['mode' => 'active', 'authority' => 'enforce', 'qrAuthority' => 'enforce', 'confirmare' => 'on'], 'outletperdele' => $full + ['confirmare' => 'yes']]));
    expect($registry->find('trendhome')?->confirmarePermitted === false && in_array(['code' => 'confirmare_requires_authority_enforce', 'sourceKey' => 'trendhome'], $registry->issues(), true));
    expect($registry->find('outletperdele')?->confirmarePermitted === false && in_array(['code' => 'invalid_confirmare_mode', 'sourceKey' => 'outletperdele'], $registry->issues(), true));
    expect($registry->find('trendhome')?->canIngest() === true, 'An unreadable Confirmare setting never makes the source unusable.');
});

test('ARASYA_SOURCE_CONFIRMARE_<SOURCE> is loaded from the environment and the private file like every source setting', function (): void {
    $env = ['HOME' => sys_get_temp_dir(), 'ARASYA_APP_ENV' => 'test', 'ARASYA_APP_SECRET' => str_repeat('t', 32), 'ARASYA_DB_NAME' => 'x', 'ARASYA_DB_USER' => 'x', 'ARASYA_DB_PASSWORD' => 'x', 'ARASYA_ALLOWED_ORIGINS' => 'http://127.0.0.1',
        'ARASYA_SOURCE_SECRET_TRENDHOME' => SOURCE_TEST_TRENDHOME_SECRET, 'ARASYA_SOURCE_MODE_TRENDHOME' => 'active', 'ARASYA_SOURCE_AUTHORITY_TRENDHOME' => 'enforce',
        'ARASYA_SOURCE_QR_AUTHORITY_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_DOCUMENT_AUTHORITY_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_CONFIRMARE_TRENDHOME' => 'on'];
    $config = Config::fromEnvironment(new ConfigLoader($env));
    expect(($config->sourceSettings['trendhome']['confirmare'] ?? null) === 'on' && SourceRegistry::fromConfig($config)->find('trendhome')?->confirmarePermitted === true);
    unset($env['ARASYA_SOURCE_CONFIRMARE_TRENDHOME']);
    expect(SourceRegistry::fromConfig(Config::fromEnvironment(new ConfigLoader($env)))->find('trendhome')?->confirmarePermitted === false, 'Absent: off.');
});

test('every per-source key Config reads survives ConfigLoader (regression: the payment gate key was silently dropped)', function (): void {
    preg_match_all('/"(ARASYA_SOURCE_[A-Z_]+)_\{\$suffix\}"|\'(ARASYA_SOURCE_[A-Z_]+)_\' \. self::sourceEnvironmentSuffix/', (string) file_get_contents(dirname(__DIR__) . '/src/Config/Config.php'), $matches);
    $prefixes = array_values(array_unique(array_filter([...$matches[1], ...$matches[2]])));
    expect(count($prefixes) >= 11 && in_array('ARASYA_SOURCE_PAYMENT_GATE', $prefixes, true) && in_array('ARASYA_SOURCE_PAYMENT_GATE_VERIFIED', $prefixes, true), 'Config key scan found: ' . implode(',', $prefixes));
    $env = ['HOME' => sys_get_temp_dir()];
    foreach ($prefixes as $prefix) {
        $env[$prefix . '_TRENDHOME'] = 'x';
    }
    $values = (new ConfigLoader($env))->load();
    foreach ($prefixes as $prefix) {
        expect(array_key_exists($prefix . '_TRENDHOME', $values), "ConfigLoader drops {$prefix}_<SOURCE>.");
    }
});

test('every global key Config reads survives ConfigLoader (regression: the Finance switches were silently dropped)', function (): void {
    preg_match_all("/'(ARASYA_[A-Z0-9_]+)'/", (string) file_get_contents(dirname(__DIR__) . '/src/Config/Config.php'), $matches);
    $keys = array_values(array_filter(array_unique($matches[1]), static fn (string $key): bool => !str_starts_with($key, 'ARASYA_SOURCE_')));
    expect(in_array('ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS', $keys, true) && in_array('ARASYA_FINANCE_OPENING_BALANCE_POSTING', $keys, true), 'Config key scan found: ' . implode(',', $keys));
    $env = ['HOME' => sys_get_temp_dir()];
    foreach ($keys as $key) {
        $env[$key] = 'x';
    }
    $values = (new ConfigLoader($env))->load();
    foreach ($keys as $key) {
        expect(array_key_exists($key, $values), "ConfigLoader drops {$key}.");
    }
    $owners = '00000000-0000-4000-8000-0000000000a1,00000000-0000-4000-8000-0000000000a2';
    $loaded = (new ConfigLoader(['HOME' => sys_get_temp_dir(), 'ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => $owners]))->load();
    expect(($loaded['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS'] ?? null) === $owners, 'the owner allowlist reaches Config unchanged');
});

test('the B2B finance gate refuses an unknown mode, decides on server data only and never rewrites its journal', function (): void {
    $G = \Arasya\Operations\B2B\FinanceGate::class;
    $profile = static fn (array $over = []): \Closure => static fn (string $company): array => array_replace(['verificationStatus' => 'VERIFIED', 'registeredCountry' => 'RO', 'accountCurrency' => 'RON',
        'reconciliationStatus' => 'RECONCILED', 'riskColor' => 'GREEN', 'creditLimitStatus' => 'APPROVED', 'approvedCreditLimit' => '100.00', 'creditLimitCurrency' => 'RON', 'currentExposure' => '0.00',
        'availableCredit' => '100.00', 'exposureBasis' => 'ledger_balance_only', 'creditPolicyVersion' => null, 'creditReviewRequired' => false, 'creditPurchaseEligibility' => 'ELIGIBLE', 'eligibilityBlockers' => []], $over);
    $order = ['order_uuid' => '00000000-0000-4000-8000-00000000b001', 'order_type' => 'CUT_ONLY', 'currency_code' => 'RON', 'gross_total' => '77.35', 'finance_decision' => null];
    $now = '2026-11-10 10:00:00.000000';
    $code = static function (callable $work): ?string { try { $work(); return null; } catch (\Arasya\Operations\Http\ApiException $e) { return $e->status . ' ' . $e->errorCode; } };
    // Off evaluates nothing and needs no Finance reader.
    $off = new $G();
    expect($off->mode() === 'off' && $off->releaseMode() === 'off' && $off->configured() && $off->decide('c', $order, $now)['outcome'] === 'NOT_EVALUATED' && $off->recheck('c', $order, $now)['outcome'] === 'NOT_EVALUATED');
    // Every unknown value is a refusal on both phases, never off. An active mode without a Finance reader too.
    foreach (['enforced', 'OFF', 'Enforce', 'on', 'true', '1', '', ' shadow', "enforce\n"] as $bad) {
        $gate = new $G($bad, $profile());
        expect(!$gate->configured() && $code(fn () => $gate->decide('c', $order, $now)) === '503 FINANCE_GATE_MISCONFIGURED' && $code(fn () => $gate->recheck('c', $order, $now)) === '503 FINANCE_GATE_MISCONFIGURED', "mode '{$bad}' is refused");
        $release = new $G('off', $profile(), $bad);
        expect(!$release->configured() && $release->decide('c', $order, $now)['outcome'] === 'NOT_EVALUATED' && $code(fn () => $release->recheck('c', $order, $now)) === '503 FINANCE_GATE_MISCONFIGURED', "release mode '{$bad}' is refused at submission only");
    }
    expect($code(fn () => (new $G('enforce'))->decide('c', $order, $now)) === '503 FINANCE_GATE_MISCONFIGURED' && $code(fn () => (new $G('off', null, 'shadow'))->recheck('c', $order, $now)) === '503 FINANCE_GATE_MISCONFIGURED', 'an active mode without a Finance reader is refused');
    // The release mode inherits the gate mode unless it is set.
    expect((new $G('enforce', $profile()))->releaseMode() === 'enforce' && (new $G('enforce', $profile(), 'shadow'))->releaseMode() === 'shadow' && (new $G('off', $profile(), 'enforce'))->mode() === 'off');
    // Finalization: the order must fit the available credit, in the account currency, with no blocker.
    $allowed = (new $G('enforce', $profile()))->decide('c', $order, $now);
    expect($allowed['outcome'] === 'ALLOWED' && $allowed['reasons'] === [] && $allowed['phase'] === 'finalization' && $allowed['profile']['availableCredit'] === '100.00' && !array_key_exists('companyId', $allowed['profile']));
    expect((new $G('enforce', $profile(['availableCredit' => '77.35'])))->decide('c', $order, $now)['outcome'] === 'ALLOWED', 'an exactly sufficient credit is enough');
    $over = (new $G('enforce', $profile(['availableCredit' => '77.34'])))->decide('c', $order, $now);
    expect($over['outcome'] === 'BLOCKED' && $over['reasons'] === ['CREDIT_LIMIT_EXCEEDED'] && (new $G('shadow', $profile(['availableCredit' => '77.34'])))->decide('c', $order, $now)['outcome'] === 'WOULD_BLOCK');
    expect((new $G('enforce', $profile(['accountCurrency' => 'EUR'])))->decide('c', $order, $now)['reasons'] === ['ORDER_CURRENCY_MISMATCH'], 'no currency conversion');
    // UNVERIFIED is not GREEN; a missing limit is not a limit of zero; missing data never becomes an allowance.
    $unknown = (new $G('enforce', $profile(['riskColor' => 'UNVERIFIED', 'availableCredit' => null, 'approvedCreditLimit' => null, 'creditLimitStatus' => 'NO_APPROVED_LIMIT', 'eligibilityBlockers' => ['RISK_NOT_ASSIGNED', 'NO_APPROVED_LIMIT']])))->decide('c', $order, $now);
    expect($unknown['outcome'] === 'BLOCKED' && $unknown['reasons'] === ['RISK_NOT_ASSIGNED', 'NO_APPROVED_LIMIT'] && !in_array('LIMIT_ZERO', $unknown['reasons'], true));
    expect((new $G('enforce', $profile(['availableCredit' => '0.00', 'approvedCreditLimit' => '0.00', 'eligibilityBlockers' => ['LIMIT_ZERO']])))->decide('c', $order, $now)['reasons'] === ['LIMIT_ZERO', 'CREDIT_LIMIT_EXCEEDED']);
    // Release check: the exposure already holds this order, so a full limit passes and an exceeded one does not.
    $finalized = $order + [];
    $finalized['finance_decision'] = json_encode($allowed);
    $exact = (new $G('enforce', $profile(['currentExposure' => '100.00', 'availableCredit' => '0.00', 'eligibilityBlockers' => ['NO_AVAILABLE_CREDIT']])))->recheck('c', $finalized, $now);
    expect($exact['outcome'] === 'ALLOWED' && $exact['phase'] === 'production_submission' && $exact['grandfathered'] === false && $exact['changedSinceFinalization'] === [] && $exact['finalization']['outcome'] === 'ALLOWED');
    $exceeded = (new $G('enforce', $profile(['approvedCreditLimit' => '50.00', 'availableCredit' => '-27.35'])))->recheck('c', $finalized, $now);
    expect($exceeded['outcome'] === 'BLOCKED' && $exceeded['reasons'] === ['CREDIT_LIMIT_EXCEEDED'] && $exceeded['changedSinceFinalization'] === ['approvedCreditLimit']);
    $red = (new $G('enforce', $profile(['riskColor' => 'RED', 'eligibilityBlockers' => ['RISK_RED']])))->recheck('c', $finalized, $now);
    expect($red['outcome'] === 'BLOCKED' && $red['reasons'] === ['RISK_RED'] && $red['changedSinceFinalization'] === ['riskColor']);
    expect((new $G('enforce', $profile(), 'shadow'))->recheck('c', $finalized, $now)['mode'] === 'shadow' && (new $G('enforce', $profile(['eligibilityBlockers' => ['RISK_RED']]), 'shadow'))->recheck('c', $finalized, $now)['outcome'] === 'WOULD_BLOCK');
    foreach ([null, 'not json', json_encode(['mode' => 'off', 'outcome' => 'NOT_EVALUATED'])] as $earlier) {
        $old = (new $G('enforce', $profile()))->recheck('c', ['finance_decision' => $earlier] + $order, $now);
        expect($old['grandfathered'] === true && $old['changedSinceFinalization'] === [] && $old['outcome'] === 'ALLOWED', 'an order without an evaluated decision is evaluated at release');
    }
    // CEO exception: bound to the order and the company, unexpired, large enough, same currency, RED now, credit reasons only.
    $row = ['exception_uuid' => '00000000-0000-4000-8000-00000000e001', 'company_uuid' => 'c', 'order_uuid' => $order['order_uuid'], 'currency_code' => 'RON', 'amount' => '77.35', 'status' => 'APPROVED', 'expires_at' => '2026-11-10 10:00:00.000001'];
    $with = static fn (array $over = [], array $reasons = ['RISK_RED', 'NO_APPROVED_LIMIT']): array => (new $G('enforce', $profile(['riskColor' => 'RED', 'availableCredit' => null, 'eligibilityBlockers' => $reasons]), null,
        static fn (string $id): ?array => $id === $order['order_uuid'] ? array_replace($row, $over) : null))->decide('c', $order, $now);
    $covered = $with();
    expect($covered['outcome'] === 'ALLOWED_BY_CEO_EXCEPTION' && $covered['exception'] === ['id' => $row['exception_uuid'], 'amount' => '77.35', 'currency' => 'RON', 'expiresAt' => $row['expires_at']] && $covered['reasons'] === ['RISK_RED', 'NO_APPROVED_LIMIT']);
    foreach ([['amount' => '77.34'], ['currency_code' => 'EUR'], ['expires_at' => $now], ['expires_at' => '2026-11-09 23:59:59.000000'], ['company_uuid' => 'other'], ['status' => 'REQUESTED'], ['status' => 'REJECTED']] as $overRow) {
        expect($with($overRow)['outcome'] === 'BLOCKED', 'exception not applicable: ' . json_encode($overRow));
    }
    expect($with([], ['RISK_RED', 'IDENTITY_NOT_VERIFIED'])['outcome'] === 'BLOCKED' && $with([], ['RISK_RED', 'ACCOUNT_NOT_RECONCILED'])['outcome'] === 'BLOCKED' && $with([], ['RISK_RED', 'CURRENCY_ISSUE_OPEN'])['outcome'] === 'BLOCKED', 'identity, account and currency reasons are never covered');
    expect($with([], ['NO_APPROVED_LIMIT'])['outcome'] === 'BLOCKED', 'an exception serves a RED company only');
    expect((new $G('enforce', $profile(['eligibilityBlockers' => ['RISK_RED']])))->decide('c', $order, $now)['outcome'] === 'BLOCKED', 'no exception reader, no exception');
    // The refusals carry reason codes and the phase, never an amount.
    $refusal = $G::refusal($over);
    expect($refusal->status === 409 && $refusal->errorCode === 'FINANCE_NOT_ELIGIBLE' && $refusal->details === ['reasons' => ['CREDIT_LIMIT_EXCEEDED'], 'phase' => 'finalization']);
    expect($G::refusal($red)->errorCode === 'FINANCE_RELEASE_BLOCKED' && $G::refusal($red)->details === ['reasons' => ['RISK_RED'], 'phase' => 'production_submission']);
    // Source rules: the journal is insert-only; the gate reads no browser input and writes no ledger, stage, shipment or delivery row.
    $source = dirname(__DIR__) . '/src';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            expect(preg_match('/\b(UPDATE|DELETE\s+FROM)\s+b2b_finance_gate_decisions\b/i', (string) file_get_contents($file->getPathname())) !== 1, $file->getFilename() . ' never rewrites the finance gate journal');
        }
    }
    $gateSource = (string) file_get_contents($source . '/B2B/FinanceGate.php');
    expect(preg_match('/\bPDO\b|INSERT|UPDATE|DELETE|Request|\$_(GET|POST|COOKIE)/', $gateSource) !== 1, 'FinanceGate is a pure decision: no SQL, no request data');
    expect(preg_match('/b2b_account_movements|operational_orders|order_activity_events|trendyol|awb/i', (string) file_get_contents($source . '/B2B/FinanceGateJournal.php')) !== 1, 'the journal touches its own table only');
    $readiness = (string) file_get_contents($source . '/B2B/FinanceGateReadiness.php') . (string) file_get_contents(dirname($source) . '/bin/b2b-finance-gate-readiness.php');
    expect(preg_match('/\b(INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP)\b/', $readiness) !== 1 && str_contains($readiness, 'START TRANSACTION READ ONLY') && !str_contains($readiness, 'FinanceGateJournal'), 'the readiness report is read-only and journals nothing');
    $submit = (string) file_get_contents($source . '/B2B/ProductionCommands.php');
    expect(strpos($submit, '$this->finance->recheck(') < strpos($submit, '$this->writer->createInternal(') && strpos($submit, "if(\$existing!==false) \$result=['status'=>200") < strpos($submit, '$this->finance->recheck('), 'the release check runs before any production row and never for an existing handoff');
});

test('the Finance configuration guard refuses unreviewed Finance values and never reports a value', function (): void {
    $a = '00000000-0000-4000-8000-0000000000a1';
    $b = '00000000-0000-4000-8000-0000000000a2';
    $fails = static fn (array $result): array => array_values(array_map(static fn (array $c): string => $c['check'], array_filter($result['checks'], static fn (array $c): bool => $c['state'] === 'FAIL')));
    foreach ([[], ['ARASYA_FINANCE_OPENING_BALANCE_POSTING' => 'disabled'], ['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => ' , ', 'ARASYA_FINANCE_CEO_EMPLOYEE_UUID' => '']] as $values) {
        $result = FinanceConfigGuard::inspect($values);
        expect($result['ok'] && $result['defaults'], 'the defaults pass without an acknowledgement');
    }
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_OPENING_BALANCE_POSTING' => 'enabled'])) === ['finance_config_not_acknowledged']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => $a])) === ['finance_config_not_acknowledged']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_CEO_EMPLOYEE_UUID' => $a])) === ['finance_config_not_acknowledged']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_OPENING_BALANCE_POSTING' => 'Enabled'])) === ['finance_opening_balance_posting_unrecognized']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => 'Mesut Yeman,Zelal Yeman'])) === ['finance_risk_limit_authority_invalid_entries_2']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => "{$a},{$a}"])) === ['finance_risk_limit_authority_duplicate_entries']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_CEO_EMPLOYEE_UUID' => 'mesut'])) === ['finance_ceo_employee_invalid']);
    // The acknowledgement is the fingerprint of the exact reviewed values. Order and case of the list do not matter.
    $reviewed = ['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => "{$a},{$b}"];
    $fingerprint = FinanceConfigGuard::inspect($reviewed)['fingerprint'];
    expect(FinanceConfigGuard::inspect(['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => strtoupper("{$b} , {$a}"), 'ARASYA_FINANCE_CONFIG_ACK' => $fingerprint])['ok']);
    expect($fails(FinanceConfigGuard::inspect([...$reviewed, 'ARASYA_FINANCE_OPENING_BALANCE_POSTING' => 'enabled', 'ARASYA_FINANCE_CONFIG_ACK' => $fingerprint])) === ['finance_config_acknowledgement_stale']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_RISK_LIMIT_AUTHORITY_UUIDS' => $a, 'ARASYA_FINANCE_CONFIG_ACK' => $fingerprint])) === ['finance_config_acknowledgement_stale']);
    // API 2.67.0: the B2B finalization finance gate is off by default; shadow or enforce is an activation needing review.
    expect(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'off'])['ok'] && FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'off'])['defaults']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'enforce'])) === ['finance_config_not_acknowledged']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'shadow'])) === ['finance_config_not_acknowledged']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'on'])) === ['b2b_finance_gate_unrecognized']);
    $gate = FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'shadow'])['fingerprint'];
    expect(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'shadow', 'ARASYA_FINANCE_CONFIG_ACK' => $gate])['ok']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'enforce', 'ARASYA_FINANCE_CONFIG_ACK' => $gate])) === ['finance_config_acknowledgement_stale'], 'shadow -> enforce needs a new review');
    // The release check at production submission inherits the gate when absent; a set value is reviewed on its own.
    $states = static fn (array $values): array => array_column(FinanceConfigGuard::inspect($values)['checks'], 'check');
    expect(in_array('b2b_finance_release_gate_off_inherited', $states([]), true) && in_array('b2b_finance_release_gate_enforce_inherited', $states(['ARASYA_B2B_FINANCE_GATE' => 'enforce']), true));
    expect(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_RELEASE_GATE' => 'off'])['defaults'] && in_array('b2b_finance_release_gate_off', $states(['ARASYA_B2B_FINANCE_RELEASE_GATE' => 'off']), true));
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_RELEASE_GATE' => 'enforce'])) === ['finance_config_not_acknowledged'], 'a release check alone is an activation');
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_RELEASE_GATE' => 'Shadow'])) === ['b2b_finance_release_gate_unrecognized']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'enforced', 'ARASYA_B2B_FINANCE_RELEASE_GATE' => ''])) === ['b2b_finance_gate_unrecognized', 'b2b_finance_release_gate_unrecognized']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'enforced', 'ARASYA_FINANCE_CONFIG_ACK' => FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'enforced'])['fingerprint']])) === ['b2b_finance_gate_unrecognized'], 'an acknowledgement never excuses a malformed value');
    // API 2.68.0 switches: order types, Finance collections and the B2B account write closure are separate reviewed values.
    foreach ([['ARASYA_B2B_ORDER_TYPES' => 'off'], ['ARASYA_FINANCE_COLLECTIONS' => 'disabled'], ['ARASYA_B2B_ACCOUNT_WRITES' => 'enabled']] as $values) {
        expect(FinanceConfigGuard::inspect($values)['ok'] && FinanceConfigGuard::inspect($values)['defaults'], 'explicit defaults need no acknowledgement');
    }
    foreach ([['ARASYA_B2B_ORDER_TYPES' => 'enabled'], ['ARASYA_FINANCE_COLLECTIONS' => 'enabled'], ['ARASYA_B2B_ACCOUNT_WRITES' => 'finance_only']] as $values) {
        expect($fails(FinanceConfigGuard::inspect($values)) === ['finance_config_not_acknowledged'], 'each 2.68.0 switch is reviewed: ' . key($values));
        expect(FinanceConfigGuard::inspect($values + ['ARASYA_FINANCE_CONFIG_ACK' => FinanceConfigGuard::inspect($values)['fingerprint']])['ok']);
    }
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_ORDER_TYPES' => 'on'])) === ['b2b_order_types_unrecognized']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_FINANCE_COLLECTIONS' => 'Enabled'])) === ['finance_collections_unrecognized']);
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_ACCOUNT_WRITES' => 'disabled'])) === ['b2b_account_writes_unrecognized']);
    $typesOnly = FinanceConfigGuard::inspect(['ARASYA_B2B_ORDER_TYPES' => 'enabled'])['fingerprint'];
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_ORDER_TYPES' => 'enabled', 'ARASYA_B2B_FINANCE_GATE' => 'shadow', 'ARASYA_FINANCE_CONFIG_ACK' => $typesOnly])) === ['finance_config_acknowledgement_stale'], 'order types reviewed alone never cover the finance gate');
    expect(in_array('b2b_order_types_off', $states([]), true) && in_array('finance_collections_disabled', $states([]), true) && in_array('b2b_account_writes_enabled', $states([]), true));
    $config = static fn (array $values): \Arasya\Operations\Config\Config => new \Arasya\Operations\Config\Config(...['environment' => 'test', 'appSecret' => str_repeat('t', 32), 'dbHost' => '127.0.0.1', 'dbPort' => 3306, 'dbName' => 'x_test', 'dbUser' => 'x', 'dbPassword' => 'x',
        'allowedOrigins' => ['https://b2b.arasyahome.ro'], 'sessionTtlSeconds' => 3600, 'sessionTouchIntervalSeconds' => 300, 'loginUsernameLimit' => 5, 'loginIpLimit' => 50, 'loginWindowSeconds' => 900, 'trustProxy' => false, 'trustedProxies' => [], ...$values]);
    expect(\Arasya\Operations\Http\AuthController::b2bFeatures($config([])) === [], 'production defaults announce no B2B feature');
    expect(\Arasya\Operations\Http\AuthController::b2bFeatures($config(['b2bOrderTypes' => 'enabled'])) === ['orderTypes'], 'order types alone never open the finance panel');
    expect(\Arasya\Operations\Http\AuthController::b2bFeatures($config(['b2bFinanceGate' => 'shadow'])) === ['financeGate'], 'the finance gate alone never opens order types');
    expect(\Arasya\Operations\Http\AuthController::b2bFeatures($config(['b2bFinanceReleaseGate' => 'shadow'])) === ['financeGate']);
    expect(\Arasya\Operations\Http\AuthController::b2bFeatures($config(['b2bAccountWrites' => 'finance_only'])) === ['accountsReadOnly']);
    expect(!$config(['b2bAccountWrites' => 'disable'])->b2bAccountWritesEnabled() && !$config(['b2bOrderTypes' => 'Enabled'])->b2bOrderTypesEnabled() && !$config(['financeCollections' => 'on'])->financeCollectionsEnabled(), 'an unrecognized value never widens anything');
    // The browser origin list as the Finance frontend needs it: exact entries, the Finance origin listed or absent,
    // never a near miss. Not part of the fingerprint, never printed.
    $live = 'https://staff.arasyahome.ro,https://dashboard.arasyahome.ro,https://b2b.arasyahome.ro';
    expect(in_array('finance_origin_absent', $states(['ARASYA_ALLOWED_ORIGINS' => $live]), true) && FinanceConfigGuard::inspect(['ARASYA_ALLOWED_ORIGINS' => $live])['ok']);
    $listed = FinanceConfigGuard::inspect(['ARASYA_ALLOWED_ORIGINS' => $live . ', https://finance.arasyahome.ro']);
    expect($listed['ok'] && $listed['defaults'] && in_array('finance_origin_listed', array_column($listed['checks'], 'check'), true));
    expect($listed['fingerprint'] === FinanceConfigGuard::inspect([])['fingerprint'], 'the origin list is not part of the Finance fingerprint');
    foreach (['https://finance.arasyahome.ro/', 'https://Finance.arasyahome.ro', 'https://finance.arasyahome.ro:443', 'https://*.arasyahome.ro', 'http://staff.arasyahome.ro', 'https://user@staff.arasyahome.ro'] as $wrong) {
        expect(in_array('allowed_origins_malformed_entries_1', $fails(FinanceConfigGuard::inspect(['ARASYA_ALLOWED_ORIGINS' => $live . ',' . $wrong])), true), 'malformed origin refused: ' . $wrong);
    }
    foreach (['https://www.finance.arasyahome.ro', 'https://finance.arasyahome.com', 'http://finance.arasyahome.ro'] as $near) {
        expect(in_array('finance_origin_unexpected', $fails(FinanceConfigGuard::inspect(['ARASYA_ALLOWED_ORIGINS' => $live . ',' . $near])), true), 'near miss refused: ' . $near);
    }
    expect(FinanceConfigGuard::inspect(['ARASYA_APP_ENV' => 'test', 'ARASYA_ALLOWED_ORIGINS' => 'http://127.0.0.1:4173,http://localhost:5175'])['ok'], 'loopback origins pass outside production');
    expect(!FinanceConfigGuard::inspect(['ARASYA_ALLOWED_ORIGINS' => 'http://127.0.0.1:4173'])['ok'], 'loopback origins fail in production');
    $printed = json_encode(FinanceConfigGuard::inspect(['ARASYA_ALLOWED_ORIGINS' => $live . ',https://finance.arasyahome.ro/'])['checks']);
    expect(!str_contains((string) $printed, 'arasyahome'), 'no origin is printed');
    $both = FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'enforce'])['fingerprint'];
    expect($fails(FinanceConfigGuard::inspect(['ARASYA_B2B_FINANCE_GATE' => 'enforce', 'ARASYA_B2B_FINANCE_RELEASE_GATE' => 'off', 'ARASYA_FINANCE_CONFIG_ACK' => $both])) === ['finance_config_acknowledgement_stale'], 'switching the release check off needs a new review');
    // The running API keeps the configured value exactly: it is validated where it is used, never rewritten to off.
    $configSource = (string) file_get_contents(dirname(__DIR__) . '/src/Config/Config.php');
    expect(!str_contains($configSource, "? \$this->b2bFinanceGate : 'off'") && str_contains($configSource, 'return $this->b2bFinanceGate;'), 'Config does not normalize the gate mode');
    foreach (['ARASYA_B2B_FINANCE_GATE', 'ARASYA_B2B_FINANCE_RELEASE_GATE'] as $gateKey) {
        expect(((new ConfigLoader(['HOME' => sys_get_temp_dir(), $gateKey => 'enforced']))->load()[$gateKey] ?? null) === 'enforced', "{$gateKey} reaches the API unchanged");
    }
    $text = json_encode(FinanceConfigGuard::inspect([...$reviewed, 'ARASYA_FINANCE_CEO_EMPLOYEE_UUID' => $b, 'ARASYA_FINANCE_OPENING_BALANCE_POSTING' => 'enabled'])['checks'], JSON_THROW_ON_ERROR);
    expect(!str_contains($text, $a) && !str_contains($text, $b), 'checks never contain a configured value');
    // The acknowledgement key reaches the guard, and the running API never reads it.
    expect(((new ConfigLoader(['HOME' => sys_get_temp_dir(), 'ARASYA_FINANCE_CONFIG_ACK' => $fingerprint]))->load()['ARASYA_FINANCE_CONFIG_ACK'] ?? null) === $fingerprint);
    expect(!str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Config/Config.php'), 'ARASYA_FINANCE_CONFIG_ACK'));
});

test('ARASYA_SOURCE_PAYMENT_GATE_<SOURCE> is loaded, and a mode other than off needs its confirmation key', function (): void {
    $base = ['HOME' => sys_get_temp_dir(), 'ARASYA_APP_ENV' => 'test', 'ARASYA_APP_SECRET' => str_repeat('t', 32), 'ARASYA_DB_NAME' => 'x', 'ARASYA_DB_USER' => 'x', 'ARASYA_DB_PASSWORD' => 'x', 'ARASYA_ALLOWED_ORIGINS' => 'http://127.0.0.1',
        'ARASYA_SOURCE_SECRET_TRENDHOME' => SOURCE_TEST_TRENDHOME_SECRET, 'ARASYA_SOURCE_MODE_TRENDHOME' => 'active',
        'ARASYA_SOURCE_SECRET_OUTLETPERDELE' => SOURCE_TEST_OUTLET_SECRET, 'ARASYA_SOURCE_MODE_OUTLETPERDELE' => 'active'];
    $gate = static function (array $env, string $source = 'trendhome'): array {
        $registry = SourceRegistry::fromConfig(Config::fromEnvironment(new ConfigLoader($env)));
        return [$registry->find($source)?->paymentGateMode->value, in_array(['code' => 'payment_gate_unverified', 'sourceKey' => $source], $registry->issues(), true)];
    };
    expect($gate($base) === ['off', false], 'Absent: off, no issue.');
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'off']) === ['off', false]);
    // Deploying the loader fix alone changes nothing: the value written before the fix stays inert and is reported.
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'enforce']) === ['off', true], 'Unconfirmed enforce runs as off and is reported.');
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'observe']) === ['off', true]);
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_PAYMENT_GATE_VERIFIED_TRENDHOME' => 'observe']) === ['off', true], 'A confirmation of another value is no confirmation.');
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_PAYMENT_GATE_VERIFIED_TRENDHOME' => 'enforce']) === ['enforce', false]);
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'observe', 'ARASYA_SOURCE_PAYMENT_GATE_VERIFIED_TRENDHOME' => 'observe']) === ['observe', false]);
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'Enforce ', 'ARASYA_SOURCE_PAYMENT_GATE_VERIFIED_TRENDHOME' => 'enforce']) === ['enforce', false]);
    expect($gate([...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'sometimes', 'ARASYA_SOURCE_PAYMENT_GATE_VERIFIED_TRENDHOME' => 'sometimes'])[0] === 'off', 'An unreadable value stays off.');
    $two = [...$base, 'ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_PAYMENT_GATE_VERIFIED_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_PAYMENT_GATE_OUTLETPERDELE' => 'enforce'];
    expect($gate($two) === ['enforce', false] && $gate($two, 'outletperdele') === ['off', true], 'Each source is confirmed separately.');

    // The private secrets.json behaves exactly like the environment.
    $home = sys_get_temp_dir() . '/arasya-gate-config-' . bin2hex(random_bytes(6));
    mkdir($home . '/arasya-config', 0700, true);
    try {
        $file = static function (array $keys) use ($home): array {
            file_put_contents($home . '/arasya-config/secrets.json', json_encode([
                'ARASYA_APP_SECRET' => str_repeat('j', 32), 'DB_NAME' => 'db', 'DB_USER_NAME' => 'u', 'DB_USER_PASSWORD' => 'p', 'ARASYA_ALLOWED_ORIGINS' => ['https://staff.arasyahome.ro'],
                'ARASYA_SOURCE_SECRET_TRENDHOME' => SOURCE_TEST_TRENDHOME_SECRET, 'ARASYA_SOURCE_MODE_TRENDHOME' => 'active', ...$keys,
            ], JSON_THROW_ON_ERROR));
            chmod($home . '/arasya-config/secrets.json', 0600);
            $registry = SourceRegistry::fromConfig(Config::fromEnvironment(new ConfigLoader(['HOME' => $home])));
            return [$registry->find('trendhome')?->paymentGateMode->value, in_array(['code' => 'payment_gate_unverified', 'sourceKey' => 'trendhome'], $registry->issues(), true)];
        };
        expect($file(['ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'enforce']) === ['off', true]);
        expect($file(['ARASYA_SOURCE_PAYMENT_GATE_TRENDHOME' => 'enforce', 'ARASYA_SOURCE_PAYMENT_GATE_VERIFIED_TRENDHOME' => 'enforce']) === ['enforce', false]);
    } finally {
        @unlink($home . '/arasya-config/secrets.json');
        @rmdir($home . '/arasya-config');
        @rmdir($home);
    }
});
