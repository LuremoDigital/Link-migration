<!--
The Plugin Store listing. Copy it by hand into Craft Console; nothing syncs it.
Publish it together with the first release that has the `php craft link-migrator` guide. Version 1.5.0 does not have it.

Short description:
Move Hyper and Typed Link fields to Craft's own Link field with one guided command.

Images, in this order: screenshots/1-guide.png to 5-same-handle.png
Icon: src/icon.svg

The long description starts below this comment.
-->

Does your Craft 5 site use **Verbb Hyper** or **Typed Link Field**, and do you want to use Craft's built-in **Link** field instead? Link Migrator adds the new fields, copies your links into them, and removes the old fields from your entry forms.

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

URL, entry, asset, category, email and phone links move with their text, new-tab setting, URL suffix, title, ARIA label, class, ID and `rel`, as far as your Craft version supports them.

These cases need your attention first:

- Fields that allow multiple links are skipped, because Craft's Link field holds one link.
- Links to users, sites or products, embeds and SMS links do not move.
- Hyper links with custom fields, or with attributes such as `data-track`, need a change before their field can be switched over.

The scan of your templates cannot find everything. Test your pages and GraphQL queries as well.

## Staging and production

The new fields travel with your project config. The content is copied in each environment, also where `allowAdminChanges` is off. The guide tells you when an environment is ready for the switch.

There are separate commands for scripts and CI, with dry runs and JSON reports.

## Requirements

- Craft CMS 5.3 or later. 5.6 or later is better, because older versions cannot store a link's title, class or `rel`.
- PHP 8.2 or later.
- Hyper or Typed Link Field, installed and enabled until every field is switched over.

The whole migration was tested with Hyper 2.3.19 and 3.4.0. Typed Link Field has only been covered by unit tests, so try it on a copy of your site first.

## Free and open source

I built Link Migrator after a client asked if their site could use Craft's own Link field instead of a plugin. It is free, with every feature included, under the MIT license. Found a bug? [Report it on GitHub](https://github.com/LuremoDigital/Link-migration/issues).

Link Migrator is not affiliated with Verbb, which makes Hyper, or with the makers of Typed Link Field.
