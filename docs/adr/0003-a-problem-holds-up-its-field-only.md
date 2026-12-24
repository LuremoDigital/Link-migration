# A problem holds up its own field, and cannot be waved through

A link to a deleted entry cannot be copied, and `finalize` refuses a field with such a link. The guide keeps that promise: it has no “continue anyway” for unverified links. It shows which entry has the problem and offers to go on with the fields that are ready.

This is stricter than it could be. The problem is often in an old revision, which nobody can edit, so the only way out is to remove revisions with `php craft utils/prune-revisions`. We accept that for now, because an “accept this loss” option would weaken the one check that people rely on when they remove the source plugin.
