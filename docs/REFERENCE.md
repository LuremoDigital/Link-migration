# Link Migrator reference

For a normal migration you do not need this page: run `php craft link-migrator` and follow the [README](../README.md). This page describes the separate commands for scripts and CI, and the details behind them.

- [Commands](#commands)
- [Options](#options)
- [One environment](#one-environment)
- [Several environments](#several-environments)
- [Link types and attributes](#link-types-and-attributes)
- [Template changes](#template-changes)
- [Reports, backups and state](#reports-backups-and-state)

## Commands

Each command does one step and asks no questions. The guide uses the same steps, so you can combine the two.

All commands start with `php craft link-migrator/migrate/`.

| Command | What it does | What it changes | Returns non-zero when |
| --- | --- | --- | --- |
| `audit` | Lists the source fields, how they map, and code that may need a change. | Nothing | A field cannot be migrated |
| `mismatches` | Lists the lines that use something a native link does not have. | Nothing | It finds any such line |
| `prepare-fields` | Adds a native field next to each source field and records which belong together. | Fields, layouts, project config | A field fails |
| `adopt-prepared` | Records the native fields that arrived through deployed project config. | Plugin state | A field fails, or there is nothing to record |
| `content` | Copies the links and reads them back. | Content | There is any warning or error |
| `status` | Shows the phase, native handle and counts of each field. | Nothing | Never |
| `finalize` | Checks all links again, then removes the source fields from the layouts. | Layouts, project config | A field is not ready, or there are mismatches you did not acknowledge |
| `rollback-info` | Shows the counts of earlier content runs. It does not restore anything. | Nothing | Never |

- `prepare-fields`, `adopt-prepared`, `content` and `finalize` refuse to write without `--force=1`. Use `--dry-run=1` to see what they would do.
- `prepare-fields` and `finalize` need an environment where `allowAdminChanges` is on. The other commands also work where it is off.
- `finalize` handles each field on its own. If one field is not ready, the others are still switched over.
- `finalize` does not delete the source fields. Their values stay in the database until an entry is saved, because Craft then drops the values of fields that are no longer in its layout.
- Until you switch over, you can run `content` again at any time. It skips links that are already copied and copies the ones that changed. Until then the source field counts: a change made by hand to a copied native link is replaced.
- The old `fields` and `all` commands do nothing except point to the current ones.

## Options

All of these are off by default, except `--batch-size`.

| Option | Used by | What it does |
| --- | --- | --- |
| `--field=ctaLink`, `-f` | All commands, and the guide | Only handles the source field with this handle. |
| `--dry-run=1`, `-n` | `prepare-fields`, `adopt-prepared`, `content`, `finalize` | Shows the result and writes a report, but changes nothing else. |
| `--force=1` | The same four | Required to write. |
| `--create-backup=1`, `-b` | `content` | Saves each source value to a file before it is copied. |
| `--batch-size=100` | `content` | The number of elements to load at a time. The default is 100. |
| `--target=someHandle` | `adopt-prepared` | The native field to use when its handle is not `<sourceHandle>Native`. Requires `--field`. |
| `--acknowledge-mismatches=1` | `finalize` | Confirms that you reviewed the lines that `mismatches` reports. Without it, `finalize` stops when there are any. |
| `--keep-handles=1` | `finalize` | Gives each native field the handle of its source field, as the guide does. |

Without `--keep-handles=1`, your templates must change from `entry.ctaLink` to `entry.ctaLinkNative`. `mismatches` does not report that change.

## One environment

Back up the database and commit `config/project` first. Read each report before you go on.

```bash
# 1. Check
php craft link-migrator/migrate/audit
php craft link-migrator/migrate/mismatches

# 2. Add the native fields
php craft link-migrator/migrate/prepare-fields --dry-run=1
php craft link-migrator/migrate/prepare-fields --force=1

# 3. Copy the content
php craft link-migrator/migrate/content --dry-run=1
php craft link-migrator/migrate/content --force=1 --create-backup=1
php craft link-migrator/migrate/status

# 4. Change your templates, then scan again
php craft link-migrator/migrate/mismatches

# 5. Switch over
php craft link-migrator/migrate/finalize --dry-run=1
php craft link-migrator/migrate/finalize --force=1 --acknowledge-mismatches=1 --keep-handles=1
```

To migrate one field, add `--field=ctaLink` to every command.

A script that stops on a non-zero exit code also stops when `audit` finds a field that cannot be migrated, or when `mismatches` finds a line to review.

## Several environments

Change fields in one environment only, and deploy its project config to the others. Copy the content in each of them.

```bash
# 1. Where you edit fields. Commit config/project afterwards.
php craft link-migrator/migrate/prepare-fields --force=1
php craft link-migrator/migrate/content --force=1 --create-backup=1
php craft link-migrator/migrate/status

# 2. In every other environment, after the first deploy.
#    The templates still use the source fields.
php craft project-config/apply
php craft link-migrator/migrate/adopt-prepared --dry-run=1
php craft link-migrator/migrate/adopt-prepared --force=1
php craft link-migrator/migrate/content --dry-run=1
php craft link-migrator/migrate/content --force=1 --create-backup=1
php craft link-migrator/migrate/status

# 3. Where you edit fields, when `status` shows phase=readyToFinalize for each
#    field in every environment. Change your templates first. Commit
#    config/project and the templates together afterwards.
php craft link-migrator/migrate/mismatches
php craft link-migrator/migrate/finalize --dry-run=1
php craft link-migrator/migrate/finalize --force=1 --acknowledge-mismatches=1 --keep-handles=1

# 4. In every other environment, just before the second deploy. This copies
#    links that editors changed in the meantime.
php craft link-migrator/migrate/content --force=1 --create-backup=1

# 5. In every other environment, after the second deploy.
php craft project-config/apply
```

Do not deploy the switch before the content is copied and checked everywhere. Applying project config does not check this for you.

`adopt-prepared` looks for `<sourceHandle>Native`. If there are several candidates, it stops and asks for `--field` and `--target`.

## Link types and attributes

| Source type | Native type | Notes |
| --- | --- | --- |
| URL, entry, asset, category, email | The same type | Links to elements keep the site they point to. |
| Commerce product | Product | Needs Commerce 5.1 or later. With an older version, a Hyper link becomes a URL link with a warning, and a Typed Link or Linkit link is not copied. All of them hold up the field. |
| Phone | Phone (`tel`) | |
| SMS: an `sms:` address in a Hyper URL link, or an SMS type of another plugin | SMS | Needs Craft 5.7 or later. The native field gets the SMS type if the Hyper type has the name or handle “SMS”. Otherwise you get a warning, until you turn on **SMS** in the native field. Craft writes `?body=` as `&body=`. |
| Typed Link `custom` | URL | Only if the native field accepts the value. |
| Linkit Twitter, Facebook, Instagram, LinkedIn | URL | |
| Hyper embed, custom or plugin type | URL, if it has one | Reported as a warning, which holds up the field. |
| Anything else, such as user, site or product variant | None | Not copied. Reported as a warning, which holds up the field. |

The text, new-tab setting, URL suffix, title, ARIA label, class, ID and `rel` move along. The URL suffix, title, ARIA label, class, ID and `rel` need Craft 5.6 or later.

If the native field cannot store the text or another setting of a link, for example because **Show the Label field** or **Target** is off, you get a warning that names the setting. Turn it on in the native field and run `content` again.

### Limits on what can be chosen

Limits on which sections, volumes, category groups or product types can be chosen are kept. If a Hyper field has several link types for the same kind of element, the native field allows the sources of all of them together. Sources that do not exist anymore are left out, with a warning. If none are left, the field is refused: choose them again in the field settings first. If the native field is already there, you get a warning instead, and the native field keeps its own settings.

`prepare-fields` sets the limits when it makes the native field, and does not change them later.

Hyper can also limit the choice with a condition, such as only entries by a certain author. Craft links have no such setting. The audit reports it, and editors can choose more in the native field.

### Hyper custom attributes

`title`, `aria-label`, `class`, `id`, `rel`, `target` (only `_blank`) and `download` move to the matching setting of the native link. For `download`, first enable **Download** under **Advanced Fields** in the settings of the native field. This needs Craft 5.7 or later.

Other attributes, and values that Craft would change, such as the class `md:flex`, are not copied. The rest of the link is. The report names the attributes, and they hold up `finalize` until you remove them from the Hyper link. In old revisions they do not hold it up: the report lists them under `revisionLosses`.

### Hyper custom fields

Custom fields of a Hyper link have no place in a native link. If at least one of them has a value, the link is copied with a warning, which holds up the field. A switch that is off or a number `0` counts as a value, because an editor can have chosen it. Empty custom fields give no warning.

A link without a destination is not copied. If something is filled in in its custom fields, it gives a warning and holds up the field until you empty them or remove the link. Here, a switch that is off and a field that still has its default do not count, because Hyper stores those for every link that was added and left empty, or cleared. A default that an editor chose on purpose looks the same, so it is not reported either. In old revisions such a link does not hold up the field: the report lists the custom fields under `revisionLosses`.

### Links that need a closer look

- **Deleted elements:** the link is copied with its text and has no URL, just like the source link. The report counts these under `deadLinks`. `.label` still returns the text, so check `.url` before you show the link.
- **Cleared links:** a Hyper or Linkit link that was cleared after it was copied is cleared in the native field too. For Typed Link you get a warning, which holds up the field until you clear the native field yourself. A native link that you filled in by hand, next to an empty source field, stays as it is. The same goes for a native link whose Hyper or Linkit value was dropped by Craft, because the entry was saved while the source field was not in its layout.
- **No destination:** a link with only a text, such as Hyper's Passive type, is not copied, because Craft stores nothing without a destination. It gives a warning and holds up `finalize` until you give it a destination or clear it. In old revisions it does not hold it up: the report lists the texts under `revisionTexts`. A link without a text and a destination counts as empty and gives no warning, even if it has a title or an ARIA label. For custom fields, see [Hyper custom fields](#hyper-custom-fields).
- **Spaces:** a space in a URL or `mailto:` address becomes `%20`, because Craft would make it a `+`. For the same reason, a space in a phone number becomes a `-` in Craft versions that would do that there. Spaces around a value are left out. A `+` of your own stays.
- **Phone numbers:** a number with a `.` or `/` is not accepted by Craft and holds up the field.

### Typed Link Field

- When a linked element is deleted for good, Typed Link only keeps the text of the link. That is a link without a destination, as described above. In the Control Panel the field then looks empty. Choose a new destination, or save the entry to clear the text. If the element cache of the field is on, the old address can be left too. Then the link holds up the field in old revisions as well.
- Typed Link has no URL for a link to an element that is disabled, pending or expired. The `.url` of a native link does have one. Where such links must stay hidden, use `getUrl(false)` on Craft 5.10 or later, or check `.element.status`.
- If the field does not allow links to other sites, each link points to the site of its own entry, as in Typed Link.
- The default text of the field becomes the label of links without a text of their own.
- Custom query strings become the URL suffix, with a `?` in front if it was missing.
- Automatic `noopener noreferrer` moves to `rel` for links that open in a new tab.
- `custom` links may use relative URLs, anchors and custom schemes only if the source field had validation turned off for that type and your Craft version has the setting.
- The settings that make a custom text required or limit its length have no native equivalent. The audit reports them.
- If a field also allows a type without a native equivalent, such as `site`, `user` or a type of another plugin, the audit reports it and the native field does not get that type. Links of such a type hold up the field. A field that allows no other types is refused.

### Linkit

- Twitter, Facebook, Instagram and LinkedIn links become URL links. The native field then accepts any address, not only one of that network.
- The default text of the field becomes the label of links without a text of their own. Linkit can still store a text or new-tab setting that the field no longer offers. It ignores them, so they are not copied.
- Links that open in a new tab get `noopener noreferrer` as `rel`, as in Linkit. This needs Craft 5.6 or later.
- A URL link that starts with an alias, such as `@web/about`, is not copied, because Craft does not resolve aliases in links. It holds up the field until you replace the alias with a full address or a path.
- The native field allows paths, anchors (`#`) and `mailto:` addresses in URL links if the Linkit field did. For `mailto:`, Craft only has **Allow custom URL schemes**, which also allows others, such as `tel:`. It needs Craft 5.7 or later. In older versions such links hold up the field.
- Without a text of its own, a Linkit link to an asset shows the filename, and a URL link the whole address. A native link shows the title of the asset, and the address without `https://`.
- Custom dropdown labels, placeholders and selection labels have no native equivalent. The audit reports them.
- If a field also allows links to users or a type from another plugin, the audit reports it and the native field does not get that type. Links of such a type hold up the field. A field that allows no other types is refused.

## Template changes

The guide and `mismatches` name the replacement for each line they find. They scan the `templates`, `modules`, `src` and `config` folders, without `config/project`. The scan is a help, not proof: test your templates and integrations. GraphQL output changes too.

An empty native link is `null`, while Hyper returns an object. Use `{% if entry.ctaLink.url ?? null %}` where a link can be empty.

| Source link | Native link |
| --- | --- |
| `.text`, `.linkText`, `getText()` | `.label`. A link without a text of its own then shows the title or address of its target. |
| `.linkValue` | `.value` for the stored value, `.url` for the address |
| `.newWindow` | `.target`, which is `_blank` or empty |
| `getLink()` with arguments | `.link`, or your own `<a>` tag if you pass a text or attributes |
| `getHtml()`, `getData()` | No equivalent. Write the HTML yourself. |
| Hyper link classes, such as `verbb\hyper\links\Entry` | `.type`, which is `entry`, `asset`, `category`, `product`, `email`, `tel`, `sms` or `url` |
| `hasElement()` | `.element` |
| `isEmpty()` | `not link.url` |

Only for Typed Link Field:

| Source link | Native link |
| --- | --- |
| `.customText` | `.label` |
| `getCustomText()`, `getDefaultText()`, `getIntrinsicText()` | No exact equivalent. `.label` can hold any of the three, so write the fallback yourself. |
| `.customQuery` | `.urlSuffix` |
| `.linkedUrl`, `getIntrinsicUrl()` | `.url` |
| `.linkedId` | `.element.id` or `.value` |
| `.linkedTitle` | `.label` or `.element.title` |
| `.linkedSiteId`, `getSiteId()` | `.element.siteId` |
| `isCrossSiteLink()` | Compare `.element.siteId` with the site of the entry |
| `getElement(true)` | `.element`, without the argument |
| `getUrl(options)` | `.url`. Change the URL yourself. |
| `getLinkAttributes()`, `getRawLinkAttributes()` | `.attributes` on Craft 5.9 or later. Add your own attributes yourself. |
| `getTarget()`, `getTitle()`, `getAriaLabel()` | `.target`, `.title`, `.ariaLabel` |
| `getAllowTarget()` and other checks of field settings | Remove the check and read the value |

Only for Linkit:

| Source link | Native link |
| --- | --- |
| `{{ entry.ctaLink }}`, `{{ entry.ctaLink\|raw }}` | `{{ entry.ctaLink.link ?? '' }}`. Linkit prints a whole `<a>` tag, a native link only its URL. |
| `.link(attributes)`, `getLink(attributes)` | `.link`, or your own `<a>` tag with the attributes |
| `.customText` | `.label` |
| `.label` | No equivalent. In Linkit this is the name of the link type, in a native link its text. The scan does not report it. |
| `.type` | `.type` is a short name, such as `entry`, instead of a class name |
| `.typeHandle` | `.type`, which is `tel` instead of `phone`, and `url` for social links |
| `.available` | `.url`. Linkit hides links to disabled elements in `.link`, and a native link does not. Where they must stay hidden, check `.element.status`. |
| `.targetString` | `.target`, which is empty instead of `_self` |
| `.baseLinkAttributes` | `.attributes` on Craft 5.9 or later, which also has the `href` |
| `.entry`, `.asset`, `.category`, `.user`, `.product` | `.element` |

## Reports, backups and state

Every command except `status` and `rollback-info` writes a report to `storage/runtime/link-migrator/`: a `.json` file, and a `.log` file with the same content. So does each step of the guide that changes something. The counts are complete, but each list stops at 250 items.

With `--create-backup=1`, `content` also saves each source value it copies or cannot copy to `storage/runtime/link-migrator/backups/`. The guide always does this. The files are for looking up old values: no command restores them.

Reports and backups can contain content from your site. Do not make them public.

### Prompt for a coding agent

When a run of the guide ends and it found manual work, it writes `agent-prompt.md` to the same folder. The next time, it replaces that file. The guide does this for:

- links that hold up their field, after the content was copied,
- template lines that need a change,
- errors while adding the native fields or switching over,
- an environment that is not ready for the switch,
- fields that cannot be migrated. If there is nothing else to do, it only does this where fields can be changed, because that is where such a field is rebuilt.

It does not write a prompt if you stop before it found any of this, if you have to wait for a deploy, or if a field is “too early”. The separate commands, and the guide without an interactive terminal, never write one.

The prompt names fields, element IDs, code files with their line numbers, and the report to read. It has no titles, texts, addresses or lines of code, because an agent could take what an editor wrote there for an instruction. It does tell the agent to read them in the report, the database and the templates, and to treat all of that as data.

The plugin keeps its state in two database tables:

| Table | What is in it |
| --- | --- |
| `linkmigrator_fieldmappings` | Which native field belongs to which source field, and how far it is |
| `linkmigrator_migrations` | The result for each element |
