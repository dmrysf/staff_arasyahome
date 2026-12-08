<?php

declare(strict_types=1);

namespace Arasya\Operations\Integration;

use Arasya\Operations\Document\DeliveryContext;
use Arasya\Operations\Http\ApiException;
use Arasya\Operations\Order\OperationalOrderItem;
use Arasya\Operations\Order\SourceOrderSnapshot;
use Arasya\Operations\Support\Uuid;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Maps the versioned first-party source order contract (schemaVersion 1) to a
 * normalized SourceOrderSnapshot. Every field is validated strictly; unknown
 * production stages are never guessed from labels or commerce status.
 */
final class SourceOrderPayloadMapper
{
    private const ROOT_KEYS = ['schemaVersion', 'eventId', 'changedAt', 'order', 'production'];
    private const ORDER_KEYS = ['id', 'number', 'status', 'availability', 'notes', 'acceptedAt', 'items', 'delivery', 'payment', 'submission', 'pricing', 'dueDate', 'financial', 'contact'];
    /**
     * Optional order facts this server accepts (heartbeat `orderFacts`, API 2.38.0). API 2.40.0: `contact` (a callable
     * telephone number exists) and `financialAttention` (order.financial.attention after a change of the total). API
     * 2.41.0: `financeTasks` (the Phase 5 attentions of the shop's finance record).
     */
    /** API 2.70.0: `meterBasis` (order.items[].meterBasis: the line's pricing basis and priced length, Production Intelligence V2). */
    /** API 2.46.0: `paymentFinancing` (order.payment.financing: a TBI credit order keeps the established flow, owner K-12). */
    /** API 2.74.0: `productCategory` (order.items[].category: the shop catalog category of the line's product, CEO reports). */
    public const ORDER_FACTS = ['pricing', 'dueDate', 'financial', 'contact', 'financialAttention', 'financeTasks', 'paymentFinancing', 'meterBasis', 'productCategory'];
    /** The category rules a shop states (the same as the catalog export, ProductCategoryImport). */
    public const CATEGORY_RULES = ['single_main_category', 'primary_category'];
    /**
     * Why a Confirmare order needs a financial decision (order.financial.attention, never an amount). With a closed state
     * (waiting, partial, unknown): additional_payment_due and refund_due (API 2.40.0), transfer_pending (a recorded bank
     * transfer waits for another employee's verification) and reconciliation_required (a shop refund the finance record
     * does not explain), API 2.41.0. With `cleared` only: refund_liability (acknowledged on the current prices, refunded
     * after the final manufacturing stage) and refund_pending (a bank refund waits for verification), API 2.41.0.
     */
    public const FINANCIAL_ATTENTION_OPEN = ['additional_payment_due', 'refund_due', 'transfer_pending', 'reconciliation_required'];
    public const FINANCIAL_ATTENTION_CLEARED = ['refund_liability', 'refund_pending'];
    public const FINANCIAL_ATTENTION = [...self::FINANCIAL_ATTENTION_OPEN, ...self::FINANCIAL_ATTENTION_CLEARED];
    /** Confirmare financial clearance (order.financial, API 2.38.0): states and bases only, never an amount. */
    public const FINANCIAL_STATES = ['cleared', 'waiting', 'partial', 'unknown'];
    /** API 2.86.0: `advance_exempt`, an unpaid cash-on-delivery order the owner exempted from the advance (YD SOFT 2.37.0). */
    public const FINANCIAL_BASES = ['online_payment', 'zero_total', 'advance_collected', 'advance_exempt'];
    private const SUBMISSION_KEYS = ['submittedAt', 'evidence'];
    private const PAYMENT_KEYS = ['method', 'advanceStatus', 'advanceRevision', 'advanceConfirmedAt', 'financing'];
    private const MAX_ADVANCE_REVISION = 1000000;
    private const ITEM_KEYS = ['id', 'line', 'name', 'sku', 'variant', 'color', 'width', 'height', 'unit', 'meters', 'quantity', 'options', 'meterBasis', 'category'];
    private const MAX_OPTIONS = 20;
    private const MAX_ITEMS = 200;

    /** @param array<string, mixed> $payload */
    public static function map(string $sourceKey, array $payload): SourceOrderSnapshot
    {
        self::allowKeys($payload, self::ROOT_KEYS, ['schemaVersion', 'eventId', 'changedAt', 'order']);
        if ($payload['schemaVersion'] !== 1) {
            throw new ApiException(422, 'SOURCE_SCHEMA_UNSUPPORTED', 'Only source schema version 1 is supported.');
        }
        $order = self::object($payload['order'], 'order');
        self::allowKeys($order, self::ORDER_KEYS, ['id', 'number', 'availability', 'items']);

        $stageId = null;
        if (array_key_exists('production', $payload) && $payload['production'] !== null) {
            $production = self::object($payload['production'], 'production');
            self::allowKeys($production, ['workflowKey', 'workflowVersion', 'stageId', 'stageLabel'], ['workflowKey', 'workflowVersion', 'stageId']);
            if ($production['workflowKey'] !== 'curtain-production' || $production['workflowVersion'] !== 1 || !is_string($production['stageId'])) {
                throw new ApiException(422, 'SOURCE_STAGE_UNKNOWN', 'The source production stage is not part of curtain-production@1.');
            }
            $stageId = $production['stageId'];
        }

        $availability = $order['availability'];
        $operationalStatus = match ($availability) {
            'active' => 'in_progress',
            'cancelled' => 'unavailable',
            default => throw self::invalid('order.availability'),
        };

        $status = null;
        if (array_key_exists('status', $order) && $order['status'] !== null) {
            $status = self::object($order['status'], 'order.status');
            self::allowKeys($status, ['code', 'label'], ['code']);
        }

        $rawItems = $order['items'];
        if (!is_array($rawItems) || !array_is_list($rawItems) || count($rawItems) > self::MAX_ITEMS) {
            throw self::invalid('order.items');
        }
        $items = [];
        $meterBasis = [];
        $categories = [];
        $ambiguousCodes = [];
        foreach ($rawItems as $index => $rawItem) {
            $item = self::object($rawItem, "order.items[{$index}]");
            self::allowKeys($item, self::ITEM_KEYS, ['id', 'line', 'name', 'quantity']);
            if (array_key_exists('meterBasis', $item)) {
                $meterBasis[self::identifier($item['id'], "order.items[{$index}].id")] = self::meterBasis($item['meterBasis'], "order.items[{$index}].meterBasis");
            }
            // API 2.74.0: the catalog category is keyed by the line's product code; a line without a code has nothing to
            // key it by, and one code stated with two different categories in the same order is ambiguous and dropped.
            // Report evidence only: an invalid category is dropped, never a reason to refuse or delay the order itself.
            if (array_key_exists('category', $item) && $item['category'] !== null) {
                try {
                    $category = self::category($item['category'], "order.items[{$index}].category");
                } catch (ApiException) {
                    $category = null;
                }
            }
            if (isset($category)) {
                $code = self::optionalString($item['sku'] ?? null, "order.items[{$index}].sku");
                $code = $code === null ? '' : trim($code);
                $key = mb_strtolower($code);
                if ($code !== '' && mb_strlen($code) <= 120 && !isset($ambiguousCodes[$key])) {
                    if (isset($categories[$key]) && [$categories[$key]['label'], $categories[$key]['subcategory'], $categories[$key]['rule']] !== [$category['label'], $category['subcategory'], $category['rule']]) {
                        unset($categories[$key]);
                        $ambiguousCodes[$key] = true;
                    } else {
                        $categories[$key] ??= $category + ['code' => $code, 'name' => self::string($item['name'], "order.items[{$index}].name")];
                    }
                }
            }
            unset($category);
            try {
                $items[] = new OperationalOrderItem(
                    Uuid::v4(),
                    self::identifier($item['id'], "order.items[{$index}].id"),
                    self::positiveInt($item['line'], "order.items[{$index}].line"),
                    self::string($item['name'], "order.items[{$index}].name"),
                    self::optionalString($item['sku'] ?? null, "order.items[{$index}].sku"),
                    self::optionalString($item['variant'] ?? null, "order.items[{$index}].variant"),
                    self::optionalString($item['color'] ?? null, "order.items[{$index}].color"),
                    self::optionalNumber($item['width'] ?? null, "order.items[{$index}].width"),
                    self::optionalNumber($item['height'] ?? null, "order.items[{$index}].height"),
                    self::optionalString($item['unit'] ?? null, "order.items[{$index}].unit"),
                    self::optionalNumber($item['meters'] ?? null, "order.items[{$index}].meters"),
                    self::positiveInt($item['quantity'], "order.items[{$index}].quantity"),
                    self::options($item['options'] ?? null, "order.items[{$index}].options"),
                );
            } catch (InvalidArgumentException) {
                throw self::invalid("order.items[{$index}]");
            }
        }

        try {
            return new SourceOrderSnapshot(
                $sourceKey,
                self::identifier($order['id'], 'order.id'),
                self::string($payload['eventId'], 'eventId'),
                1,
                self::timestamp($payload['changedAt'], 'changedAt'),
                self::string($order['number'], 'order.number'),
                $stageId,
                $status === null ? null : self::string($status['code'], 'order.status.code'),
                $status === null ? null : self::optionalString($status['label'] ?? null, 'order.status.label'),
                self::optionalString($order['notes'] ?? null, 'order.notes'),
                $operationalStatus,
                array_key_exists('acceptedAt', $order) && $order['acceptedAt'] !== null ? self::timestamp($order['acceptedAt'], 'order.acceptedAt') : null,
                $items,
                self::delivery($order['delivery'] ?? null),
                self::payment($order['payment'] ?? null),
                self::submission($order['submission'] ?? null),
                self::pricing($order['pricing'] ?? null),
                self::dueDate($order['dueDate'] ?? null),
                self::financial($order['financial'] ?? null),
                self::contact($order['contact'] ?? null),
                $meterBasis === [] ? null : $meterBasis,
                $categories === [] ? null : array_values($categories),
            );
        } catch (InvalidArgumentException) {
            throw self::invalid('order');
        }
    }

    /**
     * Optional pricing fingerprint (API 2.38.0): {"fingerprint": "sha256:<64 hex>"}. The source hashes its own currency,
     * totals and line prices; no amount ever reaches Arasya. A Confirmare approval is bound to it.
     */
    private static function pricing(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $pricing = self::object($value, 'order.pricing');
        self::allowKeys($pricing, ['fingerprint'], ['fingerprint']);
        if (!is_string($pricing['fingerprint']) || preg_match('/^sha256:[0-9a-f]{64}$/D', $pricing['fingerprint']) !== 1) {
            throw self::invalid('order.pricing.fingerprint');
        }
        return $pricing['fingerprint'];
    }

    /**
     * Optional Confirmare financial clearance (API 2.38.0), evaluated by the source on the order's final total:
     * {"state": "cleared"|"waiting"|"partial"|"unknown", "basis": "online_payment"|"zero_total"|"advance_collected"|null,
     *  "pricingFingerprint": "sha256:<64 hex>"|null}. `cleared` needs a basis and the pricing fingerprint the source
     * evaluated (so a later total change is detected); any other state has no basis. There is no exemption basis yet:
     * an exemption would need an authorized, reasoned and audited decision, so it cannot be stated. No amount is accepted.
     *
     * @return array{state: string, basis: string|null, pricingFingerprint: string|null}|null
     */
    private static function financial(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $financial = self::object($value, 'order.financial');
        self::allowKeys($financial, ['state', 'basis', 'pricingFingerprint', 'attention'], ['state', 'basis', 'pricingFingerprint']);
        $state = $financial['state'];
        $basis = $financial['basis'];
        $pricing = $financial['pricingFingerprint'];
        if (!in_array($state, self::FINANCIAL_STATES, true)) {
            throw self::invalid('order.financial.state');
        }
        if ($state === 'cleared' ? !in_array($basis, self::FINANCIAL_BASES, true) : $basis !== null) {
            throw self::invalid('order.financial.basis');
        }
        if ($pricing === null ? $state === 'cleared' : !is_string($pricing) || preg_match('/^sha256:[0-9a-f]{64}$/D', $pricing) !== 1) {
            throw self::invalid('order.financial.pricingFingerprint');
        }
        $attention = $financial['attention'] ?? null;
        if ($attention !== null && !in_array($attention, $state === 'cleared' ? self::FINANCIAL_ATTENTION_CLEARED : self::FINANCIAL_ATTENTION_OPEN, true)) {
            // An open attention never comes with `cleared`; an acknowledged refund liability only with `cleared`.
            throw self::invalid('order.financial.attention');
        }
        // The key joins the array only when stated, so the receipt hash of every earlier event stays the same.
        return ['state' => $state, 'basis' => $basis, 'pricingFingerprint' => $pricing] + ($attention === null ? [] : ['attention' => $attention]);
    }

    /**
     * Optional contact fact (API 2.40.0): {"phone": true|false}, whether the shop holds a callable customer telephone
     * number on its real billing or delivery telephone field. A boolean only: the number never travels with an event.
     */
    private static function contact(mixed $value): ?bool
    {
        if ($value === null) {
            return null;
        }
        $contact = self::object($value, 'order.contact');
        self::allowKeys($contact, ['phone'], ['phone']);
        if (!is_bool($contact['phone'])) {
            throw self::invalid('order.contact.phone');
        }
        return $contact['phone'];
    }

    /** Optional due date (API 2.38.0): a calendar date, Y-m-d. Orders due earlier are confirmed first. */
    private static function dueDate(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw self::invalid('order.dueDate');
        }
        return $value;
    }

    /**
     * Optional printable delivery identity. Email is not part of the contract and is rejected; the
     * phone is masked before it is stored.
     *
     * @return array{name: string|null, company: string|null, addressLines: list<string>, phoneMasked: string|null}|null
     */
    private static function delivery(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        try {
            return DeliveryContext::fromSource(self::object($value, 'order.delivery'));
        } catch (InvalidArgumentException) {
            throw self::invalid('order.delivery');
        }
    }

    /**
     * Optional advance payment facts (schema 1 extension, sent only by sources that saw the heartbeat's
     * paymentGateMode). Classes and states only, never amounts:
     * {"method": "cod"|"online"|"unverified", "advanceStatus": "not_required"|"waiting"|"partial"|"confirmed",
     *  "advanceRevision": int (number of recorded confirmations, never decreasing for one source order),
     *  "advanceConfirmedAt": ISO-8601 UTC|null (only with "confirmed")}. A verified online payment never needs an
     * advance (`not_required`); an unverified payment is always `waiting` (closed until the source confirms it).
     *
     * @return array{method: string, advanceStatus: string, advanceRevision: int, advanceConfirmedAt: DateTimeImmutable|null}|null
     */
    private static function payment(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $payment = self::object($value, 'order.payment');
        self::allowKeys($payment, self::PAYMENT_KEYS, ['method', 'advanceStatus', 'advanceRevision']);
        $method = $payment['method'];
        $status = $payment['advanceStatus'];
        $revision = $payment['advanceRevision'];
        if (!in_array($method, \Arasya\Operations\Production\PaymentGate::METHODS, true)) {
            throw self::invalid('order.payment.method');
        }
        if (!in_array($status, \Arasya\Operations\Production\PaymentGate::ADVANCE_STATUSES, true) || ($method === 'online' && $status !== 'not_required') || ($method === 'unverified' && $status !== 'waiting')) {
            throw self::invalid('order.payment.advanceStatus');
        }
        if (!is_int($revision) || $revision < 0 || $revision > self::MAX_ADVANCE_REVISION) {
            throw self::invalid('order.payment.advanceRevision');
        }
        $confirmedAt = null;
        if (array_key_exists('advanceConfirmedAt', $payment) && $payment['advanceConfirmedAt'] !== null) {
            if ($status !== 'confirmed') {
                throw self::invalid('order.payment.advanceConfirmedAt');
            }
            $confirmedAt = self::timestamp($payment['advanceConfirmedAt'], 'order.payment.advanceConfirmedAt');
        }
        // API 2.46.0: a consumer credit order (TBI) states `financing: true`; only with an unverified payment.
        $financing = $payment['financing'] ?? false;
        if (!is_bool($financing) || ($financing && $method !== 'unverified')) {
            throw self::invalid('order.payment.financing');
        }
        return ['method' => $method, 'advanceStatus' => $status, 'advanceRevision' => $revision, 'advanceConfirmedAt' => $confirmedAt] + ($financing ? ['financing' => true] : []);
    }

    /**
     * Optional submission evidence (schema 1 extension, sent only by sources that saw the heartbeat's `confirmare`
     * state): {"submittedAt": ISO-8601 UTC, "evidence": one of WorkflowCohort::EVIDENCE_KINDS}. It is the first instant
     * the source held the order in a submitted status, never a checkout draft's creation, an update or a payment.
     * It decides the workflow cohort of a new canonical order once (WorkflowCohort) and is never printed.
     *
     * @return array{submittedAt: DateTimeImmutable, evidence: string}|null
     */
    private static function submission(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $submission = self::object($value, 'order.submission');
        self::allowKeys($submission, self::SUBMISSION_KEYS, self::SUBMISSION_KEYS);
        if (!in_array($submission['evidence'], \Arasya\Operations\Production\WorkflowCohort::EVIDENCE_KINDS, true)) {
            throw self::invalid('order.submission.evidence');
        }
        return ['submittedAt' => self::timestamp($submission['submittedAt'], 'order.submission.submittedAt'), 'evidence' => $submission['evidence']];
    }

    /**
     * Optional source manufacturing options exactly as the source states them (for example
     * "Confecționare: 2 bucăți"). Nothing is inferred when they are absent.
     *
     * @return array{options: list<array{label: string, value: string}>}|null
     */
    private static function options(mixed $value, string $field): ?array
    {
        if ($value === null) {
            return null;
        }
        if (!is_array($value) || !array_is_list($value) || count($value) > self::MAX_OPTIONS) {
            throw self::invalid($field);
        }
        $options = [];
        foreach ($value as $index => $option) {
            $option = self::object($option, "{$field}[{$index}]");
            self::allowKeys($option, ['label', 'value'], ['label', 'value']);
            $label = self::string($option['label'], "{$field}[{$index}].label");
            $text = self::string($option['value'], "{$field}[{$index}].value");
            if (mb_strlen($label) > 80 || mb_strlen($text) > 200) {
                throw self::invalid("{$field}[{$index}]");
            }
            $options[] = ['label' => $label, 'value' => $text];
        }
        return $options === [] ? null : ['options' => $options];
    }

    /** @param array<string, mixed> $value @param list<string> $allowed @param list<string> $required */
    private static function allowKeys(array $value, array $allowed, array $required): void
    {
        foreach (array_keys($value) as $key) {
            if (!in_array($key, $allowed, true)) {
                throw self::invalid((string) $key);
            }
        }
        foreach ($required as $key) {
            if (!array_key_exists($key, $value)) {
                throw self::invalid($key);
            }
        }
    }

    /** @return array<string, mixed> */
    private static function object(mixed $value, string $field): array
    {
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw self::invalid($field);
        }
        return $value;
    }

    private static function string(mixed $value, string $field): string
    {
        if (!is_string($value) || trim($value) === '' || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw self::invalid($field);
        }
        return trim($value);
    }

    private static function optionalString(mixed $value, string $field): ?string
    {
        return $value === null || $value === '' ? null : self::string($value, $field);
    }

    private static function identifier(mixed $value, string $field): string
    {
        if (is_int($value) && $value > 0) {
            return (string) $value;
        }
        $string = self::string($value, $field);
        if (preg_match('/^[A-Za-z0-9._-]{1,128}$/D', $string) !== 1) {
            throw self::invalid($field);
        }
        return $string;
    }

    private static function positiveInt(mixed $value, string $field): int
    {
        if (!is_int($value) || $value < 1 || $value > 1_000_000) {
            throw self::invalid($field);
        }
        return $value;
    }

    private static function optionalNumber(mixed $value, string $field): ?float
    {
        if ($value === null) {
            return null;
        }
        if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < 0 || $value > 1_000_000) {
            throw self::invalid($field);
        }
        return round((float) $value, 3);
    }

    private static function timestamp(mixed $value, string $field): DateTimeImmutable
    {
        if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value) !== 1) {
            throw self::invalid($field);
        }
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'));
        } catch (\Exception) {
            throw self::invalid($field);
        }
    }

    /**
     * order.items[].meterBasis (API 2.70.0): {kind, length}. `length` is the priced length in metres the shop's price rule
     * used, only for a linear kind; anything else is rejected rather than guessed.
     * @return array{kind: string, length: float|null}
     */
    public static function meterBasis(mixed $value, string $field): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw self::invalid($field);
        }
        self::allowKeys($value, ['kind', 'length'], ['kind']);
        $kind = $value['kind'];
        if (!is_string($kind) || !in_array($kind, \Arasya\Operations\Intelligence\MeterContract::BASIS_KINDS, true)) {
            throw self::invalid($field . '.kind');
        }
        $length = self::optionalNumber($value['length'] ?? null, $field . '.length');
        if ($length !== null && ($length <= 0 || !in_array($kind, ['fabric_linear', 'rail_linear'], true))) {
            throw self::invalid($field . '.length');
        }
        return ['kind' => $kind, 'length' => $length];
    }

    /**
     * order.items[].category (API 2.74.0): {label, subcategory, rule}, the shop catalog category of the line's product by
     * the catalog export's rule (main category = the single non-marketing top-level category, the Yoast primary category
     * between several). A product without a category is sent without the key, never with a guess.
     * Throws on an invalid shape; the order mapper then drops the category and keeps the order (API 2.74.0).
     * @return array{label: string, subcategory: string|null, rule: string}
     */
    public static function category(mixed $value, string $field): array
    {
        if (!is_array($value) || array_is_list($value)) {
            throw self::invalid($field);
        }
        self::allowKeys($value, ['label', 'subcategory', 'rule'], ['label', 'rule']);
        $text = static function (mixed $raw, int $max, bool $required, string $name) use ($field): ?string {
            if (!$required && ($raw === null || (is_string($raw) && trim($raw) === ''))) {
                return null;
            }
            $clean = is_string($raw) ? trim(preg_replace('/\s+/u', ' ', $raw) ?? '') : '';
            if ($clean === '' || mb_strlen($clean) > $max || preg_match('/[\x00-\x1F\x7F]/', $clean) === 1) {
                throw self::invalid($field . '.' . $name);
            }
            return $clean;
        };
        if (!is_string($value['rule']) || !in_array($value['rule'], self::CATEGORY_RULES, true)) {
            throw self::invalid($field . '.rule');
        }
        return ['label' => (string) $text($value['label'], 120, true, 'label'), 'subcategory' => $text($value['subcategory'] ?? null, 255, false, 'subcategory'), 'rule' => $value['rule']];
    }

    private static function invalid(string $field): ApiException
    {
        return new ApiException(422, 'SOURCE_PAYLOAD_INVALID', "Source payload field is invalid: {$field}.");
    }
}
