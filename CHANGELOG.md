# Changelog

## 0.14.4

- Payment: refuse redirect start with an amount from the request (#59)

To migrate:

- `/api/payment/redirect/…` answers 404 by default. A project using it overrides
  `getAmountForRedirect()` in its `Controller\Payment` and returns the target's price
  computed on the server, or, for now, sets `const REDIRECT_AMOUNT_FROM_REQUEST = true;`
  there (the old behaviour, hole included);
- an override of `getAmountForRedirect()` that reads `?amount=` is still vulnerable –
  rewrite it to the target's price.

## 0.14.3

- Refuse CLI actions reached over HTTP (#53)
- Bind OAuth callbacks to the login that started them (state) (#54)
- Add hooks to limit password sign-in attempts (#55)
- Send a valid SameSite value instead of 1 (#56)
- Rotate the session id on sign-in, keeping shortIntId (#57)
- Refuse malformed OAuth answers instead of a TypeError (#58)

## 0.14.2

- Admin: escape JSON columns in lists and forms (#52)

To migrate:

- `%json_field%`, the cell of a `FieldType::json` column and of any non-scalar value
  now carry HTML entities (`&quot;`): the browser shows the same text, but a consumer
  that parsed a cell's HTML as JSON has to decode it;
- list cells are substituted in one pass (`strtr`): a `%x%` inside a substituted value
  is no longer substituted again;
- a list `value` callback printing visitor text escapes it with
  `diAdminList::escapeText()`, not `StringHelper::out()` (that one leaves `%`);
- the Comments and UserSession lists escape `Comment\Model::getDescriptionForAdmin()`,
  `getUserAppearance()` and the user's `getStringAppearanceForAdmin()` /
  `getAppearanceFeedForAdmin()`: a project override returning tags (a link) shows them
  as literal text – return text there (entities are fine).

## 0.14.1

- Alfa-Bank: payment token instead of login and password (#51)

## 0.14.0

- YooKassa: API v3 gateway (#50)
- Payment: payer return addresses of YooKassa and CloudPayments are signed (HMAC)

To migrate:

- `Payment::gatewayCallbackUri()` takes a fifth argument, the gateway secret, and signs
  the address (`sig`, `ReturnSignature`). A subclass calling it with four arguments or
  overriding it with the old signature must be updated;
- the YooKassa `return` and CloudPayments `success`/`fail` actions accept only a signed
  address; an unsigned one redirects to `getUnsignedReturnHref()` (the site root) with
  no side effects. Returns issued before the deploy, or before a gateway secret is
  re-issued, land on the root; the notification still credits the payment;
- `Yandex\Vendor`: `SBERBANK_ONLINE` → `SBERPAY` (the old constant and the name
  `sberbank-online` still resolve); `TINKOFF` (КупиВКредит, `KV`) is gone, id 12 is now
  `T_PAY` (`t-pay`); titles changed («SberPay», «СБП»);
- `YooKassa\Helper::getApiHttpCode()` and `MerchantApi::getData()` are removed;
  `fetchPayment()` takes an optional timeout; without credentials no request is sent;
- YooKassa refuses a non-RUB draft in `getFormUri()`.

## 0.13.4

- Robokassa: pass customer email to the payment form (#48)

## 0.13.3

- Alfa-Bank: fix the acquiring helper; test stand is now alfa.rbsuat.com (#46)

To migrate (projects with an `AlfaBank\Settings`):

- the test stand moved: `apiUriDemo` is now `https://alfa.rbsuat.com/payment/rest/`
  (was `https://web.rbsuat.com/ab/rest/`). A project on the old stand keeps it by
  redeclaring `const apiUriDemo` in its Settings; the `apiUri` option is not a way
  back without its own login and password – the constructor refuses it;
- `getLogin()`/`getPassword()` pick the demo pair by `isTestMode()`, as the endpoint
  does (they read the `testMode` constant before). A Settings that drives
  `isTestMode()` from config now sends the demo pair to the demo stand – it used to
  send the production pair there;
- every failed call throws `AlfaBank\RequestError` (extends `\Exception`, so an
  existing `catch (\Exception)` still works; a bank code or a cURL failure threw
  before too). New: a non-JSON or non-200 answer used to come back as `[]` (and
  `getFormUri()` as `null`), an «ok» without `orderId`/`formUrl` as `null` – now they
  throw. A
  `refund.do` after a transport failure may have gone through – check the status
  (`paymentAmountInfo.refundedAmount`) before repeating it;
- the log has the method, the order number and the bank code only, no request or
  answer.

## 0.13.2

- Robokassa: ERIP vendor (#47)

## 0.13.1

- Robokassa SBP/SberPay/T-Pay vendors, atomic configuration cache (#45)

- Robokassa: SBP, SberPay and T-Pay vendors; `getTemplateData()` and `isVendorUsed()`
  read the vendor list through the project class's `getPaymentVendorsUsed()` (#45)
- Robokassa: Yandex Pay `IncCurrLabel` is now the Alias `YandexPay` – `YandexPayPSR`
  is not offered to the shop, and the form opened the full method list (#45)
- Robokassa: card `IncCurrLabel` is the Alias `BankCard` – with the Label `BankCardPSR`
  the form showed the full method list too (#45)
- Configuration cache is replaced atomically (temp file + `rename()`): `updateCache()`
  now needs write access to the cache DIRECTORY, not just the file. A failed write is
  still a warning by default; pass `['throw' => true]` to get an exception (#45)

## 0.13.0

- Push: FCM, RuStore and Web Push senders (#44)

## 0.12.1

- Mail: custom headers from the queue settings (#42)

## 0.12.0

- Cash desk contract v2: pending receipts, fiscalized report, heartbeat and journal (#43)

- Cash desk contract v2: `pending_receipts`, `receipt_fiscalized`, `heartbeat` in
  `Controller\Cash` (Bearer token, kopecks, idempotent reporting), cash desk journal
  copy and watchdog queries

To migrate (from 0.11.1):

- run the core migrations **by idx** (or from a project migration, `up_new` does not
  see them): `20261031150000` (`migrations/payments/`) adds `fiscal_mark_kkt`,
  `fiscal_fn_number`, `fiscal_kkt_reg_number`, `fiscal_total` and the queue index to
  `payment_receipts` (creates the table from the dump of the engine if it is missing);
  `20261031150100` (`migrations/cashdesk/`) creates `cashdesk_heartbeat` and
  `cashdesk_journal`. Both are idempotent;
- set `CASHDESK_TOKEN` (env) before pointing a cash desk at v2: without it every v2
  request is refused with 401; override `cashDeskPaymentsPlace()` (tag 1187) – the
  default is `Config` main protocol + domain, which differs per environment;
- v1 `get_new_receipts` no longer serves a receipt that already has a `fiscal_doc_id`
  (the same condition as v2), otherwise a rollback to the old app prints again what
  v2 fiscalized; `set_receipt_uploaded` is unchanged;
- v1 is fail closed: an empty `secret()` (null or '') refuses every request, the
  comparison is `hash_equals`, a non-scalar `secret` is refused. A project whose v1
  worked without a secret must set one;
- **Apache with mod_php does not pass `Authorization` to PHP** without a rewrite rule
  (`RewriteRule .* - [E=HTTP_AUTHORIZATION:%{HTTP:Authorization}]`) or
  `CGIPassAuth On`: every v2 request is then 401. The controller falls back to
  `getallheaders()` where it exists, but configure the server rather than rely on it;
- a project that pads `getUserData()` with its own address should override
  `cashDeskBuyerEmail()` / `cashDeskBuyerPhone()` / `isCashDeskEmailUsable()` on its
  receipt model, otherwise the default reads the user's own email and phone;
- a receipt model reading more related models than the user and the target (a
  draft, say) lists them in `cashDeskRelatedIds()`: the queue preloads them per type
  for the whole batch, anything else is one query per receipt.

New API (`Controller\Cash`, all protected, override as needed):

- hooks: `onDoubleFiscalization()`, `onFiscalTotalMismatch()`, `onBrokenReceipt()`,
  `onJournalConflict()`, `onMissingCashDeskToken()`, all ending in
  `reportCashDeskProblem()` (log + `E_USER_WARNING`) by default. The defaults of
  `onBrokenReceipt()` (per receipt) and `onMissingCashDeskToken()` report at most
  once an hour through marker files in `brokenReceiptMarkerFolder()` (under
  `Config::getCacheFolder()`, or the system temp folder when that is empty or not
  writable; a marker that can't be written means a report every time); markers not
  renewed for the queue window (`dates`) are removed. An override decides on its own;
- `pending_receipts` takes an optional `exclude: [ids]` (the cash desk's quarantine,
  at most 500 positive integers, 400 otherwise): those receipts are not served and
  do not take the batch. A broken receipt is skipped; the queue is read on by keyset
  (`date_payed`, `id`) past a run of them, at most `PENDING_SCAN_MAX` rows a poll –
  up to that many broken receipts in a row don't stall the good ones; more is the
  project's bug, and `onBrokenReceipt()` reports it;
- `receipt_fiscalized`: the same document = the same number and, when stored, the
  same fiscal drive number; a repeat over a recorded but unreported document sets
  `date_uploaded` and fills only the EMPTY fiscal columns from the cash desk's data,
  with the same total check as a first write;
- a heartbeat carries a UUID root `journalId`, 400 without it (nothing stored);
  the status (without the journal) is at most `STATUS_MAX_BYTES` (64 KB, 413) and is
  stored even when journal entries are bad. Entries are taken one by one: one
  without a positive seq is skipped, one of another journal is skipped and acked
  (the ack moves on); skipped entries are reported once an hour. Journal rows are
  unique by (`journal_id`, `seq`);
- validation, 400 otherwise: requests at most 1 MB (413), the body a JSON object;
  `documentNumber` and `sign` (FPD) fit uint32, `total`/`shiftNumber`/
  `receiptNumber` a signed INT column; `sign`, `fnNumber`, `registrationNumber` are
  digit STRINGS (a JSON number loses leading zeros); `dateTime` is ISO 8601 with a
  zone and an existing date and time (`2026-02-30` is refused, not rolled over);
- more hooks: `onUnexpectedReceiptReport()` – `receipt_fiscalized` for an unpaid
  receipt is 404 `{"error":"not_found"}` and nothing is written; one paid before the
  queue window is written (a late report is legitimate) and reported too;
  `onJournalStoreFailure()` – a heartbeat stores the status first, and a journal
  that fails to store is reported and answered 500 without an ack, so the cash desk
  resends it; `onMissingCashDeskToken(string $reason)` also covers a token with
  whitespace inside (`cashDeskTokenProblem()`);
- `exclude` over 500 ids is still 400 and is reported through
  `reportCashDeskProblem()` once an hour (the client stops a source itself before
  that); a failed preload is logged (`logCashDesk()`);
  NUL bytes are stripped from heartbeat strings and keys (Postgres refuses them in
  jsonb and text); a failed queue query logs its SQL and throws a message without it;
  a stored document number with leading zeros is the same document;
  `overdueReceiptIds()` takes `$exclude` (cut in SQL, not from the limit);
  `preloadCashDeskRelations()` returns the receipts whose `cashDeskRelatedIds()`
  failed (they go to `onBrokenReceipt()`, the rest are served);
- `PaymentReceipt\Model::asArrayForCashDeskV2()` and its `cashDesk*()` methods;
  `normalizeCashDeskPhone()` returns E.164 or nothing: with an explicit `+`/`00` the
  digits are taken as written (8–15, no leading 0), except `+8 9XX…` (no country
  code starts with 89), which is a Russian number; an email longer than tag 1008
  (64 characters, `CASH_DESK_CONTACT_MAX_LENGTH`) falls back to the phone, and
  `+7800…` (toll-free, the shop's) is never a buyer's phone; Russian rules (`8…`, ten digits
  on 9) apply to numbers without a prefix – `+81 3…` and `+961 1…` are not Russian;
- new: `sql/postgres/payment_receipts.sql` (for new tables; there was no Postgres dump).

## 0.11.1

- Queue: forPdo() without the CMS takes the project's Setup

## 0.11.0

- Queue: Postgres task queue, worker, scheduler and mail pump (#40)

## 0.10.13

- Admin form: max-length counter inside dynamic rows (#39)

## 0.10.12

- diImage: AVIF detection and conversion through the HEIF converter chain (#38)

## 0.10.11

- Replace deprecated 'self::' string callable in diActionsLog

## 0.10.10

- Admin payment filters: vendor filter depends on the selected system (#36)

## 0.10.9

- Admin form: opt-out of content type autofill via data-core-type-change

## 0.10.8

- PostgreSQL: migrations list cache, actions log, payment drafts filter, database dumps (#33)

## 0.10.7

- Fix Tinkoff card source mapped by a Cyrillic key

## 0.10.6

- Passwords: bcrypt models accept and upgrade legacy md5, keyed cookie secret (#31)

## 0.10.5

- Postgres: insertIgnore() and insert_or_update() report the id of the row they touched

## 0.10.4

- Postgres: LASTVAL no longer aborts transactions; after statements returning rows getLastInsertId() keeps the previous id

## 0.10.3

- Admin list: render 0 and "0" instead of an empty cell

## 0.10.2

- Payment: `payment/pay_draft_manual` requires a logged-in admin (#27)

## 0.10.1

- Admin edit log: lazy-loaded tab with cursor paging (#26)

## 0.10.0

- Postgres: dumps follow Don't Do This, session time zone follows PHP, admin generator reads text and time types (#25)

To migrate (PostgreSQL projects only; MySQL, SQLite and Mongo are unaffected):

- the Postgres session now runs in PHP's time zone (`Postgresql::__connect()` sets
  it from `date_default_timezone_get()`). `DEFAULT CURRENT_TIMESTAMP` on a `timestamp`
  column (without zone) now writes PHP's wall-clock time, not the DB server's; if the
  two zones differed, rows written before and after the upgrade differ by that offset.
  A zone Postgres refuses fails the connection. A project that ran `SET TIME ZONE`
  itself can drop it;
- `sql/postgres/*.sql`: keys are `bigint GENERATED ALWAYS AS IDENTITY`, strings are
  `text`, time is `timestamptz`, pin hashes have a sha256-hex `CHECK`. The dumps are for
  new tables only – there is no migration, existing tables keep their schema. An
  explicit-id `INSERT` into the new tables needs `OVERRIDING SYSTEM VALUE` and a
  `setval` after it;
- `AdminPagesManager` on Postgres generates a one-line field for `text` (WYSIWYG only
  for `content`, `short_content`, `links_content`) and recognizes time columns by type.

## 0.9.1

- AuthorizationPin: store NULL user_id when there is no user

## 0.9.0

- diEmail: join headers with CRLF on PHP 8+
- AuthorizationPin: one-time codes and tokens; Pdo affected rows fix (#23)

To migrate:

- run the core migration **by idx**: `20261001120000` (`migrations/auth/`) creates
  `authorization_pin` and `authorization_pin_failure` for the current engine. It is
  `CREATE TABLE IF NOT EXISTS`: a project with its own older `authorization_pin`
  keeps it and converts it with its own migration (columns of `sql/authorization_pin.sql`);
- `AuthorizationPin\Model::verifyCode()` returns a `CheckResult`, and
  `consumeToken()` an empty model instead of `null` – replace `=== null` checks with
  `->isOk()` / `->exists()`;
- set `AUTH_PIN_SECRET` (env) – the HMAC key of short codes; without it they are
  hashed with plain sha256 and a line is logged once per request. Changing it only
  invalidates codes alive at that moment; tokens are unaffected;
- `sql/authorization_pin.sql`: `updated_at` is now `NOT NULL DEFAULT CURRENT_TIMESTAMP
  ON UPDATE CURRENT_TIMESTAMP` (Postgres: `NOT NULL DEFAULT CURRENT_TIMESTAMP`);
- a project model/collection registered for `authorization_pin` must now extend the
  core ones: `PinCode`, `Collection::purge()` and the limits read their constants
  through it.

### Authorization pins: codes and tokens out of the box

`Entity\AuthorizationPin` stores one-time codes and tokens hashed (see below), keyed
by a normalized target. A new code never cancels earlier ones, a wrong guess burns
an attempt on every live code of the target, and the attempt is claimed by a
guarded UPDATE before comparing. Issue limits: per ip and per target per hour,
plus a daily per-target cap (`MAX_PER_TARGET_DAY`); `exceededRateLimit()` names the
limit hit, `RateLimitedException::getLimit()` carries it. `verifyCode()` answers
with a verdict (`Verdict`: ok, missing, expired, exhausted, mismatch, plus
malformed and blocked from the service) – for logs and logic, not for the
response. `findToken()` looks a link token up without consuming it.
`Purpose::authentication = 1` is reserved by the core.

Codes are HMAC-ed (`hashCode()`, `AUTH_PIN_SECRET`), tokens stay plain sha256
(`hashToken()`; `hashValue()` is a deprecated alias of it). `issueCode()` takes
named locks around the limit check and the insert (ip, then purpose+target): a
synchronized burst of 20 requests used to issue 20 codes against a limit of 5; a
lock not taken within `LOCK_TIMEOUT` (3 s) refuses with `LIMIT_BUSY` (`'busy'`). A
verified code invalidates the other pending codes of its purpose and target. Codes
and tokens share the issue counter of a purpose – use different purposes. MySQL and
PostgreSQL only.

`Entity\AuthorizationPin\FailureLog` – failed checks per (ip, target) across
purposes, `MAX_FAILURES` per `FAILURE_WINDOW`; never throws (a read failure counts
as 0, a write failure is logged, `purge()` returns `null`).

`Tool\Auth\PinCode` – the service: `send()` normalizes, issues and delivers through
a per-channel `PinDeliverer` (email by default: `PinEmailDeliverer`, template
`emails/authorization_pin/<purpose>` with a core `default`), logs a hit limit by
target hash; `check()` refuses malformed codes and spent budgets before any
lookup and records every other refusal. `Tool\Auth\LoginMethod` reads
`auth.primary_method` and falls back to `DEFAULT_METHOD` (`password_only`) when
the key is absent or broken. `Tool\Http\SameOrigin` – the CSRF rule.

`Controller\Auth` gains `POST /api/auth/pin_send/` and `/api/auth/pin_login/`:
`{ok, message, reason}`, one answer for unknown, not allowed and rate-limited
addresses, one refusal text for every code reason (only the failure limit has its
own). Off unless `LoginMethod` allows codes; hooks for the user lookup, the
sign-in rule and the steps around the session.

### Named locks in the DB layer

`diDB::acquireNamedLock(string $name, int $timeoutSeconds): bool` and
`releaseNamedLock(string $name): void` – MySQL `GET_LOCK`/`RELEASE_LOCK`,
PostgreSQL `pg_try_advisory_lock` (polled until the timeout)/`pg_advisory_unlock`;
the key is a hash of database and name. Other engines throw `diDatabaseException`.

### Controller strings fall back to English

`diBaseController::L()` returns the English string for a key missing in the
requested language (before: the key itself), and a language with no strings no
longer raises a warning. Override single strings through `$customLanguage` or
`localLanguageStrings()`; redeclaring `$language` replaces the parent's set.

### `User\Model::saveSkippingValidation()`

Saves a state change without the sign-up validation and restores the validation
mode even when `save()` throws.

## 0.8.11

- Migration: fail when executeSqlFile restore reports errors (#20)

## 0.8.10

- Map Postgres timestamptz and timetz to model temporal types

## 0.8.9

- fixed json treatment in diModel

## 0.8.8

- updated release.sh script: release if gh installed and authenticated

## 0.8.7

- renamed SBP in tinkoff to short version, added release.sh script

## 0.8.6

Nothing to migrate.

### Payment draft: pay system and vendor on two lines

`PaymentDraft\Model::getPaySystemWithVendorShortStr()` takes an optional
separator (default `/`, as before) and declares a `string` return type. The
template data gains `pay_system_with_vendor_double_str` – the same pair split by
`<br />`, for narrow admin columns.

### Prettier config names the PHP plugin

`.prettierrc` lists `@prettier/plugin-php`, so PHP files are formatted without
passing the plugin on the command line. Prettier 3 resolves it from the config's
directory: a checkout needs `node_modules` with the plugin next to it (in a
consuming project – a symlink to the project's own `node_modules`).

## 0.8.5

Nothing to migrate, but **the admin edit log grows on its own after the update**:
every page whose `useEditLog()` is on starts logging the rows of its dynamic
fields too. To keep a page as it was, override
`BasePage::useEditLogForNestedEntities()` to return `false`.

### Rows of `'dynamic'` fields reach the edit log

`diDynamicRows::submit()` saves a table-backed dynamic field's rows with a bare
`save()` and removes them with a raw `DELETE`, so no edit-log record ever saw
them: `addEditLogRecord()` compared only the parent's own columns, and `Submit`
cuts dynamic fields out of those. `submit()` now reads the rows by the field's own
`subquery` before and after and hands both to the page, and the rows are folded
into the parent's record – the one the form's history tab reads:

- `field[id].column` – an edited column;
- `field[id]` – an added row (the whole row as JSON in "new") or a removed one
  (the whole row in "old", enough to restore it except its pic/file columns,
  whose files `submit()` deletes).

After a deletion `submit()` renumbers `order_num`, so the record also lists each
shifted row. Values are compared as stored: whitespace counts, `NULL` differs
from `''`, JSON columns are compared canonically (key order ignored, types
not). Not covered: lite `int[]`/`string[]` fields and
`dynamic_pics`/`dynamic_files`.

Logging never costs the save. A failed snapshot read is reported instead of being
read as "no rows" (which would log every row as removed); failures go through the
new `BasePage::onNestedEditLogFailure()`.

### A record that fails to save is reported

`addEditLogRecord()` used to swallow any exception from `save()` under a
"validation failed -> no changes" comment. "No changes" never reaches that
`catch` any more (`buildEditLogRecord()` returns `null` for it), so what does
is a store outage or a failed validation after the submit itself was saved. It
now goes to `onEditLogSaveFailure()`: file log plus `E_USER_WARNING`, the same
reporter as `onEditLogUnavailable()`. Override it to report to your monitoring.

Covered by `php/tests/Admin/NestedEditLogTest.php` and
`php/tests/Entity/AdminTableEditLog/NestedRowsLogTest.php`.

## 0.8.4

Patch: a failed cURL handle initialization in the T-Bank gateway client no
longer crashes with a fatal error. Nothing to migrate, nothing to turn on.

### Tinkoff `MerchantApi` no longer throws a class that does not exist

`MerchantApi.php` imported `HttpException` unqualified – a global class from
pecl_http v1, left over from the original T-Bank SDK (2017). PHP 8 has no such
class, but `use` is not checked at load time, so the file loaded fine and only
broke when `curl_init()` failed: `Error: Class "HttpException" not found`
instead of a catchable failure. `_sendRequest()` now reports a failed
`curl_init()` the same way it already reports a failed `curl_exec()` – through
`getError()`, prefixed `cURL error:`, with the request args left out of the
message – they carry the Token, and `buildQuery()` is public, so a consumer's
own call may put anything else there, up to a Receipt with the payer's email
and phone. Covered by `php/tests/Payment/TinkoffCurlInitFailureTest.php`.

## 0.8.3

Patch: the DB-IP spelling of Zaporizhzhia counts as a new region. Nothing to
migrate, nothing to turn on.

### «Zaporizhia» is recognised

`GeoIpLocation::$novorossiaRegions` listed `Zaporizhzhia` and `Zaporizhzhya
Oblast` – the spellings GeoLite2 uses. A project reading DB-IP City Lite instead
therefore lost the addresses DB-IP labels `Zaporizhia`: `isNovorossia()` said no,
and the region fell back to its country, Ukraine. Measured on dbip-city-lite
2026-09: 4 of 79 sampled Zaporizhzhia addresses carry that spelling, while every
other Crimea and new-region name DB-IP uses was already in the lists.

The lists are matched by region NAME, and that is not a shortcut to tidy up
later: DB-IP publishes no `iso_code` for subdivisions at all, so a code-based
check would recognise nothing there.

## 0.8.2

Patch: the admin panel can be zoomed on a phone. Nothing to migrate, nothing to
turn on.

### Pinch zoom is no longer blocked

`templates/admin/_index/_parts/head_basic_tags.html.twig` declared
`maximum-scale=1.0, user-scalable=0, minimum-scale=1.0` (plus a meaningless
`height=device-height`), so on a phone a dense admin table or an inline SVG chart
could not be enlarged at all. The viewport is now `width=device-width,
initial-scale=1`: the page loads at the same scale as before, only zoom is allowed.

### iOS fields stay at 16px

`maximum-scale=1` was also what stopped iOS Safari from zooming the page into a
focused field with a font smaller than 16px; without it every tap into a 14px admin
input would enlarge the page. `parts/inputs.styl` therefore sets text inputs,
`select` and `textarea` to 16px under `@supports (-webkit-touch-callout: none)` –
iOS WebKit only, so desktop and Android keep 14px. `!important` on purpose: a field
a project styles smaller would otherwise bring the jump back.

`css/admin/admin.css` is rebuilt with `stylus -u nib -p css/admin/stylus/admin.styl`.

## 0.8.1

Patch: an error page rendered from `HttpException` goes out with a matching HTTP
status. Nothing to migrate, nothing to turn on.

### The status follows the exception

`CMS::work()` rendered `errors/{code}` from a caught `HttpException` but finished
with `HttpCode::header()` of the CMS response code, which defaults to 200. A module
that threw `HttpException::notFound()` (or any other) without `setResponseCode()`
served its error page as `200 OK`, and `renderBeforeError()`, which branches on
the same code, missed its per-code setup.

`HttpException::pageStatus(int $cmsStatus)` now decides the status. `CMS::work()`
sets it before `sendHeaders()` and `renderBeforeError()`; `Admin\Base::work()`,
which had its own copy of the rule, uses the same method:

- while the CMS still holds 200 – the exception's code;
- if that code is not a 4xx/5xx – 500: the page is an error page either way, and
  such a code is a bug at the throw;
- a non-200 CMS code is kept. The `error*()` helpers throw the code they set, so
  this only matters to a consumer that set one code and threw another.

### `new HttpException(null)` means 500

The constructor's docblock always promised 500 for a null code, but the code came
out as 0 and the status line as `HTTP/1.1 0`, which breaks the response. It is 500
now.

**Consequences for consumers.** A page that threw an `HttpException` without
setting the code now gets the matching status instead of 200, so a proxy cache that
stores only successful responses stops caching it. The admin panel no longer sends
a non-error exception code as the status. No code changes needed.

## 0.8.0

Minor: a new payment gateway, CloudPayments. Additive — no schema change, no
migration, nothing to turn on for a project that does not use it.

### CloudPayments, the redirect way

`Payment\CloudPayments\{Helper, MerchantApi, Vendor}` plus the usual four
registrations a gateway needs: a `Payment\System` constant, a branch in
`System::getSystemClass()`, a `case` in `Payment::initiateProcess()` (with
`initCloudPayments()`) and `Controller\Payment::cloudPaymentsAction()`. A fifth
place, `Entity\PaymentDraft\Model::getVendorStr()`, gets its branch too —
without it the admin prints `Vendor #10` and nothing errors.

The scheme is the redirect one every other gateway here uses: `orders/create`
returns the payment page URL, the browser goes there, the outcome arrives by a
signed server notification. No widget, no card data on the merchant side.

### What a consumer inherits, and what it must decide

Three new hooks on `Controller\Payment`, all no-ops or safe defaults:

- `acceptsTestPayments()` — **`false` by default, deliberately.** At CloudPayments
  the test mode is a state of the SITE in the cabinet and the credentials are the
  same either way, so a test notification carries a valid signature and would
  otherwise run the entire live path: receipt, `postProcess()`, and whatever the
  project does with a paid receipt afterwards. Override it to allow test payments
  outside production.
- `onCloudPaymentsMisroutedNotification()` — a notification arrived at an address
  contradicting its own status, i.e. the cabinet is misconfigured and a real
  payment is at risk. Override to raise it to monitoring.
- `checkCloudPaymentsAmount()` — logs a mismatch between the sum asked for and
  the sum reported. Override to raise it.

`Payment::gatewayCallbackUri()` is new and generic: it builds the absolute
address of one of this controller's own callbacks, taking the draft-id parameter
name as an argument, because every gateway spells it differently (`InvoiceId`
here, `OrderId` at T-Bank, `InvId` at Robokassa).

### Four rules this gateway is built on

**`Authorized` is not a payment.** Only `Completed` is. `Authorized` is the hold
of the two-stage scheme — the sum is blocked for up to seven days and captured
by a confirmation this code never sends. Treating it as paid would deliver goods
for money that unblocks a week later. Same call `Tinkoff` makes with `CONFIRMED`
versus `AUTHORIZED`. A hold is a third outcome: recording a failure for it would
bury a live attempt.

**The signature is the only door.** CloudPayments publishes no IP allowlist, so
the HMAC over the RAW body is all that separates a real notification from anyone
who can guess a draft id. It is verified before the draft is loaded, let alone
saved; the body is read before anything can re-encode it; and the draft is
resolved from the parsed body only — never from the query string, which the
signature does not cover.

**A signature says WHO, not WHICH.** A signed notification carrying a foreign
`InvoiceId` would otherwise mark another gateway's draft paid, and getting there
needs no attacker: one account shared by two sites, or overlapping id sequences.
Hence the `pay_system` check on the paid branch.

**A webhook answers in the protocol, always.** Every branch returns either
`{"code":0}` (accepted, nothing more expected) or a non-zero code, which makes
the gateway retry for ~45 minutes. `die($message)` from the draft loader is gone
from this path: a reply that is not the protocol's JSON is retried a hundred
times while its content is lost. Notifications are POSTed, so the branch demands
POST and answers 404 otherwise.

Covered by `php/tests/Payment/CloudPaymentsHelperTest.php`,
`CloudPaymentsNotificationRoutingTest.php` and `SystemRegistryTest.php` — the
last one walks every wired system and requires it to resolve in all four places,
naming the library's existing gaps (webmoney and paymaster have no launch
branch, sberbank and alfabank no vendor container, sms_online is unimplemented)
rather than failing on them.

## 0.7.2

Patch: the auth singleton stops being shared between the site and the admin
panel. Nothing to migrate, nothing to turn on.

### One auth instance per auth class, not one per process

`diCore\Tool\Auth` kept its instance in a single `protected static $instance`.
A static property is one storage for the whole hierarchy, and the hierarchy
holds two authentications at once: the site one (this class and its project
child) and the admin one (`diAdminUser`, whose `USER_MODEL_TYPE` is `admin`).
Whichever was constructed last won, so every admin entry point —
`diBaseController::initAdmin()`, `diCore\Admin\Base`, `MigrationsManager` —
replaced `Auth::i()` for the rest of the request, and `Auth::i()->getUserModel()`
started answering with an `Admin` model. Any user-only getter on it then died in
`diModel::__call`; the consuming project hit this in an admin CLI worker, where
the crash is unconditional (`… invalid method Entity\Admin\Model::is/…`).

Instances now live in a private map keyed by the resolved child class, so
`diCore\Tool\Auth::i()`, `diAuth::i()` and a project `Auth::i()` still share one
object while `diAdminUser::i()` keeps its own. That also explains and removes
`diAdminUser::$instance2` (`// todo: investigate why this was happening`): it was
a workaround for the same collision, and with the map `diAdminUser::i()` returns
the object `initAdmin()` already built instead of running a second full
authentication.

**Consequences for consumers.** `Auth::i()` inside an admin request now returns
the *site* user's auth, which is what its type says — code that (knowingly or
not) relied on it answering with the admin, e.g. an `isSuper()` check reached
from an admin page, has to ask `diAdminUser::i()` explicitly. And the
`protected static $instance` field is gone: a project subclass that reads or
writes it (typically its own `i()` override, or a redeclaration added to work
around this very collision) must drop that code and use the base `i()`.

## 0.7.1

Patch: fixes on top of 0.7.0, plus the admin date-range work that landed after
the tag. Nothing to migrate, nothing to turn on.

### Admin date-range defaults

`diAdminFilters` now keeps `date_range` and `date_str_range` values as arrays
when their boundaries come from `default_value` / `default_value2`. Previously
the first default string became the entire filter value and PHP 8 raised
`Cannot access offset of type string on string` while building the range. Scalar
request input is normalized to the configured boundaries as well. Covered by
`php/tests/Admin/FiltersDateRangeTest.php`. Rendering Mongo-backed ranges also
keeps BSON `UTCDateTime` min/max values intact: the generic array helper used to
coerce a selected date string to the object's type (`stdClass`), after which
`strtotime()` crashed. The Mongo `between` query builder likewise keeps the
already typed BSON boundaries intact instead of unwrapping them into
`['milliseconds' => …]`, which matched no BSON dates.

### Settings edit log: a record that points at a table, not a row

The settings record is the first one whose `target_id` is synthetic, and
everything resolving a target assumed a row. `Model::getTarget()` went through
`createForTable()`, which throws for a table with no model class, and
`Admin\Page\AdminTableEditLog::renderForm()` calls it unguarded – so opening a
settings record in the log module killed the page. The new
`Model::hasTargetModel()` asks that question before the throw; `getTarget()` then
returns an empty `\diModel` bound to the table (rendered as `---`), and
`getTargetAdminHref()` points at the module instead of a `/form/<id>/` that does
not exist. Deliberately NOT `createForTableNoStrict()`: that branch loads the row
by id, and a synthetic id resolves to whatever real row happens to carry it – a
wrong target reads far worse than none.

**Consumers rendering the log themselves must ask the same question.** A project
template that prints `target_table#target_id` has to gate the id part on
`hasTargetModel()`, and it must be deployed together with this version: on an
older library the call falls into `diModel::__call` (`has('target_model')`) and
silently answers `false` for every record.

### Settings edit log: a broken journal now says so

Both `catch (\Throwable)` blocks in `Controller\Configuration` were empty. The
journal still has no right to break saving the settings, but best-effort is not
the same as silent: an unreachable store looked exactly like "nobody changed
anything", which is the one answer this log exists to disprove. Both now report
through the new overridable `onEditLogFailure()` – file channel `admin_edit_log`
plus `E_USER_WARNING`, the same way `BasePage::onEditLogUnavailable()` reports the
reading side, and itself wrapped so an unwritable log directory cannot reach the
save.

### A library test must not assert what a consumer decides

`ConfigurationEditLogTest::testGateIsAskedByModuleNotByTableName` compared the
gate's answer for the `configuration` module against a literal `false`. That
holds only while no project has turned the settings log on – and consumers run
`php/tests` under their own bootstrap, so the first project that accepts the
invitation turns this suite red. It now asserts the answer equals the module's
own, with the renamed table pointing at a probe page that answers the opposite.

Covered by `php/tests/Entity/AdminTableEditLog/SyntheticTargetTest.php` and
`php/tests/Controller/ConfigurationEditLogTest.php`.

## 0.7.0

Minor: the settings page gets an edit log of its own, off by default. Nothing
changes for a consumer that does not turn it on – no migration, no new default
behaviour – but the admin edit-log machinery grew two public entry points on the
way, and one of them fixes a latent trap for any future caller.

### Settings page: an edit log, off by default

The settings were the last admin page without a history: one checkbox there
changes the behaviour of the whole site (record lifetimes, feature toggles,
prices), and there was nothing to roll back to and no way to tell who switched
it off, or when. A project turns it on the same way as anywhere else – by
overriding `useEditLog()` on its `Admin\Page\Configuration`. The default stays
`false`, so nothing changes for existing consumers, and no migration is needed:
the `admin_table_edit_log` table already exists.

- **`Controller\Configuration`** takes a snapshot of the settings before the
  action and after it, and stores the difference as ONE `AdminTableEditLog`
  record per save (`storeAction()`) or per deleted picture (`delPicAction()`).
  Nothing changed means no record. The setting keys take the place of field
  names, so the existing diff rendering works unchanged.
- **`Admin\Page\Configuration::EDIT_LOG_TARGET_ID`** – settings are not a row,
  and `Model::validate()` demands a non-empty `target_id` (`0` counts as empty),
  so the whole table is logged as one logical record. `target_table` comes from
  the new `Data\Configuration::getTableName()`, never from a literal.
- **The log tab** is appended after the settings groups, so the first tab is
  still a settings one.

Only settings the page actually shows are logged (they have a `title` and no
`hidden` flag) – what is not editable there cannot have been edited. The
snapshot always re-reads the database: `store()` refreshes the in-memory data
for unchecked checkboxes only, so reading `Cfg::getData()` alone would compare
the new state against itself for everything else.

The whole write is best-effort (`catch (\Throwable)`): a journal has no right to
break saving the settings. Note that this also covers the CLI case, where there
is no admin – `admin_id` is then `0`, `validate()` refuses the record and it is
dropped, exactly like a list toggle made from a worker.

`BasePage::printEditLog()` is split into `shouldPrintEditLog()` (the condition),
`renderEditLog()` (the content, including the degradation notice) and
`printEditLog()` (condition + `getForm()->setInput()`) so a page with no id and
no form can reuse the middle one. Behaviour for every existing page is
unchanged. The `useEditLog()` gate used by writers outside the form now lives in
`Admin\Base::isEditLogEnabledForModule()`, shared by `diListController` (through
the `…ForTable()` wrapper) and the settings controller instead of being copied.

Two things the second render path forced out into the open:

- **`BasePage::registerEditLogEscaper()`** — the log template pipes every diff
  through `escape('insdel')`, and an escaping strategy Twig does not know is a
  `RuntimeError`, not a fallback. That registration used to happen in
  `beforeRenderForm()`, i.e. only on the form path; `renderEditLog()` now does it
  itself. A template with a hard dependency on a runtime registration has to
  acquire it where it is rendered — the second caller arrives years later, and
  the failure is a 500 rather than a missing feature.
- **The gate is asked by MODULE, not by table name.** For an ordinary entity the
  two coincide, which is why `…ForTable()` still exists. The settings page is the
  exception: `Data\Configuration::setTableName()` renames its table while the page
  stays at `/_admin/configuration/`, so a table-name gate resolves to no page,
  answers "not logged", and leaves the tab rendering an empty journal forever with
  nothing in any log. Hence `Admin\Page\Configuration::ADMIN_MODULE`.

The settings page renders its tab through `renderEditLogSafely()`. The base
deliberately guards only the store read so a code bug stays loud, which on a
record form costs the form — but the settings form lives on the very page the log
tab is on, and `BasePage::create()` turns the exception into `die($message)` on
prod. A loud failure there removes the only tool for fixing it, so this page
degrades to the same notice the outage path shows, and reports through
`onEditLogUnavailable()`.

Covered by `php/tests/Controller/ConfigurationEditLogTest.php`,
`php/tests/Admin/EditLogGateTest.php` and
`php/tests/Admin/EditLogEscaperTest.php`.

## 0.6.0

Minor, not patch: `MerchantApi` now verifies the gateway's TLS certificate, and
on a host whose store lacks the root that is the difference between "payments
work" and "no payment works at all". Nothing about the PHP API breaks, but
`composer update` alone can change whether the gateway is reachable — see the
warning below before taking it.

### Tinkoff: SBP payload (`GetQr`)

- **`Payment\Tinkoff\MerchantApi::getQr($args)`** – the missing `GetQr` call,
  next to the other API methods.
- **`Payment\Tinkoff\Helper::getSbpPayload($paymentId): ?string`** – the SBP
  string (`https://qr.nspk.ru/…`) of an already inited payment, from which both
  the QR picture and the bank-app deep link are built. Asks for
  `DataType=PAYLOAD` (`IMAGE` would return an SVG).

It parses the raw JSON body itself instead of reading MerchantApi's
success/error flags, exactly like `getPaymentState()`: those flags key off the
top-level `ErrorCode` and conflate "the request failed" with "this payment has
no QR". And it **never throws** – a transport failure, an empty body,
undecodable JSON, a missing or false `Success`, a `Data` that is not an SBP
payload all return `null` and are logged. SBP is an extra payment option, so the
caller has to be able to fall back to the web form; an exception here would take
the whole checkout down with it.

**What counts as a payload is checked, not assumed** (`Helper::isSbpPayload()`):
that string becomes the QR the payer scans and the link they tap, i.e. it *is*
the payment destination, so "some `https://` string the gateway sent back" is
not a good enough test. It must be printable ASCII within
`SBP_PAYLOAD_MAX_LEN` (no control characters — they would also forge log lines),
parse as `https://` with no userinfo, and point at `nspk.ru` or a subdomain of it
— override `getSbpPayloadDomains()` to widen. Scheme and host are compared
case-insensitively (RFC 3986 makes both so, and `parse_url()` normalises
neither); the path is not — it carries the QR id.
Anything else switches SBP off for that payment rather than pointing the payer
elsewhere. Bodies and exception messages are run through `sanitizeForLog()`
before being logged: `Token`/`Password` redacted, control characters flattened,
length capped.

#### Behaviour changes in `MerchantApi` (BREAKING for a host without the anchor)

- **TLS certificates are verified** (`VERIFY_TLS`, `CURLOPT_SSL_VERIFYPEER` /
  `VERIFYHOST`). The channel carries the request `Token` and brings back the
  URLs the payer is then sent to — `PaymentURL`, the SBP payload — so accepting
  any certificate meant anyone on the path could redirect a payment.

  ⚠️ **On a RF host this breaks every payment until a CA bundle is configured,
  and upgrading `ca-certificates` does NOT help.** Measured on production:
  `securepay.tinkoff.ru` is signed by the Минцифры root (`Russian Trusted Root
  CA` → `Russian Trusted Sub CA`), which no standard trust store carries and
  none will. The symptom is cURL error 60, `verifyresult=19` (self signed
  certificate in certificate chain) — indistinguishable at a glance from the
  ordinary "your ca-certificates package is stale" failure, and cured the
  opposite way. Probe the host BEFORE deploying:

  ```bash
  sudo -u www-data php -r '$c=curl_init("https://securepay.tinkoff.ru/v2/GetState");
  curl_setopt_array($c,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_SSL_VERIFYPEER=>true,
  CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_TIMEOUT=>10]); curl_exec($c);
  printf("errno=%d %s\n", curl_errno($c), curl_error($c));'
  ```

- **New: `MerchantApi::setCaBundle($path)` and the `Helper::getCaBundlePath()`
  seam** — that is the supported answer to the above. `Helper::getApi()` feeds
  the path in, so a project supplies its anchor by overriding one static method
  in its own `Settings` and never has to replace `getApi()`. `null` (the
  default) leaves the host's store untouched, so nothing changes for a consumer
  whose gateway verifies already.

  The bundle is deliberately **not** installed system-wide: a state root may
  issue a certificate for ANY domain, so adding it to the machine's store would
  weaken every other outbound connection the host makes in order to fix one
  gateway. And the path is not checked for existence — an unreadable file makes
  cURL fail with error 77 naming that file, which beats quietly verifying
  against something else. Note that `CAINFO` replaces the default CA *file*
  while a build with a default `CAPATH` (Debian: `/etc/ssl/certs`) keeps reading
  the system directory too, so make the bundle self-sufficient for the hosts you
  call rather than relying on that.

  `const VERIFY_TLS = false` remains only as a stop-gap for a genuinely broken
  host — it removes the protection for every method and every host, whereas the
  bundle adds exactly one anchor. It lives on `MerchantApi`, so reaching it means
  a subclass plus a `Helper::createApi()` override (see below); before that seam
  existed the constant was documented but unreachable.
- **Every parsed field now describes the response in hand** — `PaymentId`,
  `Status` and `PaymentURL` are cleared before a new body is read, including on
  the error branches and on a transport failure. They used to be left at their
  previous value, and one api instance serves a whole reconciler run: after a
  `GetState`(payment A), an error reply for payment B left `$api->status` still
  reporting A's `CONFIRMED` as if it were B's. A stale value read as the current
  one is worse than an obviously absent `null`.
- **A missing `PaymentURL` is an error only for the methods that return one**
  (`PAYMENT_URL_METHODS`, i.e. `Init`; `buildQuery()` passes the path down and
  the parsing moved to the overridable `handleResponse()`). That is the whole
  method-dependent part. Before it, a *successful* `GetState`/`GetQr` on the
  cached instance left a bogus `Tinkoff response missing PaymentURL` in
  `getError()` — which is what the caller reads to decide the call failed.
  **The comparison is case-insensitive**: `buildQuery()` is public and its
  docblock invites custom calls, so the method name comes from the consumer, and
  a strict match silently skipped the check for `buildQuery('init', …)`.
- **New: the `Helper::createApi()` seam.** `getApi()` used to hard-code
  `new MerchantApi(...)`, which made the documented `VERIFY_TLS = false` escape
  hatch unreachable — a subclass declaring it had nowhere to be plugged in.
  Override `createApi()` to substitute one.
- **`Helper::isSbpPayload()` caps the payload at `SBP_PAYLOAD_MAX_LEN` (512).**
  A real SBP string is 50-120 characters; without a ceiling an arbitrarily long
  one passed every other check, went on to a QR encoder, and — if the caller
  stored it — into a column a non-strict `sql_mode` truncates silently.

Covered by `php/tests/Payment/TinkoffSbpPayloadTest.php` and
`php/tests/Payment/TinkoffCaBundleTest.php`.

### `Controller\Feedback::afterModelSaved()` – hook between the save and the email

`sendAction()` used to go straight from `$this->getModel()->save()` to
`sendEmailNotification()`, so a project extending the controller had no point at
which to touch the row it had just stored. It now calls `afterModelSaved()` in
between; the return value is ignored.

The default implementation is empty (`return $this;`), so nothing changes for
existing projects. The order is the point: an override can create a neighbouring
record and link the feedback row to it, and the notification then goes out about
the already-linked message. If `save()` throws, the hook is not called at all.

The signature – no parameters, no declared return type – is part of the contract:
an override declares it the same way, and adding a return type in the parent
later would make every existing override incompatible (fatal error on class
load). The model is reached through `$this->getModel()`.

What the hook does **not** get is a transaction around the row. `save()` opens
and commits its own (`\diModel::save()`), and the hook runs after that commit
while still inside `sendAction()`'s `try`. An exception from an override
therefore only changes the answer — `ok=false`/400, or, for a `SpamException`,
`ok=true` with the email skipped — and leaves the feedback row stored. The
client normally resends, which stores it a second time, so an override that can
fail owns its own cleanup or idempotency.

## 0.5.1

### `LocalizationMigration::insertValues()` — keyed by language, not positional

**Breaking for anyone already calling it** (the helper is new in this cycle, so
most consumers are not): the per-token list is now `['ru' => …, 'en' => …]`. A
positional list is refused with an exception rather than silently mapped.

Why: a positional list has to agree with a column order defined in the consumer's
model, in another repository. The day a project inserted a language in the middle
of that list, every later migration wrote each translation into its neighbour's
column — silently, and nothing about the data looked wrong until a visitor read
Spanish where Italian should be.

- **`$strict` (second argument, on by default)** — every language the model has a
  column for must be present, and an unknown one is an error. `false` ships a
  deliberate subset: the remaining columns are written as `''` and the shortfall
  is logged. Refused in both modes: an empty translation list, a nameless token,
  a positional list and a non-scalar value. The whole batch is validated before
  the first row is written, so a bad token cannot leave the migration half-applied.
- **The table and the language set now come from the consumer's model**
  (`getLocalizationModel()` → `Model::create()`, project namespaces first) instead
  of literals. `down()` therefore deletes from that same table, and it escapes the
  token names it deletes by — `diDB::in()` quotes but does not escape, and a token
  name is prose too ("it's").
- **`Entity\Localization\Model::getValueFields()`** derives the value columns
  from `$fieldTypes`, matching `value` and `xx_value` with a two-letter code (an
  unrelated `default_value` is left alone). A consumer with extra languages
  declares them in its own model's `$fieldTypes` and needs no override here.
- The scaffolding template for `_cfg/migrations/localization/` now shows this API.

Covered by `php/tests/Database/LocalizationMigrationInsertValuesTest.php` and
`php/tests/Entity/LocalizationValueFieldsTest.php`.

## 0.5.0

Minor, not patch: `diImage::isHeic()` answers differently for the same file, so
a consumer's upload pipeline can take a branch it did not take before. Everything
else is additive.

### `diImage::isHeic()` no longer asks finfo

It reads the ISO-BMFF `ftyp` brands out of the first bytes instead — major and
compatible both — and rejects `avif`/`avis` before consulting the HEIF list.

Why the change: finfo's magic database differs between systems and versions (the
same file answers differently on macOS and on Ubuntu focal, and the bare `heif`
brand comes back as `application/octet-stream` in places), and the old two-string
comparison against `image/heic` / `image/heif` never covered the **sequence**
brands at all — `hevc`, `msf1` and friends, i.e. exactly the live photos and
bursts a phone produces. An unrecognised HEIF is simply not converted, after
which `getimagesize()` answers 0×0 and a zero-size picture travels on with no
exception and no log line, so the failure was silent.

**What changes for you:** more files are recognised (sequences, and files that
keep `heic`/`mif1` only among the compatible brands), and AVIF is now explicitly
NOT one of them — it is MIAF too and declares `mif1` compatible, so by that brand
alone the two are indistinguishable. If your pipeline relied on AVIF reaching the
HEIC branch, it no longer does.

### `diImage::convertHeicToJpeg()` — a converter chain with a deadline

Was: one `exec()` of one binary, an exception on a non-zero exit. Now:

- **A fallback chain** — the platform CLI (`heif-convert` on Linux, `magick
  convert` on mac), then **ext-imagick** (no `exec()`, so it does not tie up an
  FPM worker; needs a libheif delegate), then the other CLI. It throws only when
  every one has failed, carrying each attempt's reason.
- **A zero exit code is no longer taken as success.** With several top-level
  images in a HEIC (live photo, burst, depth map) both `heif-convert` and
  ImageMagick write `out-1.jpg` instead of `out.jpg` **and still exit 0** — which
  read as a successful conversion with no output. The result is re-read
  (`safeImageSize`, not `filesize`) and the first numbered frame adopted;
  leftovers are cleared between attempts.
- **A hard time budget**, `HEIC_TOTAL_TIMEOUT_SEC` (20 s), shared by the whole
  chain rather than granted per converter. `set_time_limit()` on Unix does not
  count time spent in system calls, so nothing bounded that `exec()` before. The
  in-process ext-imagick step is bounded by its share as
  `Imagick::RESOURCETYPE_TIME` (process-global, restored afterwards).

### New: `diCore\Helper\ProcessHelper`

`ProcessHelper::run($command, $seconds)` → `['code', 'output', 'timedOut']`. Runs
the command through `proc_open`, drains the pipe non-blockingly (a full pipe
buffer would deadlock the child), and sends SIGTERM then SIGKILL at the deadline.
Degrades to plain `exec()` where `proc_open` is disabled.

Three things worth knowing before using it:

- **Pass the command as an ARRAY when the kill has to reach the binary.** A
  string goes through `sh -c`, and only a single command can be `exec`-prefixed
  to replace the shell; a compound one leaves the shell's children behind (the
  call still returns on time).
- **The real ceiling is `$seconds + TERM_GRACE_SEC`** — the pause between SIGTERM
  and SIGKILL is on top of your timeout.
- **Output is one stream, capped at `MAX_OUTPUT_BYTES` (16 KB), tail kept.**
  stderr is merged into stdout by the kernel, so the order is the one the utility
  wrote; how much a foreign binary prints is nobody's decision, hence the cap.

### Speed log: a per-action threshold

`diBaseController::SLOW_SPEED_ACTIONS` (default `[]`) raises the slow-speed bar
for one action — `const SLOW_SPEED_ACTIONS = ['upload' => 25.0]` — and
`Logger::speedFinish()` takes it as a third, optional `$slowValue` argument
(`null` keeps the global `Environment::slowSpeedValue`). Existing call sites are
unaffected.

**Do not mute such an action instead.** In `slow` mode the per-request lines only
buffer and `speedFinish()` is what flushes them, so muting drops the request's
whole block — and a stuck `exec()` in exactly this kind of action is what
exhausts an FPM pool. Raise the bar, keep the stall visible.

Also fixed there: `speedFinish()` now clears its buffer, so a request that calls
it twice (`autoCreate()` then `createAttempt()`) no longer writes the same block
to the log twice.

---

## 0.4.0

Minor, not patch: the shipped dumps change charset, generated DDL and the
connection init change behaviour, and a new migration runs on upgrade. Nothing
here is breaking for a consumer that keeps its own `Data\Config`, but «install
the update and carry on» is not the whole story — read the note below.

### Removed (BREAKING)

- **`dbUpdater`** (`php/lib/dbUpdater.php`) is gone. It was global, so the
  autoloader picked it up and a consumer could call it directly — use migrations.
  Deprecated for years, but deleting an autoloaded class is still a break: grep
  your project for `DBUpdater` before upgrading.

### utf8mb4 support

utf8(mb3) cannot store 4-byte characters (emoji), and unless `sql_mode` is strict
MySQL truncates the value at the first one **silently** — text is lost with no
error anywhere.

- **The shipped `sql/*.sql` dumps are now `utf8mb4` / `utf8mb4_general_ci`.**
  A charset is never named without its collation, so a table can no longer pick
  up the server default (`utf8mb4_0900_ai_ci` on MySQL 8) and collide with the
  rest of the schema on a join.
- **`Config::dbEncoding` / `dbCollation` still default to mb3.** Raising them
  would put an mb4 connection over the mb3 schema of every existing consumer on
  a mere `composer update`. New projects should set `utf8mb4` in their own
  `Data\Config`; existing ones convert first, then switch. See README.
- **New `diCore\Database\Tool\CharsetConverter`** — the conversion engine
  (per-column `MODIFY`, MyISAM→InnoDB, database default, stored programs,
  relaxed/strict session handling), so a consumer's migration is a few lines.
  It selects by **collation**, not charset, so a table already on utf8mb4 but
  carrying MySQL 8's default `utf8mb4_0900_ai_ci` is converted too — otherwise
  it keeps colliding with the rest of the schema on a join. Procedures,
  functions, views and triggers are rebuilt as well, and the DEFINER of every
  one of them is checked against the current account **before** the first
  `DROP`, since DDL does not roll back.
- **New migration `charset/20260728100000`** converts the tables this package
  ships to whatever charset the project configured. Run it **by idx** — the
  list-based helpers only scan the consuming project's migration folder. On
  SQLite/PostgreSQL it is a no-op; on a project still configured as mb3 it
  **refuses to run**, rather than being recorded as done and never converting
  anything once the config is flipped. A genuine no-op for a project that stays
  on mb3 or runs on SQLite/PostgreSQL: it never narrows a charset, and it does
  not apply to non-MySQL connections. It converts the tables only — stored
  programs attached to them stay on their old charset context, see README.
- **`diModel::getCreateTableQuery()`, `diActionsLog::initTable()` and
  `diSearch::check_index_table_existence()`** follow the configured charset
  instead of a hardcoded `utf8`, via the new `Config::getDbCharsetClause()` /
  `getDbColumnCharsetClause()`. Both omit `COLLATE` rather than emit a blank one
  (`diSearch` used to produce `collate ;`, a syntax error that left the site
  without a search index), and a blank `dbCollation` is written to the db log
  once per process instead of passing unnoticed — MySQL 8 then hands the table
  its own `utf8mb4_0900_ai_ci`, which collides with everything else on a join.
- **Dump export (`Controller\Db`) writes the charset each table actually has**,
  read from `information_schema`, instead of the configured one — plus its
  `ROW_FORMAT` and any per-column `COLLATE`. With the shipped dumps on mb4 and
  `Config::dbEncoding` still mb3 the two legitimately differ, so the old code
  would have described an mb4 table as mb3: restoring that dump narrowed the
  table silently. Per-column collations were being dropped outright, which turns
  a `_bin` column case-insensitive on restore.
- **Dump export no longer loses `UNIQUE`.** The marker was stripped off the
  index name and then never written back, so every unique index came out of the
  dump as a plain `KEY` and the restored table happily accepted duplicates.
  Unrelated to the charset work, but one line away from it.
- **`diDB::initCharset()` fixed:** `set_charset()` now runs BEFORE
  `SET NAMES … COLLATE …`. It issues its own `SET NAMES` and resets the collation
  to the charset default, so running it last silently discarded the configured
  collation — invisible on mb3 (same default), not on mb4. It also tolerates an
  empty collation and no longer swallows a failed `set_charset()` — **a charset
  the server rejects now throws `\diDatabaseException`**, exactly as an
  unreachable database does, instead of leaving the client on the previous
  charset and mangling 4-byte characters on every write. Not `_fatal()`: that
  ends in `die()`, so the answer is **HTTP 200** with the error in the body (an
  nginx cache in front keeps serving it after the fix) and it is not a
  `\Throwable`, so it walks past the handler a consumer uses to serve its own
  503. Note this is reachable by configuration alone — mysqlnd rejects the name
  `utf8mb3`, the spelling MySQL 8.0.28+ calls canonical, so **do not put it in
  `dbEncoding`; keep `utf8`**.

  A **collation** the server rejects is treated differently, on purpose: raising
  `dbEncoding` to `utf8mb4` and forgetting `dbCollation` leaves a pair MySQL
  refuses (`ERROR 1253`), and failing there would take a whole site down over a
  typo. The charset is already applied by that point, so nothing can be
  truncated: the connection falls back to that charset's default collation and
  the reason goes to the file log. Only if the plain `SET NAMES` is refused too
  is it fatal.
- **PDO driver:** the DSN charset comes from the configuration instead of a
  hardcoded `utf8`, which used to leave `PDO::quote()` on mb3 while the server
  session had moved to mb4.
- **`ROW_FORMAT=DYNAMIC`** is declared by every shipped dump that indexes a
  `varchar(255)` — 1020 bytes in mb4, over the 767-byte limit of InnoDB's older
  `COMPACT` format — and the converter switches a `COMPACT`/`REDUNDANT` table to
  it as part of the widening `ALTER`, which would otherwise abort. So no minimum
  MySQL version beyond what the rest of the library needs. The MyISAM→InnoDB
  move sets it too: MyISAM allows a 1000-byte key, so an index already over 767
  bytes AT THE OLD CHARSET could not even reach InnoDB's `COMPACT` format.
- Stored programs created under **`NO_BACKSLASH_ESCAPES`** are refused by name
  in the pre-flight: the tokeniser that keeps rewrites out of string literals
  assumes a backslash escapes the next character, and under that mode it does
  not — so a literal ending in one reads as running on into the code after it.
- Stored programs are recreated **on a session already switched to the target
  charset** (MySQL stamps a program with the charset context it was created
  under, so rebuilding on the old connection would put them straight back), and
  charset tokens are rewritten **only outside string literals and comments** — a
  routine that builds SQL as a string is left as it is.
- Stored programs keep their **own `sql_mode`** and, for triggers, their **firing
  order**: `SHOW CREATE` carries neither, so recreating them naively stamped the
  (deliberately relaxed) session mode on every one and reordered any group
  sharing a table/timing/event.
- Column **`DEFAULT`s come from `SHOW CREATE TABLE`**, the only source that keeps
  them: `information_schema.COLUMN_DEFAULT` renders a 4-byte character as `?`
  (so does `SHOW COLUMNS`), and re-quoting that value wrote the mangled text
  back and reported success. Hit exactly the tables this converter is most often
  pointed at — already utf8mb4, but on MySQL 8's default collation. A default
  that cannot be read back is now refused by name instead of guessed at.
- **`ENUM`/`SET` members holding a 4-byte character are refused**, for the same
  reason one level worse: the member's text lives inside `COLUMN_TYPE`, which the
  rebuild copies verbatim, and here `SHOW CREATE TABLE` renders it as `?` TOO —
  the real values sit in a data dictionary table SQL may not read, so there is no
  lossless source at all. Converting anyway redefined the member as the literal
  `?` and every stored row holding the original collapsed to the enum error value
  `''`, silently. A member legitimately containing `?` is refused as well: the
  false positive costs one table converted by hand, the false negative a column.
- The **pre-flight names any index that will not fit once widened**, for both
  key caps: MySQL's 1000 bytes on the FULLTEXT tables left on MyISAM, and
  InnoDB's 3072 for everything else (a MyISAM table without FULLTEXT is measured
  against InnoDB's, since it becomes InnoDB first). An indexed
  `latin1 varchar(1000)` fits today and needs 4000 bytes in mb4; before, that
  surfaced only from a failed `ALTER` partway down the table list, leaving the
  schema half converted under a connection already switched to mb4.
