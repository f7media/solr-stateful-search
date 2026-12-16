# Upgrading

This is the extension's first public release. There is no previous public
version to upgrade from, and this file currently has nothing to report.

From the next release onward, this file records every change between
versions that needs action on the consuming site: a changed default, a
renamed or removed setting, a database migration, or a change to the wire
format (the PSR-14 events, the `data-latch-*` client attributes, the
`Http\Protocol` field names) that a site's own customisation relies on. See
`CHANGELOG.md` for the full, chronological list of additions, changes and
fixes.

Migrating a project-specific, in-house predecessor of this extension to the
published package is out of scope for this file: the wire format, database
schema and TypoScript namespace of this extension were not designed to be
compatible with any such predecessor.
