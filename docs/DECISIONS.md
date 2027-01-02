# BankSync development decisions

This document records intentional architectural and workflow decisions so they remain explicit across future development.

## Repository and integration

- `vanyolai/dolibarr-banksync` is the canonical development source.
- The module is embedded into `vanyolai/dolibarr` under `htdocs/custom/banksync` using `git subtree --squash`.
- Development should happen in the standalone BankSync repository first; Dolibarr consumes reviewed BankSync states via subtree pulls.
- BankSync lives under the native **Bank / Cash** main menu, not as a separate top-level Dolibarr menu.

## Import and staging

- Imported bank rows first enter BankSync staging; import does not directly create native Dolibarr bank/payment records.
- Source bank accounts are explicitly mapped to native Dolibarr bank accounts.
- Even an exact source-account match is only a suggestion until a user confirms the mapping once.
- Raw provider data and stable source identifiers are preserved for auditability and idempotency.

## BinX classification

Current exact BinX mappings:

- `CDPT` -> transfer -> Dolibarr payment code `VIR`
- `DMCT` -> transfer -> Dolibarr payment code `VIR`
- `ITRF` (electronic money sent to another BinX account) -> transfer -> Dolibarr payment code `VIR`
- A transaction of an unknown kind is posted as `VIR`, so that a new bank code does not block it.
- `CAPA` -> card -> Dolibarr payment code `CB`
- `CHRG` -> bank fee -> no direct payment code; posting may inherit the payment mode from its grouped companion transaction, otherwise falls back to `VIR`
- `PPCF` -> card fee -> native bank-fee posting uses payment code `CB`

Notes:

- `CAPA` counterparty-account data must not be treated as an IBAN/partner bank account; BinX may place card-related identifiers there.
- `CHRG` rows are separate real bank movements but are normally companion fees, not invoice payments.

## Wise CSV import

- The source is the "transaction history" CSV export. Its headers are in the language of the account, so the columns are read by position and every row is checked strictly; a file that does not fit is refused as a whole.
- One file holds all currency balances and becomes one statement, and one source account to map, per currency. The export has no account number, so the source account is called `WISE`.
- Amounts are net of the Wise fee. The fee becomes a bank-fee entry of its own, so that the payment equals the invoice and both entries together equal the balance movement.
- When Wise converted a payment, the amount in the currency of the merchant is added to the bank reference.
- Only `COMPLETED` rows and card refunds (`REFUNDED` with direction `IN`) are imported; the number of the others is shown.

## Wise API

- Tested with a personal token of a business account in the EU (2026-12-30): balance statements answer 403, also to a signed request, and so do the details of card payments. The list of activities, transfers and quotes are served, so the synchronization is built on those. Only GET requests are sent.
- `resource.type-resource.id` of an activity equals the id in the CSV export. Both ways use the same provider key and entry ids, so the same movement is stored once.
- The amount of a card payment in a foreign currency includes the Wise fee, and the API does not tell how much it is. Such an entry is marked, and the CSV import then leaves out the separate fee line.
- A payment that Wise took from several balances is not read from the activity list, which names only the currencies ("EUR, HUF"). It is reported; the CSV export has one row per balance and brings in each part.
- The activity list leaves out the fee of a cash withdrawal. The withdrawal is stored and also reported, and the CSV export adds the fee.
- A transfer that was paid from another bank instead of the Wise balance looks the same in the API as one paid from the balance. The CSV export does not contain it. The user has to ignore such an entry.
- An outgoing transfer is split into amount and fee from its quote, and only when transfer and quote add up.
- What an activity did to the balance is never guessed. Conversions, batch payments and amounts that do not add up are listed for the user, who can bring them in from the CSV export.
- Activities come in when they are completed. Every run looks back 14 days before the last one, so that pending ones are not lost.
- The token is stored by `dolibarr_set_const` in a constant ending in `_KEY`, which Dolibarr encrypts. The setup page never shows it.

## Reconciliation policy

- Automatic matching is normally advisory.
- A `100%` confidence score by itself is **not** sufficient for automatic confirmation.
- A customer- or supplier-invoice candidate may be auto-confirmed only when all of the following are true:
  - it is the single qualifying strict candidate for the transaction;
  - the bank amount equals the invoice's remaining amount, exactly or within the rounding tolerance below (HUF: ±1 HUF);
  - the bank reference contains the full invoice/customer/supplier reference (`reference` signal, not merely a partial reference); upper and lower case, spaces and punctuation do not matter, and a number without any digit never counts;
  - there is a strong identity signal: exact normalized partner-name match or matching registered partner bank account;
  - the transaction has no already confirmed/posted allocation;
  - the invoice is not already confirmed for another bank transaction;
  - the candidate has not previously been explicitly rejected by a user.
- Card payments carry no invoice reference, and transfers may carry an order or pro forma number. A supplier-invoice candidate may be auto-confirmed without its reference when the amount is equal, exactly or within the rounding tolerance below, the partner name is a strong match, the dates are at most 14 days apart, and nothing else fits: no second open invoice of a matching partner with that amount, no second open payment of the same name and amount near the invoice date, and no number of another invoice of that supplier in the bank reference. An exact amount beats a rounded one. The number of another partner's invoice blocks only when that invoice has the same amount too. Incoming payments always need the reference.
- The remaining amount of a target is its open balance less what other bank transactions already took by confirmation, posted or not. Together they cannot take more than the open balance. A fully covered target stays visible with a link to the payment that covers it.
- When a candidate meets the evidence rules but something else fits too (another payment, another invoice, already confirmed elsewhere), the review page states that reason and links the other transaction.
- Human rejection is sticky: automatic matching must never overwrite a preserved rejected decision for the same target.
- Salary, social-contribution/tax, card matches outside the rule above, partial-reference matches and other heuristic candidates remain advisory even if their accumulated score reaches `100%`.
- Automatic reconciliation confirmation does **not** by itself mean automatic Dolibarr posting. The posting mode below decides.
- Confidence and workflow state are separate concepts:
  - confidence: Certain / Strong / Possible / Weak / Manual
  - workflow: suggested / confirmed / rejected / posted
- Manual reconciliation is always available even when the automatic matcher produces no candidate.
- Card transactions require merchant-aware matching because provider merchant text often differs from the legal Dolibarr partner name and card rows do not expose a usable partner IBAN.
- Payment gateways put their own prefix before the merchant (`SIMPLEP*powerbizt`, `SIMPLEP*RIEL.HU`). `Mol*` is the payment provider Mollie, not the oil company MOL, and a bare order number after it names no merchant. The prefix and a web-address ending are dropped, and the rest is compared with the partner name from the start of any word, because the merchant text is often cut off.
- A card merchant that starts with the partner's first word (`SIMPLEP*anrodiszlec` and ANRO Épületdíszítés) counts as a similar name: it raises the score, but never confirms a match by itself. A separate first word may be three letters long (`MOL 25055 sz. toltoall`). Shorter words and everyday ones such as `auto` or `magyar` do not count.
- Earlier decisions identify a partner whose bank name differs from its company name (`VASUDVAR` and ZM-ÉP Kft.). The evidence is the confirmed and posted invoice matches of the same counterparty name, or of the same account for transfers.
  - Shops of a chain differ only in their number, so for cards the name before the first number counts as well (`MOL 25055 …` and `MOL 31002 …`). Where the shops belong to different companies, this only raises the score.
  - One earlier match, or a name that led to several partners, counts as a similar name: a higher score, no automatic confirmation.
  - Two or more matches, all with the same partner, count as a partner-name match, so the auto-confirm rules above apply with all their other conditions.
  - A match that was confirmed automatically on such evidence is marked `auto-confirm:learned:` and never serves as evidence itself, so one mistake cannot confirm the next. Rejecting a match takes its evidence away.
  - Nothing extra is stored; the evidence is read from the matches each time.
- Several payments of one counterparty may settle one invoice (`SIMPLEP*HESTORE.HU` 4,630 and 61,696 for an invoice of 66,326.72). The partner must be proven, every payment within 14 days of the invoice, and their sum equal to the open amount up to a fraction of a forint. It is a suggestion of 95%.
  - Exactly two such payments are confirmed together, unless the invoice or the sum is ambiguous, or one of them has an open invoice of its own amount. Three payments stay a suggestion.
- A confirmed match whose document was deleted in Dolibarr is released, both by the batch search and when the transaction is opened. The row stays as a rejected one (`released:target-deleted`), and the review page says what happened. Posted matches are never touched.
- Once confirmed matches cover the bank amount, nothing more can be confirmed for that transaction. The confirmed documents come first in the list.
- Some counterparties collect for several companies (couriers with cash on delivery, marketplaces, payment providers). They are recognised by rule, never by a name in the code: the name is listed in the setup (`BANKSYNC_COLLECTOR_NAMES`), or people have already confirmed its payments for more than one partner.
  - The name of a collector says nothing about the invoice, so its earlier matches do not count. The only open invoice with the same amount and a close date becomes a strong suggestion (85%). It is never confirmed automatically.
  - An invoice of the collector itself still counts by its name, but another invoice with the same amount stops the automatic confirmation.
- A transfer between own accounts is confirmed automatically when the counterparty name on one side is the company's own name, and exactly one opposite movement of the same amount exists on another mapped account within 3 days. When there are several, or only the name fits, it stays a suggestion.
- Money sent by mistake and its return are matched with each other: opposite transfers of the same amount and currency with the same partner, at most 60 days apart. The pair is confirmed automatically only when a reference speaks of a mistake and neither side has a second possible pair; this comes before the invoice rules, as such a reference often names an invoice. Otherwise it is a suggestion, because a refund may belong to a credit note. Both sides are confirmed or rejected together. Each side is posted as a various payment (`PaymentVarious`) on one configured account, where the two cancel out.
- A transfer to a clearly identified partner gets a higher score when exactly one of the partner's open invoices has that amount. The score alone never confirms it; the auto-confirm rules above decide.
- Bank account numbers are compared in one canonical form: the 16-digit, 24-digit and IBAN spellings of a Hungarian account are the same account.
- A configured tax/VAT destination account only identifies the domain. A candidate still needs an unpaid native contribution or VAT declaration; when none exists, the reconciliation page says so.
- When the declaration was never entered, the user can create it from the bank payment, for one transaction or a selection of the list. The bank amount becomes the declared amount, the period defaults to the month before the payment, and the match is approved together with the creation. Nothing is created without this review step. The type is suggested from the configured account, from the account that another bank shows for the same payee name, from an earlier match of that name, or from a word that only one type shares. A record of the same type and amount for the same month, or an unpaid one without a payment, blocks the creation.
- For card transactions, a strong normalized merchant-name <-> partner-name match is sufficient to surface open supplier invoices as candidates even when amount/reference/date evidence is weak. Such candidates remain advisory and must still be confirmed manually unless they independently satisfy the strict invoice auto-confirm rules above.
- The BinX statement does not mark purchases in a foreign currency. A card amount in HUF with a fraction most likely comes from a conversion, so the review page points out that the invoice is probably foreign and has to be recorded by hand, because the NAV download does not contain it.
- Card candidate ranking should use amount proximity and date proximity to rank multiple open invoices from the same merchant, but weak amount/date evidence must not suppress an otherwise clear merchant relationship.
- Salary matching uses the salary period (`salary.datesp` / `salary.dateep`) as its primary temporal evidence. `salary.datep` is the payment date and may be empty before the salary is paid, so it must not be the field that excludes an otherwise valid unpaid salary candidate.
- For salary candidates, employee-name match, payroll wording in bank text (for example `munkabér`, `salary`, `payroll`), amount proximity and closeness to the salary-period end are independent advisory signals.
- Salary candidates and manual salary search results must display the salary period (start–end) so recurring monthly salary objects for the same employee can be distinguished safely.

## Allocation model

- One bank transaction may reconcile to multiple Dolibarr business objects.
- Reconciliation is therefore N:N and stores an `allocated_amount` per target.
- Transaction-level reconciliation states are:
  - `new`: reconciliation work is still required
  - `partially_matched`: one or more confirmed allocations exist, but the transaction is not fully reconciled
  - `matched`: no further reconciliation work is required
  - `posted`: native Dolibarr posting has been created
- For invoice/salary/tax-like business objects, `matched` normally means confirmed allocations balance the bank transaction within reconciliation tolerance.
- A classified standalone bank fee has no business object to allocate against, so it becomes `matched` immediately after classification. It must not stay in the `new` reconciliation queue.
  - `ignored`: a person decided, with a reason, that the row must never be booked; it is excluded from matching and posting until restored
- **Ready for posting is not a transaction status.** It is only a posting-preview result indicating that the already reconciled transaction currently satisfies the native posting preconditions.
- A candidate may be confirmed with a manually adjusted allocation amount.
- Multiple invoices can be confirmed progressively until the full bank amount is allocated.
- A credit note is a settlement component with a negative allocation: invoice + credit note = bank amount. It is offered for payments in the usual direction only (outgoing to a supplier, incoming from a customer); its refund is not handled yet.
- When the bank reference names two or more open documents of one partner and their balances add up to the bank amount, each is allocated in full. They are confirmed together, provided the partner is identified by name or bank account and no other payment uses any of them.

## Rounding tolerance

- A bank moves whole forints only. When the bank amount is whole, every allocation is stored in whole forints, also when the document total has a fraction (total 34,694.98, payment and allocation 34,695). The parts of a group still add up to the bank amount.
- A difference below one forint cannot be paid. Such a document counts as fully covered, and posting marks it as paid with Dolibarr's own `setPaid()`; the preview says so. This is separate from the ±1 HUF rule below, which is about whole forints.

- Tiny differences should not leave transactions permanently `partially_matched`.
- Current reconciliation tolerance:
  - HUF: ±1 HUF
  - other currencies: ±0.01 currency units
- If the difference is within tolerance, the transaction may be considered `matched`, but the difference must remain visible as a rounding difference and must not be silently discarded.
- For customer and supplier invoices the difference is posted as the accountant decided (December 2026): the invoice is paid in full, and the difference becomes a `PaymentVarious` with its own bank line. More money out or less money in than invoiced is an expense (8636), the opposite is income (9636). The bank lines add up to the bank amount.
- The two accounts are settings (`BANKSYNC_ROUNDING_LOSS_ACCOUNTANCY_CODE`, `BANKSYNC_ROUNDING_GAIN_ACCOUNTANCY_CODE`), because they depend on the company's chart of accounts. Without them an overpayment stays blocked, and an underpayment leaves the difference open on the invoice, with a warning.
- Native posting must preserve bank-account accuracy.
- For contributions and VAT no such rule exists. A tolerated difference may be shown as `matched` there, but it blocks native posting.

## Invoices in a foreign currency

- Dolibarr closes an invoice by its amount in the company currency, which the NAV import takes from NAV. The bank amount depends on the rate of another day, so the two rarely agree. `BankSyncInvoiceCurrency` translates between them.
- An allocation stays in the currency of the bank account and adds up to the bank amount. `llx_banksync_match.settled_amount` holds what it settles of the invoice in the company currency; it is empty for invoices in the company currency. Open balances count the settled amount.
- **Paid from an account in HUF:** the invoice is paid at its own rate, and the difference becomes a `PaymentVarious` with its own bank line, like a rounding difference. The accounts are settings (`BANKSYNC_EXCHANGE_LOSS_ACCOUNTANCY_CODE`, `BANKSYNC_EXCHANGE_GAIN_ACCOUNTANCY_CODE`); the accountant has to name them, and without them such a transaction is not posted.
  - A payment within 5% of the book value counts as the whole invoice, any other as a part payment. The review page shows this as a box that the user can change. A difference above 5% is posted only from the preview, never from the list or on approval.
  - Wise tells the original amount, and the import writes it at the end of the reference. When it equals the open amount of the invoice in its own currency, it counts as an exact amount, so the auto-confirm rules apply. It also tells how much a part payment settles, as when Wise took one payment from a EUR and a HUF balance. In the text of other banks the pattern is not read.
  - BinX does not tell it. An invoice within 5% is then a suggestion, and is never confirmed automatically.
  - The Wise API includes the fee in the amount of a card payment, so there the fee becomes part of the exchange difference.
- **Paid from an account in the currency of the invoice:** the amounts are compared and posted in that currency. Dolibarr adds the HUF value of the bank line at the rate of the invoice, so no exchange difference arises at the payment; revaluing the account is left to the accountant. The Multicurrency module must be on, and totals need two decimals (`MAIN_MAX_DECIMALS_TOT`), because Dolibarr rounds the payment to that setting.
- An account in a foreign currency cannot pay an invoice in another currency, HUF included.
- Fees, transfers and returned payments of such an account are not posted yet: `PaymentVarious` has no amount in the company currency, and the journal would take the foreign amount for HUF.
- Invoices of one partner in several currencies become one native payment for each currency, because Dolibarr does not mix them.

## Posting policy

- The setup decides when a fully reconciled transaction is posted (`BANKSYNC_POSTING_MODE`):
  - `approval`: a match that the user confirms, and that completes the transaction, is posted at once. The user's click is the confirmation.
  - `auto` (default since 0.6.31): the candidate search also posts what it has just confirmed itself. Assigning the money means the payment is made, so a second step would only leave paid invoices open. Opening a page never posts anything, and transactions that were reconciled earlier or reopened are left to the user.
  - `manual`: posting is a separate step.
- The review page of a reconciled transaction says that the payment is not recorded yet, and records it with one button in every mode. The preview stays available, and is needed for what the button refuses, such as a possible duplicate.
- Whatever cannot be posted stays reconciled, and the reason is shown.
- Several transactions can be posted from the list with Dolibarr's own mass action. The summary before the confirmation lists what will be posted and what is left out; only the former is sent on. Every transaction is posted in its own database transaction.
- An unlinked line of the same amount on the bank account, at most 7 days apart, may be the same payment entered by hand. Mass and immediate posting leave such a transaction alone; the preview shows the line and lets the user decide.
- Native posting must use Dolibarr business/domain APIs where available, not direct SQL writes into Dolibarr core business tables.
- Direct SQL is allowed for BankSync-owned staging/reconciliation/audit tables.
- Read-only SELECTs against core tables may still be used by matching/search code where a suitable performant public API is not available, but core mutations must go through native Dolibarr objects/methods.
- Native targets currently implemented for the first posting milestone:
  - customer invoice -> `Paiement::create()` + `Paiement::addPaymentToBank()`
  - supplier invoice -> `PaiementFourn::create()` + inherited `addPaymentToBank()`
  - internal transfer -> `Account::addline()` on both accounts + `Account::add_url_line()`, as Dolibarr's own transfer screen does; the statement posted second links to the booked line (same accounts and amount, at most 7 days apart) instead of booking it again
  - bank fees -> `PaymentVarious::create()`; Dolibarr itself creates and links the bank line through `Account::addline()`
  - salary -> `PaymentSalary::create()` + `PaymentSalary::addPaymentToBank()`, one payment and bank line for each salary; it needs Dolibarr's own right for writing salaries
- Viewing the preview never creates a native record.
- Actual posting requires the dedicated BankSync `post` permission and the corresponding native Dolibarr permission.
- Posting is idempotent. `llx_banksync_posting` has a unique `(entity, fk_transaction)` boundary and stores the resulting native object type/id plus native bank-line id. A transaction cannot be posted twice.
- BankSync does not delete native payments. When the user has deleted all native objects of a posting in Dolibarr, the transaction is reopened (`reversed`) with its matches confirmed, and can be posted again. The history stays in the posting row. While any of the objects is left, the transaction stays posted.
- Native core writes and the BankSync posting audit/status updates are wrapped in one outer DoliDB transaction; Dolibarr's nested transaction depth keeps domain-object transactions inside that atomic boundary.
- From an account in a foreign currency only invoice payments are posted, see above.
- Invoice posting supports one native target type per bank transaction. Mixed target types are blocked until a deliberate native workflow exists.
- Invoices of several partners in one bank transaction become one native payment with its own bank line per partner, because Dolibarr's bank journal finds the partner account only for a bank line with a single partner. The bank lines together give the bank amount.
- An invoice and its credit note are posted as one native payment with a negative line for the credit note, as Dolibarr's own payment screen does. Dolibarr then closes both documents.
- If the Accounting module is enabled, bank-fee posting requires an explicit `BANKSYNC_BANK_FEE_ACCOUNTANCY_CODE`. The value must be agreed with the accountant; BankSync must not invent an accounting account.

## UX principles

- Dates are shown with `dol_print_date`, so they follow the translation keys (`FormatDateShort`) and their overrides. No date format is hard-coded.
- The review and posting pages are ordinary Dolibarr cards: tabs, `dol_banner_tab` with the link back to the list and the previous/next arrows, two columns of `tableforfield`, buttons through `dolGetButtonAction`, questions through `formconfirm`, and documents through their own `getNomUrl`.
- `100%` candidates are visually highlighted as **Certain match**. Only candidates satisfying the auto-confirm policy above are automatically confirmed; all other `100%` candidates remain suggestions.
- Lower-confidence candidates are visually distinguished as Strong / Possible / Weak.
- Manual matches are shown as **Manual**, not as `0%` confidence.
- Reconciliation pages should show a transaction-level allocation summary: bank amount, confirmed allocation, and remaining/rounding difference.
- Reconciliation is a sequential review workflow. Opening **Find candidates / Review**, performing actions on the reconciliation page, and then using **Back to list** must restore the transaction list page and the exact transaction row the user came from instead of returning to the top of the list.
- The restored transaction-list state must include active filters as well as pagination and row position.
- Batch candidate scanning must preserve the current transaction-list page and active filters.
- Batch candidate scanning works on the open transactions that the filters show, at most 1000 at a time, the newest first, and tells how many it left out.
- Leaving the review page, by its button or by the menu, leads back to the same page, filters and row; when the row no longer fits the filters, to the place where it was.
- The transaction list is the one place for every bank movement: what BankSync imported and the lines that were recorded in Dolibarr by hand. A line that came from an imported transaction is listed once, as that transaction. Lines recorded by hand need the right to read the bank, and lead to Dolibarr's own page. Nothing is stored about them.
- The list is built from Dolibarr's components (`print_barre_liste`, `selectDate`, `selectarray`, tabs, sortable titles). It deviates from the usual layout on request of the user: account cards on top, filters above the table instead of in its header, and the tabs To do, Settled, Ignored and All with their counts. The stylesheet takes its colors from the theme.
- The balance on an account card is Dolibarr's own, so it leaves out what is not recorded yet. BankSync stores no bank balance.
- Filters: one search field (partner, reference, account number, document, amount), booking dates with shortcuts for the previous month, quarter and year, direction, account, bank event type, kind of reconciliation and status. The list opens with the open work.
- A single strong suggestion (80% or more, covering the whole amount) can be assigned from the list with one click, or for a selection. Assigning also records the payment, unless posting is set to manual. The candidates are searched again at that moment: when the suggestion is no longer the one that was shown, nothing is assigned and the review page opens.
- Posting preview is available for reconciled (`matched`) transactions and remains a separate step from reconciliation state.
- After posting, the preview remains an audit view and links to the created native Dolibarr object; the posting action is no longer offered.
