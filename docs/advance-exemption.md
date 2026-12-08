# Owner advance exemption (API 2.86.0, YD SOFT 2.37.0, Staff 2.62.1)

Owner decision 2026-12-08: a cash-on-delivery order may be exempted from the Confirmare advance **one order at a time**,
by the owner, with a written reason. The general advance rule does not change.

## Where the decision lives

The shop owns the money facts, so the exemption is recorded in the shop (YD SOFT `AdvanceExemption`, order meta
`_yd_arasya_advance_exemption`, a private order note and the plugin audit log). It is granted from WP-CLI only:

```
wp yd-arasya confirmare exempt --orders=<id,...> --approval=<reference> --reason=<text>          # dry run
wp yd-arasya confirmare exempt --orders=<id,...> --approval=<reference> --reason=<text> --apply
wp yd-arasya confirmare unexempt --orders=<id,...> --reason=<text> --apply                      # revoke
```

A grant is refused unless the order is open (processing / on-hold), protected by Confirmare, cash on delivery, has a
known pricing fingerprint and a positive total, no money received or refunded, no transfer or refund waiting, no open
finance attention and no final invoice.

## What it changes

- `ConfirmareFinancial` states `cleared` on the new basis `advance_exempt` only while the record is valid, the order is
  still cash on delivery, its pricing fingerprint is the one the exemption was granted on, and no money was received
  (net 0, nothing waiting). Any price, line, shipping or tax change ends it; money that arrives later follows the normal
  rule (`advance_collected`).
- The courier collects the whole remaining total: MoneyPosition K = T − verified net money = T. The Staff AWB path
  (`Operations::awb_create`) already sends exactly K and refuses another amount (`cod_changed`).
- The final invoice is allowed (`payment_not_cleared` no longer applies). An exempted order never edited since checkout
  keeps the checkout prices the customer accepted (no `total_not_accepted`); any edit brings the telephone acceptance back.
- No payment, collection, transfer, proforma, invoice, customer message or call is created. The proforma cycle and the
  payment tracking skip cleared orders.

## Arasya

- Migration 066 replaces the 036 basis CHECK with one that also accepts `advance_exempt` (no row changed; idempotent).
- `SourceOrderPayloadMapper::FINANCIAL_BASES`, the source-access readers, `ConfirmationClearance::financialOpen`
  (`advance_exempt` belongs to `cod`), `PaymentEvidence` (counted as `unverified`, never as proven money) and the
  automatic cancellation guard (`advance_exempt` is no money, like `zero_total`).
- Approval: the order still needs its Confirmare approval and customer check. For an order no operator called, root uses
  the existing manager route (`managerApprove`, no call recorded): the shop employee it is routed to calls the customer and
  records the customer check before production, then prints the production document as usual.

## Rollback

Revoke the exemption per order (`unexempt`). An older API refuses the basis at ingestion; the wider CHECK stays.
