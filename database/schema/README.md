# Doctrine ORM XML mappings

These XML mappings describe the existing account User, Role and Permission tables. They are not the full
account schema. The repositories read scalar projections to preserve raw values, including subsecond timestamps
and JSON membership, before reconstructing released aggregates. They do not use the EntityManager's identity map
for permission decisions or expected-state checks.

Check the mappings with `./bin/console --env=local doctrine:schema:validate --skip-sync`. Do not run ORM schema
update or use its schema diff as a migration: the mappings do not own the claims, reference fences, or other
DBAL tables. Keep schema changes in explicit [Doctrine migrations](../migrations/).

## Where we keep DBAL

The [User, Role and Permission repositories](../../src/Adapter/Persistence/Repository/Account/) use Doctrine
for ordinary mapped reads. Role and Permission updates and deletes use immediate DQL so later checks in the
same transaction see the change. The repositories do not flush or commit; `DoctrineUnitOfWork` owns both.
The remaining SQL serves a specific requirement:

| Adapter | Why SQL remains |
| --- | --- |
| `DoctrineUserRepository` | Resolve canonical email through the shared address-claim index, compare the complete stored User under a row lock, and couple replacement, claims, sessions and reset cancellation. MySQL JSON checks protect assignment references. |
| `DoctrineRoleRepository` and `DoctrinePermissionRepository` | Lock the catalog before exact-state and reference checks, preserve Role incarnation and normalized-name claims, and keep raw column comparisons. All three catalog pages read rows and totals from one SQL statement, including empty and out-of-range pages. |
| `DbalRefreshSessionRepository` | Lock and compare the stored revision; update the digest index in the same transaction. Read active pages with their totals and resolve current and spent credentials exactly. |
| `DbalActivationGrantRepository` and `DbalPasswordResetGrantRepository` | Fence the current generation under a User lock, match the exact expected state, preserve predecessor/successor atomicity and return bounded due or expired identities without claiming work. |
| `DbalAuditEvidenceRepository` | Insert package evidence on the caller's already active transaction without changing it. |
| `DbalFirstAdminProgress` | Serialize the one bootstrap reservation with the catalog fence and correlate the persisted steps with the exact audit records. |
| `DbalAccountAuthAttempts` | Serialize and commit admission buckets on the independent connection, even if the account operation later rolls back. |
