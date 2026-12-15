# Upgrading from v2
Hyper 3 is a major release with storage, performance, and API changes. Use this page to identify the template, configuration and integration changes needed when moving from Hyper 2.

Coming from Hyper 1 on Craft 4? Follow [Upgrading from v1](/get-started/upgrading-from-v1) for the direct upgrade, then review the changes below.

Update the `verbb/hyper` requirement to `^3.0` and run `php craft up`. Hyper rebuilds its link relations during the update, so links don't need resaving. Embed links need their metadata fetched again with a console command, as described in [Embed Links Need Refreshing](#embed-links-need-refreshing). The update also adds a Default Link Type Config to your project config, which you commit and deploy with your code changes.

## Breaking Changes

### Unknown Link Methods

Link objects use Craft’s normal method handling. A call to an unknown method throws an error instead of returning null, and attached behaviour methods receive their arguments normally. Read custom fields as properties, such as `link.caption`; use `link.caption ?? null` when a field may be absent from a link type’s layout.

### Literal Link Destinations

Hyper 3 treats stored link destinations as literal text. If your links use environment-variable references or Craft aliases, replace them with public URLs or Site links before upgrading. For destinations selected by your application configuration, resolve the public URL in trusted template or module code. Check the rendered links on each site after updating them.

This also applies to URL link type defaults and fixed values. Craft's configured site base URLs continue to work through Site links.

### Scoped Embed Headers

The `embedHeaders` setting now maps exact HTTPS origins to their headers. Replace a flat header array with an origin-keyed map, and list every page, API, metadata or image origin that requires credentials separately:

```php
<?php

return [
    'embedHeaders' => [
        'https://media.example.com' => [
            'Authorization' => 'Bearer private-api-token',
        ],
    ],
];
```

The legacy flat format is rejected because it would send the same credentials to every embed request. Origins must use HTTPS and match the scheme, hostname and port exactly; subdomains do not inherit headers.

### Embed Links Need Refreshing

Hyper 3 only renders an Embed link’s HTML from metadata that Hyper fetched and signed, so stored embed HTML can’t be altered before it reaches your pages. Hyper 2 saved embed metadata without a signature. After updating, `link.getHtml()` and `link.getIframeSrc()` return null for those links, as do the `html` and `iframeSrc` fields in GraphQL, and templates that fall back to a plain link show that link in place of the player. The URL, title and other metadata still load. The next time an element with these links is saved, including by a resave or by propagation to another site, Hyper removes the old embed HTML from its stored data.

After running `php craft up`, fetch the metadata again with the `hyper/content/refresh-embeds` console command. Run it without options first. This dry run lists the links that need refreshing without contacting any provider. Then run it with `--dry-run=0` to fetch and save the metadata:

```shell
php craft hyper/content/refresh-embeds
php craft hyper/content/refresh-embeds --dry-run=0
```

Hyper fetches each URL once, applying the link type’s allowed domains and your `embedHeaders` setting, and saves the signed result on every element, draft and revision that uses it. The command reports any link it couldn’t fetch, such as a video the provider no longer serves, and that link stays a plain link. If you have many links to one provider, such as YouTube, add `--delay=2` so the provider doesn’t start limiting requests partway through. The command updates content, so run it in each environment after updating. [Console Commands](/developers/console-commands) lists the options for limiting it to one field or to particular elements.

Check a page that shows an embed, then run the dry run again. It should report no links left to refresh, apart from any that failed.

### Link Content Shape

Saved link content now identifies its link type with a stable **`linkTypeHandle`** only. Hyper 2 saved a PHP class name in `type` alongside a `handle`. Hyper 3 reads these older values when loading existing content, but new saves identify the type with `linkTypeHandle`.

This only affects you if you read the raw field content JSON directly or depend on the class name in `type`. The new shape doesn't change how Twig and PHP read links. Embed links do need refreshing for a separate reason, described in [Embed Links Need Refreshing](#embed-links-need-refreshing).

A stored URL link — `type` is gone in v3 and `handle` becomes `linkTypeHandle`:

::: code-group
```json [Hyper 2]
{
    "type": "verbb\\hyper\\links\\Url",
    "handle": "default-verbb-hyper-links-url",
    "linkValue": "https://verbb.io",
    "linkText": "Verbb",
    "newWindow": false
}
```

```json [Hyper 3]
{
    "linkTypeHandle": "url",
    "linkValue": "https://verbb.io",
    "linkText": "Verbb",
    "newWindow": false,
    "uid": "e5f2c0b1-2752-4f47-bb9c-3ad65da84f7c"
}
```
:::

Element links change the same way — only the type identifier differs:

::: code-group
```json [Hyper 2]
{
    "type": "verbb\\hyper\\links\\Entry",
    "handle": "default-verbb-hyper-links-entry",
    "linkValue": 42
}
```

```json [Hyper 3]
{
    "linkTypeHandle": "entry",
    "linkValue": 42,
    "uid": "a17b9d34-7c4c-4d71-9af4-562f3be05297"
}
```
:::

For raw content migrations, the [Content API](/developers/managing-embedded-content) captures link type aliases so it can locate fields in legacy link rows. Rows saved before link UIDs were introduced are identified by their stored index, with `linkUid` set to null. Raw field replacements preserve that representation without generating a UID.

### GraphQL Type Names

Concrete GraphQL link types are named `{fieldHandle}_{PascalCaseLinkTypeHandle}_LinkType`. Hyper 2 used the label for custom types; Hyper 3 uses the configured handle. Built-in types keep their expected names, such as `linkField_Url_LinkType`, when the field uses its original handle.

For a custom type labelled **Promotion** with the handle `promoUrl`, change the fragment from `Promotion` to `PromoUrl`. These partial selections belong inside the same entry-type fragment in your existing query:

::: code-group
```graphql [Hyper 2]
linkField {
    ... on linkField_Promotion_LinkType {
        linkText
    }
}
```

```graphql [Hyper 3]
linkField {
    ... on linkField_PromoUrl_LinkType {
        linkText
    }
}
```
:::

Hyper 3 uses the original field handle from **Settings → Fields** in the concrete type name. A field layout's alias still identifies the query field, but does not rename its type. If a field named `resourceLinks` is aliased as `apiLinks`, replace any `apiLinks_Url_LinkType` fragment with `resourceLinks_Url_LinkType`. This also applies when updating an earlier Hyper 3 beta. The corresponding partial selection is:

```graphql
apiLinks {
    ... on resourceLinks_Url_LinkType {
        linkText
    }
}
```

Inspect the active schema in GraphiQL and rerun each affected query. Custom type fragments should resolve and return the same intended fields. See [GraphQL](/graphql/queries) for a complete query and [HyperLinkInterface](/graphql/interfaces-types#the-hyperlinkinterface-interface) for the interface contract.

### Removed Element Cache API

Custom integrations that call `getElementCache()` or use the `ElementCache` service must change. Hyper 3 removes that service and the `hyper_element_cache` and `hyper_field_cache` tables. There is no replacement cache-clear call: use supported link reads, explicit loading paths or reverse queries according to the task.

| Hyper 2 Integration | Hyper 3 Approach |
| --- | --- |
| `Hyper::$plugin->getElementCache()->preloadCache()` | Remove the manual preload. Normal frontend queries use automatic target batching. |
| `Hyper::$plugin->getElementCache()->clearCache()` | Remove the call. Hyper does not maintain those element-cache tables. |
| Direct reads from `hyper_element_cache` | Use Link objects for destinations or `craft.hyper.getRelatedElements()` for incoming links. |

Search custom modules, plugins and deployment scripts for the removed service and table names. Run the affected frontend and console paths after replacing those calls. [Loading Links](/reference/loading-links) documents the supported loading API. Ordinary templates using Link objects do not need to manipulate an index or cache table.

### Link Collections and Empty Destinations

Hyper 3 excludes links without a resolved URL from ordinary iteration, `first()`, array access, counting and rendering shortcuts. `link.isEmpty()` now checks the resolved destination, regardless of saved text, classes or custom fields. Selected entries that are unavailable are empty too. GraphQL lists also use the collection’s default selection, so URL-less rows are omitted unless requested with `resourceLinks(empty: null)` (replace `resourceLinks` with your field handle). Stored content remains intact, including incomplete links, custom fields and unavailable link types.

Templates that only render anchors can remove their manual filtering:

::: code-group
```twig [Hyper 2]
{% for link in entry.hyperField|filter(link => not link.isEmpty()) %}
    {{ link.getLink() }}
{% endfor %}
```

```twig [Hyper 3]
{% for link in entry.hyperField %}
    {{ link.getLink() }}
{% endfor %}
```
:::

Templates intentionally reading URL-less links must opt in with `entry.hyperField.empty(null)`. This includes Passive headings and User or Form selections that have no frontend URL. `empty(true)` selects only empty destinations; `empty(false)` restores the default. Test these templates with an unfinished link and an unavailable entry, and check their loop indexes and empty branches.

Hyper 3 keeps explicit collection conveniences such as `getLink()`, `url`, `text` and `customLinkText`, but removes arbitrary forwarding to the first link. Read custom fields and type-specific methods on the Link itself:

::: code-group
```twig [Hyper 2]
{% set linkedEntry = entry.hyperField.getElement() %}
{% if linkedEntry %}
    {{ linkedEntry.title }}
{% endif %}
```

```twig [Hyper 3]
{% set link = entry.hyperField.first() %}
{% set linkedEntry = link ? link.getElement() : null %}
{% if linkedEntry %}
    {{ linkedEntry.title }}
{% endif %}
```
:::

Similarly, replace collection custom-field reads such as `entry.hyperField.summary` with a guarded `first()` result or a loop. PHP code must edit a Link object directly rather than writing `$collection->linkText`. Both single and multiple field modes use the same collection rules; `getLink()` renders only the first selected link in either mode.

In editing or migration code, `getLinks()` and `serializeValues()` continue to return all stored links. Use `all()` for a filtered array. Saving a filtered collection retains every stored record; deleting excluded records requires an explicit replacement, such as `$links->withLinks($links->where($condition)->all())`. See [LinkCollection](/reference/link-collection) for conditions, sorting and the complete API.

### Link Output and Allowed Addresses {#link-output-and-uri-policy}

Hyper 3 escapes ordinary link-label strings in `getLink()`. If your templates used HTML strings as labels, use template-authored Twig markup instead. Keep editor content escaped. [Rendering Links](/feature-tour/rendering-links#include-markup-in-the-label) shows a capture-based example.

The shared URL policy permits `http`, `https`, `mailto`, `tel` and `sms`, plus relative addresses and fragments. For application schemes your site uses, add them to `allowedUriSchemes` in `config/hyper.php`, then check the affected links on the frontend. Custom links also follow this policy. Executable schemes and event-handler attributes are blocked.

## Behaviour Changes

The following changes affect editing and loading behaviour. Review the parts your site uses; the relation rebuild runs automatically during the upgrade.

### Relation Index Rebuild

The upgrade rebuilds `hyper_links` from saved field content without resaving that content. Missing or stale legacy caches do not affect the result, and repeated links retain their order and separate occurrences.

Links whose targets have been permanently deleted retain their stored data but do not produce relation rows. Drafts, revisions and trashed owners retain their content and are excluded from the relation index. Existing beta installations also receive the rebuild when updating. Fresh installs do not create the legacy cache tables, and Hyper no longer appears under Utilities → Clear Caches.

### Field UI & the Empty State {#field-ui-amp-the-empty-state}

The CP field no longer pre-renders a blank link for **single-link** fields. In v2 a single-link field always showed one editable link block, even before you'd entered anything. In v3 an empty field shows a clear **empty state** with an “Add link” action — you add the link explicitly, the same way multi-link fields already worked. The add button creates a link of the field’s **Default Link Type**, and its menu lists the other enabled types.

The field value remains a `LinkCollection`. Its template reads now use the selected non-empty links consistently in both field modes; review the collection changes above.

### Eager Loading with `with()`

Hyper now handles its own `with()` paths during element query preparation. In v2 these paths were effectively ignored, so this is a new capability rather than a change you need to react to. Include the Hyper field handle first:

```php
use craft\elements\Entry;

Entry::find()
    ->section('nav')
    ->with(['myLinkField.linkedElements.thumbnail'])
    ->all();
```

See [Eager Loading](/feature-tour/eager-loading) and [Checking Link Performance](/guides/developers/checking-link-performance).

### Multisite Propagation

Multisite propagation is fixed in v3. Element links now localise during Craft propagation (`normalizeValue()` / `propagateValue()`), matching native Link/Entries field behaviour.

Multi-link fields on entries using **Translate for each site** keep a separate list on each site, as they did in v2. Turn on **Sync Links Across Sites** to keep the list the same on each site while retaining translated labels for matching links. Links from Hyper 2 don’t match across sites, so the first sync replaces the other sites’ lists, including their translated labels, and you’ll need to re-enter those translations once. See [Working with Multiple Sites](/feature-tour/working-with-multiple-sites#sync-links-across-sites) for the conditions and destination-site behaviour.

### Removed Twig Page Preload

Hyper no longer preloads element cache on `BEFORE_RENDER_PAGE_TEMPLATE`. Hyper loads linked destinations together when a frontend query loads the elements containing them. Template output is unchanged; this is an internal performance change.

### Vizy Content Migrations

Hyper uses its Vizy 3 adapter when migrating content on installations running Vizy 3. With Vizy 4, it uses Vizy's Content API to find and update nested fields. See [Managing Embedded Content](/developers/managing-embedded-content) for capturing field locations and transforming nested values.

### Other Behaviour Changes

A few smaller behaviours changed to match the new storage model:

- `craft.hyper.getRelatedElements()` now resolves purely from `hyper_links` rather than the removed element cache.
- `target` / `newWindow` now fall back to the field-level default when they aren’t set per link, rather than sometimes ignoring it.
- Link type settings use `LinkTypeDefinition` objects. Custom integrations that previously treated settings as Link objects must use the definition API.
- Deleting a site now scrubs stale site UIDs from settings, link type configs, and stored content, where v2 could leave them behind.

## Deprecated Changes

### Console Migration Commands

Migration commands are now **one action per source** with a `--step` flag, rather than a separate `-field` / `-content` command per source:

```shell
# v3 — one command per source, choose the step
./craft hyper/migrate/typed-link --step=field
./craft hyper/migrate/typed-link --step=content
./craft hyper/migrate/typed-link              # omit --step to run both (default: all)
```

Sources are `typed-link`, `linkit`, `link`, `craft-link` and `oembed`. Use the source-conversion guides in User Guides for their individual steps.

The old per-step commands (`hyper/migrate/typed-link-field`, `hyper/migrate/typed-link-content`, and their `linkit` / `link` equivalents) still work, but are **deprecated** — they now raise a Craft deprecation warning (see **Utilities → Deprecation Warnings**). Update any deploy scripts or run-once hooks to the `--step` form.
