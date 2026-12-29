<p align="center">
  <img src="src/icon.svg" width="120" alt="Link Migrator icon">
</p>

<h1 align="center">Link Migrator</h1>

<p align="center">
  Move your Hyper, Typed Link or Linkit fields to Craft's own Link field with one guided command.
</p>

<p align="center">
  <a href="https://plugins.craftcms.com/link-migrator"><img src="https://img.shields.io/badge/Craft%20Plugin%20Store-link--migrator-E5422B.svg" alt="Craft Plugin Store"></a>
  <img src="https://img.shields.io/badge/Craft%20CMS-5.5%2B-E5422B.svg" alt="Craft CMS 5.5+">
  <img src="https://img.shields.io/badge/PHP-8.2%2B-777BB4.svg" alt="PHP 8.2+">
  <img src="https://img.shields.io/badge/license-MIT-0F172A.svg" alt="MIT license">
</p>

---

Does your Craft 5 site use [Verbb Hyper](https://plugins.craftcms.com/hyper), [Typed Link Field](https://plugins.craftcms.com/typedlinkfield) or [Linkit](https://plugins.craftcms.com/linkit), and do you want to use Craft's built-in Link field instead? Link Migrator adds the new fields, copies the links into them, and removes the old fields from your entry forms.

You run one command in a terminal:

```bash
php craft link-migrator
```

It explains every step and asks before it changes anything. Your templates can keep using the same field handles, such as `entry.ctaLink`. The old fields are never deleted for you.

Link Migrator is free.

## Before you start

- You need Craft 5.5 or later and PHP 8.2 or later. Craft 5.6 or later is better: older versions have no place for things like a link's title, class or `rel`.
- Keep Hyper, Typed Link Field or Linkit installed and enabled until every field is switched over in every environment.
- Back up your database and commit `config/project`. The guide also offers a database backup before it changes anything.
- Try it on a copy of your site first. The whole migration was tested with Hyper 2.3.19 and 3.4.0, with Typed Link Field 3.0.0-beta, and with Linkit 5.0.0.

## Install

Install Link Migrator from the Plugin Store, or with Composer:

```bash
composer require luremo/craft-link-migrator
php craft plugin/install link-migrator
```

## Migrate your site

Run the guide where you normally edit fields, usually on your own computer:

```bash
php craft link-migrator
```

It starts like this:

```text
1 of 5  Check
  ctaLink (Hyper): needs a native field
  socialLinks (Hyper): cannot be migrated. Hyper field allows multiple links; Craft native Link is single-value.

2 of 5  Add the native fields
  ctaLink  →  ctaLinkNative
Each native field is placed next to its source field. Nothing is removed, and your templates keep working.
Editors keep using the source field until the switch. The native one is labeled “new, not in use yet”.

Add these fields now? (yes|no) [no]:
```

The *source field* is your Hyper, Typed Link or Linkit field. The *native field* is the Craft Link field that replaces it.

1. **Check.** The guide lists your link fields and says what each one needs.
2. **Add the native fields.** Each source field gets a native field next to it. Editors keep using the source field for now.
3. **Copy the content.** The guide copies the links and reads each copy back to check it. It lists the links that need your attention, and where to find them. A [coding agent](#let-a-coding-agent-do-it) can help you fix them.
4. **Check your templates.** The guide lists the lines that use something a native link does not have, and what to write instead.
5. **Switch over.** The source fields leave the entry forms. The native fields take over their handles.

You can stop at any question and run the same command again later. It continues where you left off. To migrate one field at a time, add its handle: `php craft link-migrator --field=ctaLink`.

### Clean up

1. Check the pages that show links.
2. Commit `config/project` together with your template changes.
3. When everything works everywhere, delete the old fields under **Settings → Fields**. This cannot be undone, so keep a database backup.
4. Uninstall Hyper, Typed Link Field or Linkit once none of your fields use it, and then Link Migrator.

## Staging and production

Does your site also run somewhere else? The new fields travel with your project config, but every environment has its own content. So the links must be copied in each environment **before** you switch over.

1. **Where you edit fields:** run `php craft link-migrator`. After copying, it asks about other environments. Answer `todo`.
2. **Deploy:** commit `config/project`, `composer.json` and `composer.lock`, and deploy them. Do not change your templates yet.
3. **In every other environment:** run these commands until the guide says `This environment is ready`.

   ```bash
   php craft project-config/apply
   php craft link-migrator
   ```

   If it says that the environment is not ready yet, fix the links it lists first. Do not deploy the switch for those fields.

   If fields can be changed there too (`allowAdminChanges` is on), the guide asks about other environments instead. Its content is copied by then, so answer `todo` to stop.
4. **Where you edit fields:** run `php craft link-migrator` again and answer `done`. Change your templates and switch over.
5. **In every other environment:** just before you deploy the switch, run `php craft link-migrator` once more. This also copies links that editors changed or cleared in the meantime. Ask them not to edit links until the deploy is done.
6. **Deploy the switch:** commit `config/project` together with your template changes, deploy them, and run `php craft project-config/apply`.

> [!WARNING]
> If you deploy the switch before the links are copied, the guide marks those fields “too early”. Do not edit content in that environment: saving an entry drops its old link. Deploy the previous project config again, run the guide there, and only then deploy the switch.

## What does not move by itself

URL, entry, asset, category, Commerce product, email, phone and SMS links move with their text and settings, as far as your Craft version supports them. Linkit's Twitter, Facebook, Instagram and LinkedIn links become URL links. These cases need your attention:

| What you have | What happens | What you can do |
| --- | --- | --- |
| A field that allows multiple links | The field is skipped. Craft's Link field holds one link. | Rebuild it yourself, for example as a Matrix field with a Link field in it. Or keep the source plugin installed. |
| A field that is used more than once in the same field layout | The field is skipped. | Give each place its own field first. |
| A field that is also used inside Hyper links or Vizy blocks | The field is skipped. | Use a field of its own there, and keep the source plugin installed. |
| Links to users, sites or product variants, embeds and link types from other plugins | They hold up their field. A field that only allows such types is skipped. | Replace the link with a supported type, such as URL. |
| Links to Commerce products, on a Commerce version before 5.1 | They hold up their field. | Update Commerce, or replace the link. |
| SMS links, on a Craft version before 5.7 or if the native field does not allow them | They hold up their field. | Update Craft, or turn on **SMS** in the settings of the native field. Then run the guide again. |
| Hyper links with something in their custom fields | They hold up their field. A switch that is off or a number `0` counts too, if the link has a destination. A link without a destination does not hold up its field in old revisions. There, the data is missing if someone restores the revision. | Store the data somewhere else, and empty the custom fields. If a field cannot be emptied, replace the link with one of a link type without custom fields. |
| Hyper links with custom attributes, such as `data-track` | They hold up their field, except in old revisions. There, the attributes are missing if someone restores the revision. | Add the attributes in your template if you need them, and remove them from the link. |
| Links with a text but no destination, such as Hyper's Passive type | They hold up their field, except in old revisions. There, the guide shows the texts, and they are missing if someone restores the revision. | Give the link a destination, or move the text to another field and clear the link. |
| Linkit links that start with an alias, such as `@web` | They hold up their field. | Replace the alias with a full address or a path. |
| Links to something that was deleted | They are copied with their text and lead nowhere, as before. In a Typed Link field, a link to something that was deleted for good counts as a link without a destination. | Repair them now or later. |

“Holds up” means that the field cannot be switched over until you fix the link and run the guide again. Your other fields can go ahead.

If the link is in an old revision, you cannot edit it. Fix save errors and field settings first, then retry the copy. Only if the old content still blocks migration and you can discard **all** old revisions, back up the database and preview the command with `--dry-run=1` before deleting them:

```bash
php craft utils/prune-revisions --max-revisions=0
```

This does not remove old revisions of something in the trash. If you do not need that item, delete it permanently. Otherwise, restore it first.

### Let a coding agent do it

If something needs manual work, the guide writes a prompt for a coding agent, such as Claude Code or Cursor. It covers what the guide found in that run: links that hold up their field, template lines, fields that are skipped, and errors. Open the agent in your project and paste the line that the guide shows:

```text
Read storage/runtime/link-migrator/agent-prompt.md and follow it.
```

- Let it work in a local copy of your site. If the guide ran on staging or production, copy the prompt and the report to your local copy first, together with that database.
- The agent reads content of your site, such as titles and links. The prompt itself has none of that content.
- The prompt tells the agent to ask you before it deletes anything, and to leave the switch-over to you. An agent can make mistakes, so check its changes. Then run `php craft link-migrator` again.

## Change your templates

Most templates need few changes, because the native fields take over the old handles. If your templates already use a new handle, such as `entry.ctaLinkNative`, that one stays instead. The guide shows which lines to change. Make those changes together with the switch, because the pages need both.

An empty native link is `null`, so check for a URL wherever a link can be empty:

```twig
{% if entry.ctaLink.url ?? null %}
  <a href="{{ entry.ctaLink.url }}">{{ entry.ctaLink.label }}</a>
{% endif %}
```

The guide scans your `templates`, `modules`, `src` and `config` folders. It cannot find everything, so test your pages as well. GraphQL output also changes: check your queries yourself. The [template reference](docs/REFERENCE.md#template-changes) lists the common changes.

## Go back

- **Before the switch:** your site still uses the source fields. You can stop here, or delete the native fields.
- **After the switch:** there is no undo command. Restore the database backup from before the switch, together with the `config/project` and templates from that moment. Content that was edited after the backup is lost.

Do not count on the old values without a backup. They stay in the database after the switch, but Craft drops them from an entry as soon as someone saves it.

## Scripts and CI

Without an interactive terminal, the guide changes nothing and only shows how far each field is. For scripts there are separate commands that each do one step. See the [reference](docs/REFERENCE.md) for these commands, their options, and the reports and backups they write.

## Support

- [Report a bug](https://github.com/LuremoDigital/Link-migration/issues). Include your Craft, PHP and source plugin versions, and the JSON report from `storage/runtime/link-migrator/`. Reports can contain content from your site, so check them before you share them.
- [Changelog](CHANGELOG.md)

Link Migrator is released under the [MIT License](LICENSE.txt). It is not affiliated with Verbb, which makes Hyper, or with the makers of Typed Link Field and Linkit.

<p align="center">Built by <a href="https://github.com/LuremoDigital">Luremo</a> for the Craft CMS community.</p>
