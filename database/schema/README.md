# Doctrine ORM XML mappings

This directory is configured for XML mappings of `App\Adapter\Account\Persistence` types. It does not yet
contain mappings: the account repositories still use DBAL. Store schema changes in explicit
[Doctrine migrations](../migrations/), not SQL snapshots or automatic ORM schema updates.
