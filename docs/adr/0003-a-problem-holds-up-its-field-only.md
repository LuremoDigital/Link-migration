# A problem holds up its own field, and cannot be waved through

Some links cannot be copied in full, such as a link to a user, and `finalize` refuses a field with such a link. The guide keeps that promise: it has no “continue anyway” for unverified links. It shows which entry has the problem and offers to go on with the fields that are ready.

This is stricter than it could be. The problem can be in an old revision, which nobody can edit, so the only way out is to remove revisions with `php craft utils/prune-revisions`. We accept that for now, because an “accept this loss” option would weaken the one check that people rely on when they remove the source plugin.

There are three exceptions, all only in old revisions. Nobody can edit a revision, and the loss only shows if someone restores it. In a current entry or a draft, they still hold up the field.

- Custom attributes of a Hyper link, such as `data-track`. The link itself is copied, and the guide names the attributes before the copy is confirmed.
- A link with a text but no destination, such as one of Hyper's Passive type. Craft cannot store it, so nothing is copied. The guide shows the texts before the copy is confirmed.
- A Hyper link with something in its custom fields but no destination. Nothing is copied here either, and the guide names the custom fields.

A dead link is not a problem in this sense. A native link to a deleted element keeps its text and has no URL, which is what the source link does too. Copying it loses nothing, so the guide only mentions it.
