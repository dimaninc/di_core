# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project Overview

`dimaninc/di_core` is a PHP CMS core library (Composer package) used as a dependency in web projects. It provides a full MVC stack: ORM, admin panel, routing, templating, authentication, and database migrations.

**PHP >= 8.1**, **Twig >= 2.11**, **PHPUnit ^11**

## Key Commands

```bash
# Install dependencies
composer install

# Run migrations (from consuming project root)
php vendor/dimaninc/di_core/php/admin/workers/cli.php controller=migration action=up_last_not_executed

# Run tests (core library)
./vendor/bin/phpunit -c phpunit.xml.dist

# Run tests (consuming project uses phpunit-project.xml.dist as template)
./vendor/bin/phpunit -c phpunit.xml

# Release: changelog, version in composer.json, commit, tag, push (asks before writing)
bash scripts/release.sh [--dry-run]

# Post-install setup scripts (from consuming project root)
sh vendor/dimaninc/di_core/scripts/copy_core_static.sh
sh vendor/dimaninc/di_core/scripts/create_work_folders.sh
```

## Architecture

### Two-layer class system

- **`php/lib/`** — Legacy global classes (no namespace): `diModel`, `diCollection`, `diBaseController`, `diLib`, `diTwig`, `diTypes`
- **`php/src/diCore/`** — Namespaced code (PSR-4: `diCore\`): entities, admin pages, controllers, traits, helpers

New code goes in `php/src/diCore/`. Legacy classes in `php/lib/` are base classes still actively extended.

### Entity pattern (Model + Collection)

Each database entity lives in `php/src/diCore/Entity/{EntityName}/` with two files:

- **`Model.php`** — extends `\diModel`. Represents a single row. Uses magic methods: `getFieldName()`, `setFieldName($v)`, `hasFieldName()`. Field names are CamelCase transforms of snake_case DB columns (e.g., `created_at` → `getCreatedAt()`).
- **`Collection.php`** — extends `\diCollection`. Query builder with fluent interface: `filterByField($value, $operator)`, `orderByField($direction)`, `selectField()`.

Both files include `@method` PHPDoc blocks for IDE autocompletion. Traits add shared behavior:

| Model Trait | Collection Trait | Purpose |
|---|---|---|
| `Traits\Model\Hierarchy` | `Traits\Collection\Hierarchy` | Parent-child tree |
| `Traits\Model\AutoTimestamps` | `Traits\Collection\AutoTimestamps` | created_at/updated_at |
| `Traits\Model\JsonProperties` | `Traits\Collection\JsonProperties` | JSON field handling |
| `Traits\Model\ActiveInside` | `Traits\Collection\ActiveInside` | Active/inactive status |
| `Traits\Model\UserInside` | — | User ownership |
| `Traits\Model\Tagged` | `Traits\Collection\Tagged` | Tag associations |
| `Traits\Model\OrderItem` | `Traits\Collection\OrderItem` | Sort ordering |

Entity types are registered in `diTypes` (integer constants). Model declares `const type`, `const table`.

### Controllers

Extend `diBaseController`. Located in `php/src/diCore/Controller/`. Action methods named `action{Name}()`. REST controllers use `_postAction()`, `_putAction()`, `_deleteAction()`. Bilingual `$language` arrays (en/ru) for error messages; `L()` falls back to English for a missing key or language. A subclass overrides single strings through `$customLanguage` or `localLanguageStrings()` – redeclaring `$language` drops every parent string. Routes resolve via PSR-4: `/api/auth/login` → `Controller\Auth::actionLogin()`.

**`_cli*Action` is reachable only from the CLI SAPI.** `act()` builds the REST prefix from `REQUEST_METHOD`, which the client writes, and nginx passes any method token to FPM – so `CLI /api/<controller>/<action>/` ran crons and workers over HTTP. `act()` now answers 404 outside the CLI for any method whose RESOLVED name starts with `_cli` (case-insensitive) and asks `static::isCli()` (a test overrides it). **Check the resolved name, never the raw method:** `camelize()` drops the empty parts around `_`, and PHP method names ignore case, so `_CLI`, `CLI_` and `C_LI` reach the same `_cliRunAction` while none of them equals `cli` (nginx accepts `A–Z`, `_`, `-` in a method). The prefix stays a routing rule; an action that must not run on a web request still checks rights itself. Covered by `php/tests/Controller/CliActionOverHttpTest.php`.

**Speed log: `LOG_SPEED` gates the controller, `SLOW_SPEED_ACTIONS` raises the bar for one action.** In `slow` mode the per-request lines only buffer — it is `speedFinish()` that flushes them, so an action-level MUTE would drop the request's whole block. Don't do that: for an action whose duration is inherently large (upload, image processing) the global threshold means a slow-speed entry on every request, but muting it also hides a genuine wedge, and a stuck `exec()` in exactly such an action is what exhausts an FPM pool. Give it its own threshold instead — `const SLOW_SPEED_ACTIONS = ['upload' => 25.0]`, passed through as `speedFinish($message, $module, $slowValue)`. `createAttempt()` closes the request without knowing the action, so `autoCreate()` stores it in `static::$routedAction` first. Covered by `php/tests/Controller/SpeedLogActionsTest.php`.

### Admin panel

- **`Admin\Base`** — Admin shell, menu, routing. URL pattern: `/_admin/{module}/{method}/{id}`
- **`Admin\BasePage`** — CRUD base for list/add/edit. Subclassed per entity in `Admin\Page\{Name}`
- **`Admin\Form`** — Form field definitions and rendering
- **`Admin\Submit`** — Form processing, file/image uploads
- **`Admin\Grid`** — List/table display with sorting and columns

**A list cell is substituted `%column%` → value in one pass, and a callback's output is substituted too.** `diAdminList::replaceValues()` runs on every cell, `value` callbacks included; it is `strtr`, so a substituted value carrying `%other%` is not substituted again. A column the model declares `FieldType::json` is HTML-escaped there – decided by the field type, not the value's shape: from SQL it arrives as a string (only Mongo hands over an array); any non-scalar value is escaped too, declared or not. The form's static JSON field (`Form::valuePrinterJson()`) is escaped as well – such columns often hold visitor text (a user agent, utm). Every other scalar column goes in raw, including a JSON column without a `$fieldTypes` entry or of a table with no model class. So visitor text gets a `value` callback through `diAdminList::escapeText()` (tags, quotes and `%` → `&#37;`; ready entities like `&laquo;` are kept – they render as text): plain `StringHelper::out()` leaves `%`, and a «%content%» anywhere in the row – a comment, an author's name – pulls in that column's raw value (`Comments`, `Feedback`, `UserSession`, `MailQueue`, `AdminTasks` use it). Covered by `php/tests/Admin/JsonOutputEscapingTest.php`.

**Edit-log writes made outside the admin form are gated by ONE helper: `Admin\Base::isEditLogEnabledForModule($module)`** (`isEditLogEnabledForTable()` is the thin wrapper for a writer that only knows the table). The flag itself stays where it always was (the page's `useEditLog()`), but the writers (list toggle/delete in `diListController`, `Controller\Configuration`) run where the admin `Base` (`$X`) is not built, so the page is instantiated with `newInstanceWithoutConstructor()` and anything that throws counts as "no logging". Don't inline a second copy of that resolution: the two writers would then disagree about whether the same table is logged. **Ask by the name the page is ADDRESSED by, not by the one it happens to store into:** for an ordinary entity they coincide, but `Data\Configuration::setTableName()` renames the settings table under a page still reached as `/_admin/configuration/` — gating on the table name there resolves to no page at all, so the journal stays empty forever while the page keeps showing its tab, and nothing errors. **A library test must not assert what a CONSUMER decides:** the gate test used to compare the answer for `configuration` against a literal `false`, which held only while no project had turned the log on — the first one that did turned this suite red (consumers run `php/tests` under their own bootstrap) for doing exactly what the library invites. It now asserts the answer equals the module's own, with the table pointing at a probe page that answers the opposite.

**The settings page logs too, with a synthetic target.** `Admin\Page\Configuration::useEditLog()` (default `false`, a project turns it on; the gate asks by `Admin\Page\Configuration::ADMIN_MODULE`, never by the table) makes `Controller\Configuration` wrap `storeAction()`/`delPicAction()` in `runWithEditLog()` – snapshot before, action, snapshot after, ONE record with just the difference. The setting keys stand in for field names, which is what lets the existing diff template render it unchanged. Two things that are not obvious: the snapshot always re-reads the DB (`loadAllFromDB()`), because `store()` refreshes `self::$data` only for the checkboxes it unchecked, so `getData()` alone answers with pre-store values; and the record needs a `target_id` it doesn't have (settings are not a row, and `Model::validate()` rejects an empty one, which `0` is) – hence `Admin\Page\Configuration::EDIT_LOG_TARGET_ID`, the whole table as one logical record. The write is wrapped in `catch (\Throwable)` end to end: a journal has no right to break saving the settings — but **best-effort is not silent**: both catches report through `Controller\Configuration::onEditLogFailure()` (file channel + `E_USER_WARNING`, mirroring `BasePage::onEditLogUnavailable()` on the reading side), or an unreachable store reads as «nobody changed anything», which is the one answer this log exists to disprove. **A record may point at a TABLE rather than a row, and every target resolver must ask first** (`Model::hasTargetModel()`): `getTarget()` went through `createForTable()`, which throws for a table with no model class, and `Admin\Page\AdminTableEditLog::renderForm()` calls it unguarded — a settings record killed that page. It now yields an empty `\diModel` bound to the table (`---`), and `getTargetAdminHref()` points at the module, not at a `/form/<id>/` that does not exist. Not `createForTableNoStrict()`: that loads by id, and a synthetic id resolves to whatever real row carries it — a wrong target reads worse than none. Covered by `php/tests/Controller/ConfigurationEditLogTest.php` and `php/tests/Entity/AdminTableEditLog/SyntheticTargetTest.php`.

**Rows of a table-backed `'dynamic'` field are logged into the PARENT's record, not a record of their own.** `diDynamicRows::submit()` saves them with a bare `save()` and removes them with a raw `DELETE`, so nothing else sees them: it reads the rows by the field's own `subquery` before and after, hands both to `BasePage::addNestedEditLogSnapshot()`, and `buildEditLogRecord()` folds them in through `Model::addNestedRowsData()` – `field[id].column` for an edited column, `field[id]` with the row as JSON for an added or removed one (enough to restore the row, but not its pic/file columns: `submit()` deletes those files from disk). Why the parent: the form's log tab reads only the parent's `target_table`/`target_id`, so a record per child row would exist and be seen by nobody. Expect `order_num` shifts in the record: after a deletion `submit()` renumbers the remaining rows, and each shifted row is a real stored change. The gate is `BasePage::useEditLogForNestedEntities()`, which follows `useEditLog()`; override it to switch nested logging off – switching it on without `useEditLog()` writes records the form's tab won't show. A failed snapshot read throws instead of reading as "no rows" (which would log every row as removed), and every failure goes to `onNestedEditLogFailure()` without costing the save; a record that fails to SAVE goes to `onEditLogSaveFailure()` – that `catch` used to be silent. Not covered: lite `int[]`/`string[]` fields (no rows of their own) and `dynamic_pics`/`dynamic_files`. Covered by `php/tests/Admin/NestedEditLogTest.php` (the real `submit()` over a throwaway table) and `php/tests/Entity/AdminTableEditLog/NestedRowsLogTest.php`.

**The log template cannot be rendered without `BasePage::registerEditLogEscaper()`** — it pipes every diff through `escape('insdel')`, and a strategy Twig does not know is a `RuntimeError`, not a fallback. So `renderEditLog()` registers it itself, at the render, instead of relying on `beforeRenderForm()`: a page without a form never runs that. General shape, worth remembering past this template: **a template with a hard dependency on runtime registration must acquire it where it is rendered, not where one of its callers happens to prepare it** — the second caller is written years later and the failure is a 500, not a missing feature.

**The log tab is `shouldPrintEditLog()` + `renderEditLog()` + `printEditLog()`, split on purpose.** The settings page fits none of the base defaults: it has no id (so its `shouldPrintEditLog()` drops that condition), and no form at all (so it places `renderEditLog()`'s string into its own tab template instead of `getForm()->setInput()`). Its tab goes LAST, so `FIRST_TAB` stays a settings group, and into its own block template – `tab_page.htm` wraps content in `<table class="grid">` while the log is a `<ul>` – but still inside `{TAB_PAGES}`, because `js/admin/diConfiguration.js` hands `diTabs` the `form [data-purpose="tab-pages"]` container. And it renders through `renderEditLogSafely()`, not `renderEditLog()`: the base deliberately leaves everything but the store read unguarded so a code bug surfaces, which on a record form costs the form — here it costs the ONLY door to the settings, since `BasePage::create()` turns the exception into `die($message)` on prod and the settings are then changeable only in the database. **Weigh "fail loudly" against what the failing page IS:** on a page that is itself the recovery tool, a loud failure removes the recovery.

**The log tab loads lazily by default (`BasePage::shouldLazyLoadEditLog()`).** The form gets an empty container (`lazy.html.twig`); `diEditLogLazyLoad()` (`js/admin/diAdminForm.js`) fetches chunks from `Controller\AdminTableEditLog::pageAction()` once the tab is selected and on scroll, and the controller drives `loadEditLogPage()` of a `liteCreate()`'d page. Four things that are not obvious. **Lazy mode bypasses `renderEditLog()` and `form_field.html.twig`** – a project override of either stops being used with no error; the records are drawn by `renderEditLogItems()` / `_items.html.twig` (which `form_field` includes too, so overriding `_items` covers both modes). **Paging is an `id < last_id` cursor, so `createEditLogCollection()` must order by id DESC**, and the cursor and the record id are never cast to int: in a Mongo store both are ObjectId strings, and `(int)` ended the history after one chunk. The cursor's shape is checked by the page (`isValidEditLogCursor()`: decimal for SQL, ObjectId for Mongo) – hex for SQL would read as `id < 0` in MySQL and fail the cast in PostgreSQL, reported as an outage. **Rights are checked before the page is constructed** (`canAccessModule()` on a lite `Base`, then `liteCreate($module, $X)`): the constructor may have side effects. **A failed chunk stops automatic loading** and is retried only by a click (status line or tab) – scroll-driven retries against a down store would report to monitoring on every scroll event, and the degraded answer's `has_more=false` must not end the loading for good. Covered by `php/tests/Admin/EditLogLazyLoadTest.php` and `php/tests/Controller/AdminTableEditLogTest.php`.

### Templating

Primary: Twig (`.html.twig` in `templates/`). Legacy: FastTemplate (`.html` in `tpl/`). Core templates use `@core` namespace. Twig cache: `_cfg/cache/twig/`.

**A page answering with `HttpException` goes out with the exception's code unless the CMS already holds one.** `CMS::work()` renders `errors/{code}` from the exception but sends the CMS response code, so a module that threw `HttpException::notFound()` without `setResponseCode()` served its 404 page as 200 OK. `work()` now sets the status from `HttpException::pageStatus()` first – BEFORE `renderBeforeError()`, which branches on the code too. `Admin\Base::work()` uses the same method: one rule, not two copies. A non-200 CMS code is kept for compatibility (the `error*()` helpers throw the code they set, so this only matters to a consumer that set one code and threw another). While the CMS still holds 200, an exception code outside 4xx/5xx is a bug at the throw and goes out as 500, not 200 – the page is an error page either way. `new HttpException(null)` now means 500, as its docblock always promised (it used to carry code 0 and send `HTTP/1.1 0`). Covered by `php/tests/Base/HttpExceptionPageStatusTest.php`.

### Cookies: SameSite (`diCookie`)

`diCookie::set()` always calls `setcookie()` with an options array (`setcookieOptions()`), so `sameSite` is applied with or without `asOptions` – the positional form had no place for it and dropped it. `sameSiteValue()`: `true`/`1`/`'1'` → `Lax` (they went out as the invalid `SameSite=1` before, which Firefox and Safari ignored – now the cookie really stays off a cross-site POST, e.g. a payment gateway's return form or OAuth `form_post`), `Lax`/`Strict`/`None` in any case → the canonical form, `false`/`null`/`''`/`0`/`'0'` → no attribute, anything else → no attribute plus `onInvalidSameSite()` (file log). **`None` needs `Secure`:** on https (`diRequest::isHttps()`, or `https` as the first value of `X-Forwarded-Proto`) it forces it – without it Chrome drops the cookie; over plain http a Secure cookie is not stored at all, so there `None` is omitted and logged (once per process – per request under FPM, once for a whole long-lived worker), and the cookie keeps the browser default. An explicit `'secure' => true` is never overridden. The cookie leaves through `sendCookie()`, the seam tests override. Covered by `php/tests/Tool/CookieSameSiteTest.php`.

**`Tool\Auth::setCookie()` sets `static::COOKIE_SECRET` HttpOnly** (`auth_secret`, and `auth_admin_secret` through `diAdminUser`): with the user id it signs in for weeks without a session. Client code tells «signed in» by `COOKIE_REMEMBER`, issued with the secret only while `rememberUser()` is true; sign-out must wait for the server's response, JS cannot delete the secret. Covered by `php/tests/Tool/AuthStoreCookiesTest.php`.

### Images

`diImage` (global, `php/lib/`) — GD-based thumbnails, watermarks, format detection.

**`exec()` has no timeout — use `Helper\ProcessHelper::run($command, $seconds)` for anything external.** `set_time_limit()` on Unix does not count time spent in system calls, so a wedged child process holds an FPM worker until the pool starves. The helper runs the command through `proc_open`, drains both pipes non-blockingly (a full pipe buffer would deadlock the child) and sends SIGTERM then SIGKILL at the deadline, returning `['code', 'output', 'timedOut']`. **Pass the command as an ARRAY when the kill has to reach the binary** — a string goes through `sh -c`, and only a single command can be `exec`-prefixed to replace the shell; a compound one leaves the shell's children behind (the call still returns on time). Degrades to plain `exec()` where `proc_open` is disabled. Covered by `php/tests/Helper/ProcessHelperTest.php`.

**HEIF is detected by its `ftyp` brand, not by finfo — and AVIF is excluded FIRST.** `diImage::isHeic()` reads the ISO-BMFF brands (major + compatible) out of the first bytes. AVIF is MIAF too and declares `mif1` compatible, so the two are indistinguishable by that brand alone; `avif`/`avis` are checked before the HEIF list, so `isHeic()` answers false for AVIF and only `isAvif()` recognises it – consumers branch on `isHeic()` for the mass iPhone path and opt into AVIF separately; both then go through the same converter chain on purpose (next paragraph). Beyond that: the magic database differs between systems and versions, and a two-string comparison against `image/heic`/`image/heif` never covered the *sequence* brands (`hevc`, `msf1` — live photos and bursts) at all. The asymmetry is what forces the care: an unrecognised HEIF is simply not converted, `getimagesize()` then answers 0×0, and a zero-size picture travels on with no exception and no log line. Covered by `php/tests/Image/HeicDetectionTest.php` — **with a real AVIF layout** (`avif` + `mif1 miaf MA1B`): the first version of that fixture was a 16-byte `ftyp` with no compatible brands at all, which no encoder produces, so it passed while real AVIF files did not. A test built to pass is worse than no test.

**HEIC → JPEG converts through a fallback chain, not one binary.** `diImage::convertHeifToJpeg()` (`convertHeicToJpeg()` is its deprecated alias) walks `getHeicConverterOrder()` for HEIC and AVIF alike — the platform's CLI (`heif-convert` on Linux, `magick convert` on mac), then **ext-imagick** (no `exec()`, so it does not fork an FPM worker; needs a libheif delegate), then the other CLI — and throws only when every one failed, with each attempt's reason in the message and in the log. Two invariants: a zero exit code is not success (`heicOutputIsUsable()` re-reads the file, since `safeImageSize()` would otherwise hand a 0×0 image downstream), and a failed attempt's leftover file is deleted before the next converter runs. iPhone photos are the most common upload there is — a single failing converter must not mean nobody can upload anything. The whole chain shares ONE time budget (`HEIC_TOTAL_TIMEOUT_SEC`), including the in-process ext-imagick step — that one can't be interrupted from outside, so its share is applied as `Imagick::RESOURCETYPE_TIME` (process-global, hence restored afterwards). Not one budget per converter — three timeouts in a row would be the tripled worst case the timeout exists to prevent; each attempt gets what is left, and an exhausted budget is refused rather than run unbounded. **An AVIF source (`isAvif()`) takes the same chain, not one hand-picked converter:** which of them reads AVIF (a libheif with an AV1 decoder, an ImageMagick delegate) is a property of the host, and a library must not pin what a consumer's host decides – a converter without support refuses at once, and the shared budget bounds the rest. Only the message and the fallback log line say `AVIF` instead of `HEIC`; both still go to the `diImage/convertHeicToJpeg` log module. **A source with alpha tries `heif-convert` last** (`getHeifConverterOrderFor()`): JPEG has no alpha, and without a background transparent areas turn black with no error – a logo or a cut-out product, routine for AVIF. ImageMagick puts alpha on white itself (`HEIF_ALPHA_BACKGROUND`, `-alpha remove` / `ALPHACHANNEL_REMOVE`); `heif-convert` has no such flag, and flattening through its PNG output was dropped – PNG is ~50× slower than JPEG there (26 s vs 0.5 s at 15 MP), past the whole chain budget. So a host whose ImageMagick cannot read the format still converts, with a black background, exactly as before; ImageMagick steps leave `heif-convert` `HEIF_ALPHA_RESERVE_SEC` of the budget, so a slow ImageMagick failure cannot starve it – about 3 s in practice, net of the kill grace pause, which may then happen twice within the same 22 s ceiling. The reserve is taken even where `heif-convert` is absent (ImageMagick gets 15 s instead of 20): a deliberate price, not worth a binary check per upload. `hasHeifAlpha()` searches the alpha URN in the first 64 KB only; a `meta` box after the pixels keeps the normal order. Tests in `php/tests/Image/`: `HeicDetectionTest` (ftyp detection, `isAvif()`), `HeicConversionTest` (the chain, budget, messages), `HeifAlphaTest` (alpha detection, the order, both ImageMagick converters on PNG and on a real AVIF with alpha; a converter or a decoder missing on the host is checked before the run and skips, any failure after it fails).

### Payment gateways

Each gateway is a `Payment\{Name}\Helper` (extends `Payment\BaseHelper`) that a project subclasses as `Settings`, plus a thin API client. Two invariants from `Payment\Tinkoff` generalise to any of them.

**A field parsed out of a gateway response describes THAT response — clear it before reading a new one.** The api client is cached per helper (`getApi()`) and one instance serves a whole reconciler run, so anything left from the previous call silently belongs to another payment; `handleResponse()` therefore resets `PaymentId`/`Status`/`PaymentURL` up front, ahead of every early return, and the transport-failure branch resets them too. Only whether a MISSING `PaymentURL` counts as an error is method-dependent (`PAYMENT_URL_METHODS`) — and that comparison is **case-insensitive**, because `buildQuery()` is public and the method name comes from the consumer. Covered by `php/tests/Payment/TinkoffSbpPayloadTest.php`.

**A string the gateway sent back is not a place to send a payer until it is checked.** The SBP payload becomes the QR and the deep link, i.e. it IS the payment destination, so `Helper::isSbpPayload()` demands https, no userinfo, a whitelisted host, printable ASCII anchored with `\z` (`$` also matches before a trailing newline — that one leaked a log-forging `\n`) and a length cap. `PaymentURL` has the same shape of hole and is **not** covered yet — see the `TODO(BOTCARD-10)` in `MerchantApi::handleResponse()`.

**A payment start's amount is the target's price, never the request's.** `Controller\Payment::redirectAction()` (`/api/payment/redirect/{system}/{vendor}/{target_type}/{target_id}/`) used to start a draft on `?amount=`, and nothing downstream compares the paid sum with the price (`initDraft()`'s check is commented out), so a target bought for 1 was credited as paid. It now answers 404 unless `getAmountForRedirect()` returns a number: a project overrides it to compute the price, or sets `REDIRECT_AMOUNT_FROM_REQUEST = true` to keep the old start (the hole included). The method stays untyped so an existing override still compiles. Covered by `php/tests/Controller/PaymentRedirectAmountTest.php`.

**TLS is verified** (`MerchantApi::VERIFY_TLS`), and a root missing from the host's store is answered with a bundle — `Helper::getCaBundlePath()` → `CURLOPT_CAINFO` — never by turning verification off: the bundle adds one anchor, the constant removes the protection for every host. `Helper::createApi()` is the seam for substituting an api subclass. Covered by `php/tests/Payment/TinkoffCaBundleTest.php`.

**A transport failure is reported through `getError()`, never thrown** — and that now includes the one branch that used to throw: `curl_init()` returning false. Both clients (Tinkoff, CloudPayments) leave the raw response `false`, clear the parsed fields and return `false`, because every caller already branches on `getError()` — `Helper::getFormUri()` turns it into an `\Exception`, `getPaymentState()`/`getSbpPayload()` into a logged `null`. What it threw before was `HttpException` — a pecl_http v1 class PHP 8 does not have, so the branch raised `Error: Class "HttpException" not found` instead of anything a caller could read. The handle is opened through `MerchantApi::openCurl()`, a second seam next to `Helper::createApi()`, purely so a test can force that branch; a test that exercises it **must assert the override was used**, or it silently POSTs to the live gateway instead of failing. Covered by `php/tests/Payment/TinkoffCurlInitFailureTest.php`.

**`Payment\AlfaBank` (RBS/BPC) throws `RequestError` on every failed call** – unlike the clients above – `transport` (no usable answer: the bank may still have done it), `bankCode`, or an "ok" without what the method promises. A blind repeat is safe only for the status and for `register.do` (code 1 = already registered, `isDuplicateOrder()` – only for that method); after a transport failure `refund.do` is checked by status first, or the refund doubles. Credentials and endpoint never mix options with `Settings`: an empty option is not given, half a pair or an endpoint option (`testMode`, `apiUri`, https only) without a pair or a token is an `InvalidArgumentException`, and a pair or a payment token (`token` option, sent as the `token` parameter instead of `userName`/`password`, never together with a login) from the options goes to the options' endpoint (production by default), never to the one `Settings::isTestMode()` picks; in `Settings`, `isTestMode()` picks both the endpoint and the pair. The log gets the method, a sanitised order number and bank code, never parameters or answers; https only, no redirects (the POST carries the password). A callback checksum covers exactly the bank's parameters (`isCallbackGenuine()`). `openCurl()` is the seam for `send()`'s branches, with the same "assert the override was used" rule. Covered by `php/tests/Payment/AlfaBankHelperTest.php`.

**`Payment\YooKassa` is the API v3 gateway; the old `Yandex\Kassa` (checkOrder/paymentAviso, MD5) is deprecated** and goes after 01.03.2027 (issue #49). A project picks the protocol at payment start by overriding `Payment::usesYooKassaApi()`; both share `System::yandex_kassa` and `Yandex\Vendor` (`$codes` – old `paymentType`, `$apiTypes` – `payment_method_data.type`; `isApiSupported()` says which a protocol has). **A notification body is trusted for one thing only – the payment id**: `yooKassaNotification()` decides by `GET /v3/payments/{id}`, then by the draft from `metadata`, its pay system and `test` (`acceptsTestPayments()`); an unknown id is a 200 (ignored), a failed API call a 503, so YooKassa retries for 24 hours. A notification from outside YooKassa's networks is logged and handed to `onYooKassaForeignIp()`, never refused – the API read is the protection, the IP list only a signal. `Idempotence-Key` is `draft-<id>`, and every click starts a new draft, so it only makes a retried `createPayment()` of the same draft return the same payment. **One YooKassa shop serves one site**: the only check of `metadata.draft_id` is the draft's pay system, so two sites on one shop would credit each other's payments to their own drafts. **`$codes` holds no `null`**: `VendorContainer::id(null)` searches it strictly, so a `null` code made every payment without a `paymentType` that vendor. `waiting_for_capture` (a hold) is neither paid nor failed – `onYooKassaHold()`. The 54-FZ receipt is opt-in (`Helper::SEND_RECEIPT`, `receiptFor()`): a project with its own cash desk must not send it. The core draft has no field for the payment id, so the return URL asks the project through `getYooKassaPaymentId()`, filled by `Helper::afterPaymentCreated()`. Covered by `php/tests/Payment/YooKassa*Test.php` and `php/tests/Controller/YooKassaCallbackTest.php`.

**A payer return address built by `Payment::gatewayCallbackUri()` is signed** (`Payment\ReturnSignature`, HMAC with the gateway's own secret over system, sub-action and draft id): the return redirects to the draft's target, so an unsigned draft id let anyone enumerate other buyers' pages. The controller checks it in `isSignedReturn()` (YooKassa `return`, CloudPayments `success`/`fail`) before loading the draft; a bad signature goes to `getUnsignedReturnHref()` with no side effects – the notification still credits the payment. A new caller of `gatewayCallbackUri()` must verify its return the same way. Re-issuing a gateway secret sends every return still in flight to that page. **Class constants stay untyped here** – `composer.json` allows PHP 8.1, typed constants are 8.3 syntax and a parse error there. Covered by `php/tests/Controller/YooKassaCallbackTest.php`, `CloudPaymentsReturnTest.php`.

### Cash desk contract v2 (`Controller\Cash`)

A fiscal cash desk (a Raspberry with a KKT) polls the site and prints its receipts. v2 is three `POST` actions with JSON bodies and `Authorization: Bearer <CASHDESK_TOKEN>` (`hash_equals`; an empty expected token refuses everything – fail closed): `pending_receipts` (`{"limit"}` → receipts, money in integer kopecks via `PaymentReceipt\Model::toKopecks()`), `receipt_fiscalized` (the document the KKT printed), `heartbeat` (status + a copy of the cash desk journal, answered with `journalAckSeq`). v1 (`get_new_receipts`, `set_receipt_uploaded`) stays for a rollback, fail closed as well: an empty `secret()` refuses everyone, `hash_equals`, a non-scalar `secret` refused. A receipt's shape comes from `Model::asArrayForCashDeskV2()` and its protected `cashDesk*()` methods (contact, items, payment object/method, type) – a project overrides those, never copies the array; the site-level `cashDeskPaymentsPlace()`, the token and the tables are on the controller. Not `get*` names: `diModel::__call` answers any unknown `get*` with a field, so an inaccessible protected getter would silently read `null`.

Invariants – the ones a printed receipt can't take back:

- **A receipt is served only while it has neither `date_uploaded` nor `fiscal_doc_id`, and only within `Cash::dates` – by v1 `get_new_receipts` too** (`noFiscalDocumentCondition()`, one condition for both): after a rollback the old app would otherwise print again what v2 fiscalized without a report. Real tables can hold years of unreported rows (thousands, in a live one) – without the window the cash desk would print them. v1 `set_receipt_uploaded` still writes unguarded (`save()`), which is why v1 and v2 must never poll at the same time.
- **`receipt_fiscalized` decides by the changed-row count of ONE guarded UPDATE** (`WHERE … fiscal_doc_id empty AND date_uploaded IS NULL`), never read-then-write. 0 rows → re-read: the same document is an idempotent 200, any other (or a receipt reported without one) is 409 `{"error":"conflict","documentNumber"}` plus `onDoubleFiscalization()`. **"The same document" is the same number AND, when the row stores one, the same fiscal drive** (`isSameFiscalDocument()`): numbering restarts on a new drive. A same-document repeat over a row with the document but no `date_uploaded` (OFD mail, by hand) sets `date_uploaded` by its own guarded UPDATE (`fiscal_doc_id = <that> AND date_uploaded IS NULL`), otherwise the receipt stays overdue forever; the same UPDATE fills only the EMPTY fiscal columns (a filled one may come from OFD mail) and the total is checked as on a first write. A total that differs from the payment is still written (it is a fact from the fiscal drive) and goes to `onFiscalTotalMismatch()`.
- **The contact phone is E.164 or nothing** (`normalizeCashDeskPhone()`): with an explicit `+`/`00` the digits are taken as written (8–15), and only a number without a prefix goes through `Helper\Phone::clean()`'s Russian rules (`8…`, ten digits on 9) – `clean()` would read `+81 3…` (11 digits on 8) or `+961 1…` (10 on 9) as Russian. Anything else is dropped – a receipt sent to a stranger's number is worse than the fallback contact.
- **Every request body is bounded**: 1 MB (413, by `Content-Length` and by the body itself), a JSON object (a list is 400), numbers within their columns (`documentNumber` uint32, `total`/`shiftNumber`/`receiptNumber` signed INT), patterns anchored with `\z` (`$` passes a trailing newline). `pending_receipts` takes `exclude` (≤ 500 ids the cash desk holds in quarantine), so they don't fill its batch.
- **`Authorization` under Apache + mod_php needs a rewrite rule or `CGIPassAuth On`**, or every request is 401; `cashDeskAuthorizationHeader()` falls back to `getallheaders()`.
- **`amount` is a FLOAT column**: `toKopecks()` rounds, but a single-precision value loses a kopeck from about 131 000 ₽ – fine for these prices, not for a large one.
- **The KKT's FPD goes to `fiscal_mark_kkt`**; `fiscal_mark` is written too only when `useFiscalMarkFromCashDesk()` says so (a project may fill it from OFD mail).
- **A receipt that breaks the contract is skipped, not served** (`cashDeskReceiptProblem()`: sums of items and payments = total, total > 0, name ≤ 128 chars …) and handed to `onBrokenReceipt()` on every poll (the default reports a receipt once an hour, by a marker file); the queue is read on by keyset (`date_payed`, `id`) past a run of them, at most `PENDING_SCAN_MAX` rows a poll: up to that many broken receipts in a row don't stall the good ones behind; more is the project's bug, and `onBrokenReceipt()` reports it.
- **Journal rows are unique by (`journal_id`, `seq`)**: a heartbeat must carry a UUID root `journalId` (400 without one, nothing stored), and every entry the same one – a new SD card starts a new journal at seq 1 next to the old rows. **The status is stored whatever the journal holds** (≤ `STATUS_MAX_BYTES`, 413): a bad entry is skipped, acked when it has a seq (of another journal), reported hourly – one bad entry must not read as «cash desk offline». A repeat is ignored and acked, a repeat with OTHER contents within the same journal goes to `onJournalConflict($journalId, …)`. The ack is the highest seq of THIS request, i.e. of this journal (`null` when it had none) – never the table maximum.
- **Every hook defaults to file log + `E_USER_WARNING`**; override them to reach monitoring. A failed read throws rather than answering "nothing pending".

Watchdog queries for a project's cron: `Cash::lastHeartbeat()` / `lastHeartbeatAgeSeconds()` and `Cash::overdueReceiptIds($minutes)`. Schema: `migrations/payments/20261031150000`, `migrations/cashdesk/20261031150100` (by idx), dumps in `sql/` and `sql/postgres/` (`payment_receipts` got its first Postgres dump). Covered by `php/tests/Controller/CashDeskV2Test.php` (throwaway tables built from the dumps; live Postgres or MySQL with `DI_CORE_TEST_DB`) and `php/tests/Database/CashDeskMigrationTest.php` (live only).

### Database

Supports MySQL (primary), PostgreSQL, SQLite, MongoDB. Schema files in `sql/` with engine-specific variants in `sql/postgres/`, `sql/sqlite/`. Connection managed by `diCore\Database\Connection`.

**`sql/postgres/` follows the PostgreSQL wiki "Don't Do This"**: keys are `bigint GENERATED ALWAYS AS IDENTITY` (not `serial`). `ALWAYS`, not `BY DEFAULT`: the core never inserts an explicit id (`setIdAutoIncremented(false)` is not called anywhere in it), and a `pg_dump` restore works with `ALWAYS` (its `COPY` may write identity columns, its `setval` moves the counter). Under `BY DEFAULT` an explicit-id `INSERT` (a project model with `setIdAutoIncremented(false)`, a hand-written import) passes but leaves the counter behind, and the next ordinary insert fails with a duplicate key – later and elsewhere; under `ALWAYS` it is refused at once (`OVERRIDING SYSTEM VALUE` is the explicit way, followed by `setval`). The same was true of `serial`, so this is not a regression of `BY DEFAULT`, just no reason to choose it, strings are `text` (not `varchar(n)`/`char(n)` – a length in the type is an arbitrary limit that fails an insert in production; a real limit is a `CHECK`, e.g. `^[0-9a-f]{64}$` on sha256 hashes), time is `timestamptz`. These dumps are for new tables only – an existing project converts its own schema if it wants to. **`timestamptz` is safe only because `Postgresql::__connect()` sets the session zone to PHP's** (`setSessionTimeZone()`): PHP writes time as a string without an offset, and under the server's zone it would read back shifted by the difference. A zone Postgres refuses fails the connection rather than writing wrong times. Covered by `php/tests/Database/PostgresqlSessionTimeZoneTest.php` (live, `DI_CORE_TEST_DB=postgresql://…`). No length `CHECK`s replaced the dropped `(n)` on purpose: a value the code generates has its length in the code (`UserSession\Model::token_length`, overridable), and outside input (`user_agent`, feedback fields, `ip` with a zone id) is validated where it is accepted – a DB limit only turned an over-long value into a failed insert (`user_agent varchar(255)` failed session creation for long User-Agent headers). **The admin page generator can't read `text` the MySQL way on Postgres**: there `AdminPagesManager::tuneType()` makes it a one-line `string`, WYSIWYG only by name (`$wysiwygFieldNames`), and maps the full Postgres time type names (`timestamp with time zone`, …) by type, not only by `$dateTimeFieldNames` (`php/tests/Tool/Code/AdminPagesManagerFieldTypeTest.php`).

**Mongo connection options.** Timeouts keep the driver's own defaults — the library must not retune them for every consumer, since the safe value depends on topology (a replica set needs server selection to ride out a primary election). Set the three timeouts per connection in the settings array (other URI options are ignored); `Connection::open()`/`openByDsn()` also take them as a trailing `$extraOptions` argument, because a DSN's query string is not parsed. See [`doc/mongo-timeouts.md`](doc/mongo-timeouts.md).

**Admin edit-log degradation.** `Admin\BasePage::renderEditLog()` guards only its store read (against `\Exception`, so code bugs still surface) and fills the tab with a "temporarily unavailable" notice — the tab is registered unconditionally, so an empty one would read as "never edited". Failures go through the overridable `onEditLogUnavailable()` hook, which by default only writes to the file log. **Override it to report to your monitoring:** the same guard also turns a real breakage (e.g. a table missing after a bad migration) from a loud 500 into a quiet notice. An override of `createEditLogCollection()` must not make the render load chunks lazily (that happens inside the template, outside the guard); `setPageSize()` is not that and is the answer for a log nothing else bounds – `count()` clamps itself to the page size, so the single `loadChunk()` already sets `loaded`.

**Charset: the shipped `sql/*.sql` dumps are `utf8mb4`, `Config::dbEncoding` still is not.** The default connection charset stays mb3 on purpose — raising it would put an mb4 connection over the mb3 schema of every existing consumer on a `composer update`. New projects set `utf8mb4`/`utf8mb4_general_ci` in their own `Data\Config`; existing ones convert the schema and flip the config in ONE deploy (order depends on whose migration runs — see README). **Never spell `dbEncoding` as `utf8mb3`:** mysqlnd rejects that name, and `initCharset()` treats a refused charset as a broken connection (throws `\diDatabaseException`, same as an unreachable host). **Never name a charset without its collation** in generated DDL — use `Config::getDbCharsetClause()` / `getDbColumnCharsetClause()` (they omit `COLLATE` rather than emitting a blank one, and log the misconfiguration), never a literal `utf8`. **Anything reading a column DEFAULT for DDL must use `SHOW CREATE TABLE`** — `information_schema.COLUMN_DEFAULT` and `SHOW COLUMNS` render a 4-byte character as `?`. `diCore\Database\Tool\CharsetConverter` is the conversion engine (per-column `MODIFY`, MyISAM→InnoDB, `ROW_FORMAT=DYNAMIC`, database default, stored programs, DEFINER/sql_mode/key-cap pre-flights) and `migrations/charset/20260728100000` converts this package's own tables — run it **by idx**, the list-based helpers only scan the consuming project's folder. Tables built in code (`di_migrations_log`, `configuration`, `di_actions_log`, `search_index_*`) have no dump and are not in its list. Full upgrade notes, invariants and the consumer-migration recipe: [`README.md`](README.md) and [`CHANGELOG.md`](CHANGELOG.md).

**Engine-specific raw SQL needs a branch, or must be portable.** The log tables built in code (`di_migrations_log`, `di_actions_log`) pick their DDL by engine (`diActionsLog::getCreateTableSql($engine)`), and a hand-written query quotes names through `$db->escapeTable()`/`escapeField()` and pages with `LIMIT n OFFSET m` (`LIMIT a,b` is MySQL-only). User filters in the admin go through `diAdminFilters::getUserWhere()` (`INSTR` on MySQL, `STRPOS` elsewhere); it takes the numeric id from the raw value, not from the quoted one (that was always 0), and only quotes the value: `buildQuery()` has escaped it already (a second escape breaks `O'Brien`), and **it escapes with the filters' own connection (`self::getDb()->escape_string()`), never `StringHelper::in()`** – that one uses `global $db` or `addslashes`, and `\'` closes the literal on PostgreSQL (`standard_conforming_strings`), i.e. an injection; escape with the connection that runs the query. The user is found by id only for an all-digit value (`12abc` is not user 12), and by email case-insensitively on every engine. `diActionsLog` checks its table once per process and connection (`CREATE INDEX` takes a ShareLock), with the DDL of that connection's engine. Covered by `php/tests/Database/ActionsLogEnginesTest.php` and `php/tests/Admin/UserWhereFilterTest.php`.

**Database dumps on PostgreSQL use `pg_dump`/`psql`, never the PHP dumper.** `Controller\Db::createAction()` on Postgres runs `Postgresql::getDumpArgv()` through `ProcessHelper::run()` (argv array, no shell, timeout from `getPostgresCliTimeout()` – override it in a project's `Controller\Db` subclass); the PHP dumper below it reads MySQL `SHOW ...`. Only tables that exist are dumped, each passed as `--table="name"` (pg_dump reads a bare name as a pattern: lower-cased, `* ? .` are wildcards). The dump goes through **stdout into a host file and psql reads the host file through stdin** (`ProcessHelper::run(..., ['stdout' => $file])`), never `--file=`: with `docker exec` a path would point inside the container. The password goes only in `PGPASSWORD` (argv is visible in `ps` and logs), `PGTZ` carries PHP's time zone (as `setSessionTimeZone()`; a time without an offset would otherwise be read in the server's zone by `psql` and in PHP's by the parser). Dumps use `--inserts` (with `--data-only` no `--clean`) and get `CHMOD_FILE`; a zero exit without a non-empty file is an error. **Restore on Postgres is the line parser by default – core migrations rely on it (`Migration::executeSqlFile()` sets no `system`) and hosts may have no `psql`; `psql --single-transaction -v ON_ERROR_STOP=1` (`restorePostgres()`) runs only with `system=1`**, like `mysql` on MySQL. A failed `psql` is an error, never a retry through the parser (a late failure would duplicate rows); a missing `psql` falls back to the parser with a log line. The parser is not a SQL parser: it does not understand `$$` bodies of functions/triggers; it never alters data inside a quoted string (no trim there, full lines of any length, the line's own ending kept – a `fgets` chunk plus a glued `\n` once added a byte to a 70 KB value); on Postgres it treats `\'` as two characters (`standard_conforming_strings`); a non-empty unterminated tail is an error (`ok=false`) on every engine; the web time limit breaks only at a statement boundary (a resume starts with an empty `$query`). After a Postgres parser run the session is reset (`Postgresql::resetSession()`: `RESET ALL` + the PHP time zone), because the pg_dump header leaves `search_path=''`. The page sends `system` from its `#system` checkbox on restore ONLY for PostgreSQL (`data-restore-with-system`): on MySQL the checkbox belongs to the dump, and sending it would run `mysql` with the password in argv and refuse a `.gz`; `ProcessHelper` returns `128 + signal` for a killed process, so only `EXIT_NOT_STARTED` means "no psql". A `.gz` for `psql` is inflated in chunks to a temp file and must reach the end of the stream. Custom commands: `Postgresql::setDumpCommand()` / `setRestoreCommand()`, or `setLocalDockerDumpCommand()` / `setLocalDockerRestoreCommand()` (`docker exec -i -e PGPASSWORD -e PGTZ postgres ...`; `-i`, `-t` corrupts piped output) – each also stops passing `--host`/`--port` on ITS OWN side only (PHP's `localhost:15432` is wrong inside the container, while a host `psql` next to a dockerised `pg_dump` must still reach the right server); setting a plain command again restores them. Covered by `php/tests/Database/PostgresCliDumpTest.php` and `PostgresRestoreActionTest.php` (live part: `DI_CORE_TEST_DB=postgresql://…` plus `pg_dump`/`psql`, `DI_CORE_PG_BIN` for their directory).

**Removed: `dbUpdater`** (`php/lib/dbUpdater.php`). It was deprecated but global and autoloaded, so a consumer could still be calling it — use migrations.

### Migrations

Files in `_cfg/migrations/` (in consuming project), format `{idx}_{name}.php`. Extend `diCore\Database\Tool\Migration`. Must implement `up()` and `down()`. Tracked in `di_migrations_log` table. Managed via `MigrationsManager`.

**Scaffold the migration file with the generator, then fill in `up()`/`down()`** — don't hand-write the file. Two ways:

- Admin UI: **Admin → Migrations** (`/_admin/migrations/`) has a create form; `idx` defaults to the current `YmdHis`.
- CLI (`MigrationsManager::createMigration($idx, $name, $folder = '')`):
  ```bash
  php -r "
  require 'vendor/dimaninc/di_core/php/cliHelper.php';
  (new \diCore\Database\Tool\MigrationsManager())->createMigration(date('YmdHis'), 'Added product table');
  echo 'Done';
  "
  ```

The generator writes the file with the correct class name (`diMigration_{idx}`), matching `$idx`/`$name`, a transliterated/slugified filename, and empty `up()`/`down()` stubs. The optional third arg is a subfolder (e.g. `'payments'` → `_cfg/migrations/payments/`). After scaffolding, fill `up()` (e.g. `$this->executeSqlFile([...], \diCore\Controller\Db::getDumpsFolder() . 'tables/')` for a new table, or `$this->getDb()->q("ALTER TABLE ...")` for alterations).

**Localization migrations add tokens with `LocalizationMigration::insertValues($values, $strict = true)`** — `'token' => ['ru' => …, 'en' => …]`, **keyed by language, never positional**. A positional list forced the caller to agree with a column order defined in another repository, and the day a project inserted a language in the middle, every later migration wrote Spanish into the Italian column — silently, and nothing about the data looked wrong until a visitor read it. A language key cannot drift, which is also why the ORDER of the value columns now carries no meaning, only their set. Each token becomes one `INSERT IGNORE` (key and values escaped through the DB API), so a translation an editor already changed survives a re-run.

`$strict` is completeness: every language the model has a column for must be present, an unknown one is an error. Pass `false` for a deliberate subset — the remaining columns are written as `''` (not left to the column default, so a re-run cannot depend on the schema) and the shortfall is logged, never silent; an unknown language is then skipped and logged too, which is what lets a six-language migration install on a two-language database. An empty translation list is an error in **both** modes. The whole batch is validated before the first row is written, so a bad token cannot leave the migration half-applied.

**The table and the language set both come from the project's localization model** (`getLocalizationModel()` → `Model::create()`, resolved project-namespace-first). `Entity\Localization\Model::getValueFields()` derives them from `$fieldTypes` — matching `value` and `xx_value` with a two-letter code, so an unrelated `default_value` column is not written to by every migration — which means adding a language to a project is one line in its model, and cannot be done half-way. This package's own `sql/localization.sql` has only `value` and `en_value`.

`insertValues()` does **not** fill `$names`, and it can't: `down()` runs in its own process on an instance whose `up()` never ran, so list the tokens there by hand or the rollback is a silent no-op (`diDB::in([])` compares against `''`). Covered by `php/tests/Database/LocalizationMigrationInsertValuesTest.php` and `php/tests/Entity/LocalizationValueFieldsTest.php`.

**The last-log cache must never answer from an empty cache.** `MigrationsManager::cacheLastLogsForIdx()` (the migrations list page) preloads the last log row per idx in one query; with the cache on, `getLastLogByIdx()` answers an idx it does not hold as "not executed" without asking the DB. The query used MySQL backticks, so on PostgreSQL it failed, the cache was already switched on and EVERY migration read as not applied while the log held them as `direction = 1` – failure turned into a plausible answer. Now the table is quoted by the engine (`$db->escapeTable()`), and the cache is switched on only after the query succeeded; a failed one leaves it off (reads go one by one) and is reported by `reportCacheFailure()` (file log + `E_USER_WARNING`), not swallowed. Covered by `php/tests/Database/MigrationsLastLogCacheTest.php` (live part: `DI_CORE_TEST_DB=postgresql://…`).

### Task queue (`diCore\Queue`, PostgreSQL)

A job table with `FOR UPDATE SKIP LOCKED` reserving, LISTEN/NOTIFY wake-up, a long-lived `Worker` and `Scheduler` under systemd, the core's `mail_queue` sent from a worker (`MailPump`, pseudo-queue `Worker::MAIL`). **A project configures it by subclassing `Setup` as `<Namespace>\Queue\Setup`** (found by `basicCreate()`): queues, rules, worker groups, handlers, schedule, `report()` for monitoring, and the constants naming server-side objects (table, channel, order-lock class, lock names) – a project already running a queue keeps its own values, or old and new processes disagree during a restart. Its scripts are thin wrappers over `Cli::worker()` / `Cli::scheduler()`; business code pushes through `QueueFactory::create()` (the `Queue` interface), which picks up a `<Namespace>\Queue\PgQueue` subclass for a project with a source of its own. An entry point without the CMS (no diLib) uses `QueueFactory::forPdo($pdo, new <Namespace>\Queue\Setup())`: nothing is looked up there, so the Setup is passed and a PgQueue subclass is not picked.

DDL: `sql/postgres/job.sql` (no queue list – the project adds `CHECK (queue IN (...))` matching `Setup::queues()`) and `sql/postgres/job_notify.sql` (`di_queue_notify(channel[, payload])`; it has a `$$` body, so it is run whole, never through `executeSqlFile()`). There is no core migration: the project's migration loads both and creates its trigger.

Invariants, each covered by `php/tests/Queue/` (live: `DI_CORE_TEST_DB=postgresql://…`, own table `di_test_job` and channel): a claim is one guarded `UPDATE`, an outcome is written only `WHERE status = 'running' AND attempts = ?` (an abandoned run never overwrites its re-issue); a push with an order key locks the key until commit (order = commit order); `endTask()` rolls back what a handler left open **through the core first**, down to nesting level 0 – a raw `ROLLBACK` leaves `diDB`'s counter behind and every later "transaction" of the process autocommits; the scheduler does the same after every task (`OpenTransaction::rollBack()`), before probing the connection – inside an aborted transaction the probe fails too; the run timeout is SIGALRM plus `statement_timeout`/`lock_timeout` at 4/5 of it, and the lock is twice the timeout; rule shapes are checked when `Policy` is built (timeout 0 would zero the lock, empty delays a `TypeError` after the run). `report()` gets a task's final failure, an exhausted interrupted run, a transaction left open (by a handler or a scheduler task), a failed scheduler task and a fatal process error – not a retry, not `PermanentFailure`; it runs after the outcome is written and a failure of it is only a journal line. A mail pass is not interrupted mid-letter: one send may take the whole SMTP timeout, so a project keeps it short. One order key – one queue: a worker does not see a holder in another queue and sleeps until its idle poll.

### Push (`diCore\Push`)

Senders only, no tables, no queue, no recipient choice: who owns a device (a session, a user, a visitor), where it is stored and when to send stay in the project. `Fcm` (FCM HTTP v1, service-account key; the OAuth token is cached per instance, so a worker keeps one), `RuStore` (vkpns, service token; `Message::$link` becomes the click deep link), `WebPush` (VAPID through `minishlink/web-push`). The library is only in `suggest`: a project installs `^11` (the constructor changed in v11; needs PHP 8.2+) with `symfony/http-client` and `nyholm/psr7`. Settings come through constructors, never env: projects name their keys differently. `send()` answers `Delivery::Delivered` or `Delivery::Gone` (the project deletes the device) and throws `TransportError` for anything worth a retry; its text never carries the token or the provider's body, since it lands in job errors and Sentry. Gone rules: FCM `UNREGISTERED`, or `INVALID_ARGUMENT` from `FcmError` whose message names the registration token and without a `BadRequest` detail (an oversized or malformed message answers the same `INVALID_ARGUMENT`; `Message` also refuses more than 4096 bytes); RuStore `NOT_FOUND`/`UNREGISTERED` in the body or 400 naming the registration token – never a bare 404 (a proxy or a changed path would drop every token at once); Web Push 404/410 or keys that fail `WebPushSubscription::hasValidKeys()` after base64 normalization (a host off the list is a `TransportError` at send time, so a gap in the list can't silently delete subscriptions; registration refuses it) – any library exception is a `TransportError` (the same exceptions come from a broken VAPID key, which would otherwise drop every subscription). `WebPush` checks the VAPID pair (the public key derived from the private one) and the subject in the constructor. Library notices (no GMP/BCMath) go to an optional PSR-3 logger, `NullLogger` by default: through `trigger_error` a strict project error handler would turn them into a constructor failure. `WebPushSubscription::normalizeKey()` turns plain base64 into base64url; `isValid()` and `send()` both apply it. After a VAPID key change old subscriptions get 403 and stay `TransportError`; the project deletes them itself. Wrong input (non-scalar data, negative ttl, broken UTF-8) is `\InvalidArgumentException` from `Message`; a payload the service refuses stays a `TransportError`. **A web push endpoint is chosen by the browser and POSTed to by the server**, so `WebPushSubscription::isValid()` (https, port 443, a known push-service host, key formats) guards both registration and sending, and the default HTTP client follows no redirects – a forged endpoint would otherwise make the server call internal addresses. Keys: `php vendor/dimaninc/di_core/scripts/generate-vapid-keys.php`. Covered by `php/tests/Push/` (web push tests skip without the suggested packages).

## Conventions

- **ALWAYS scaffold entities and admin pages with the generators, then edit the result.** Never hand-write a `Model.php` / `Collection.php` / `Admin/Page/*.php` from scratch. The mandated flow for any new entity is: create the SQL schema + migration → run the migration so the table exists → run `ModelsManager` to generate Model + Collection → run `AdminPagesManager` to generate the admin page → only then manually adjust the generated files (extra fields, columns, custom logic). The generators introspect the live table, so the table must exist first. See "Adding a New Entity to a Project" below for the exact commands.
- **Use `Model::createById($id)` and `Model::createBySlug($slug)` instead of `Model::create($id)`**. The generic `create()` is ambiguous; always prefer the explicit factory methods.
- DB columns are `snake_case`; magic accessors are `CamelCase` (e.g., `order_num` → `getOrderNum()`)
- In old code image fields come in groups: `{name}`, `{name}_w`, `{name}_h`, `{name}_t` (filename, width, height, type), lately this changed to only `{name}` storing.
- Entity `const type` must match `diTypes` integer constant
- Model `$publicFields` controls which fields appear in API/public output
- Model `$fieldTypes` maps columns to `FieldType` enum (json, date, etc.)
- Model `$picStoreSettings` configures image upload/resize behavior
- Collections are lazy-loaded — query executes on first iteration/count
- Admin pages are registered as modules in the admin menu system
- Build strings by interpolation, not concatenation: `"$systemId-$vendorId"`, `"$title: $value"`, not `$systemId . '-' . $vendorId`
- Nothing guessable (tokens, keys, file names) comes from `rand()`/`mt_rand()` — use `get_unique_id()` or `StringHelper::random()`; never seed the global generator except through `diCollection::seedRandomizer()`

### Date/Time Formatting

Use `\diDateTime::sqlFormat()` instead of `date('Y-m-d H:i:s')` for SQL datetime strings:

```php
\diDateTime::sqlFormat();              // current datetime → 'Y-m-d H:i:s'
\diDateTime::sqlFormat('-1 hour');     // relative (strtotime-compatible)
\diDateTime::sqlFormat('+10 minutes');
```

Also available: `\diDateTime::sqlDateFormat()` for date-only (`Y-m-d`).

### Model/Collection Destroy Methods

- `$model->destroy()` — **in-memory only**, clears model data, does NOT delete the DB record
- `$model->hardDestroy()` — deletes DB record + related files and data
- `$collection->softDestroy()` — **batch** deletes all DB records by IDs (single `DELETE ... WHERE id IN (...)` query), no related file cleanup
- `$collection->hardDestroy()` — iterates models to kill related files, then batch deletes DB records

**Rule:** Use `softDestroy()` on collections when entities have no related files — it's a single query instead of N individual deletes. Use `hardDestroy()` only when models have images or related data that need cleanup.

### Database & Collection gotchas

These bite when using `diDB` / `diCollection` directly (e.g., in tests or one-off scripts) outside of the entity layer.

**`diCollection` pagination is 1-indexed.** `setPageNumber(0)` returns zero rows even though `count()` reports the correct total — there is no page 0. Either omit `setPageNumber()` (default is page 1) or pass `setPageNumber(1)`. Symptom: `count() === N` but the iterator yields nothing.

**`diDB` query API.** Methods on `\diDB` / `\diMYSQLi` you actually have:

| Need | Use |
|---|---|
| Run any SQL | `$db->q($sql)` — returns the mysqli_result for SELECTs, bool for writes |
| Fetch one row from a result set | `$db->fetch($rs)` (object) or `$db->fetch_array($rs)` (array) |
| Read one record by WHERE | `$db->r($table, 'WHERE id=1', 'id, email')` — returns **stdClass**, accessed via `->field` |
| Read all records by WHERE | `$db->ar($table, 'WHERE …', 'id, email')` — array of stdClass |
| Count rows in a result set object | `$db->count($rs)` (operates on `$rs`, NOT a query) |
| Count rows by WHERE clause | `(int) $db->r($table, 'WHERE …', 'COUNT(*) AS n')->n` — or use `Collection::create()->filterBy…()->count()` |
| Insert / update / delete | `$db->insert($t, $vals)`, `$db->update($t, $vals, 'WHERE…')`, `$db->delete($t, 'WHERE…')`, `$db->insert_or_update(…)`, `$db->insertIgnore(…)` |
| Last inserted id | `$db->getLastInsertId()` |
| Escape values | `$db->escape_string($s)`, `$db->quoteValue($s)`, `$db->quoteField($f)` |

There is **no** `getCount()`, `getRecordsCount()`, or `getRecordsCountByQuery()`. If you find yourself reaching for those, either run `SELECT COUNT(*)` via `q()`/`r()`, or use the Collection layer — that's what it's for.

**A JSON field's structure is escaped once, by the DB layer.** `diModel::prepareValuesForDb()` passes an array value through untouched; `diDB::getJsonForStructure()` (and each driver's override) escapes every nested string. Escaping in both stored one extra layer per save, so a quote's backslashes doubled on every save of the row until the query exhausted memory. It also stored int, float and `true` leaves as strings (`false` and `null` passed through); since the fix they keep their JSON type, so rows saved earlier hold `"13"` where new ones hold `13` – a consumer reading such a leaf compares loosely or normalises. **In SQL too:** MySQL orders a JSON string above every number, so `JSON_EXTRACT(col, '$.n') < 5` is false on an old `"3"`; compare through `->>`, `JSON_UNQUOTE` or `CAST(… AS UNSIGNED)`. INF/NAN have no JSON form and are stored as the strings `"INF"`/`"NAN"`; any other unencodable value (invalid UTF-8) throws `\InvalidArgumentException` from `diDB::encodeJsonStructure()` rather than being written as `''`. Covered by `php/tests/Database/JsonFieldEscapingTest.php` and, without a server, `PostgresqlJsonStructureTest.php`.

**`Traits\Model\JsonProperties` hardcodes the column name `properties`.** Reading the trait source: `setProp()`/`prop()` always reference `'properties'`. If your entity uses a different JSON column (e.g. `payload`, `settings`, `data`), do NOT `use JsonProperties`. Either:
- Call `\diModel`'s underlying helpers directly: `$model->getJsonData($field, $path)`, `$model->updateJsonData($field, $path, $value)`, `$model->hasJsonData($field, $path)`, `$model->killJsonData($field, $path)`. These take the column name as the first arg.
- Or write thin wrappers on the entity's `Model` class (e.g. `getProp(string $path)` that delegates to `getJsonData('payload', $path)`).

**`Model::create()` factory shape.** `Model::create()` with no args creates an empty unsaved model — fine for inserts. For lookups, prefer the explicit factories:
- `Model::createById($id)`
- `Model::createBySlug($slug)`
- `Collection::create()->filterBy…()->getFirstItem()` returns an empty model when nothing matches; check `$m->exists()` before using it.

**Filter magic methods.** `filterByEmail($value)`, `orderByCreatedAt('asc')`, `selectId()` etc. are all generated by `\diCollection::__call()` based on field names — they're listed in the Collection's `@method` PHPDoc but not declared as real methods. Operator support: `filterByX($value, $operator)` where `$operator` is `'='`, `'!='`, `'>'`, `'<='`, `'>='`, `'<'`, etc.

**Upsert id-recovery on `Model::save()`.** When `allowInsertOrUpdate()` hits the UPDATE path, the model's id is auto-populated – on MySQL via the `LAST_INSERT_ID(<idField>)` trick, on PostgreSQL via `RETURNING <idField>` (`Postgresql::executeInsertOrUpdate()`): `ON CONFLICT` spends `nextval()` before the conflict check, so there `LASTVAL()` is a burned value, never the touched row's id; without an auto-increment field the upsert runs through `rq()` and reports `0` – no `LASTVAL`, `getLastInsertId()` untouched. **On PostgreSQL a model upsert conflicts on `id` only** (`saveToDb()` passes no key field, `setUpsertFields()` is used on Mongo only): an auto-increment model doesn't send its id, so its UPDATE path is unreachable and a conflict on another unique key fails with a unique violation – unlike MySQL's `ON DUPLICATE KEY` on any unique key. `saveToDb()` sets the id from `insertIgnore()` only for an auto-increment key (a table without a sequence reports a stale `LASTVAL`). Both wired through `diDB::insert_or_update($..., $autoIncrementField)` from `saveToDb()`. When `allowSkipConflictOnInsert([...lookupFields])` is called with the unique-key columns and the row already exists, `insertIgnore()` reports no id (nothing written – `0`, on every engine) and `saveToDb()` runs a follow-up `SELECT` on those columns to populate the id. Without lookup fields, the model is left without an id on conflict (the INSERT IGNORE silently skips). Covered by `php/tests/Database/SaveToDbTest.php`, `PostgresqlUpsertIdTest.php` and `PostgresqlSaveToDbTest.php`.

**On PostgreSQL `LASTVAL()` inside a transaction runs only under a savepoint, and after `q()` only for a statement without a result set.** `lastInsertId()` is `LASTVAL()` there; it fails in a session with no `nextval()` yet (a fresh connection, a table without a sequence), and inside a transaction that failure aborts it (25P02) – every later query silently returns nothing, and the COMMIT of the aborted transaction is a silent ROLLBACK (an insert through `save()` was lost). `Postgresql::__insert_id()` wraps it in `SAVEPOINT`/`ROLLBACK TO`; `Postgresql::rememberInsertId()` (called by `Pdo::__q()`) skips statements that return rows (`columnCount() > 0`: `SELECT`, `WITH … SELECT`, `… RETURNING`), so reads pay nothing. The price, inside a transaction: every insert that asks for its id (`insert()`, a written `insertIgnore()` – every insert through `save()`; not a skipped `insertIgnore()` nor an upsert, which uses `RETURNING` or no id) and every statement without a result set run through `q()` (`UPDATE`, `DELETE`, DDL, `SET` – e.g. `Migration::executeSqlFile()`) costs 2 extra round trips (plus an ERROR line in the server log when the session has no `nextval()` yet); use `rq()` for writes that need no id. By design, a statement that returns rows never updates `getLastInsertId()`: after `… RETURNING` (take the id from its result), `SELECT nextval()` or `SELECT f()` that inserts it returns the **previous** id, not `null`. Don't ask `__insert_id()` after every query again, and don't decide by query text whether something inserted (leading comments, `WITH`). Covered by `php/tests/Database/PostgresqlTransactionReadsTest.php` (a counting subclass checks that reads don't ask).

**Named locks: `diDB::acquireNamedLock($name, $timeoutSeconds): bool` / `releaseNamedLock($name)`** – session-level, MySQL `GET_LOCK` and PostgreSQL `pg_try_advisory_lock` (polled; `pg_advisory_lock` would wait forever), keyed by a hash of database + name; other engines throw. Release in `finally`. Not `lockTable()`: that locks whole tables for the rest of the statement batch.

**`exists()` ignores the id.** It checks the data fields only, so a model loaded with `select(['id'])` reads as missing; test `getId()` there.

**PDO drivers keep the `exec()` count.** `rq()`, `execWrite()` and `update()` go through `PDO::exec()`, whose affected count used to be dropped – affected rows then came from `rowCount()` of the previous query, and a guarded `UPDATE … WHERE id=? AND status=?` passed or failed by what a SELECT before it returned. Covered by `php/tests/Database/PdoAffectedRowsTest.php`.

### Password attempt limit (`Tool\Auth` hooks)

`authUsingPost()` runs from the constructor, so any POST carrying the login and password fields checks a password – a limit in `Controller\Auth::loginAction()` would miss most of them. Three protected hooks around the check, empty by default: `isPasswordAttemptAllowed($login)` (`false` ends the attempt exactly like a wrong password, so the limit is no account oracle), `onPasswordAttemptFailed($login)` (a refused attempt does not get here: a sliding window counting refusals counts them in the first hook), `onPasswordAttemptSucceeded($login)` (to reset a counter; `updateAuthorizedUserData()` also runs for session and cookie sign-ins). **The hooks run inside the `Auth` constructor: use `$this`, never `Auth::i()`** – the instance is registered only after the constructor, so `i()` builds another one, which signs in again and recurses until the stack overflows (no `catch` stops that). Storage and thresholds are the project's. `$login` is passed as typed – normalising it is the project's job, or `User@x` and `user@x` get separate budgets; a non-scalar login or password is malformed input, refused before the hooks and spending nothing. **The admin panel is not covered by the project's `Auth`:** `diAdminUser` extends `diAuth` → `Tool\Auth`, so a project overrides the hooks in its `diAdminUser` subclass as well (`diAdminUser::create()` finds it through `diLib::getChildClass()` as `<Namespace>\admin_user`, or a global `diCustomAdminUser`), or `admin_login`/`admin_password` stay unlimited. Not covered at all: the old-password check in `User\Model::cabinetSubmitPassword()`. Covered by `php/tests/Tool/PasswordAttemptHooksTest.php`.

### Password hashing

Per model, not per site: `const use_insecure_password_hash` (default `true` – md5, unchanged for existing projects); a project switches an entity to bcrypt by overriding it in its subclass (`Entity\Admin\Model`, `Entity\User\Model`). Not a `Config` flag: admins and users may move at different times, and two switches for one thing would leave open which wins.

- **Switching is safe for existing rows.** Under bcrypt a stored md5 (32 hex) still verifies (`legacy_md5_password_hash_allowed`, default `true`; turn it off on an entity that never had md5), and `Tool\Auth` calls `upgradePasswordHash()` after a successful POST sign-in: it rewrites the hash once `passwordNeedsRehash()` says so – md5, or bcrypt of another `password_hash_cost` (`null` = PHP's default, which differs between 8.3 and 8.4, so a PHP upgrade rehashes everyone; pin it). A project that salted its md5 by overriding `hashPasswordFromRawToDb()` must move the salt into `legacyPasswordHash()` before switching – one override can't return bcrypt for new passwords and salted md5 for old ones, and the plain md5 default locks every existing row out.
- **A project's own hasher** (an override of `hashPasswordFromRawToDb()` with another cost or argon2) never satisfies `passwordNeedsRehash()`; `upgradePasswordHash()` then compares `password_get_info()` of the old and the fresh hash and writes nothing when they match – otherwise the hash, and every "remember me" cookie derived from it, would change at each sign-in. That costs one extra hash per sign-in: override `passwordNeedsRehash()` together with the hasher. The upgrade never costs the sign-in: any `\Throwable` is logged, the old hash is kept, the previous validation mode is restored.
- **MySQL: the column must hold 60 characters.** `admins.password` was `varchar(32)` before 08.2023 – widen it before switching. Outside strict mode MySQL cuts the value silently and the admin is locked out for good. On MySQL `upgradePasswordHash()` checks the column width in `information_schema` BEFORE writing and leaves the old hash if it doesn't fit (logged at every sign-in until the column is widened); not write-read-restore: the cut value would be visible to a parallel sign-in and stuck if the process died between the writes, and old tables may be MyISAM, without transactions. The admin form's password field has no such guard. Hashes are compared in PHP, so the collation doesn't matter.
- **Cookie secret ("remember me")** comes from the user model's own class (`Tool\Auth::storeCookies()` used to call `\diBaseUserModel::hash()`, always md5, while the check went through the subclass – a bcrypt model never signed in by cookie). For bcrypt it is `hash_hmac('sha256', <stored hash>, AUTH_COOKIE_SECRET)`: the bcrypt hash itself must never reach a cookie (brute-forced offline), and the key keeps a leaked dump from forging cookies. **Without the env key it fails closed**: no secret cookie is issued or accepted for a bcrypt model (an unkeyed HMAC is computable from a dump), logged on every request that checks or issues such a cookie (a stale cookie keeps logging until it expires – failed cookie checks don't clear it). md5 models keep `md5(<stored hash>)`, so issued cookies stay valid. **Switching a model from md5 to bcrypt signs out every remembered user** – their cookie is `md5(<md5 hash>)`, the check expects the HMAC; set `AUTH_COOKIE_SECRET` before switching, or "remember me" stays off. Accepting the old `md5(<stored hash>)` for legacy rows is deliberately not done: it is forgeable from a dump. Every comparison is `hash_equals`; a non-scalar password (`auth_secret[]=x`) is refused before any cast.

Covered by `php/tests/Entity/PasswordHashTest.php` (no DB writes: `save()` and the width check are stubbed; a model still needs the `default` connection to be constructed) and `php/tests/Tool/AuthStoreCookiesTest.php`.

### Session id at sign-in

`Tool\Auth::rotateSessionId()` runs on every sign-in that writes the user into the PHP session: the success branch of `authorize()` for the POST password, the "remember me" cookie and a token passed as `?auth_token=` (a link into a webview, a mail – a one-off, kept in the session like a password, or the next click is anonymous), and `forceAuthorize()` (sign-up, PIN, OAuth, password reset, an admin signing in as a user). **A token sign-in from the `auth_token` header neither rotates nor writes the user into the PHP session** – the header comes with every request, so the token is checked on each one, so a planted id has nothing to capture; with the write, an app sending `X-Session` but not reading the new one back rotated on every request and lost its guest cart each time. The id may be planted, and must not stay signed in – a cookie sign-in under a planted id handed the victim's session to whoever planted it. It runs before `storeSession()`, so the user is written only into the new session (`regenerate()` destroys the old record). Skipped when `USE_PHP_SESSION` is off (the session signs nobody in), and when the client brought no id (`diSession::idFromClient()`: no session cookie, no `X-Session`) – PHP generated it in this request, nobody could plant it, and a client without cookies would otherwise rotate on every sign-in. A project that passes the id some other way overrides `idFromClient()`, or its sign-ins are never rotated. `Auth` reaches `diSession` through `sessionClass()` (`getClass()`), so such overrides are seen.

**What is keyed on the raw id moves in `onSessionIdChanged($oldId, $newId)`**; the core moves its cart (`Cart\Model::moveSession()`: one `UPDATE`, skipped where the table doesn't exist; guest carts only – one with a `user_id` is found by it anyway, and a previous user's cart under the same id must not follow the next one; `autoCreate()` and `migrateToUser()` call `Auth::i()` before they read the id – `Controller\Cart` builds the cart before anything signs in, and a lookup by the pre-rotation id missed the moved cart and created a second one. **Only when they read it:** with explicit arguments (`migrateToUser($sid, $uid)`, `autoCreate($id or $sid, …, $uid)`) they never ask `Auth`, so they are callable from `Auth`'s own hooks), a project overrides it (calling parent) for its own rows – taking the user from `$this` (`getUserId()`), **never `Auth::i()`**: the hook usually runs inside the `Auth` constructor, the instance is registered only after it, so `i()` builds another one that signs in again and recurses until the stack overflows (the `catch` around the hook does not stop that). Moved, never looked up by the old id too: the old id can be revived by whoever planted it (`session.use_strict_mode` is off by default), and must not find a signed-in user's rows. A failure there is logged and costs the rows, not the sign-in. `UploadHandler`'s `user_dirs` folder is a random name kept in the session, not the id, for the same two reasons.

**Parallel requests at a cookie sign-in each rotate on their own.** The session cookie lives `COOKIE_LIFE_TIME` (30 days), PHP's session GC defaults to 24 minutes, so a "remember me" sign-in under a still-present session cookie is common. An SPA firing several requests on load signs in by cookie in each of them; each rotates the same old id, the browser keeps the last `Set-Cookie`, and whatever the others wrote into their sessions is lost – a guest cart moved by a losing request stays under its id. The same holds for an app with `X-Session`. Not handled in code: a project that cares sends one request first.

**`shortIntId()` and `shortId()` change with the id**, like everything derived from it: keeping the old value would hand the signed-in user's rows to whoever planted the old id (they compute it from that id). A project with rows keyed on it moves them in `onSessionIdChanged()` (from `diSession::shortIntIdOf($oldId)` to `shortIntIdOf($newId)`, or the first `SHORT_ID_LENGTH` characters of each id); without that, such rows stay with the old id at sign-in. The new id reaches the client by `Set-Cookie` and the `X-Session` response header (listed in `exposeHeaders` of `diRequest::enableCors()`, or cross-origin JS can't read it). A rotation refused because headers were already sent is logged (`diSession`), since the old id then stays signed in; so is a failed `session_regenerate_id()` (e.g. the save handler could not destroy the old record), after which PHP has closed the session and the sign-in is not saved. Covered by `php/tests/Tool/SessionRegenerateTest.php`, `SessionRotationOnSignInTest.php`, `UploadUserDirTest.php`, `php/tests/Entity/CartMoveSessionTest.php`.

### Authorization pins (`Entity\AuthorizationPin`)

One-time codes (typed by a person) and tokens (links, bot deep links) for sign-in, confirmations, account actions – out of the box: tables `authorization_pin` + `authorization_pin_failure` (`sql/`, `sql/postgres/`, core migration `migrations/auth/20261001120000`, run by idx), the model (store, issue, verify, limits), `FailureLog` (failed checks), the service `Tool\Auth\PinCode` (normalize → issue → deliver through a per-channel `PinDeliverer`, email by default; check against the failure budget), `Tool\Auth\LoginMethod` (`auth.primary_method`) and the sign-in endpoints `Controller\Auth::_postPinSendAction()` / `_postPinLoginAction()`. A project extends `Purpose` (1 = `authentication` is the core's, its own values > 1) and overrides hooks instead of copying code.

Engines: MySQL and PostgreSQL only (no SQLite dumps; the issue path needs named locks).

Invariants. Nothing is stored in plain: short codes are `hash_hmac('sha256', code, AUTH_PIN_SECRET)` (`Model::hashCode()`, key from `codeHashSecret()`; without it – plain sha256, readable from a leaked dump within the code's TTL, logged once per request), tokens plain sha256 (`hashToken()`; 128 random bits need no key, and issued links must keep matching). The limit check and the insert in `issueCode()` run under named locks (ip, then purpose+target – fixed order, released in `finally`); a lock not taken within `LOCK_TIMEOUT` is a refusal (`LIMIT_BUSY`), never an unguarded issue – without the locks a parallel burst passes the count all at once. A new code never invalidates earlier ones (anyone could cancel a victim's code); a VERIFIED code invalidates the other pending codes of its purpose+target (only someone who knows a right code can do that). A wrong guess burns an attempt on every live code of the target, claimed by a guarded UPDATE before comparing (parallel guesses can't exceed `MAX_ATTEMPTS`). Codes and tokens share the issue counter of a purpose, and a verified code invalidates pending tokens of its purpose too – give them different purposes. Raw SQL takes the table name from one place, `Model::tableName()`. The verdict (`Verdict`) is for logs, never for the response: the endpoints answer identically for unknown, not allowed and rate-limited addresses, give one refusal text for every code reason (only the failure limit has its own), check the failure budget BEFORE looking the user up, and consume the code BEFORE issuing the session. The failure budget is keyed by (ip, target hash) – not the bare ip (carrier NAT), not the user id (unknown targets must hit it alike) – and degrades instead of throwing. Malformed input spends nothing. `clientIp()` is `REMOTE_ADDR` only. Limits count rows by `created_at`, so `Collection::purge()` keeps everything younger than `Model::limitHorizon()`. `LoginMethod` without the key is `password_only`: a project never gets sign-in by code by surprise. Covered by `php/tests/Entity/AuthorizationPin*Test.php`, `php/tests/Tool/Auth/`, `php/tests/Tool/Http/SameOriginTest.php`, `php/tests/Controller/AuthPinLoginTest.php`, `php/tests/Database/AuthorizationPinMigrationTest.php` (live parts: `DI_CORE_TEST_DB=postgresql://…` or `mysql://…`; it temporarily replaces the `default` connection).

### OAuth2 `state` (`diOAuth2`)

`getLoginUrlParams()` adds a random `state` kept in the session per vendor, and `processReturn()` refuses a callback whose `state` is missing, foreign or not a string with a 400 – before the profile is requested: without it a callback with someone else's `code` signed the visitor into a foreign account or linked a foreign profile to theirs. Single use: a matching callback consumes it; a mismatch keeps it, so a forged callback can't cancel a login the visitor started. **An override of `getLoginUrlParams()` must call `parent::getLoginUrlParams()`**: otherwise no state is sent and every callback is a 400 – `getLoginUrl()` logs that (`diOAuth2`). **`USES_STATE = false` is not a fix for that:** it switches the CSRF check off. It is for a protocol without `state` that checks its callback itself – `diOAuth2Twitter` (OAuth 1), whose `assertState()` compares the callback's `oauth_token` with the request token kept in the session. **`getLoginUrl()` issues a new state on every call**, replacing the previous one: call it when the login starts (`oauth2Action()`), not to render links on a page, or a login begun in another tab (or before an ajax re-render) gets a 400. One state per vendor, so the same applies to two logins started in parallel. Covered by `php/tests/Tool/OAuth2StateTest.php`.

## Testing

di_core ships its own framework tests under `php/tests/`. They are self-contained (create their own throwaway tables in `setUp`) and are intended to be picked up by the consumer project's PHPUnit by adding a second `<directory>` entry next to `tests/unit`:

```xml
<directory suffix="Test.php">vendor/dimaninc/di_core/php/tests</directory>
```

`phpunit-project.xml.dist` already includes this entry. Tests use the consumer project's bootstrap (DB connection, autoload) — keep them framework-only, no project-specific entities or types.

## Adding a New Entity to a Project

Step-by-step guide for creating a new database entity in a project that uses `di_core`.

**Prerequisites:** The project namespace is registered in `_cfg/common.php` via `\diLib::registerNamespace()`. The local dev domain is defined in `src/{Namespace}/Data/Environment.php`.

### Step 1: Create the SQL schema file

Create `db/dump/tables/{table_name}.sql` with `CREATE TABLE IF NOT EXISTS`.

**Conventions:**
- InnoDB engine, `DEFAULT CHARSET=utf8mb4`, `COLLATE=utf8mb4_general_ci` — **always name the collation too**: a charset without one gets the server default (`utf8mb4_0900_ai_ci` on MySQL 8), which then collides with every other table on a join
- `id` is `BIGINT AUTO_INCREMENT` primary key (or `INT` for small tables)
- Columns use `snake_case`
- `created_at` → `TIMESTAMP DEFAULT CURRENT_TIMESTAMP`
- `updated_at` → `TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP`
- Named indexes (`idx`, `slug_idx`, `target_idx`, etc.)

### Step 2: Create a migration

**Scaffold the file with the generator, then fill in `up()`** (see "Migrations" above) — don't hand-write it:

```bash
php -r "
require 'vendor/dimaninc/di_core/php/cliHelper.php';
(new \diCore\Database\Tool\MigrationsManager())->createMigration(date('YmdHis'), 'My entity');
echo 'Done';
"
```

This writes `_cfg/migrations/{idx}_My-entity.php` with the right class name and empty `up()`/`down()`. Then fill `up()` to create the table:

```php
public function up()
{
    $folder = \diCore\Controller\Db::getDumpsFolder() . 'tables/';
    $this->executeSqlFile(['my_entity.sql'], $folder);
}
```

**Conventions:**
- Class name: `diMigration_{idx}` (set by the generator)
- `$idx` matches the timestamp in the filename
- `$name` is a human-readable description
- For new tables: use `$this->executeSqlFile()` pointing to the SQL file
- For alterations: use `$this->getDb()->q("ALTER TABLE ...")`
- Migrations can live in subdirectories — pass the subfolder as the 3rd arg of `createMigration()` (e.g., `'payments'` → `_cfg/migrations/payments/`)

Run the migration by its idx:
```bash
php vendor/dimaninc/di_core/php/admin/workers/cli.php controller=migration action=up idx=20260214120000
```

### Step 3: Register the entity type

Edit the project's `src/{Namespace}/Data/Types.php` (extends `\diCore\Data\Types`). Add:

1. **A new integer constant** (pick the next available ID):
   ```php
   const my_entity = 88; // next unused ID
   ```

2. **An entry in `$tables`** (type ID → table name):
   ```php
   self::my_entity => 'my_entity',
   ```

3. **An entry in `$names`** (type ID → name string, usually matches the constant name):
   ```php
   self::my_entity => 'my_entity',
   ```

4. **An entry in `$titles`** (type ID → human-readable title):
   ```php
   self::my_entity => 'My Entity Title',
   ```

### Step 4: Generate Model and Collection

Generate from CLI using `ModelsManager` (`diCore\Tool\Code\ModelsManager`):

```bash
php -r "
require 'vendor/dimaninc/di_core/php/cliHelper.php';
(new \diCore\Tool\Code\ModelsManager())->createEntity(
    ['default', 'my_entity'],  // [connection, table]
    true,                       // create model
    '',                         // model class name (auto-detected)
    true,                       // create collection
    '',                         // collection class name (auto-detected)
    \diLib::getFirstNamespace() // project namespace
);
echo 'Done';
"
```

This generates:
- `src/{Namespace}/Entity/{PascalCaseName}/Model.php` — with `@method` PHPDoc annotations, `$fieldTypes`, and auto-detected traits (`AutoTimestamps` if `created_at`+`updated_at` exist, `TargetInside` if `target_type`+`target_id` exist)
- `src/{Namespace}/Entity/{PascalCaseName}/Collection.php` — with `filterBy`/`orderBy`/`select` annotations and matching traits

**Note:** The entity class name is derived from the table name by singularizing and camelizing it (e.g., `my_entities` → `MyEntity`, `discount_first_visit` → `DiscountFirstVisit`). The `const type` references `\diTypes::{name}` which must already exist from Step 3.

### Step 5: Generate an admin page

Whenever the entity needs an admin UI, **always generate the page with `AdminPagesManager` first, then edit it** — do not write `Admin/Page/*.php` by hand.

Generate from CLI using `AdminPagesManager` (`diCore\Tool\Code\AdminPagesManager`):

```bash
php -r "
require 'vendor/dimaninc/di_core/php/cliHelper.php';
(new \diCore\Tool\Code\AdminPagesManager())->createPage(
    ['default', 'my_entity'],  // [connection, table]
    '',                         // caption (auto-detected from Types titles)
    '',                         // class name (auto-detected)
    \diLib::getFirstNamespace() // project namespace
);
echo 'Done';
"
```

This generates `src/{Namespace}/Admin/Page/{PascalCaseName}.php` with:
- List view with auto-detected columns
- Form with fields based on column types (auto-maps to `string`, `int`, `checkbox`, `datetime_str`, `pic`, etc.)
- Default sorting by `order_num ASC` (if exists) or `id DESC`
