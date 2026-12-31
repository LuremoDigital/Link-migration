# Changelog

## 2.2.0 - 2026-12-31

### Added

- When all fields are switched over, the guide thanks you and links to the page where you can leave a review on the Craft Plugin Store.

## 2.1.0 - 2026-12-29

### Added

- When something needs manual work, the guide now writes a prompt for a coding agent, such as Claude Code or Cursor, and shows the line to paste. The prompt is `storage/runtime/link-migrator/agent-prompt.md`. It has only the tasks that apply to your site: links that hold up their field, template lines, fields that are skipped, and errors. It has no content from your site, and it tells the agent to leave the switch-over to you.
- Link Migrator now also migrates [Linkit](https://plugins.craftcms.com/linkit) fields. URL, email, phone, entry, asset and category links move to the same native type, and Twitter, Facebook, Instagram and LinkedIn links become URL links. Links to users, and links that start with an alias such as `@web`, hold up their field. The template scan finds what Linkit links have and native links do not, including `{{ entry.ctaLink|raw }}`, which prints a whole `<a>` tag in Linkit.
- Links to Commerce products are now copied as product links, on Commerce 5.1 or later, for Hyper, Typed Link and Linkit. They keep the site they point to, and a link to a deleted product is copied like any other dead link. Before, they held up their field. Which product types can be chosen is kept. If the field was prepared by an earlier version, turn on **Product** in the settings of the native field and run `migrate/content` again.
- SMS links in Hyper fields are now copied as SMS links, on Craft 5.7 or later. Before, they held up their field. Hyper keeps them in a URL type, as an address that starts with `sms:`. If that type is named “SMS”, the native field gets the SMS type too. Otherwise, or if the field was prepared by an earlier version, turn on **SMS** in the settings of the native field and run `migrate/content` again.

### Changed

- Some messages said “Hyper” for fields of any source plugin. They now say “source”.

### Fixed

- Limits on which sections, volumes or category groups can be chosen in a Hyper field are now kept. Before, the native field allowed all of them, without a warning. A native field that an earlier version prepared does not change: set the limit yourself in its settings, for example under **Entry Sources**. If the limit only names sources that do not exist anymore, the audit now refuses the field, as it does for other source plugins. A condition for which elements can be chosen has no place in a native field, and now gives a warning.
- A Hyper link with something in its custom fields, but no destination and no text, is no longer skipped as an empty value. Craft cannot store it, so the data was lost without a warning. It now gives a warning and holds up its field. Switches that are off and fields that still have their default do not count, because Hyper also stores those for a link that nobody filled in. In old revisions such a link does not hold up the field: the report lists the custom fields under `revisionLosses`, and the guide names them before you confirm. `finalize` also refuses fields that an earlier version marked as ready if they still have such a link.
- A space in the URL of a Hyper link or Typed Link now becomes `%20`. Before, Craft made it a `+`, so the link could lead to another address, without a warning. The same goes for a space in the subject of a `mailto:` address, and on some Craft versions for phone numbers, where it becomes a `-`. Run `migrate/content` again to correct fields that are not finalized yet. In a field that is already finalized, look for a `+` in its links.
- A field that already has a native field is no longer refused when all sources it allows are gone. Before, a Typed Link field could get stuck halfway through its migration. It now gives a warning, and the native field keeps its own settings.
- The guide now recommends to remove all old revisions only if a link in one of them holds up its field and nothing else can solve it. Before, it also did so for problems that an update, a field setting or a retry solves.
- For a link in an old revision of something in the trash, the guide no longer recommends to remove all old revisions. Craft skips those, so the field stayed held up. The guide now says to delete the item permanently or to restore it.
- The guide no longer stops with “Invalid section ID” if a link that holds up its field is in a nested entry of a deleted section, or “Invalid category group ID” for a deleted category group. It now lists that place, and says that Craft deletes it for good after a while.
- The template scan now also finds `.newWindow` of Hyper links.
- Hyper links whose custom fields are all empty no longer hold up their field. A switch that is off or a number `0` still counts as filled, because an editor can have chosen it.
- Typed Link fields that allow all link types, the default of Typed Link Field, can now be migrated. Before, the audit refused them with “Typed Link enabled link types could not be determined”.
- A Typed Link field that also allows a type without a native equivalent, such as `user` or `site`, is no longer refused as a whole. Like in a Hyper field, only an actual link of such a type holds up the field. A field that allows nothing else is still refused.

## 2.0.0 - 2026-12-24

### Added

- `php craft link-migrator` guides you through the whole migration. It asks before each write, offers a database backup, lists links that need attention with the entry they are in, and continues where you left off when you run it again. It recognizes whether fields can be changed in the current environment or arrive through deployed project config. Without an interactive terminal it changes nothing and only shows how far each field is. All `link-migrator/migrate` commands still work.
- `finalize --keep-handles=1` gives each native field the handle of its source field in the field layouts, so templates can keep using `entry.ctaLink`. The guide does this by default. Without the option, `finalize` leaves the handles as they were.

### Changed

- Link Migrator now needs Craft 5.5 or later. On Craft 5.3 and 5.4 no link was ever copied: `content` left the native fields empty, and `finalize` refused them.
- `finalize` now fails where `allowAdminChanges` is disabled. Before, it changed the field layouts in that database only.
- A native field now takes over the width, tip, warning and conditions of its source field in the layout, besides the label, instructions and required setting.
- Until `finalize`, the label of the native field ends in “(new, not in use yet)”, so editors can tell the two fields apart.
- A field that is used more than once in the same layout is now reported by the audit as unsupported, instead of failing on every entry with “Prepared target field is missing from the element field layout”.
- On Craft 5.6 and later, `content` no longer makes Craft store a new revision of each entry it saves, unless the entry has none yet. Craft leaves native links to deleted elements out of new revisions, which could keep a field from being finalized.
- `content` no longer rewrites a value that already matches its source, such as one in a revision that Craft made during an earlier run.
- Expanded mismatch scanning across Typed Link Field’s documented method and Twig getter-property API. Source-only matches are scoped to audited fields and simple aliases, portable no-argument native calls are ignored, and guidance retains text fallback, attribute override, and lossy cross-site semantics.

### Fixed

- A link to a deleted element no longer holds up the migration, and no longer loses its text. It is copied as it is: a native link to a deleted element has no URL, just like the source link. The report counts these links under `deadLinks`, and the guide lists the ones you can repair.
- `prepare-fields` and `finalize` now save field layouts in the project config. Before, they changed only the database, so deployed environments never got the native fields in their layouts. If you ran `prepare-fields` with an earlier version, run it again before you deploy.
- On multi-site installs, links to entries, assets and categories now keep the site they point to. Before, every site linked to the element in the primary site, without a warning. Run `migrate/content` again to correct fields that are not finalized yet. A link to an element in another site no longer blocks finalization.
- `mismatches` no longer reports the source fields in `config/project`. Before, a Hyper field with its own link types always gave mismatches that no template change could solve.
- `mismatches` also finds fields by the handle that a field layout gives them, and scans the `@templates` folder when it is not in the project root.
- `prepare-fields` and `finalize` now report a field layout that cannot be saved. Before, `finalize` could mark such a field as finalized.
- Hyper 3 fields that use a shared Link Type Config, the default for new fields, are now audited and prepared with the link types of that config instead of being refused with “Hyper field has no enabled link types”.
- Content migration now recognizes the link type of values saved or loaded by Hyper 3. Before, URL links gave a warning that kept their field from `readyToFinalize`, and entry, asset, category, email and phone links were skipped with an “Unsupported Hyper link type” warning. If you ran `migrate/content` on Hyper 3 with an earlier version, run it again.
- `content` now copies URL, email and phone links on Craft 5.5.0 to 5.9.4. Before, each of them gave the error “Call to private method craft\fields\Link::types()”, and their field could not be finalized.
- On Craft 5.5, Hyper links that open in a new tab keep doing so. Before, `prepare-fields` left that setting of the native field off, and it was lost without a warning. For a field that an earlier version prepared, `content` now asks you to turn it on.
- Before Craft 5.6, the audit and the guide now name the settings of Hyper links that Craft cannot store, such as the title and ARIA label. Before, they were lost without a word.
- A Hyper 3 link that does not store whether it opens in a new tab, such as one that was imported, now follows the default of its field, as it does in Hyper. Before, the native link always opened in the same tab.
- The title and ARIA label of Hyper links are no longer lost. Run `migrate/content` again to add them to fields that are not finalized yet. A native field prepared by an earlier version needs **ARIA Label** enabled under its Advanced Fields first; until then, links that have one give a warning.
- Custom attributes on Hyper links are no longer dropped without a warning. `title`, `aria-label`, `class`, `id`, `rel`, `target="_blank"` and `download` move to the matching setting of the native link; `download` needs **Download** enabled under the Advanced Fields of the native field. Other attributes, such as `data-*`, give a warning that names them and keep their field from being finalized until they are removed from the Hyper link. In old revisions, which nobody can edit, they do not hold up the field: the report lists them under `revisionLosses`, and the guide names them before you confirm. Run `migrate/content` again for fields that are not finalized yet.
- A link with a text but no destination, such as one of Hyper's Passive type, is no longer skipped as an empty value. Craft cannot store such a link, so its text was lost without a warning. It now gives a warning and keeps its field from being finalized until you give the link a destination or clear it. In old revisions it does not hold up the field: the report lists the texts under `revisionTexts`, and the guide shows them before you confirm. `finalize` also refuses fields that an earlier version marked as ready if they still have such a link.
- Typed Links to deleted elements are no longer treated as empty. Before, `content` skipped them without a warning, and saving the entry also cleared them in the source field. `content` no longer changes any stored Typed Link value. A link to an element in the trash is now copied with its text. If the element was deleted for good, only the text is left, and the link is reported like any other link without a destination. Links that an earlier version cleared can only be found in a database backup.
- A Typed Link in a field that does not allow links to other sites now keeps pointing to the site of its own entry. Typed Link ignores a stored site then, such as one left by its upgrade from version 1, but `content` used it and could link to the wrong site. Run `migrate/content` again to correct fields that are not finalized yet.
- Emoji in the texts of Typed Links are no longer copied as HTML entities, such as `&#x1f680;`. Run `migrate/content` again to correct fields that are not finalized yet.
- The guide now recommends `php craft utils/prune-revisions --max-revisions=0`. Without the option, Craft asks how many revisions to keep and suggests `maxRevisions`, so the revision with the problem usually stayed.
- The warning for SMS links no longer says that Craft has no SMS link type. Craft has one since 5.7, but Link Migrator does not convert SMS links.
- `mismatches` and the guide now name `tel` instead of `phone` as the native type for Hyper phone links.
- `content` now copies a link again when only its text, new-tab setting or another attribute changed in the source field, and `finalize` checks these too. Before, both only compared the type and destination, so such a change was lost without a warning. Changes made by hand in the native field before the switch are replaced by the source link.
- A Hyper link that is cleared after it was copied is now cleared in the native field as well. Before, the old link came back after the switch. For Typed Link, `content` gives a warning instead. A native link that was filled in by hand is left alone. So is one whose source value is gone because the entry was saved while the source field was not in its layout.
- A Hyper text, new-tab setting, URL suffix or class that the native field cannot store now gives a warning. Before, only the title, ARIA label and custom attributes did, and the rest was dropped without one.
- A link to a draft is now copied as a link to its published element. Before, the native link had no URL.
- Hyper fields are now also found while Hyper is disabled or not installed. Before, the audit found no fields then, as if everything was finished.
- Publishing an older draft no longer puts its copied link over a newer link in the entry. Drafts only count the native link as changed when their source link was changed.
- A native field is now recognized by its UID. Before, another field that got the handle of a deleted native field could be filled with links.
- A native field that you renamed to the handle of its deleted source field is no longer taken for a source field. Before, migrating it again replaced it with a new, empty field in the layouts.
- When `prepare-fields` fails on a field layout, running it again continues with the same native field. Before, it added a second one, such as `ctaLinkNative2`.
- A Hyper link with an empty destination and no text is now treated as empty, instead of giving a warning. This includes the `[null]` that Hyper 2 stores when an editor clears an entry, asset or category link.
- A field no longer counts as ready when a later `content` run fails.
- A field that is also used inside the links of a Hyper field, or inside the blocks of a Vizy field, is now reported by the audit as unsupported. Before, `content` did not find the links stored there, called the field ready, and `finalize` removed it.
- `finalize` now checks every field layout before it saves the first one, so an invalid layout no longer leaves a field switched over in only some of its layouts.
- `finalize` checks a field again when its source field is back in a field layout after the switch. Before, it reported such a field as finalized without looking at its links.
- A dry run of `content` now counts links that can only be copied in part as warnings, also when they were copied before. Like a real run, it then returns a non-zero exit code.
- On multi-site installs, the first `migrate/content` no longer reports “Native Link target does not match the current Hyper value” for revisions that Craft creates during the run.

## 1.5.0 - 2026-08-17

### Changed

- Removed the Control Panel wizard. Link Migrator now exposes its staged migration workflow through CLI commands only.
- Added staged migration support for Typed Link Field (`lenz\\linkfield` and legacy `typedlinkfield`) sources. Audit detects fields without loading their PHP class; content migration requires the source plugin to remain installed and enabled. URL, email, phone, asset, category, entry, and valid custom URL values migrate to native Link fields, with source restrictions and supported editor attributes retained. Unsupported or unsafe values are reported and preserved by optional backups.
- Hardened Typed Link and Hyper migration integrity: prepared native settings now normalize and validate every scalar value, unknown enabled types and explicit-empty element sources refuse preparation, stale disabled custom settings cannot broaden URL inputs, lossy attributes warn and block readiness, default text and automatic noreferrer settings are retained where supported, warning backups remain discoverable, query suffixes normalize without discarding the link, and expanded source-API scanning gates finalization.

## 1.1.0 - 2026-08-17

### Added

- `link-migrator/migrate/adopt-prepared` CLI command: records source-to-target mappings for native Link fields that arrived through deployed project config, enabling the local prepare → deploy YAML → migrate content per environment workflow. Supports `--dry-run=1`, requires `--force=1` to write, and accepts `--field` with `--target` for non-convention handles. Refuses to guess between multiple candidate handles, warns when the matched field does not allow the mapped link types, and exits non-zero when nothing was adopted or previously recorded.
- README section on multi-environment deployment covering the two-deploy workflow and its ordering requirements.

### Fixed

- Finalization now compares live content directly instead of trusting a persisted readiness phase.
- Reconciliation recognizes Craft's stored entry/category references and `mailto:`/`tel:` values, preventing valid migrations from being blocked at cutover.

## 1.0.0 - 2026-07-09

### Added

- Initial release of Link Migrator for Craft CMS 5.
- Plugin Store description covering the staged workflow, safety controls, supported link types, template checks, and CLI usage.
- Staged migration workflow from Verbb Hyper to Craft's native Link field: audit, prepare-fields, content, and finalize.
- Control Panel wizard with per-field workflow status (admin-only).
- CLI commands with dry-run support; write commands require `--force=1`.
- Fresh content reconciliation gating finalize — cutover is refused while any non-empty source value is unverified.
- Template mismatch scanner (`migrate/mismatches`) with a finalize acknowledgement gate.
- Resumable migration state keyed by source field UID, with JSON/log reports and optional per-element backups.
