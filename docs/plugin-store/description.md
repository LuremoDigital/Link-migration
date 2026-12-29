<!--
The Plugin Store listing. Copy it by hand into Craft Console; nothing syncs it.
It describes the version after 2.0.0, which adds Linkit. Version 1.5.0 does not have the `php craft link-migrator` guide.

Short description:
Move Hyper, Typed Link and Linkit fields to Craft's own Link field with one guided command.

Images, in this order: screenshots/1-guide.png to 5-same-handle.png
Icon: src/icon.svg

The long description starts below this comment.
-->

Does your Craft 5 site use **Verbb Hyper**, **Typed Link Field** or **Linkit**, and do you want to use Craft's built-in **Link** field instead? Link Migrator adds the new fields, copies your links into them, and removes the old fields from your entry forms.

You run one command:

```bash
php craft link-migrator
```

It explains every step and asks before it changes anything. You can stop at any question and continue later.

## How it works

1. **Check.** See which link fields you have and what each one needs.
2. **Add the native fields.** Each old field gets a Craft Link field next to it. Editors keep using the old field for now.
3. **Copy the content.** Your links are copied on every site, in drafts and in revisions. Each copy is read back and compared with the original.
4. **Check your templates.** See which lines of Twig and PHP need a change, and what to write instead.
5. **Switch over.** The old fields leave the entry forms. The new fields take over their handles, so `entry.ctaLink` stays `entry.ctaLink`.

## Careful with your content

- The old fields are never deleted for you.
- You are offered a database backup before anything changes.
- A field cannot be switched over while a link in one of your entries is not copied and checked. For old revisions, you see what would be lost before you confirm.
- Links that cannot move are listed with the entry they are in, so you can fix them.

There is no undo command after the switch. To go back, you restore your database backup, project config and templates.

## What moves

URL, entry, asset, category, Commerce product, email, phone and SMS links move with their text, new-tab setting, URL suffix, title, ARIA label, class, ID and `rel`, as far as your Craft version supports them. Linkit's Twitter, Facebook, Instagram and LinkedIn links become URL links.

These cases need your attention first:

- Fields that allow multiple links are skipped, because Craft's Link field holds one link.
- Links to users, sites or product variants, and embeds, do not move. SMS links need Craft 5.7 or later, and product links need Commerce 5.1 or later.
- Linkit links that start with an alias, such as `@web`, need a full address or a path first.
- Hyper links with something in their custom fields, or with attributes such as `data-track`, need a change before their field can be switched over.

When something needs manual work, the guide also writes a prompt for a coding agent, such as Claude Code or Cursor. The agent then works on the links and templates in a local copy of your site. You check the result and switch over.

The scan of your templates cannot find everything. Test your pages and GraphQL queries as well.

## Staging and production

The new fields travel with your project config. The content is copied in each environment, also where `allowAdminChanges` is off. The guide tells you when an environment is ready for the switch.

There are separate commands for scripts and CI, with dry runs and JSON reports.

## Requirements

- Craft CMS 5.5 or later. 5.6 or later is better, because older versions cannot store a link's title, class or `rel`.
- PHP 8.2 or later.
- Hyper, Typed Link Field or Linkit, installed and enabled until every field is switched over.

The whole migration was tested with Hyper 2.3.19 and 3.4.0, with Typed Link Field 3.0.0-beta, and with Linkit 5.0.0. Try it on a copy of your site first.

## Free and open source

Link Migrator is free, with every feature included, under the MIT license. Found a bug? [Report it on GitHub](https://github.com/LuremoDigital/Link-migration/issues).

Link Migrator is not affiliated with Verbb, which makes Hyper, or with the makers of Typed Link Field and Linkit.
