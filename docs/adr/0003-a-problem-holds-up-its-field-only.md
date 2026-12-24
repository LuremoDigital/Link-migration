# A problem holds up its own field, and cannot be waved through

Some links cannot be copied in full, such as an SMS link, and `finalize` refuses a field with such a link. The guide keeps that promise: it has no “continue anyway” for unverified links. It shows which entry has the problem and offers to go on with the fields that are ready.

This is stricter than it could be. The problem can be in an old revision, which nobody can edit, so the only way out is to remove revisions with `php craft utils/prune-revisions`. We accept that for now, because an “accept this loss” option would weaken the one check that people rely on when they remove the source plugin.

A dead link is not a problem in this sense. A native link to a deleted element keeps its text and has no URL, which is what the source link does too. Copying it loses nothing, so the guide only mentions it.
