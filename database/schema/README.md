# Doctrine ORM XML mappings

The mappings describe the existing account records, not the full MySQL schema. The repositories read live scalar
projections instead of reusing Doctrine's identity map. The projections preserve stored values such as UTC
microseconds, JSON membership and credential digests before reconstituting package aggregates. Repositories use
pessimistic ORM queries for existing User, grant and session row locks. Fenced DQL writes execute immediately so
the next read in the transaction sees them. The account unit of work owns ORM flush and commit.

Active sessions and the User, Role and Permission catalogs use separate count and page queries, with the same
filter and stable ordering. Empty pages retain the filtered total. Concurrent writes can briefly change the count
between reads; it cannot be lower than the number of rows returned, as required by the package result type.
These pages do not authorize writes.

The grant scheduler uses mapped queries for bounded due and expiry scans. Its `CANONICAL_EMAIL` DQL expression
keeps MySQL's binary comparison against the stored delivery address: plain `LOWER` on a `VARBINARY` column does
not fold ASCII uppercase. The repository does not claim work while scanning.

Check the mappings with `./bin/console --env=local doctrine:schema:validate --skip-sync`. Do not run ORM schema
update or use its schema diff as a migration. Keep schema changes in explicit [Doctrine migrations](../migrations/).

## Where we keep DBAL

| Operation | Why DBAL remains |
| --- | --- |
| Catalog fence | One locking statement confirms both the singleton and MySQL `READ COMMITTED` before checking live references. A mapped row lock by itself cannot verify the session isolation level. |
| User, Role and Permission membership checks | MySQL JSON containment checks exact IDs in existing JSON arrays without reading and filtering the whole catalog. DQL has no native JSON containment operator. The catalog lock still serializes protected checks and mutations. |
| User, email claim, Role incarnation, Role and Permission insertion | The claims, dependent rows and conflict outcomes must be visible in the existing catalog or User transaction. User creation needs its row before the FK claim, and role creation couples the incarnation and unique name under a savepoint. Managed bootstrap reads definitions again before commit. DQL has no insert; deferred `persist()` would move failure detection or same-transaction visibility past those checks. |
| Session start and digest insertion | Start inserts the owning session before its index entry. Rotation must reserve the new unique digest before changing authority and return `false` on collision. A deferred insert would discover the collision at flush, too late for that outcome. |
| Grant generation insertion | A historical-ID or digest collision must return `false` before the transaction settles. The savepoint for replacement must undo predecessor terminalization on collision, even if the caller commits. DQL updates the predecessor immediately; the successor cannot wait for flush. |
| Audit evidence insert | Bootstrap initializes its managed catalog and audit inside its own DBAL reservation transaction. It does not flush Doctrine, and the package unit of work rejects nesting. An ORM insert deferred to flush would lose or delay those audit rows. The same append-only writer stays synchronous on the caller's connection for both bootstrap and normal account commands. |
| First-admin progress and audit correlation | Bootstrap owns a separate singleton reservation/confirmation sequence and the activation gate checks that persisted reservation. Its restricted evidence reads use exact MySQL JSON containment for correlation, without loading audit payloads. This task leaves the bootstrap transaction and its independently visible checkpoints in place. |
| Admission counters | Native upsert and row locks serialize the buckets on the independently committed admission connection. The account EntityManager must not enlist those writes in account rollback. |
