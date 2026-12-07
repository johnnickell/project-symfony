# Doctrine ORM XML mappings

These XML mappings describe the existing account User, Role and Permission tables. They are not the full
account schema. The repositories read scalar projections to preserve raw values, including subsecond timestamps
and JSON membership, before reconstructing released aggregates. They do not use the EntityManager's identity map
for permission decisions or expected-state checks.

Check the mappings with `./bin/console --env=local doctrine:schema:validate --skip-sync`. Do not run ORM schema
update or use its schema diff as a migration: the mappings do not own the claims, reference fences, or other
DBAL tables. Keep schema changes in explicit [Doctrine migrations](../migrations/).
