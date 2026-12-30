# Migration plan for review

No migration has run. Approval is required before database changes. Scope is the installer snapshot. Live schema drift, upgrade history and data quality remain unknown.

## Resolve names before generating migrations

| Original | Proposed destination | Reason |
|---|---|---|
| migrations | ci_migrations | Preserve version history as supplied, without adding a key. Reserve migrations for Laravel. |
| sessions | academic_sessions | Rewrite all academic FKs and queries. Keep Laravel sessions for browser state. |
| users | portal_users | Preserve legacy IDs, role, user_id and parent references. Reserve users for Laravel identities. |

Keep the other 193 names initially. Use an explicit, unique source-type and source-ID mapping for portal and staff authentication. Never merge by username alone. Inventory auth providers, account status, role grants and recovery paths before cutover. Do not copy legacy secrets into active credentials. Require supported password migration or reset and invalidate old tokens. Keep Sanctum token ownership distinct from portal IDs.

## Execution sequence after approval

1. Confirm the isolated target and effective config. Compare an authorized schema-only snapshot against the installer, including upgrade scripts, SQL mode, collations, defaults, zero dates, signedness and full-text compatibility. Review seed dependencies separately. Never run the installer against an existing database.
2. Rehearse on a disposable empty MySQL instance. Create Laravel infrastructure once. Generate legacy tables by the seven [verification waves](DATABASE_VERIFICATION.md#creation-waves), applying the name map and final DDL overlay. Preserve explicit integer sizes, nullability, timestamp behavior, comments and index definitions including custom_fields full-text. Avoid implicit bigint IDs. Defer charset changes until comparison and uniqueness tests pass.
3. Add all 232 named FKs with original actions after tables and supporting indexes exist. Load authorized records parent first in the same waves, preserving IDs. Checkpoint batches and reconcile counts before resuming. Recompute counters above imported maxima while respecting source high-water marks.
4. Reconcile implicit references separately. Load portal accounts and students before resolving family links. Report conflicting role links, missing parents, orphan enrollments and custom field owners as aggregate counts. Quarantine discrepancies for review without auto-deletion.
5. Compare normalized SHOW CREATE TABLE output to the mapped final schema. Check all keys, defaults, actions, counters, orphan counts, per-session totals, fee balances, attendance, permissions and login isolation. Require workflow sign-off and a tested restore before switching traffic.
6. For failed rehearsal discard only the isolated build after approval. Reverse dependencies by dropping FKs before tables in reverse wave order. For cutover freeze writes, snapshot and verify restore, reconcile final delta, then switch. On failure stop writes, reconcile post-switch changes and restore prior routing and verified state. MySQL DDL requires explicit recovery.

## Generated migration review — awaiting approval

Eight Laravel migrations dated 2026_12_23 follow the four existing framework migrations. See [all table mappings](MIGRATION_MANIFEST.md). Waves 1–7 create empty tables with local indexes and wave 8 adds named constraints. The three proposed renames above are implemented in the generated DDL. The identity bridge remains a proposal and has no invented table. No seeds or row imports are included.

The generator uses the frozen JSON, reviewed wave and counter lists, and the affiliation_no overlay. Run node tools/generate_migrations.mjs --check to compare committed files with generation in memory. Static checks cover ordered FK targets, reserved and duplicate names, counts and file drift. The generator assumes the current snapshot and unprefixed MySQL tables. Review again if configuration or installer inputs change.

The installer uses InnoDB and utf8mb3. Keep exact definitions including decimal scales, timestamp expressions and FULLTEXT. The 260 secondary indexes include two unique indexes. All 194 counters preserve the installer settings. No SQL runtime compatibility claim is made. Verify strict mode, available collations, identifier case and effective connection settings in a disposable rehearsal after approval.

**Recovery decision for review.** Generated down methods deliberately throw before dropping anything. This supersedes automatic reverse-order rollback for these waves. DDL can partially commit within a failed wave. Stop on failure and rebuild only a confirmed disposable target or restore a reviewed snapshot. Never use fresh, refresh or reset on a populated target. The guard cannot prevent direct drops. Restrict schema privileges separately.

**Release gate.** Original FK actions include cascading deletes into enrollment and other history. No destructive endpoint is implemented. Review the deletion policy in KNOWN_ISSUES.md before enabling writes. No operational accounts, roles, staff or students are populated.
