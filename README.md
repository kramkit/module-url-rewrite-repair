# KramKit URL Rewrite Repair

> [Guided demo](https://kramkit.com/extensions/url-rewrite-repair/#demo) · [Screenshots](https://kramkit.com/extensions/url-rewrite-repair/#extension-screenshots-title) · [Installation](https://kramkit.com/extensions/url-rewrite-repair/#installation) · [Check compatibility](https://kramkit.com/tools/compatibility/) · [Request a free assessment](https://kramkit.com/assessment/?service=install&module=url-rewrite-repair)

**1.1.0** for Magento Open Source. Review store-specific URL issues after import, restore missing routes and verify the page a shopper receives. Approve a single batch of up to 100 items or review up to 1,000 IDs as a series in Admin or the CLI.

## Choose the right action

| Incident | Start here | Success criterion |
| --- | --- | --- |
| A product link fails after an import | Open URL Rewrite Issue History. Select the store, find the SKU and inspect the exact reported path. | A new, complete audit shows the issue resolved and a storefront check confirms the intended product. |
| A migration changed inbound links | Review the intended direct URLs as a batch. Supply the approved aliases in a migration list. | Each approved redirect reaches the correct entity and the canonical meets your policy. |
| A manual redirect occupies a product path | Review the current owner with the campaign operator. | Existing routes remain intact until an owner decides which destination should win. |
| A repair must be rolled back | Review the current batch state, import history and ownership. Confirm undo using the new confirmation. | Only the recorded rows are removed. Recheck the storefront after cache invalidation. |

## Install and upgrade

The Composer release verification profile uses Magento Open Source 2.4.8-p5 with PHP 8.4, `magento/magento-jwt-framework:2.0.3`, and the applicable Adobe Open Source security patches. Follow Adobe's [patch verification guidance](https://experienceleague.adobe.com/en/docs/experience-cloud-kcs/kbarticles/ka-50927) and apply the [separate security hotfix](https://experienceleague.adobe.com/en/docs/commerce-knowledge-base/kb/announcements/commerce-apsb26-146) for this platform. Keep Composer security checks enabled. Confirm the dependency lock and the native catalog routing on your intended stack.

The qualification run used PHP 8.4.29. It passed clean Composer installation, schema verification, dependency injection compilation, Admin en_US static deployment, and all seven shipped integration checks. The checks covered product, category and CMS recovery, ownership and guarded undo, import locks, monitoring, private evidence and retention.

From the Magento root of that isolated installation, run `composer require kramkit/module-url-rewrite-repair:1.1.0` after configuring that platform. For an archive installation, copy the module to `app/code/KramKit/UrlRewriteRepair` and keep one copy. Use cURL, DOM and mbstring. Refresh generated classes on upgrade, including the batch proxy.

```sh
bin/magento module:enable KramKit_UrlRewriteRepair
bin/magento setup:upgrade
bin/magento setup:di:compile
bin/magento cache:clean config layout block_html full_page
```

**Before upgrading**, pause cron, import jobs and recovery writers. Back up the database with the matching code. Replace the code in a clean deployment with no generated classes or metadata from the previous release. In a stopped, isolated development copy, clear stale generated classes for this module before invoking the first Magento command. An old VerifyCommand interceptor has the wrong constructor after this upgrade. Never clear a running release.

Reconcile outstanding product repairs against product saves and import history. A native import may have taken ownership without changing the stored ID or fields. Earlier product repairs remain in history, but automatic undo requires proof recorded by 0.3.0-beta.3 or later. Category and CMS undo retain their existing checks.

Run the upgrade and cache commands above. The update from 1.0.0 includes no schema changes. Older installations may also need the storefront check table and product revision counter introduced in 1.0.0. Refresh single-product previews. Check existing reviewed batches for expiry. For compiled deployments, recompile DI and deploy static assets for your locales, for example `en_US`. Restart long-running consumers with the new code. Keep both recovery journals and `kramkit_url_rewrite_ownership` together with the corresponding rewrite data in backups. Installation seeds one coordination row in `kramkit_url_rewrite_guard`.

### Concurrent product imports

The native Magento product adapter uses a shared InnoDB row lock during `importData()`. Each active import needs one extra connection to the same primary database. Its separate transaction holds only the coordination lock across Magento's commits. Imports can share it. Confirmed recovery and undo for every entity type need the exclusive lock in their own journal transaction. The database must support `FOR UPDATE SKIP LOCKED`. Check capacity, connection timeouts and transaction routing before rollout.

- An active import or recovery blocks another recovery attempt immediately. The single-batch command returns 2. A series that stops during a change returns 1 and reports progress. Review again after the writer finishes. Audit and preview remain available and may reflect intermediate data.
- An import arriving during recovery waits up to 30 seconds before catalog writes. On timeout, check the import report and retry after recovery. Magento's validation, upload and staging steps are outside this lock.
- Before Magento replaces product rewrites through its URL persistence service, including ordinary product saves, the module gives up undo rights for that product in the affected stores. A native product deletion can affect all stores. This applies even to identical rewrites. Magento may republish a URL during a price-only import. An import failure after that point can also prevent undo. Review the affected URLs and import history. One unsafe item blocks the entire batch undo.
- The lock covers cooperating module and Magento product adapter writes. Custom writers, other importers, store configuration, catalog saves and direct SQL still require separate scheduling. A failed Magento import may have committed some data. Inspect affected products and routes after a failure, connection loss or failover. Avoid a rolling deployment with a mix of old and new workers.

### Plan for two catalog indexes

The module declares a nonunique index on `(attribute_id, store_id, value)` to each of `catalog_product_entity_varchar` and `catalog_category_entity_varchar` in the Magento schema. Both indexes were already present in 1.0.0. The indexes cover all varchar values in those tables. They take disk space and add maintenance work to catalog writes. Rehearse the upgrade on a current copy, check for overlapping custom indexes and plan for build time, temporary space and metadata locks before scheduling it outside imports. Check `bin/magento setup:db:status` after upgrade. Review schema changes before disabling the module and running another upgrade.

### How bulk validation scales

Each preview or apply loads the selected products together. Apply obtains fresh locks for the selected entities, website assignments and URL attributes inside the journal transaction. Matching follows the database collation. Both default and store-level URL values are considered, including competing owners without rewrite rows. Magento's scoped checks decide which candidates have a claim. A category key or path present only at store scope can block a repair even if its default attribute row is missing after an import. A large set of raw matches or a nonstandard attribute backend uses the full ownership check. This can take longer on stores with many repeated category keys.

Multi-product apply locks and revalidates the entire selection before one plain insert. On the tested MySQL repeatable-read configuration the module checks empty path, target, alternate and alias ranges in groups of up to 20. A possible match sends the group through the individual checks. The same approach checks for competing products, categories and CMS identifiers in groups. Selection alone never excludes another product from the comparison. A key is exempt only for its own entity. A raw match, unusual attribute storage or a different transaction isolation level triggers individual checks on apply. Magento URL and CMS lookups still run for each eligible product. Group results live only within the current plan and apply never reuses a preview result. Read-back maps actual generated IDs to exact store paths. Stored fields, undo rights, category relations and individual Magento results must match before commit. Undo locks and verifies every original row before deleting the selected IDs and their rights with exact row counts. A mismatch rolls back the complete transaction. Rehearse import concurrency and locking on your database before rollout.

## Monitor product imports

Monitoring is **enabled by default** for active store views. Confirm that the default Magento cron group runs regularly. Configure each store under **Stores → Configuration → General → Web → URL Rewrite Monitoring**. Use **Pause Background Checks** to keep a checkpoint while work is paused. Disable **Audit Product URLs After Native Imports** to stop processing that store. Existing results remain visible.

The native product adapter registers one pending request per enabled store inside its import guard, before the first catalog write. This covers append, replace and delete, including interrupted imports that may have committed some changes. Multiple requests coalesce. A new scan starts only after the import guard is free. Product repairs and undo also request a fresh check for stores already being monitored. For custom importers, request an audit after their writes finish.

The worker checks all enabled, individually visible products assigned to the website. A global change can affect multiple store views. It compares Magento's expected direct product routes with stored rewrites. It never sends HTTP requests, edits catalog data or applies repairs. The report reflects observations over the scan period. Catalog edits outside the coordinated import and recovery paths may require a fresh scan.

The product audit reads store-scoped URL keys and paths with the visible products in each window. Missing keys stay in the report. Consecutive assignments use inclusive ID bounds. For a 500-product background window with at least 128 assignments and up to 64 gaps, the query explicitly excludes every missing ID within those bounds. Other sparse windows use the original ID list. All three forms preserve the exact selected set and Magento's website, status and visibility checks.

The `kramkit_url_rewrite_monitor` job runs every minute. It rotates through stores, checks a 15-second budget between steps and stops after at most 1,000 steps. The last step can finish after the deadline. Cron reads up to 500 website assignments or prior findings per step. It saves at most 100 findings per transaction and resumes after the last product it checked. Manual monitoring keeps its 100-product or 100-finding step.

Every ongoing finding matches a distinct product, code and exact path from the previous completed report. At the last page, cron compares that match count with the previous number of new and ongoing findings. If every previous issue matched, cron can publish immediately. Equal totals alone are insufficient. An old path replaced by a new one still produces a resolution and a new finding.

If no issues matched, cron copies prior active findings into the resolved list in groups of 100. For mixed results it checks both snapshots. A fully cleared group of 100 narrows the next comparison in that run to 100 findings. An ongoing issue restores the wider read. Restarting the worker discards this sizing hint. Preserve report rows and their counters together. Never edit them directly.

The queue and its active run are read together for scheduling. The worker still locks and checks the current run before saving progress. For each bounded page, exact rewrites are checked against the route generated by Magento. Groups of unmatched paths share a database check for reserved paths and slash variants. An ambiguous group still goes through individual checks.

If more than one in five products in the last committed page has a finding, the worker reads at most 100 products on the next step in that store. It returns to larger reads when the cluster ends. A different worker or a restarted process chooses its first page size from the saved run totals. This setting affects only read size. Every page still checks the current store and catalog.

Every committed checkpoint survives a restart, including windows containing only hidden products. An importer holding the guard blocks publication without consuming a retry. A newer import supersedes unfinished work. Cron retries a failed page on a later invocation. Three consecutive page failures mark the run failed. Inspect the logs and queue a new run after correcting the cause.

```sh
bin/magento kramkit:rewrite:monitor status --store=default
bin/magento kramkit:rewrite:monitor status --store=default --cron
bin/magento kramkit:rewrite:monitor queue --store=default
bin/magento kramkit:rewrite:monitor work --store=default --pages=10
```

Use `queue` once for a fresh scan, then let cron continue or use `work` repeatedly. Work defaults to one step. Status returns progress and up to 20 recent runs. Exit 0 means the command succeeded. Check the run state for completion. Exit 2 indicates invalid input or work that could not proceed. Exit 1 indicates an operational failure.

### Observe a scheduled import

1. Record `status --store=default --cron` for each participating view before an ordinary product import. Confirm that monitoring is enabled and unpaused. Note the current report ID and any work already in progress.
2. Record the import adapter and its completion time. Observe the queue without invoking `queue` or `work`. A short run can finish between checks. Overlapping imports can share a request or replace a partial run.
3. Repeat the status check after scheduled cron runs. Confirm that the view has a new completed `current_id`, the expected product count and no unfinished successor. Compare its finish time with the import completion time in the same time zone. Inspect unexpected changes under URL Rewrite Issue History.

The optional `shared_cron` section shows the latest retained success, error and missed entries for the shared monitor job. A null entry means Magento has no retained row for that status. A successful job can leave a store paused, busy or still scanning. Correlate the report with the actual import log and check for other triggers before attributing a run to an import. Status reads exclude individual findings, suppression details and cron messages.

### Review issues in Admin

Grant **View URL Rewrite Issue History** and open **Marketing → SEO & Search → URL Rewrite Issue History**. Readers with Dashboard access whose roles hide either parent menu can use **URL Rewrite Issue History** on the Dashboard. Select the store view. The latest completed run stays visible while the next one scans and compares findings. Only complete runs expose their findings.

Search by current SKU, product ID or reported path. Enter exact values, including case. Multiple fields narrow the result together. The SKU is read from the current catalog. For a renamed or removed product, use its ID or the historical path. Use **Download this page (JSON)** to export up to 25 matching findings for the selected completed run. It uses the same view permission and includes the current SKU and applicable suppression expiry. It excludes suppression reasons, operators and decision tokens. Keep exports in a private location.

Filters and page links keep the run number on screen. If a new audit finishes while you are reviewing the report, the next filter or page request opens the same report in read-only mode. Choose **View latest completed run** to review current issues. An old form cannot overwrite another operator's decision or change a finding in a newer report.

- **New** means this product, issue code and exact path did not appear together in the previous completed scan. **Ongoing** retains the first observation time. **Resolved** means the previous finding disappeared from the monitored set. A hidden, reassigned or deleted product also leaves that set. Verify the storefront before concluding that a repair worked.
- **Changes** shows new and resolved findings. **Open** excludes current suppressions. A repeated scan with unchanged findings produces no new incident. Older runs preserve the observed state and do not apply today's suppressions.
- **Manage URL Rewrite Suppressions** also requires view access. Supply a reason and 1–90 days on the latest active finding. A suppression follows the same product, issue code and path in this store until expiry or removal. It does not authorize changes or prevent the next scan. Avoid customer data in reasons. Reload stale forms after another operator edits a suppression.
- Users with **Preview and View URL Rewrite Batches** can open an unsuppressed missing product in the bulk screen. Creating a preview and applying the repair remain separate actions with their own checks.

Allow space for up to 20 recent snapshots per store plus the last completed baseline if it is older. Each snapshot stores only findings and resolutions, including product IDs, paths, reasons and UTC timestamps. Suppressions include operator ID and expiry. Cron hides an old run before removing its findings in batches of 500. After the scan budget, cleanup checks a separate half-second budget between batches and stops after at most 20 batches shared across up to 20 eligible runs. Expired suppressions are removed in batches of 500. Cleanup can lag on large stores. Review access to the four `kramkit_url_rewrite_` tables ending in `watch`, `scan`, `issue` and `mute`. Recovery journals are retained separately.

## Diagnose a store view

Grant the URL Rewrite Diagnostics permission to the appropriate Admin role. Open **Marketing → SEO & Search → URL Rewrite Diagnostics**, choose an active store view and a report, then run the audit. Expand a trace to inspect the expected catalog route or follow a redirect path. A product with a missing rewrite includes a preview command.

```sh
bin/magento kramkit:rewrite:audit --store=default --type=product --limit=25
bin/magento kramkit:rewrite:audit --store=default --type=category
bin/magento kramkit:rewrite:audit --store=default --type=redirect --fail-on-findings
```

The JSON report covers one page. Supply `--after` with the returned `next_after` until that value is null. A page may check fewer than the requested 1–100 rows. Product scans first select a bounded window of website assignments. If all products in the window are hidden, `checked` can be zero with a nonempty cursor. Always follow the returned cursor. Exit code 3 indicates findings when requested. An invalid option or store returns a nonzero exit status.

- **Products** checks enabled, individually visible products assigned to the selected website. **Categories** checks active descendants of the store root. Magento supplies the expected direct request and target paths. Review missing paths, existing alternate rewrites, occupied paths, unexpected targets and invalid keys. A missing row requires a separate ownership check.
- **Redirects** follows exact stored paths in the same store for up to 20 hops, including rows beyond the page. It reports chains, cycles, self-targets, depth limits and destinations needing review. Traces omit queries and fragments. Absolute destinations are redacted. Another router, slash handling, an encoded alias or an edge rule may serve an unmatched path.
- The audit reads Magento data. Verify the actual storefront and intended product separately. Inventory, access controls, custom routers, external caches and HTTP availability require their own checks.

### Check stored owners and category relations

In **URL Rewrite Diagnostics**, select **Rewrite owners and category relations** and run the audit for one store view. Review the rewrite ID, original entity, redirect status and linked IDs. This report uses the diagnostics permission and offers no write action. To run the same check from the CLI, use the following command.

```sh
bin/magento kramkit:rewrite:integrity --store=default --limit=100 --fail-on-findings
```

Follow `next_after` with `--after` until it is null. This read-only command examines at most 100 stored rewrites per page, ordered by rewrite ID. It returns exit 3 for a page with findings when requested. An ID in this report identifies a **rewrite**. Use `entity_id` to look up the product, category or CMS page.

- `missing_owner` means the referenced native record is absent. A redirect can deliberately outlive its owner. Review the request path, redirect status and destination in Magento before deciding what to keep.
- `relation_missing` indicates an autogenerated direct product route with category metadata and no matching relation. Other relation findings identify missing product or category records, mismatched IDs and relations attached to a different entity type.
- Custom owner types are outside the owner check. A hidden or unassigned entity still has a record. Relations without any parent rewrite have no store scope and are outside this report. Use the product audit for store visibility and the redirect audit for destinations.

## Restore a batch in Admin

Open **Marketing → SEO & Search → Bulk URL Rewrite Restoration**. Give reviewers **Preview and View URL Rewrite Batches**. Operators also need **Apply URL Rewrite Batches** or **Undo URL Rewrite Batches** for the corresponding action. The diagnostic report has its own permission.

1. Choose one active store view and one entity type. Enter positive entity IDs or inclusive ranges, such as `10,12-16`. For products you can leave IDs empty and paste one exact SKU per line. Exclusions use numeric IDs in either case. The limit for a single batch is 100 items before exclusions. You can also start from missing product or category IDs in the diagnostic report.
2. Choose **Create preview**. The journal saves this selection and its proposed paths. Preview leaves the rewrite tables untouched. Check request paths, targets and reasons for blocked rows. **Already present** identifies an existing matching direct route. Resolve ownership disputes separately. Create another preview to change the selection.
3. Confirm **Apply reviewed batch** within 30 minutes. Only rows marked **Ready** are candidates. Blocked and excluded rows remain untouched even if their situation changes. A changed eligible path, conflict or verification failure rolls back all insertions. Use a fresh preview after a scope or catalog change.
4. Verify the affected storefront URLs, manual redirects and other store views. In batch history, open the applied record and confirm **Undo reviewed batch** if needed. Undo checks every inserted row in reverse order. Any changed row or new category relation stops the entire undo. The original approval deadline only limits apply.

### Review a larger selection in Admin

For up to 1,000 distinct IDs, check **Split up to 1000 selected IDs into separately reviewed batches** before creating the preview. Supply IDs or ranges, with any numeric exclusions. For SKU input use one batch at a time. The server prepares the previews during this request. Use the CLI for selections likely to exceed the web request timeout.

Follow the numbered links to inspect each saved batch and its current state. An exclusion counts toward the selection limit. **Apply reviewed batch** and **Undo reviewed batch** affect only the displayed batch. Each link identifies the selected store and saved batch IDs. It carries no approval. To pause, keep the page link or record the batch IDs and reopen them from history. Check expiry and earlier commits before continuing. If a request is interrupted, check history before creating another preview.

Use a quiet window outside imports and configuration changes. Prefer small groups when the catalog is busy. Each batch has its own transaction and undo.

## Restore a batch in the CLI

```sh
bin/magento kramkit:rewrite:batch preview --store=default --type=product --ids=10,12-16 --exclude=14
bin/magento kramkit:rewrite:batch preview --store=default --type=product --sku=TRAVEL-01 --sku=TRAVEL-02
bin/magento kramkit:rewrite:batch preview --store=default --type=category --ids=3-5
bin/magento kramkit:rewrite:batch preview --store=default --type=cms --ids=8,12
bin/magento kramkit:rewrite:batch history --store=default
bin/magento kramkit:rewrite:batch show --store=default --batch=7
bin/magento kramkit:rewrite:batch apply --store=default --batch=7 --confirm=PREVIEW_DIGEST
bin/magento kramkit:rewrite:batch undo --store=default --batch=7 --confirm=APPLIED_DIGEST
```

Use either `--ids` or repeated `--sku` options. Each SKU must match exactly one product on the website, including letter case. Duplicate entries, surrounding spaces, unknown SKUs and values longer than 64 characters block preview. The journal records submitted SKUs and their product IDs. Apply locks and rechecks the assignments for every ready item. A reassigned SKU blocks the entire operation.

ID selections keep journal format 1. SKU selections use format 2 so workers from 0.3.0-beta.3 refuse them. Review any pending SKU-based undo before downgrading.

Replace the example batch ID with the returned `batch_id`. Inspect the JSON and use the `confirm` value from the corresponding state. Applying a preview generates a different confirmation for undo. The digest binds the request to the saved state. Access to Magento CLI remains privileged. History returns up to 100 recent batches for one store. Retrieve an older batch by ID.

| Exit | Meaning |
| --- | --- |
| 0 | Command completed. Check counts and paths. |
| 3 | Preview saved with at least one blocked item. Review all reasons before applying any ready items. |
| 2 | Busy writer, invalid selection, expired approval, unsafe change, unavailable batch or no eligible changes. |
| 1 | Check the error and history. A cache warning means the database already committed. |

Catalog routes use Magento's configured dot suffix or require explicit approval with `--allow-suffixless` when the suffix is empty. CMS identifiers follow Magento's page format and store precedence. Use page IDs assigned to this store or all store views. A store-specific page can override a global page. Reserved routes, inactive entities, ambiguous owners and nonstandard path formats require separate review. An existing CMS page may already be reachable through a fallback router.

The operation inserts direct autogenerated rows only. It preserves redirects, category-context rewrites, existing direct rows and URL keys. Each inserted row must match its planned fields and resolve through Magento's rewrite finder before commit. This check does not make an HTTP request. After commit Magento receives a cache invalidation event for the affected entity IDs. Check upstream caches separately.

### Reduce startup time for two separate commands

From the Magento installation root, use the module launcher to load just the requested command with Magento dependency injection. The launcher accepts only `batch` and `series`. The commands use the same journal, expiry, locking, Magento route checks and exit codes. Either entry point can open a preview made by the other.

```sh
launcher=app/code/KramKit/UrlRewriteRepair/bin/rewrite-repair
php "$launcher" batch preview --store=default --type=product --ids=1-100
# Inspect the returned items before substituting the saved ID and confirmation.
php "$launcher" batch apply --store=default --batch=7 --confirm=PREVIEW_DIGEST
```

For a standard Composer installation the file is `vendor/kramkit/module-url-rewrite-repair/bin/rewrite-repair`. Use PHP CLI as the Magento filesystem owner. The launcher requires the installed, enabled module in its standard location and refuses maintenance mode. Use `bin/magento` for custom installation paths and environments that rely on hooks or policy checks in Magento's console application. The launcher uses the installed configuration and accepts no bootstrap overrides. Keep approvals out of shell history and logs.

### Review and apply in one terminal

```sh
bin/magento kramkit:rewrite:batch review --store=default --type=product --ids=1-100
```

Review accepts the same selection as preview. Read the saved preview and counts on the terminal, then enter its complete confirmation digest to apply only the ready rows. Enter alone or a wrong answer cancels the change and leaves the saved preview in history. A selection with no ready rows returns the preview without prompting. Use separate `preview` and `apply` commands in scripts. Both standard input and standard error must be terminals for interactive review.

No transaction stays open during the prompt. The command checks store codes, activity, assignments and stored routing settings again before applying. Any detected change requires a fresh review. Schedule deployments, configuration changes and non-cooperating writers separately. Apply still loads the journal, verifies expiry and repeats ownership checks under lock. Save the resulting batch ID and **applied** confirmation for undo.

### Review a series of up to 1,000 IDs

```sh
bin/magento kramkit:rewrite:series preview --store=default --type=product --ids=1-240 --exclude=19,104
bin/magento kramkit:rewrite:series show --store=default --batches=21,22,23
bin/magento kramkit:rewrite:series apply --store=default --batches=21,22,23 --confirm=REVIEWED_APPLY_DIGEST
bin/magento kramkit:rewrite:series undo --store=default --batches=21,22,23 --confirm=REVIEWED_UNDO_DIGEST
```

1. Choose one store and one entity type. Series preview sorts the IDs and creates up to ten ordinary saved batches. Exclusions count toward the limit. Use the single-batch command for SKU selection.
2. Inspect every item, including blocked rows. Use the returned `batch_ids` in their original order and the series-level `confirm.apply`. A null confirmation means the action is unavailable. Read `approval_blockers`. Each preview has its own 30-minute approval window.
3. Apply verifies all saved states and the ordered confirmation before the first change. For multiple actionable batches, MySQL compares the planned paths under the rewrite column's own collation using `JSON_TABLE` and column metadata. A possible duplicate or an unavailable comparison blocks series approval. Resolve conflicting owners before proceeding. Review individual batches separately if the database lacks this feature. It rechecks eligibility and ownership inside **each separate transaction**. Batches without ready changes are skipped. For an all-or-nothing operation, limit the selection to one batch of up to 100 items.
4. Review the applied state. To undo, supply the same ID order and `confirm.undo`. The command processes the batches in reverse order. Earlier changes can remain committed if another batch fails.

On exit 1, stop and read the report. Check `committed_batch_ids`, `remaining_batch_ids`, `skipped_batch_ids` and `uncertain_batch_ids`. Use `kramkit:rewrite:batch show --store=default --batch=ID` to reconcile each affected record, including after a lost terminal connection. Resolve conflicts or cache warnings. Review the remaining previews or the committed subset separately with `series show` and use its fresh confirmation. Recreate expired previews. Never infer an undo succeeded from a process exit alone.

## Verify the storefront before and after a batch

1. In **Stores → Configuration → General → Web → URL Rewrite Verification**, enable the route marker for the selected store view only if exposing numeric identifiers is acceptable. It is off by default. It adds an HTML head tag such as `<meta name="kramkit-route" content="product:1:42">` on supported product, category and CMS pages. Refresh configuration, layout, block HTML, full-page and edge caches after switching it on or off.
2. Open the saved batch in Admin. Review the generated commands and the configured store link URL, including any subdirectory, store code and final slash. Run them from the Magento root. Admin only displays commands and never contacts the storefront.
3. Save a report before applying. Exit 3 is expected for an existing 404. Review the result, apply separately and repeat the identical check with `--compare`. Keep the JSON in a private directory outside the web root. Use the post-apply file as the comparison input after undo.

```sh
bin/magento kramkit:rewrite:verify --store=default --batch=7 --ids=42 \
  --base-url=https://shop.example.org/ --require-canonical > "$HOME/before.json"
# After the separately approved apply
bin/magento kramkit:rewrite:verify --store=default --batch=7 --ids=42 \
  --base-url=https://shop.example.org/ --require-canonical --compare < "$HOME/before.json" > "$HOME/after.json"
# Follow an old migration path and allow one known intermediate path
bin/magento kramkit:rewrite:verify --store=default --batch=7 --ids=42 \
  --base-url=https://shop.example.org/ --source=42=old-bag --via=42=travel-bag
```

Choose up to 20 ready, already present, inserted or reverted items. Omitting `--ids` selects all eligible items and fails above that limit. By default the checker requests only the saved direct path. For each ID, authorize one optional source and up to two distinct intermediate paths. Use decoded store-relative paths with plain segments. Redirects can skip approved intermediates. Off-scope URLs, query strings, fragments, encoded separators and unapproved destinations stop the trace.

**Read the result.** Only HTTP 200 at the expected path with one matching marker and no canonical conflict qualifies as `verified`. Missing or duplicate markers leave the page `unconfirmed`. A matching HTML canonical is optional unless `--require-canonical` is set. Multiple canonicals or a different target require review. The comparison reads up to 256 KiB of trusted JSON for the same selection, store, batch and options. It reports `recovered`, `regressed`, `changed` or `unchanged` for each item. These labels describe observations. A regression may be expected after undo. Verification never edits a rewrite or authorizes a repair.

| Exit | Meaning |
| --- | --- |
| 0 | All selected pages verified. |
| 3 | At least one result needs review. Read its `next_step` before retrying. |
| 2 | Invalid input, incompatible comparison, unsupported destination or changed batch. |
| 1 | Unexpected operational failure. |

**Network and scope.** Use an approved public HTTPS storefront on port 443 with a lowercase DNS name and public IPv4 addresses. Each invocation pins one checked address, sends anonymous GETs without a proxy and follows up to three approved redirects manually. The limits are 32 KiB of headers and 2 MiB of body per response, two seconds to connect, six seconds per request and a shared 60-second budget checked between requests. System DNS resolution may take longer. For an isolated developer-mode store only, `--local` uses its exact configured HTTP link URL on `127.0.0.1` with an explicit port from 1024 to 65535.

Reports contain the store origin, IDs, approved paths and observations. Protect and expire them under your own retention policy. The checker reads server-rendered HTML and does not execute JavaScript, authenticate shoppers, bypass caches or validate stock and pricing. An old cached marker or custom theme can give incomplete or stale evidence. Inspect unexpected results manually. Home and no-route pages have no marker. Headless clients require separate verification.

### Verify a migration list

Pipe a UTF-8 CSV without a byte order mark into the command. Use this exact header. The limit is 32 KiB and 20 distinct eligible entity IDs from the selected batch. A blank source checks the direct URL. A source can have up to two approved intermediate paths. Supply them in order, without gaps. All paths use the same store restrictions as individual checks and may be up to 255 decoded characters.

```sh
printf 'id,source,via1,via2\n42,old-bag,travel-bag,\n53,,,\n' | \
  bin/magento kramkit:rewrite:verify --store=default --batch=7 \
  --base-url=https://shop.example.org/ --migration-list --save
```

The list supplies the selection. Omit `--ids`, `--source`, `--via` and `--compare` when reading CSV. To compare with an earlier CSV run, repeat the same selection using the individual options and pass the earlier JSON on standard input.

### Share results with an Admin reviewer

Add `--save` to retain a summary of successful and failed observations. The output includes `check_id`. A rejected request creates no summary. The default command only writes to standard output. **Marketing → SEO & Search → Saved Storefront Checks** shows the store, UTC time, batch and state, local or HTTPS mode, entity IDs, HTTP codes, marker and canonical outcomes. No store URL, alias, response text, headers or prior comparison contents are saved in the check table.

- Grant **View Saved Storefront Checks** to reviewers. With Dashboard access, reviewers can use its shortcut when a parent menu is hidden.
- **Delete Saved Storefront Checks** requires view access too. Select the confirmation box and choose **Delete check**. Deleting an observation leaves the batch, rewrites and issue history untouched.
- The most recent ten checks appear first. **Older checks** uses the last displayed ID. Reports expire from view after 30 days. Cron removes up to 500 expired checks every 15 minutes. Physical removal can lag if cron is delayed.
- History permissions apply across active store views. The store selector filters the view. It does not enforce merchant-specific store isolation.

For keyboard review, use Tab to reach the store selector, filters, page links and action buttons. Table headers identify the entity, HTTP chain and outcome. Each saved result has its own heading and numbered confirmation label. Test the installed Admin theme with the assistive technology used by your team.

### A repaired URL still returns 404

Run the store audit and verify the direct path without a migration source. If the direct row matches, inspect the Magento logs and try the product controller in the same store. Check website assignment, visibility, stock, access restrictions and the store's category product index. A newly added store can have a missing index table even when the rewrite is correct. Review `bin/magento indexer:status` and schedule any required indexing under the store's normal maintenance procedure. Check the edge and page caches, then repeat the same verification. The checker suggests investigations and never starts a reindex.

## Restore one product with the original CLI

Use the product ID from the report. Schedule the change outside imports, concurrent catalog edits and configuration changes. Run a preview first and check the store, product, request path and target against your intended destination.

```sh
bin/magento kramkit:rewrite:repair --store=default --product=42
bin/magento kramkit:rewrite:repair --store=default --product=42 --confirm=PREVIEW_DIGEST
bin/magento kramkit:rewrite:repair --store=default --history
```

Replace `PREVIEW_DIGEST` with the value of `confirm` from this preview. A fresh process rebuilds the proposal before inserting. On success save the `repair_id`. History lists the 100 most recent operations for the store. If the process stops before reporting a result, inspect history and rerun the audit before retrying.

The original command accepts a single standard product key with a matching native path and a dot suffix such as `.html`. It checks website membership, visibility, status, existing direct rewrites, slash and database collation variants, Magento lookup, competing catalog keys or paths, and active CMS identifiers. A block returns exit code 2 with a reason. Use the batch workflow for categories, CMS pages and approved suffix-free catalog paths.

The command checks and locks the product and relevant route rows, inserts one autogenerated rewrite, verifies the stored row and Magento lookup, and records the operation in the same database transaction. The confirmation includes a 30-minute expiry, the proposed operation, website, store group, category root and recent history. A successful product batch apply or undo in any store invalidates older single-product previews. Request a fresh confirmation before retrying. Access is controlled by the Magento CLI environment.

After insert and undo, the module asks Magento to invalidate pages tagged with the product ID. A cache exception returns a warning and exit code 1 after the database change has committed. Check history before retrying. Verify the shopper URL in the target store as well as any nearby campaign and localized URLs. Purge affected upstream caches when needed.

## Undo an insertion

```sh
bin/magento kramkit:rewrite:repair --store=default --undo=7
bin/magento kramkit:rewrite:repair --store=default --undo=7 --confirm=UNDO_DIGEST
```

Use the original repair ID and the confirmation from the **undo** preview. Undo checks the stored ID, ownership, request path, target, redirect flags, metadata, description and category relation. Edits, replacements and new category relations block deletion. A successful undo removes the inserted route and marks the journal entry reverted. Confirm the resulting storefront behavior. A catalog save or another extension can subsequently generate new routes.

## Limits and maintenance

This module targets standard Magento Open Source URL generation. Content staging is unsupported. Test custom generators, access controls, inventory and third-party routers separately. Concurrent imports and cached settings can affect catalog reads. Avoid competing writes. Batch history includes scope, entity IDs, paths, rewrite IDs, outcomes, timestamps and operator IDs. Admin actions use the Admin user ID. CLI actions use the effective OS user ID when available. History has no automatic pruning. Restrict database access and include the rewrite tables and journals in backups. Finish any desired undo before removing module data.

## Disable or remove

Drain all writers, export the evidence you need and take a restorable database backup. Finish any desired undo first. To pause use, disable the module and refresh generated code and caches. Remove scheduled invocations from external job runners. Re-enable it and run the upgrade commands above to resume. Magento can reconcile the two declared catalog indexes during schema updates. Allow time for large tables.

For a Composer installation, Magento invokes the uninstall hook only for explicit data removal with `module:uninstall --remove-data KramKit_UrlRewriteRepair`. The hook deletes this module’s nine tables, three configuration paths and guard initialization record. It leaves the catalog, URL rewrites and category relations in place. Removing the journals permanently removes the ability to undo recorded repairs. For a manual installation, removing code alone retains database records. Use the same code version to review retained records before any separate cleanup. Never restore a journal independently of its catalog snapshot.

## Local checks

Run from an isolated Magento root with this module installed under `app/code`. The integration test creates and removes two products, two categories, two CMS pages, a redirect and journal entries. It requires the standard `default` store, attribute set 4, the `.html` product suffix and native category and CMS rewrite generation.

```sh
php vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap app/autoload.php app/code/KramKit/UrlRewriteRepair/Test/Unit
php app/code/KramKit/UrlRewriteRepair/Test/Integration/Recovery.php . --disposable
php app/code/KramKit/UrlRewriteRepair/Test/Integration/BatchOwnership.php . --disposable
php app/code/KramKit/UrlRewriteRepair/Test/Integration/Monitoring.php . --disposable
php app/code/KramKit/UrlRewriteRepair/Test/Integration/IssueRoles.php . --disposable
php app/code/KramKit/UrlRewriteRepair/Test/Integration/IssueEvidence.php . --disposable
php app/code/KramKit/UrlRewriteRepair/Test/Integration/CheckHistory.php . --disposable
php app/code/KramKit/UrlRewriteRepair/Test/Integration/Retention.php . --disposable
```

The recovery test runs the launcher in child processes using Symfony Process. It checks saved state, refusal of unattended review and incorrect confirmations, then applies through the launcher and undoes through the service.

The ownership test creates four additional temporary products, a category and a CMS page. It checks orphan and relation evidence, changes routing settings during review, interrupts a series on a late conflict and repeats a native rewrite upsert during import coordination. Run it only on an isolated, disposable database.

The monitoring test creates a temporary store view and verifies import exclusion, publication and changes in read size. A 707-product fixture compares grouped and individual results for scoped keys, category routes, direct aliases, slash conflicts and dense findings. The test rolls back the products and removes the view with its history. Leave monitoring enabled and unpaused for the fixture. Run integration checks on a disposable installation with no other writers or cron jobs.

The issue access test creates seventeen temporary role groups in a transaction. It uses the Magento authorization policy to check the history, download, suppression, preview, apply, undo and saved check actions and their controls, then rolls the roles and rules back. It creates no Admin users. Run it only on a disposable local store with a private cache. Verify the signed-in navigation separately against the actual role tree.

The evidence test checks 26 findings, exact filters, SKU changes, missing products and private fields. The saved check test checks expiry, pagination, deletion scope and the stored fields. The retention test exercises two stores, including an interrupted purge, protected reports and a shared cleanup budget. Run them only on disposable databases without other writers.
