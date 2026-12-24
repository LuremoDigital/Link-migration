<p align="center">
  <img src="https://pluginicons.craft-cdn.com/link-migratorzuwfzbrttedlcmkdcazsbclpilqiqkbhpuht.svg?1784221213" width="120" alt="Link Migrator icon">
</p>

<h1 align="center">Link Migrator</h1>

<p align="center">
  Migrate Verbb Hyper or Typed Link Field fields and content to Craft CMS native Link fields — safely, in stages, from the CLI.
</p>

<p align="center">
  <a href="https://plugins.craftcms.com/link-migrator"><img src="https://img.shields.io/badge/Craft%20Plugin%20Store-link--migrator-E5422B.svg" alt="Craft Plugin Store"></a>
  <img src="https://img.shields.io/badge/Craft%20CMS-5.x-E5422B.svg" alt="Craft CMS 5.x">
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4.svg" alt="PHP 8.2+">
  <img src="https://img.shields.io/badge/edition-Free-0EA5E9.svg" alt="Free edition">
  <img src="https://img.shields.io/badge/license-MIT-0F172A.svg" alt="MIT license">
</p>

---

**Link Migrator** gives Craft teams one guided command to move from [Verbb Hyper](https://plugins.craftcms.com/hyper) or [Typed Link Field](https://plugins.craftcms.com/typedlinkfield) to Craft's native Link field. It checks your fields, adds native fields beside them, copies and verifies the content, lists the template lines that need a change, and switches over when everything is ready.

The original Hyper fields and values remain intact throughout the migration. Nothing is written without your confirmation, and every write leaves a report. For scripts and CI, each stage is also available as a separate command.

Link Migrator is an independent product and is not affiliated with Verbb. Hyper is a plugin by Verbb.

## Features

- **One command**: `php craft link-migrator` asks before each step, and continues where you left off.
- **Keep your template handles**: `entry.ctaLink` keeps working after the switch, now with the native link.
- **CLI only**: use the guide in a terminal, or the separate commands in CI and deployment scripts.
- **Audit before writing**: inspect Hyper and Typed Link fields, supported mappings, lossy cases, and template API mismatches.
- **Keep source data intact**: prepare parallel native Link fields instead of replacing Hyper fields in place.
- **Migrate safely**: process content in batches, resume interrupted runs, and optionally back up each source value.
- **Verify before cutover**: re-read migrated content and refuse finalization while non-empty source values remain unverified.
- **Review template impact**: find common Hyper- and Typed-Link-only properties and methods that need updating.
- **Track every run**: write human-readable logs and JSON reports to Craft's runtime storage.
- **Automate safely**: use dry runs, explicit write confirmation, and reports in deployment scripts.

## Requirements

- PHP 8.2+
- Craft CMS 5.3+
- Each source plugin installed and enabled until preparation, content migration, and finalization are complete
- Craft CMS 5.6+ recommended for the full native Link advanced-field set

## Installation

Install Link Migrator from the Craft Plugin Store or use Composer:

```bash
composer require luremo/craft-link-migrator
php craft plugin/install link-migrator
```

Link Migrator is free to use, with every feature included and no edition split.

## Migrate a Site

Keep Hyper or Typed Link Field installed and commit your current `config/project`. Then run:

```bash
php craft link-migrator
```

The guide goes through five steps. It explains each one and asks before it writes anything:

1. **Check**: shows each source field and what still has to happen to it.
2. **Add the native fields**: places a native Link field beside each source field. It offers a database backup before the first change. Editors keep using the source field until the switch; the native one is labeled “new, not in use yet”.
3. **Copy the content**: shows how many links it will copy, copies them, and reads every one back. Links that cannot be copied are listed with the entry and a link to edit it.
4. **Check your templates**: lists the lines that use something a native link does not have.
5. **Switch over**: removes the source fields from the field layouts. The native field takes over the old handle, so `entry.ctaLink` keeps working. If your templates already use `entry.ctaLinkNative`, that handle stays instead.

You can stop at any question and run the same command again later. It works out from the site itself where you left off. A field with links that cannot be copied does not hold up the other fields.

Use `--field=ctaLink` to migrate one field. Without an interactive terminal, the command changes nothing and only shows how far each field is.

### More than one environment

Fields are changed in one environment, usually your local one, and content is copied in each of them. The guide recognizes which of the two it is in.

1. Locally, run `php craft link-migrator`. After the content is copied, answer `todo` when it asks about other environments. Commit `config/project` and deploy it. Leave your templates as they are.
2. In every other environment, run `php craft project-config/apply` and then `php craft link-migrator`, until it says that the environment is ready.
3. Locally, run `php craft link-migrator` again and answer `done`. Change your templates and switch over.
4. Commit `config/project` together with the template changes, deploy, and run `php craft project-config/apply`.

Do not deploy the switch before the content is copied everywhere. If that happens, the guide reports it in the environment that was too late and explains how to go back.

## Separate Commands for Scripts and CI

The guide uses the same steps as these commands, so you can combine them. Back up the database and project config first, and inspect each generated report before proceeding.

```bash
# 1. Audit is read-only. Fix or explicitly accept anything in its report.
php craft link-migrator/migrate/audit
php craft link-migrator/migrate/mismatches

# 2. Preview, then create native Link fields beside the source fields.
php craft link-migrator/migrate/prepare-fields --dry-run=1
php craft link-migrator/migrate/prepare-fields --force=1

# 3. Preview, then copy and verify content. Backups are written only by
#    the non-dry run.
php craft link-migrator/migrate/content --dry-run=1
php craft link-migrator/migrate/content --force=1 --create-backup=1 --batch-size=100
php craft link-migrator/migrate/status

# 4. Update templates for native Link values, then scan again. A non-zero
#    exit from mismatches means potential changes were found and must be reviewed.
php craft link-migrator/migrate/mismatches

# 5. Preview, then remove source fields from layouts.
php craft link-migrator/migrate/finalize --dry-run=1
php craft link-migrator/migrate/finalize --force=1 --acknowledge-mismatches=1 --keep-handles=1
```

`audit`, `status`, and `mismatches` do not change fields, content, or migration mappings. `mismatches` intentionally exits non-zero when it finds potential source Link API usage. Every non-dry-run write command requires `--force=1`; `finalize` additionally requires `--acknowledge-mismatches=1` when the scanner finds mismatches. A successful `content` run can still return non-zero for warnings, so resolve its report before finalizing.

A link to a deleted element does not hold up the migration. It is copied with its text and has no URL, just like the source link. The report counts these links under `deadLinks`. Check `entry.ctaLink.url` in your templates before you show the link, because `.label` still returns the text.

With `--keep-handles=1`, `finalize` gives each native field the handle of its source field in the field layouts, as the guide does. Without it, templates must change from `entry.ctaLink` to `entry.ctaLinkNative`. The mismatch scanner does not report that change.

### Migrate one field

Pass the source Hyper field handle to every stage:

```bash
php craft link-migrator/migrate/audit --field=ctaLink
php craft link-migrator/migrate/prepare-fields --field=ctaLink --force=1
php craft link-migrator/migrate/content --field=ctaLink --force=1 --create-backup=1
php craft link-migrator/migrate/status --field=ctaLink
php craft link-migrator/migrate/finalize --field=ctaLink --force=1 --acknowledge-mismatches=1 --keep-handles=1
```

### Multi-environment deployment

`prepare-fields` and `finalize` change field definitions and layouts, so run them only in the environment that authors project config. Commit and deploy the resulting project-config changes. Content and the plugin's mapping state are database data, so run `adopt-prepared` and `content` in every deployed environment.

```bash
# 1. In the project-config authoring environment: prepare fields and migrate
#    its local content. Commit the generated project-config changes.
php craft link-migrator/migrate/prepare-fields --force=1
php craft link-migrator/migrate/content --force=1 --create-backup=1
php craft link-migrator/migrate/status

# 2. First deploy: apply the prepared-field project config everywhere, but
#    keep templates rendering Hyper fields. On each downstream environment:
php craft project-config/apply
php craft link-migrator/migrate/adopt-prepared --dry-run=1
php craft link-migrator/migrate/adopt-prepared --force=1
php craft link-migrator/migrate/content --dry-run=1
php craft link-migrator/migrate/content --force=1 --create-backup=1
php craft link-migrator/migrate/status

# 3. Only after every environment's content is verified: update templates in
#    the authoring environment, then finalize and commit its project config.
php craft link-migrator/migrate/mismatches
php craft link-migrator/migrate/finalize --dry-run=1
php craft link-migrator/migrate/finalize --force=1 --acknowledge-mismatches=1 --keep-handles=1

# 4. Second deploy: deploy the finalized project config and native-Link
#    template changes together.
php craft project-config/apply
```

`adopt-prepared` records the mapping for a deployed native field without changing fields or layouts, so it can run where `allowAdminChanges` is disabled. It expects `<sourceHandle>Native`; use `--field` and `--target` for a different handle. Do not deploy the final layout change until content is verified everywhere: project-config application cannot perform that per-environment verification for you.

## How the Migration Works

| Stage | What it does | Writes data? |
| --- | --- | :---: |
| `audit` | Discovers Hyper and Typed Link Field sources, mapping support, code references, and likely API mismatches. | No |
| `prepare-fields` | Creates native Link fields, places them beside their source fields in layouts, and records the mappings. | Yes |
| `adopt-prepared` | Records mappings for native Link fields that arrived through deployed project config, without creating fields. | Plugin state only |
| `content` | Copies supported values into prepared native fields and verifies saved values. | Yes |
| `status` | Shows each field's phase, target handle, and migration counters. | No |
| `finalize` | Reconciles live content, then removes source fields from layouts when every value is ready. | Yes |

`prepare-fields`, `adopt-prepared`, `content`, and `finalize` refuse CLI writes unless `--force=1` is present. `prepare-fields` and `finalize` write field layouts to the project config as well as the database, so they need an environment where `allowAdminChanges` is enabled. If template mismatches are found, finalization also requires `--acknowledge-mismatches=1` after you have reviewed and accepted the template impact. Dry runs do not write field mappings, migration state, project config, or content.

Finalization does not delete source fields. It removes them from field layouts and leaves the prepared native Link fields in place. The old values stay in the database until the content of an entry is edited, because Craft then drops the values of fields that are no longer in its layout. Use your database backup if you need them after that.

## Supported Mappings

Typed Link Field support applies when its plugin is installed and enabled: `url`, `email`, `tel`, `entry`, `asset`, and `category` migrate to their matching native Link types. Typed `custom` values migrate as native URLs only when the custom type is enabled and the prepared native URL configuration accepts the normalized value. Root-relative URLs, anchors, and custom schemes are enabled only when Typed Link has custom validation disabled and the installed Craft version supports the matching setting; stale disabled custom settings never broaden native input. Missing query prefixes normalize to `?`, while an unrepresentable suffix is stripped without discarding the link. Custom/default text, target, automatic `noopener noreferrer`, title, ARIA label, query suffixes, and valid element-source restrictions are retained where the prepared target supports them. Typed Link's custom-text required/max-length constraints have no native equivalent and are reported as lossy. Stripped attributes produce per-element warnings and optional backups, and block readiness. Unknown enabled types, explicit-empty element sources, and entirely stale element-source restrictions refuse prepare rather than broadening access. `site`, `user`, Commerce/event, and other registered Typed Link types are skipped with their complete hydrated source payload retained in an optional backup.

| Hyper type | Native Link type | Support |
| --- | --- | --- |
| URL | URL | Full |
| Entry | Entry | Full |
| Asset | Asset | Full |
| Category | Category | Full |
| Email | Email | Full |
| Phone | Phone (`tel`) | Full |
| Custom or plugin type | URL when a scalar URL is available | Partial; review required |

The migration also carries over label/text, target/new-tab behavior, URL suffix, title, ARIA label, class, ID, and `rel` where the installed Craft version supports them. Hyper custom attributes named `title`, `aria-label`, `class`, `id`, `rel`, `target` (only `_blank`) or `download` move to the matching native setting; for `download`, enable **Download** under the Advanced Fields of the native field first. Prepared target handles default to `<sourceHandle>Native`.

### Unsupported or lossy cases

- Hyper fields that allow multiple links
- Fields that are used more than once in the same field layout
- Embed-only data
- SMS links, because Craft's native Link field has no SMS type
- User, site, or plugin-specific link types without a native equivalent
- Custom fields attached to Hyper link types
- Other custom attributes on Hyper links, such as `data-*`, and values that Craft would change, such as the class `md:flex`. The link is copied and the attributes are reported by name. They hold up `finalize` until you remove them from the Hyper link. In old revisions they do not: the report lists those links under `revisionLosses`, and the attributes are missing if someone restores such a revision

Unsupported values are skipped and reported. Custom link data is included in optional backups but is not converted into native Link data.

## Template Impact

Source and native Link values do not expose the same Twig and PHP APIs. Run the scanner before finalizing:

```bash
php craft link-migrator/migrate/mismatches
```

The command exits non-zero when it finds likely mismatches, making it useful in CI and deployment checklists. Source-only API names are scoped to audited field handles and simple Twig/PHP aliases, so unrelated application methods do not block finalization. Native no-argument `getLink()`, `getElement()`, and `getUrl()` calls are left alone.

An empty native link is `null`, while Hyper returns an object. Where a link can be empty, use `{% if entry.ctaLink.url ?? null %}` around it.

Common changes include:

| Source API | Native Link |
| --- | --- |
| `.text` or `.linkText` | Usually `.label`; review source fallback behaviour |
| `linkValue` | `.value` or `.url` |
| Typed Link `customText` | `.label` |
| Typed Link `getCustomText()`, `getDefaultText()`, `getText()`, `getIntrinsicText()` | Review custom/intrinsic/default/fallback precedence explicitly; `.label` is not always equivalent |
| Typed Link `customQuery` | `.urlSuffix` |
| Typed Link `linkedId`, `linkedTitle`, `linkedUrl` | `.element`, `.value`, `.label`, or `.url` as appropriate |
| Typed Link `linkedSiteId`, `getSiteId()`, cross-site helpers | `.element.siteId`; the link keeps pointing to the same site |
| `getElement()` | `.element`; remove Typed Link’s `ignoreStatus` argument |
| `hasElement()` | Check `.element` directly |
| Typed Link `getRawLinkAttributes()` / `getLinkAttributes()` | `.attributes` on Craft 5.9+, or map attributes manually; merge passed overrides explicitly |
| Typed Link `getUrl(options)` | `.url`, with URL modifications handled explicitly |
| Typed Link setting and empty-state helpers, including Twig getter properties | Read the native value/owner element directly |
| Hyper link classes | Short type handles such as `entry`, `asset`, or `url` |
| `getLink()` with source-specific arguments, `getHtml()`, `getData()` | Render or map explicitly |

The scanner is a guide, not proof that every integration is compatible. GraphQL output also changes, so review template integrations before migrating production content.

## Reports, Backups, and State

Audit, mismatch, prepare, content, and finalize runs each write a JSON report and log file to:

```text
storage/runtime/link-migrator/
```

With `--create-backup=1`, content migration writes per-element source payloads to:

```text
storage/runtime/link-migrator/backups/
```

Resumable per-element state is stored in `{{%linkmigrator_migrations}}`. Prepared source-to-target mappings are stored in `{{%linkmigrator_fieldmappings}}` only after `prepare-fields` or `adopt-prepared` writes them. Audit and status remain read-only.

Use the informational summary at any time:

```bash
php craft link-migrator/migrate/rollback-info
```

This reports migrated, skipped, warning, error, and backup counts. It does not restore content automatically.

## Safety Checklist

- Back up the database and project config before every non-dry run.
- Review audit warnings, unsupported fields, and mismatch results before continuing.
- Keep Hyper or Typed Link Field installed and enabled until reports are clean, templates are updated, and finalization has succeeded.
- Run content migration in each environment because Craft content is environment-specific.
- Verify the site and templates before removing Hyper from the project.

## Support

- **Bug reports:** [GitHub Issues](https://github.com/LuremoDigital/Link-migration/issues). Include Craft, PHP, source-plugin versions, and the relevant JSON report.
- **Changelog:** [CHANGELOG.md](CHANGELOG.md)
- **Template migration guide:** [docs/TEMPLATE-IMPACT.md](docs/TEMPLATE-IMPACT.md)
- **Plugin Store description:** [docs/plugin-store-description.md](docs/plugin-store-description.md)

## License

Link Migrator is released under the [MIT License](LICENSE.txt).

<p align="center">Built by <a href="https://github.com/LuremoDigital">Luremo</a> for the Craft CMS community.</p>
