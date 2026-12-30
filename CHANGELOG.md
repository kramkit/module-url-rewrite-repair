# Changelog

## 1.1.0 · 2026-12-30

- The qualification run used PHP 8.4.29. It passed clean Composer installation, schema verification, dependency injection compilation, Admin en_US static deployment, and all seven shipped integration checks. The checks covered product, category and CMS recovery, ownership and guarded undo, import locks, monitoring, private evidence and retention.
- Package the runtime from `v1.1.0-rc.1` for the stable release. The release candidate entry below lists its features and upgrade notes.
- Use the Composer verification profile in the [installation guide](README.md), including Adobe's maintained JWT provider and applicable Magento Open Source security patches. Verify the store workflow on the intended stack before rollout.

## 1.1.0-rc.1 · 2026-12-30

- Public release candidate for evaluation in an isolated Magento store. Review platform dependency advisories with security checks enabled before installation.
- Run separate preview and apply commands through an optional Magento launcher that loads the selected batch or series command. Existing `bin/magento` commands remain available.
- Group product, category and CMS candidate searches for standard direct product paths. Preserve database comparison rules, native lookups, locked revalidation, import coordination and exact undo.
- Compare paths across actionable saved batches under the rewrite column's collation before issuing or accepting a series approval. If comparison fails, inspect each batch separately.
- Preview up to 1,000 IDs in Admin with exclusions, saved states and navigation. Each apply or undo requires permission and confirmation for the displayed batch.
- Include the 1.1 prerelease improvements to background scans, terminal review, CLI series and integrity diagnostics described below.
- **Upgrade impact** No schema, permission or cron changes from 1.0.0. Rebuild dependency injection and clear relevant caches before starting workers. Rehearse recovery and rollback with the store's importer and URL extensions.

## 1.1.0-beta.2

- Shorten background product queries for nearly consecutive website assignments. Exclude every gap explicitly and keep the full ID list for widely separated products. Test late assignments and stores without a URL suffix.
- Review and confirm a single batch in one interactive CLI process. Reject unattended approval and changes to stored routing settings during the prompt.
- Review up to 1,000 IDs in a CLI series. Verify the ordered confirmation, stop after a failed batch or cache warning and report progress. Undo uses a separate confirmation and reverses the order of the saved batches.
- Read existing product paths together during preview. Check clear groups without repeating the same physical lookups. Preserve Magento lookup, competing-owner checks, locked revalidation and exact undo.
- Audit missing native owners and broken product-category relations by store view in Admin and the CLI. Identify historical redirects separately for manual review.
- **Upgrade impact** The schema, permissions, cron schedule and 100-item transaction limit remain unchanged. Refresh generated classes and caches and restart workers. Test store-specific routing and import concurrency before rollout.

## 1.1.0-beta.1

- Publish a completed background scan at its final checkpoint when every previously active finding has an exact match. Retain the import guard and the locked queue and run checks.
- Read at most 100 prior findings plus one lookahead when no exact matches survive. A changed path or issue code still records the old issue as resolved and the new one as new.
- Read CLI progress without loading issue details. Use `monitor status --cron` to inspect the shared job's latest success, error and missed timestamps without retrieving log messages.
- **Upgrade impact** No schema, index, access permission or schedule changes from 1.0.0. Refresh generated code, caches and workers. Test with the merchant's import adapter and actual cron cadence before wider rollout.

## 1.0.0

- Load store-scoped URL attributes with each product audit page. Use a bounded ID range for consecutive website assignments and keep exact filtering for sparse assignments.
- Search completed issue reports by exact current SKU, product ID and reported path. Download up to 25 filtered findings without suppression reasons or decision tokens.
- Verify a bounded list of migration aliases from CSV. Save a minimal 30-day verification summary on request. View and delete saved checks with separate Admin permissions.
- Revoke product undo rights when Magento republishes a rewrite outside an import. Bind single-product confirmations to store scope, expiry and successful product batch changes.
- Clean up multiple stores within one shared background budget. Accept valid multilingual paths up to 255 decoded characters.
- Add an explicit Magento data removal hook. It preserves catalog and rewrite rows.
- **Upgrade impact** Stop background writers and use fresh generated code before the first Magento command. Run setup upgrade for the saved checks table and the product revision counter. Recompile, refresh caches and restart workers. Renew single-product previews. Review existing product ownership before undo. Both new permissions are independent of issue history.

## 0.5.0-beta.5

- Read queue and active-run details together before a scan. Recheck ownership, phase and cursor under the same transaction locks as before.
- Skip redundant database setup on exact rewrites. Check slash and collation variants together on clear pages, with smaller groups and individual checks for ambiguous paths.
- Cover imports arriving during a read and missing active runs in the disposable monitoring test.
- **Upgrade impact** No schema, scheduling or permission changes since 0.5.0-beta.4. Rebuild generated classes, refresh caches and restart long-lived workers.

## 0.5.0-beta.4

- Reduce repeated database reads when a large group of URL issues disappears after an import. The next comparison reads a smaller window only after 100 consecutive resolved entries at the start of a page. Writes remain limited to 100 findings per transaction.
- Add tests for direct and inherited Admin permissions, explicit denials, eight database-backed role combinations and independent access to bulk preview.
- **Upgrade impact** No new tables, indexes or permissions. Restart long-running workers after replacing code. The import lock, last complete report, repair checks and undo rules are unchanged.

## 0.5.0-beta.3

- Keep the selected report when filtering issue history. If a newer report appears, the earlier one shows a read-only notice and a link to the latest results.
- Adjust background reads to the most recent checkpoint in each store. A cluster of missing or alternate paths can now trigger smaller reads even after a long series of healthy products.
- Identify a single unambiguous alternate direct rewrite in grouped audit queries. Keep individual checks for ambiguous owners, possible contextual matches and reserved variants. Preview, apply and undo still perform their own checks.
- **Upgrade impact** No database changes since 0.5.0-beta.2. Refresh generated code and caches and restart existing workers.

## 0.5.0-beta.2

- Add a Dashboard shortcut for readers whose role hides the Marketing menu or its SEO section. Viewing, managing suppressions and opening bulk previews continue to use independent permissions.
- Let cron read up to 500 website assignments or prior findings per step. Checkpoint at most 100 findings at a time and use smaller reads in catalogs with widespread issues. Skip redundant lookups for unambiguous category routes.
- Check the import guard again before publishing a report. If it is busy, keep the last completed report and resume on a later invocation. Remove old findings in short, resumable batches.
- **Upgrade impact** No schema or index changes since 0.5.0-beta.1. Refresh generated classes and clean layout and configuration caches. Monitor cron time and database load after upgrading.

## 0.5.0-beta.1

- Automatically queue a read-only product URL audit after native imports. Magento cron resumes by store and page. A partial or failed scan cannot replace the last completed result.
- Add **Marketing → SEO & Search → URL Rewrite Issue History** with separate permissions to view findings and manage temporary suppressions. Compare runs, review unresolved paths and open a missing product in the existing preview workflow.
- Reduce database round trips for multi-product apply and undo. Check path variants in locked groups where supported, preserve individual owner and Magento lookup checks and verify actual generated IDs before commit.
- **Upgrade impact** Run the schema upgrade and refresh generated code before starting any workers. Four new monitoring tables store pending work, runs, issue snapshots and temporary suppressions. Monitoring defaults to enabled. Check cron capacity, retention and permissions before rollout.

## 0.4.0-beta.1

- Check a reviewed batch against the storefront with `kramkit:rewrite:verify`. Inspect approved redirect paths, rendered entity and store identity, and HTML canonical links. Compare two JSON reports before and after recovery or undo. A new public route marker is disabled by default.
- Select products by exact SKU in Admin and CLI. Apply locks and rechecks the reviewed assignments. SKU selections are recorded in batch history.
- Limit product audit queries to a window of website assignments and check straightforward gaps in groups. Continue from `next_after` even when a page checks zero products. Combine rewrite, category relation and product undo checks in a single locking read.
- **Upgrade impact** Require PHP cURL and DOM. Refresh generated code including proxies before using the new commands. No additional tables or indexes since 0.3.0-beta.3.

## 0.3.0-beta.3

- Coordinate native product imports with single and batch recovery. Imports share a database lock. Confirmed recovery requires exclusive access during its transaction. A busy recovery leaves the journal and rewrites unchanged.
- Track product undo rights by rewrite, product and store. Native replacement can retain the same rewrite ID and fields. An import that takes over a repaired route now prevents stale undo.
- **Upgrade impact** Open product repairs from earlier builds remain visible but cannot be undone automatically. Reconcile them before upgrading. Stop old writers, run the schema and data upgrade, and restart workers with the new code. Reserve one extra database connection per active product import.
- Added tests for overlapping writes, scope, lost coordination, failed imports and rollback of undo rights.

## 0.3.0-beta.2

- Added nonunique catalog varchar indexes for scoped URL key and path searches. Schedule the schema upgrade outside imports and allow space for both indexes.
- Load selected products together and acquire their entity, website and URL attribute locks in groups. Recheck candidate owners using Magento's store and website rules.
- Preserved the 100-ID review limit, journal format, route verification, atomic rollback and guarded undo.
- Added integration coverage for competing owners, store overrides, database collation, changes after approval and edited rows.

## 0.3.0-beta.1

- Added scoped Admin and CLI previews, apply and undo for up to 100 product, category or CMS IDs. Added exclusions and approval for suffix-free catalog routes.
- Added a persistent batch journal, a 30-minute approval window, separate Admin permissions and actor history. Retained the original single-product journal and commands.
- Added ownership checks for alternate direct targets, reserved paths, store-specific CMS overrides and category ancestry.
- Revalidate reviewed routes in a transaction, verify Magento lookup, invalidate entity cache tags after commit and stop undo on conflicting edits.

## 0.1.0-alpha.1

- Added read-only store view audits for product and category routes and redirect chains in Admin and CLI.
- Added confirmation-based direct product rewrite insertion, verification, history and guarded undo.
