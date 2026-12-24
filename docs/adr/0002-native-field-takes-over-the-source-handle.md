# The native field takes over the source handle

After `finalize`, a link was only available as `entry.ctaLinkNative`, so every template that used `entry.ctaLink` broke, and the mismatch scanner did not report it. The guide now gives the native field the handle of the source field in each layout when it switches over. Craft stores this as a handle override on the layout element. Only lines that use something a native link does not have still need a change.

If the templates already use the native handle of a field, the guide leaves that handle alone. The `finalize` command only does it with `--keep-handles=1`, because existing scripts and templates count on the native handle.

## Considered Options

- Rename the field itself to the old handle. Two fields cannot share a handle, so the source field would have to be renamed or deleted first, and both should stay as they are until the migration is accepted.
- Rewrite the templates. Too many ways to write the same thing in Twig and PHP to do this safely.

## Consequences

The field itself keeps the handle `ctaLinkNative` under Settings → Fields, and shows up as `ctaLink` in the layouts.
