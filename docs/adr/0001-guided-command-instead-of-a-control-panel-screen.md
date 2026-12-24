# A guided command instead of a Control Panel screen

A migration took about ten commands with flags that had to be known, typed twice (`--dry-run=1`, then `--force=1`) and run in the right order. We made that one command, `php craft link-migrator`, which asks and explains. We did not bring back the Control Panel wizard that 2.0.0 removed.

The person who migrates also edits templates, commits project config and runs `project-config/apply`, so they are already in a terminal. Copying content on a large site takes longer than a web request, so a screen would need the queue and a second place that decides what may be written. On production, where the content has to be copied as well, the screen could not change fields anyway.

## Consequences

- The guide reads its progress from the site (mappings, layouts, project config) and stores none of its own. It can be mixed with the separate commands.
- The guide never writes without a terminal. Scripts use the separate commands, which keep their flags and exit codes.
