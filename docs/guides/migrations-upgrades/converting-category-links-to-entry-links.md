# Converting Category Links to Entry Links

After Craft’s [entrification](https://craftcms.com/blog/entrification) converts category groups to sections, Hyper **Category** links still store the Category link type. Remap them to **Entry** links.

Craft’s `entrify/categories` keeps the **same element ID** (`entries.id = categories.id`), so Hyper only flips the link type/handle — no ID mapping file.

Only links whose category is now an entry are converted. Links to categories in a group you haven’t entrified stay Category links, so you can entrify one group at a time and run the command after each.

Custom link field values are retained. If the Entry link layout does not contain a field from the Category link layout, its data stays stored but is not shown in the editor. Add the corresponding custom field to the Entry link layout to use it.

## Prerequisites
1. Run Craft’s `php craft entrify/categories` (or equivalent) first.
2. Ensure each Hyper field has an enabled **Entry** link type (Category type can stay disabled afterward if every category group was entrified).

## Console

```bash
php craft hyper/migrate/entrify-categories
php craft hyper/migrate/entrify-categories --dry-run=1
```

Shared options: `--create-backup`, `--dry-run`, `--sync-relations` (default on).
