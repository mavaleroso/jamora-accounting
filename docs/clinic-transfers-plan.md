# Current clinic transfers, event version 2

The workbook replaces the original transfer valuation below. AL Jamora receives stock at decoded cost. A. Jamora receives a wholesale sale at the VAT-inclusive wholesale price, with separate JAM cost of goods sold. Neither route uses the patient's tag price. Missing acquisition values block release. Returns reverse the original snapshot. See [workbook cutover](workbook-cutover.md) before enabling synchronization. Reconcile earlier events before switching.

## Archived implementation notes

The earlier planning text below is retained for historical context. Its pricing, posting codes and settlement instructions are superseded.

# Jamora Accounting — clinic merchandise transfers

## Staging and operational limits

The sections below describe the target workflow. This implementation defaults to disabled synchronization and no approved posting routes. Run migrations against a restored staging copy before starting the new app and rebuild frontend assets. Do not rerun role seeders on existing users.

- Grant clinic.view for the Merchandise transfers screen at /clinic-transfers. Use clinic.post plus journals.approve for paired approval and JAM cash allocation. Use clinic.convert plus journals.approve in JAM for manual conversion. Existing entity access still applies.
- Use the existing Optical API base URL and token. Run php artisan clinic:sync to pull up to 100 events and send pending acknowledgements and balances. CLINIC_TRANSFER_SYNC=true schedules this every minute. Monitor scheduler logs and pending rows. Transport failures retain dirty flags for retries.
- Open Reports → Merchandise Transfers. CLINIC_APPROVED_ROUTES is a comma-separated list of entity codes. Leave a route disabled unless accounting approves the original pre-discount price for both inventory entries and the obligation. There is no separate variance entry. For missing or unequal carrying costs, each company must explicitly confirm the price on the event before it can post. Both approvals and the original event are retained. This does not enforce distinct users.
- Allocate payments using cash on hand or an active bank account available to each company. Do not enter the same receipt twice. Native vendor bill and customer statement integration remains outstanding. Run php artisan clinic:reconcile to compare linked journal balances per clinic with the dedicated ledger. The sync flag also schedules this check daily at 23:45.
- Billing uses the clinic invoice screen for version 2 merchandise after the matching transfer is posted. Unresolved transfers block invoicing. The automatic sales sync skips version 2. Keep invoice write-back enabled. Customer returns, credit notes and related sales tax adjustments are separate accounting actions.
- Conversion holds block invoice creation until POS confirms conversion. Reopen the same review to retry a transport failure. Investigate a rejected hold against both databases before any manual release. No historical conversion runs automatically.

## 1. Confirmed routing and posting decisions

JAM supplies merchandise as soon as a clinic saves a retail order. The operational obligation is **inventory price × quantity before discounts**. Use the transfer snapshot even if a customer pays less, pays later or receives a free item. Exclude services. Keep JAM wholesale sales separate.

| Destination | JAM debit | JAM credit | Clinic debit | Clinic credit |
| --- | --- | --- | --- | --- |
| A_JAMORA, separate business | 1100 Accounts Receivable — A. Jamora | 1200 Inventory | 1200 Inventory | 2000 Accounts Payable — JAM |
| AL_JAMORA, related entity | 1400 Due from A.L. Jamora | 1200 Inventory | 1200 Inventory | 2600 Due to JAM |

These are the account directions supplied by staff. Confirm each entity's configured mapping against the live chart. Track A. Jamora as JAM's trade customer and JAM as its supplier. Track A.L. Jamora by related-entity counterparty. Show 1400 in current receivables and 2600 in current liabilities. Separate merchandise balances from existing collections on behalf of other entities.

### Decisions required before posting live transfers

For a unit carried at ₱500 with a ₱1,500 selling price, POS records ₱1,500 owed. The accountant's message does not establish the peso amount to credit to inventory or how to record the ₱1,000 difference. The simple entry above works at equal values only when it also matches the approved tax and documentation treatment.

Obtain an approved worked journal for **each** route covering the JAM inventory credit, any difference, clinic inventory basis, applicable VAT, supporting documents, reversal and customer-sale cost. Confirm the legal relationship of A.L. Jamora for documentation purposes. Confirm the payable date for unreceived pre-orders. Record the approved rule version and effective date.

Build import, previews and reconciliation first. Until rules are approved, keep affected events in review, show the full operational amount separately and block live activation for that route. Never default to crediting inventory at retail, substitute cost for the agreed payable, or generate a balancing entry without authorization.

## 2. Ingestion and financial documents

1. Extend OpticalApiClient, OpticalSource and OpticalSyncService with an independent transfer consumer. Poll the authenticated transfers feed every minute with overlap prevention and provide manual retry. Existing sales sync settings must not suppress unpaid transfer events.
2. Persist a durable inbox with a unique event UUID, payload fingerprint and transfer revision. Advance the cursor only after durable receipt. Ignore identical retries, hold conflicting duplicates and fetch missing revisions before applying later ones. Acknowledge acceptance separately from posting.
3. Create a paired transfer document with source slip, order, inventory line snapshots, original price, carrying cost, destination, rule version, effective date and references to both journals. Scope each side through EntityContext. Validate active counterparties, account mappings and open periods on both sides.
4. Use dedicated merchandise posting rules through JournalPostingService and the existing source-document approval workflow. Stage both sides together. Require both approvals before atomic posting. If either side fails, leave both unposted with a visible reason. Preserve the original event date and route closed periods to authorized review.
5. Allocate trade documents to the AR/AP subledgers and related-entity documents to due-from/due-to schedules. Extend aging and statement reports to include these source documents once. Reuse existing bill and payment functionality only where it cannot duplicate inventory or liability entries.
6. Append linked reversals at original values. Preserve journal history, prohibit over-reversal and update both schedules together. A return after settlement creates a visible credit for refund or future allocation. Never rewrite a posted settlement.

## 3. Customer invoicing and merchandise cost

- Route by persisted seller and ownership version in OpticalRouter, invoice queue, invoice prefill, OpticalSaleSync, deposits and invoice write-back. A new retail slip has one clinic invoice covering all products and services. Preserve legacy split invoices and JAM wholesale. Reject cross-entity or duplicate billing.
- Use pricing version independently. Consume POS line discounts, allocated doctor's discount, tax, net sales and final totals exactly once. Validate against the saved order and existing approval thresholds. Reject mismatches and stale revisions before confirmation. Converted orders retain legacy pricing.
- Treat transfer receipt as clinic inventory. At final customer sale recognize the approved clinic inventory cost once, tied to the transferred units. Keep JAM acquisition cost separate. Prevent InvoiceService, OpticalSaleSync and OpticalStockSync from duplicating stock issues, related-party collection entries or customer revenue. Cover no-charge items with the approved expense treatment.
- Keep settlement and customer collection independent. Customer deposits, invoice confirmation, paid status and write-back cannot settle the clinic payable. Retry failed write-backs against the same invoice.
- Add a restricted conversion eligibility check and temporary billing hold keyed by conversion UUID. Reject orders with deposits, payments, invoices, prior postings or conflicting holds. Recheck inside invoice creation and confirmation. Recover interrupted holds by comparing POS conversion state before release.

## 4. Settlements and monitoring

Add one settlement screen with separate trade and related-entity views. Select the clinic, payment date, bank or cash account, reference, amount and explicit transfer allocations. Require allocations to equal the payment, enforce remaining balances under lock, reject duplicate references for the same payer and preserve approvals.

| Settlement | Clinic side | JAM side |
| --- | --- | --- |
| A. Jamora | Debit 2000, credit selected bank or cash | Debit receiving bank or cash, credit 1100 |
| A.L. Jamora | Debit 2600, credit selected bank or cash | Debit receiving bank or cash, credit 1400 |

Use paired settlement references and linked reversals. Support partial and full payments, one payment across multiple transfers within the same route, and separately approved credits. Publish a monotonic balance revision to POS after commit with retry and reconciliation.

Show gross transfers, additions, reversals, posted net, settlements, credits, outstanding balances and pending exceptions. Age unpaid transfers from the effective transfer date. Drill down to merchandise, source order, approval, journal and repayment. Restrict clinics to their own schedules and JAM to authorized consolidated users.

Reconcile daily by counterparty and transfer reference. Match JAM trade AR to A. Jamora trade AP, and JAM due-from to A.L. Jamora due-to. Compare only merchandise documents. Explain timing differences with pending events, approvals and callback failures. Report unapplied credits separately.

## 5. Joint release and acceptance

1. Back up and restore both databases in staging. Capture existing trial balances, open receivables, payables, inventory and invoice totals. Add tables, posting rules and permissions without rewriting history. Seed no opening debt without an approved opening document.
2. Deploy accounting readers and review screens before POS activation. Test both destinations with posting disabled. Validate worked examples with accounting, then run approved journals in staging. Test the existing integration baseline separately from new regressions.
3. For each clinic save an unpaid order with ₱3,500 merchandise, ₱500 services and a regular 10% discount. Expect one ₱3,500 obligation and ₱3,600 customer payable. Verify the correct account pair, separate clinic invoice, one stock handoff and no second transfer at payment or completion.
4. Remove a ₱1,000 unit before completion. Expect a ₱2,500 net transfer. Settle ₱1,000 and verify ₱1,500 outstanding on both sides and POS. Reverse the settlement and verify ₱2,500. Cancel with approved stock restoration and verify zero. Separately test a fully settled return producing a credit.
5. Test duplicate and out-of-order events, unavailable APIs, partial approval, closed periods, incorrect mappings, missing costs, concurrent settlement, unauthorized cross-company access, invoice retries and manual conversion racing with invoice creation. Verify no one-sided postings.
6. Run targeted and full Pest suites, MySQL integration tests, TypeScript checks and production builds. Enable per route only after both applications reconcile. If a route fails, stop new v2 orders and conversions for it, preserve accepted events, and process corrections through audited documents. Never fall back to legacy posting for an existing v2 order.
