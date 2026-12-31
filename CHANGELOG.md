# Changelog

## Unreleased

### Fixed

- Fixed code that’s deprecated in PHP 8.4 and later.

## 3.4.1 - 2026-12-28

### Changed

- Updated Plugin Kit to 2.6.2 and the frontend build toolchain to Vite 8.4.6.

### Fixed

- Fixed the Link (Flipbox) content migration not listing the stored content’s keys when a link can’t be converted, which made it hard to tell why.
- Fixed a high-severity vulnerability in Embed link previews.
- Fixed a medium-severity access control vulnerability.

## 3.4.0 - 2026-12-19

### Changed

- When a Hyper field has several link types, its add button now adds the field’s **Default Link Type** in one click, such as **Add URL**, with the other types in the button’s menu.
- The New Window control in the link header is now a labelled switch beside the link type, so you can see whether it’s on without hovering over it. ([#292](https://github.com/verbb/hyper/issues/292))
- Improved the performance of updating from a version before 3.2.0 on sites with Matrix or Neo fields inside links.
- Improved the performance of deleting a site.
- Improved the performance of updating from Craft 4 on sites with Hyper fields in Neo blocks or Super Table rows.
- Improved the performance of the `hyper/content/modify` and `hyper/content/sync-relations` console commands with `--include-nested=0` for Hyper fields that are also used inside a Matrix or Neo field.
- Improved the performance of content migrations when Vizy is installed.
- Improved the performance of `hyper/content/refresh-embeds` on sites with many Hyper values and few or no Embed links.
- Queue jobs run by Craft’s automatic web-based queue runner now only load linked elements once a link is read, which reduces memory use for jobs that don’t output links. Links read later in a job now reflect changes the job made to their destinations, as they already did for jobs run from the console or control panel.
- Improved the performance of replacing an asset (“Replace it”) on sites with many entries, by only rewriting content that links to the replaced asset.
- Linkit and Link (Flipbox) content migrations are now faster on sites with Hyper element links saved without a link site, such as from imports, as they no longer rebuild a field’s relations when they only fill in the missing site.

### Fixed

- Fixed `hyper/content/modify` running out of memory when re-saving the values of a large field.
- Fixed entries failing to save with a 403 error after adding a Neo block inside a link, and every autosave showing a server error when a link’s field layout includes a Neo field.
- Fixed files uploaded into an Assets field inside a Content Block or Neo field in a link staying in the uploader’s temporary folder, with no URL, after the entry was saved.
- Fixed conditional fields inside a Content Block in a link not showing or hiding until the entry was saved, and each change in the block logging a server error.
- Fixed saving two new custom link types with the same label failing with a duplicate handle error, after which saving again silently kept only one of them.
- Fixed Date fields with **Show Time Zone** losing their time zone when placed in a Matrix or Neo field inside a link, or when set on a link programmatically.
- Fixed the **Default Link Value** of URL links showing on saved links without a URL, and being saved into them when the link was edited.
- Fixed element link pickers and the **Bulk Add** picker ignoring selectable condition rules that refer to the element being edited, such as an Author rule set to `{{ authorId }}`.
- Fixed element link pickers opening on the control panel’s site instead of the site being edited in a slideout, which saved links to the wrong site’s content.
- Fixed Category and User link pickers offering categories and users the editor can’t view, which then couldn’t be saved. Editors without the “View users” permission now only see themselves in User link pickers.
- Fixed paste, **Bulk Add** and other link actions failing in Hyper fields on users and addresses for editors who can’t edit the primary site.
- Fixed element links in a shared Hyper field, such as one set to **Not translatable**, keeping the original site’s destination on the entry’s other sites when the entry was created in a single save, such as from PHP, an import or a GraphQL mutation, until the field was next edited.
- Fixed the element edit page and **Bulk Add** looking up each element link’s destination separately, which slowed down Hyper fields with many element links.
- Fixed saving entries with many element links slowing down on multisite installs, as each link was looked up separately for every other site.
- Fixed links to expired, pending or site-disabled entries looking up their destination again on every read on the front end, even with eager loading.
- Fixed GraphQL queries for User links running a query for each linked user when the schema doesn’t grant access to every user group.
- Fixed changing an entry’s type leaving it in `craft.hyper.getRelatedElements()` results for Hyper fields its new type doesn’t have.
- Fixed `hyper/content/sync-relations` not removing the relations of entries whose layout no longer has the field, which kept them in `craft.hyper.getRelatedElements()` results.
- Fixed `craft.hyper.getRelatedElements()` leaving out owners on other sites for User links saved without a link site, such as from Feed Me imports, and those links loading their user with a separate query each.
- Fixed `hyper/content/modify`, `hyper/content/sync-relations` and the content API skipping the field in Neo blocks, nested Matrix rows and Matrix rows that only exist on another site when limited to an owner with `--element-ids` or `elementIds`.
- Fixed Site links saved with their site UID in an array, and Embed links with non-string metadata, causing an error when the field was saved or output.
- Fixed `getEmbedImage()` and the GraphQL `embedImage` field returning null for Embed links saved by Hyper 1 or 2 that haven’t been refreshed.
- Fixed `hyper/migrate/entrify-categories` converting links to categories in groups that hadn’t been entrified, which left those links empty.
- Fixed the Craft Link migration keeping a query such as `?subject=` in Email link addresses, which stopped those entries from saving. The query now moves to the link’s **URL Suffix**.
- Fixed the Linkit field migration ignoring each link type’s **Custom Label**, and the field’s **Default Text** when **Allow Custom Text** is on.
- Fixed the Typed Link **Update Legacy Fields** migration step turning on every link type for fields from Typed Link 1.x that only allowed some.
- Fixed the migration pages returning a 403 error when `allowAdminChanges` is disabled, so **Migrate Content** can be run from the control panel on every environment. **Migrate Fields** and **Update Legacy Fields** still need `allowAdminChanges`.
- Fixed the plugin settings pages throwing an error instead of returning a 403 when requested by a front-end user.
- Fixed a row deleted from a Table field inside a link coming back when the entry was saved straight afterwards.
- Fixed migrating a Craft Link field with both SMS and URL turned on giving every SMS and URL link the same link type. Links already migrated keep the link type they were given.
- Fixed Feed Me imports only filling in the first of several link settings mapped to the same feed node.
- Fixed Feed Me re-imports saving entries whose Hyper fields hadn’t changed, including Hyper fields inside Matrix and Neo fields.
- Fixed Feed Me imports turning on New Window for links whose feed value was `false`, `no` or `off`.
- Fixed `like` and `not like` link collection filters treating accented capital and lowercase letters as different.
- Fixed the Site link type settings only listing the sites already selected, so others couldn't be added.
- Fixed Hyper not checking that editors can view newly linked elements inside Vizy blocks, or elements that only exist on another site.
- Fixed a low-severity reverse tabnabbing vulnerability.

## 3.3.2 - 2026-12-11

### Fixed

- Fixed GraphQL returning an empty list for Matrix and other eager-loaded fields that share their handle with a Hyper field, such as a nested Matrix field whose layout handle matches a Hyper field inside it. ([#303](https://github.com/verbb/hyper/issues/303))

## 3.3.1 - 2026-12-05

### Added

- Added the `--delay` option to the `hyper/content/refresh-embeds` console command, which waits between fetches for providers that limit how often they can be called. ([#302](https://github.com/verbb/hyper/issues/302))

### Fixed

- Fixed Embed links saving a provider’s rate-limit page, such as YouTube’s reCAPTCHA check, in place of the video when the provider limited requests during `hyper/content/refresh-embeds` or a control panel preview. These links now report the error and keep their stored value. ([#302](https://github.com/verbb/hyper/issues/302))

## 3.3.0 - 2026-12-02

### Added

- Added support for Craft’s MCP server on Craft 5.12.1 or later. AI clients can read Hyper fields as a list of links with their destinations, text, attributes and custom fields, and write them through Craft’s `elements_create` and `elements_update` tools. See [MCP](https://verbb.io/craft-plugins/hyper/docs/v3/integrations/mcp).

## 3.2.1 - 2026-11-30

### Changed
- Point the changelog URL at the craft-5 branch.

## 3.2.0 - 2026-11-29

### Added

- Added the `hyper/content/refresh-embeds` console command, which fetches the metadata of Embed links saved by Hyper 1 or 2 again so they render their embed HTML. Until then, these links render as plain links. See [Upgrading from v2](https://verbb.io/craft-plugins/hyper/docs/v3/get-started/upgrading-from-v2#embed-links-need-refreshing).

### Changed

- Clearing a link in a Hyper field, or leaving an added link blank, now stores nothing, as Craft’s Link field does. The field counts as empty in `:empty:` queries, the “is empty” filter and validation, and a cleared link no longer counts towards the minimum number of links or requires Link Text. Blank links saved before updating are removed the next time their element is saved.
- Searchable Hyper fields now index each link’s text, aria-label and title attribute, its URL, email address, phone number or embed URL and title, and the searchable fields inside the link. Link type handles, link UIDs, element IDs, the new-window setting, classes, URL suffixes, custom attributes, other embed details, fields inside links that aren’t marked searchable and array values stored by custom link types are no longer indexed. Building search keywords no longer looks up each linked element. Run `craft resave/entries --update-search-index` (and the equivalent for other element types), or use **Utilities → Search Indexes**, to update existing search indexes.
- Twig properties such as `link.text`, `link.target` and `link.type`, and others that Hyper or a link type defines, now always return Hyper’s link values when a custom field in the link’s layout has the same handle, as GraphQL and link filters already do. Read such a field with `link.getFieldValue('text')`.
- Link rendering, `getLinkAttributes()` and GraphQL `customAttributes` now leave out Custom Attributes named `html` or `text`, and apply the same URL scheme rules to `formaction` and `action` as to `href`.
- GraphQL requests authenticated as a user, with a personal access token or OAuth on Craft 5.12 or later, now return `null` for links to entries and assets that user can’t view, matching Craft’s Entries and Assets fields.
- GraphQL queries now count Hyper fields, fields on linked elements that run once per link, and relational fields inside links towards Craft’s `maxGraphqlComplexity` limit, the same way Craft counts its own relation fields. Schemas with a complexity limit may reject large Hyper queries that they previously allowed.
- GraphQL `customAttributes` on Hyper links now always returns structured data, as documented. On sites with Vizy installed, it returned a JSON string. Its scalar type is now named `HyperArrayType`, so add it to any code-generator scalar mappings.
- `craft.hyper.getRelatedElements()` and `getRelatedElementsQuery()` now find the elements linking to the canonical element when given a draft or revision, as Craft’s `relatedTo` does, so Live Preview, previews and share links list the same results as the live page. Previously they found nothing.
- Craft’s `fields/merge` command no longer merges Hyper fields with Plain Text, Email, Dropdown or other non-Hyper fields. Merging them left the links empty, or broke the control panel and templates that output the field.
- The `hyper/content/modify` console command now re-saves Hyper field values stored in an older format using the current format when run with `--dry-run=0`, and its dry run reports how many values it would re-save, as documented. Previously it reported and changed nothing. `--include-nested=0` on it and on `hyper/content/sync-relations`, and `includeNested: false` in `ModifyOptions`, now skip links in Matrix nested entries and Neo blocks.

### Fixed

- Fixed editors being unable to save, autosave, create drafts of or revert an element, or update its conditional link fields, when a Hyper field already links to an element they don’t have permission to view.
- Fixed resaves, Feed Me imports and other queue jobs run from the control panel skipping elements whose Hyper fields link to something the signed-in user can’t view.
- Fixed Matrix and Neo fields inside links causing errors or losing their content after a nested field, entry type or Neo block type handle was renamed. Existing content is updated to support renames when updating.
- Fixed content changes and migrations corrupting the whole Vizy field when they updated a Hyper link inside a Vizy 3 block.
- Fixed Hyper links to an asset disappearing when the asset was replaced by moving another file with the same name into its folder and choosing “Replace it”. Element links in Hyper fields now follow Craft’s element merges, including in drafts, revisions and nested entries, as Craft’s relation fields do.
- Fixed reverse relations and draft conflict checks losing track of a Hyper field’s owners after it was merged into another Hyper field with Craft’s `fields/merge` or `fields/auto-merge` command.
- Fixed Hyper fields set to **Not translatable** keeping the original site’s page for links to entries that were scheduled, expired or disabled when the link was saved, so other sites still linked to it once the entry went live. Links saved earlier are updated on the other sites the next time the field is edited.
- Fixed element links in Hyper fields inside Vizy blocks linking to the edited site’s page on every site, instead of each site’s own translation. Links saved earlier are updated on the other sites the next time the Vizy field is edited.
- Fixed draft conflict protection not applying to Hyper fields in Matrix nested entries edited in a slideout through the entry’s draft, which let a later save overwrite another editor’s published changes.
- Fixed drafts created before a Hyper field was added to their entry type failing to apply once that field was filled in.
- Fixed reverse relations missing entries created in the control panel on sites other than the one they were created on, and links in their Matrix, Neo and Content Block fields.
- Fixed saving or resaving elements deleting and re-creating the relations of Hyper fields whose links hadn’t changed.
- Fixed reverse-relation queries slowing down sharply for elements linked from thousands of owners.
- Fixed front-end requests that load thousands of elements with a Hyper field slowing down sharply, even when the template doesn’t output any links.
- Fixed front-end requests on multi-site installs loading extra copies of linked elements for every site that any link on the page points to.
- Fixed the relation rebuild when updating, the `hyper/content/sync-relations` command and plugin content migrations running out of memory when reading element content on large sites.
- Fixed clearing a Hyper field with `modifyRaw()` and `Change::replace(null)` leaving its relations behind, and the `hyper/content/sync-relations` command being unable to remove them.
- Fixed Hyper fields with all their links removed still matching `:notempty:` queries and the “has a value” filter, and not matching `:empty:` or “is empty”.
- Fixed switching off a Lightswitch, or clearing Checkboxes, Multi-select or Dropdown fields, inside a link reverting to the field’s default value when saved.
- Fixed empty Number cells in new Table rows inside a link breaking the link’s fields in the control panel and in templates.
- Fixed deleting Table rows inside a link causing an error when saving, and reordered Table rows inside a link reverting to their original order.
- Fixed links with no Link Text showing the “e.g. Read more” placeholder as their text when the site’s language differs from the language their link type was set up in, and `getText()` ignoring the default text passed to it for those links.
- Fixed GraphQL queries selecting `customAttributes` on Hyper links returning an error when Craft’s `lazyGqlTypes` setting is enabled.
- Fixed relation rebuilds, upgrades and content migrations failing when Neo blocks remained after applying a draft, or when other plugins’ elements were missing their element record.
- Fixed the Craft Link content migration skipping links saved on Craft 5.3 and 5.4, which made them disappear after migrating.
- Fixed the oEmbed content migration turning Craft Link content saved on Craft 5.3 and 5.4 into empty links when it ran before the Craft Link content migration.
- Fixed links on a built-in link type switching to a custom link type of the same kind after upgrading from Hyper 2, when the custom type was sorted first.
- Fixed the Link (Flipbox) migration not appearing under **Hyper → Settings → Migrations** on Craft 5, where Flipbox Link can’t be installed. It now appears while Flipbox Link fields remain to be migrated.

## 3.1.0 - 2026-11-24

### Fixed

- Fixed existing links showing as an unsupported link type, and not rendering, when their link type is disabled on the field. ([#298](https://github.com/verbb/hyper/issues/298))
- Fixed element links whose link type is disabled on the field being missing from related element queries. Their relations are rebuilt when updating. ([#298](https://github.com/verbb/hyper/issues/298))

## 3.0.7 - 2026-11-21

### Added

- Added a **Sync Links Across Sites** setting for multi-link fields using **Translate for each site**. ([#219](https://github.com/verbb/hyper/issues/219))

### Changed

- Multi-link fields using **Translate for each site** now keep a separate list on each site again, matching Craft and Hyper 2. Turn on **Sync Links Across Sites** to keep syncing added, removed and reordered links across an entry’s sites, as in 3.0.0. ([#219](https://github.com/verbb/hyper/issues/219))

### Fixed

- Fixed an error when applying a draft or saving an entry that changes to an entry type with a Hyper field the original type doesn't have. ([#296](https://github.com/verbb/hyper/issues/296))
- Fixed the web installer failing when project config contains elements with Hyper fields. ([#297](https://github.com/verbb/hyper/issues/297))

## 3.0.6 - 2026-11-14

### Fixed

- Fixed new link types added to a field's custom link type config being lost on save, and the first link type being moved to the end and enabled. ([#295](https://github.com/verbb/hyper/issues/295))

## 3.0.5 - 2026-11-10

### Changed

- Errors rebuilding link relations now include stored element state and entry ownership details to help diagnose owners that cannot be loaded.

### Fixed

- Fixed upgrades failing when Hyper content remained for incomplete elements that Craft's garbage collection deletes, such as entries missing their entry record.

## 3.0.4 - 2026-11-05

### Fixed

- Fixed upgrades failing when deleted sites retain Hyper content, without changing stored content or excluding disabled sites.
- Fixed upgrades failing when Hyper content remained for elements that no longer exist. ([#294](https://github.com/verbb/hyper/issues/294))
- Fixed Hyper link controls taking ten seconds to become interactive in Global Sets.

## 3.0.3 - 2026-11-01

### Fixed

- Fixed edits to new Matrix entries containing Hyper fields being lost during autosave, including changes to neighbouring fields.

## 3.0.2 - 2026-10-28

### Changed

- Upgrades now report the field and content storage being processed while rebuilding link relations. ([#287](https://github.com/verbb/hyper/issues/287))
- Errors rebuilding link relations now identify the element, site and content location when an owner cannot be loaded. ([#290](https://github.com/verbb/hyper/issues/290))

### Fixed

- Fixed Hyper fields creating provisional drafts when deferred field widgets initialize on a hidden tab.
- Fixed redundant link hydration when rebuilding relations, including links in excluded drafts and revisions. ([#287](https://github.com/verbb/hyper/issues/287))
- Fixed upgrades failing when Hyper content belongs to archived elements. ([#286](https://github.com/verbb/hyper/issues/286))
- Fixed upgrades failing when stored draft or revision owners could not be loaded, including Neo revision blocks. ([#285](https://github.com/verbb/hyper/issues/285))
- Fixed upgrades failing when trashed elements retained Hyper content but could no longer be loaded. ([#290](https://github.com/verbb/hyper/issues/290))

## 3.0.1 - 2026-10-22

### Fixed

- Fixed false draft conflicts preventing entries with Hyper 2 content from being saved. ([#284](https://github.com/verbb/hyper/issues/284))
- Fixed upgrades failing when stored Hyper content belongs to an unavailable plugin's element type.

## 3.0.0 - 2026-10-21

> {warning} Before upgrading to Hyper 3, review the [Upgrading from v2](https://verbb.io/craft-plugins/hyper/docs/v3/get-started/upgrading-from-v2) guide for breaking changes and required migration steps.

### Added

- Added shared **Link Type Configs** for reusing link types and field layouts across Hyper fields, alongside field-owned **Custom** configurations. ([#52](https://github.com/verbb/hyper/issues/52))
- Added **Bulk Add** for multi-link fields, with multiple element selection and one-value-per-line entry for supported link types. ([#158](https://github.com/verbb/hyper/issues/158), [D#37](https://github.com/verbb/hyper/discussions/37))
- Added a card view mode for multi-link fields. ([#246](https://github.com/verbb/hyper/issues/246), [D#36](https://github.com/verbb/hyper/discussions/36))
- Added copy, cut and paste actions for links between compatible Hyper fields. ([#107](https://github.com/verbb/hyper/issues/107))
- Added draft conflict protection to prevent concurrent edits from overwriting changes to the same Hyper field. Conflicting drafts are retained with recovery instructions.
- Added selectable-element conditions for Entry, Asset and User links, and field-layout visibility and editability conditions for link types. ([#225](https://github.com/verbb/hyper/issues/225))
- Added default values and character limits for Link Text fields. ([#210](https://github.com/verbb/hyper/issues/210), [#96](https://github.com/verbb/hyper/issues/96))
- Added default and fixed values for URL link types. ([#51](https://github.com/verbb/hyper/issues/51))
- Added the **Passive** link type for labels without a destination. ([#8](https://github.com/verbb/hyper/issues/8))
- Added a **New Window** field layout element.
- Added allowed-domain settings for individual Embed link types. ([#24](https://github.com/verbb/hyper/issues/24))
- Added options to hide Entry and Category sources without URI formats. ([#242](https://github.com/verbb/hyper/issues/242), [#63](https://github.com/verbb/hyper/issues/63))
- Added default upload volume and subpath settings for Asset links. ([#101](https://github.com/verbb/hyper/issues/101))
- Added multi-link previews to element cards and tables. ([#251](https://github.com/verbb/hyper/issues/251))
- Added link collection filtering by type handle, native attributes and custom fields, with Boolean conditions, ordering, limits and explicit empty-link selection.
- Added automatic batching of linked-element queries on frontend requests and `with()` eager-loading paths for linked elements and their fields, including links nested in Matrix and Neo. ([#222](https://github.com/verbb/hyper/issues/222), [#84](https://github.com/verbb/hyper/issues/84))
- Added a content API for inspecting and updating custom fields inside links, including links nested in Vizy content.
- Added `LinkCollectionInterface` and `LinkCollection::withLinks()` for creating a collection with a replacement set of links.
- Added a GraphQL `fields` property for custom link field values and an `empty` argument for including or selecting links without destinations. ([D#68](https://github.com/verbb/hyper/discussions/68))
- Added Embed `html`, `iframeSrc`, `embedImage` and `providerName` values to the GraphQL `HyperLinkInterface`. ([#194](https://github.com/verbb/hyper/issues/194))
- Added support for upgrading directly from Hyper 1 on Craft 4 without installing Hyper 2 first.
- Added migration support for native Craft Link and wrav/oEmbed fields. ([#124](https://github.com/verbb/hyper/issues/124))
- Added `hyper/migrate/entrify-categories` to remap Category links after Craft category entrification. ([#136](https://github.com/verbb/hyper/issues/136))
- Added `hyper/content/sync-relations` to rebuild the link relation index from stored content.

### Changed

- Hyper now requires Craft 5.9 or later and Embed 4.
- Redesigned link block headers with compact controls and inline field-layout tabs, replacing the Advanced settings slide-out. ([#160](https://github.com/verbb/hyper/issues/160))
- Empty single-link fields now show an **Add link** action instead of a blank link block. ([#141](https://github.com/verbb/hyper/issues/141))
- Multi-link fields using **Translate for each site** now synchronise added, removed and reordered links across an entry's sites while preserving existing translated labels and custom fields. ([#219](https://github.com/verbb/hyper/issues/219))
- Element links now resolve localised destinations through Craft's propagation lifecycle. ([#45](https://github.com/verbb/hyper/issues/45), [#212](https://github.com/verbb/hyper/issues/212))
- Link collections now exclude links without a resolved URL from iteration, counting, array access, first-link rendering and GraphQL results. Use `empty(null)` to include all stored links, including Passive links.
- Link `isEmpty()` now consistently checks the resolved URL across link types.
- Link destinations are now literal values. Replace environment-variable and Craft alias references before upgrading.
- Link rendering now escapes ordinary label strings and validates custom attributes. Use template-authored Twig markup for labels containing HTML.
- URL values now use a shared URI scheme policy. Configure `allowedUriSchemes` for additional application schemes.
- The `embedHeaders` setting now requires headers to be configured per exact HTTPS origin.
- Embed domain restrictions now match complete hostnames or subdomains, and control-panel previews use sandboxed frames.
- YouTube Embed links now prefer higher-resolution thumbnails when available. ([#243](https://github.com/verbb/hyper/issues/243))
- Saved content now uses stable `linkTypeHandle` identifiers instead of PHP class names. Existing Hyper 2 content remains readable, and saved link type handles are read-only. ([#255](https://github.com/verbb/hyper/issues/255))
- Link type settings now use `LinkTypeDefinition` objects. Custom integrations that treat settings as Link objects must use the definition API.
- GraphQL link type names now use original field handles and stable link type handles. Update fragments based on custom type labels or field-layout aliases. ([#218](https://github.com/verbb/hyper/issues/218))
- Link objects now use Craft's normal method handling, including attached behaviours. Unknown method calls throw an error instead of returning null.
- Reverse relation lookups now use a dedicated `hyper_links` index rebuilt from stored content during the upgrade.
- Unavailable link types retain their original content instead of falling back to the default type.
- Deleting a site now removes its references from Hyper settings, defaults and stored link content. ([#264](https://github.com/verbb/hyper/issues/264))
- Third-party content migrations now support dry runs and rebuild link relations after conversion.
- Improved Typed Link migration handling for Vizy content, orphaned elements and encoded URLs. ([#244](https://github.com/verbb/hyper/issues/244), [#226](https://github.com/verbb/hyper/issues/226), [#191](https://github.com/verbb/hyper/issues/191))

### Fixed

- Fixed cleared element selections continuing to resolve a cached target. ([#259](https://github.com/verbb/hyper/issues/259))
- Fixed field-level New Window defaults and per-link overrides not being applied consistently. ([#146](https://github.com/verbb/hyper/issues/146))
- Fixed link type layouts rendering a Link Value input when that field was omitted. ([#129](https://github.com/verbb/hyper/issues/129))
- Fixed required Link Text preventing otherwise-empty links from being saved. ([D#192](https://github.com/verbb/hyper/discussions/192))
- Fixed Embed URLs being cleared when metadata had not finished loading. ([#203](https://github.com/verbb/hyper/issues/203))
- Fixed hash-only and configured custom-scheme URL values being rejected. ([#188](https://github.com/verbb/hyper/issues/188), [#235](https://github.com/verbb/hyper/issues/235))
- Fixed empty Site links appearing to select the first available site. ([#233](https://github.com/verbb/hyper/issues/233))
- Fixed shared link attributes being lost when changing link type. ([#108](https://github.com/verbb/hyper/issues/108))
- Fixed link rendering dropping zero-valued link text, titles, ARIA labels, classes and custom attributes.
- Fixed multi-column fields overflowing narrow control-panel containers and flyouts. ([#180](https://github.com/verbb/hyper/issues/180))
- Fixed migration of Link content nested in Matrix and Super Table fields. ([#253](https://github.com/verbb/hyper/issues/253))

### Deprecated

- Deprecated separate `-field` and `-content` console migration commands for Typed Link, Linkit and Link. Use the source command with `--step=field` or `--step=content` instead, such as `hyper/migrate/typed-link --step=content`.

### Removed

- Removed arbitrary collection forwarding to the first link. Read custom fields, edit attributes and call type-specific methods on a Link obtained through `first()` or iteration. Explicit rendering conveniences such as `getLink()`, `getUrl()` and `getText()` remain available.
- Removed the `ElementCache` and `FieldCache` services, legacy cache tables, page-template preload and Hyper's Clear Caches utility entry.

## 2.3.13 - 2026-09-20

### Fixed
- Fix cross-site entry links being cleared on the first save of a new Matrix entry. ([#274](https://github.com/verbb/hyper/issues/274))
- Fix the Create backup option being ignored when migrating Link, Linkit and Typed Link fields.

## 2.3.12 - 2026-09-13

### Changed
- Normalize plugin settings.

## 2.3.11 - 2026-07-15

### Added
- Add guides to docs.

### Fixed
- Fix some field support for Vizy-owned link field migrations.
- Fix Linkit content migration for legacy Craft 2 link JSON that stores type: "entry" and entry: [id] instead of modern Linkit values.
- Fix Linkit and Link content re-migration by backfilling missing linkSiteId on already-migrated element links.

## 2.3.10 - 2026-06-27

### Fixed
- Fix element cache FK errors when Hyper fields are saved inside Vizy blocks.
- Fix Typed Link phone migration by preserving digit-only link values as strings.
- Fix Linkit and Link content migration by setting linkSiteId from each elements_sites row for element links.

## 2.3.9 - 2026-06-05

### Fixed
- Fix required Hyper fields respecting removed link inputs.

## 2.3.8 - 2026-05-30

### Fixed
- Fix an error for some field migrations in some setups when run from the command line.

## 2.3.7 - 2026-05-10

### Fixed
- Fix an error with `applyUriCriteria`.
- Fix an issue with plugin migration and project config.

## 2.3.6 - 2026-04-29

### Fixed
- Fix Assets and other element link types and their no-URL check.

## 2.3.5 - 2026-04-16

### Added
- Add `Link::customLinkText`.

### Fixed
- Fix element selectors hiding valid targets when “Allow elements without URIs” was off for link types that do not use site `uri` the same way as routable entries (Asset, Calendar Event, Formie Form, User, Commerce Variant).

## 2.3.4 - 2026-04-11

### Changed
- Remove `ElementLink::checkElementUri()` in favour of proper link type setting.

### Fixed
- Fix handling for element field sources with plugin migrations in some instances.

## 2.3.3 - 2026-03-15

### Changed
- Refactor Hyper field bootstrapping to DOM auto-mount.

### Fixed
- Fix LinkCollection first-link getters for empty values.
- Fix duplicate Hyper field initialization race.
- Fix a race condition when changing link type where block data wasn’t updating.
- Fix an error for some field migrations in some setups when run from the command line.
- Fix an error for CKEditor 5+ and other plugins using `registerScriptWithVars()`.
- Fix an edge case of linkValue sometimes being an array and not normalized correctly.

## 2.3.2 - 2026-03-03

### Added
- Add `ElementLink::modifyElementQuery` to allow element link types to modify the query to resolve the element.

### Changed
- Entry element link types now (by default) no longer return disabled entries, only entries that are considered “live”.

## 2.3.1 - 2026-02-07

### Added
- Add support for Craft Content Block fields within links.

## 2.3.0 - 2026-01-25

### Changed
- Revamp link type field rendering to use DOM portals, rather than within Vue directly.

## 2.2.12 - 2026-01-23

### Fixed
- Fix initialization of Hyper fields with Vue, in certain circumstances.

## 2.2.11 - 2026-01-13

### Fixed
- Fix an error where Lightswitch fields with a default value were not being treated correctly.

## 2.2.10 - 2025-11-06

### Changed
- Improve element-caching to exclude drafts and revisions.
- Improve change-detection checks for fields.

### Fixed
- Fix element cache not clearing cached linked-to elements when removing them from the field.

## 2.2.9 - 2025-09-16

### Changed
- Update migration-mode check.

### Fixed
- Fix an error for Site link type fields.

## 2.2.8 - 2025-09-02

### Fixed
- Fix an issue when propagating Hyper field values within Matrix fields on multi-site installs.
- Fix `craft.hyper.getRelatedElements` not working correctly.
- Fix an error when calling `craft.hyper.getRelatedElements` without a `site` param.
- Fix an issue with Craft 5.8+ and `cardThumbAlignment`.

## 2.2.7 - 2025-07-18

### Added
- Add support for Hyper fields to be shown in element indexes and element cards.

### Changed
- Update English translations.

### Fixed
- Fix link type 25% and 75% widths.
- Fix an issue with Craft 5.8+ and `cardThumbAlignment`.
- Fix extra-small lightswitch style.
- Fix an issue when switching link types for some fields (dropdowns).
- Fix JSON normalization for arrayable data.

## 2.2.6 - 2025-05-14

### Changed
- Update Typed Link migration for Super Table and Matrix fields.

### Fixed
- Fix debug code generating a `text.txt` file in `@webroot`.

## 2.2.5 - 2025-05-01

### Added
- Add placeholder to list of sites for Site link types.

### Changed
- Update `ArrayHelper::flatten`.

### Fixed
- Fix multi-site Hyper fields not propagating element link types correctly.
- Fix an error when changing field layout fields in Craft 5.7+.
- Fix lightswitch UI for Craft 5.7+.
- Fix querying custom fields on a link type with GraphQL.
- Fix field changes being triggered for element-based links.
- Fix an error when migrating content for prefixed databases.

## 2.2.4 - 2025-03-05

### Fixed
- Fix an error when embedding URLs with special characters.
- Fix an error where international phone numbers were being stripped due to JSON normalization.

## 2.2.3 - 2025-02-02

### Fixed
- Fix GraphQL link type definitions for custom link types.
- Fix link block spacing in element slide-outs.

## 2.2.2 - 2024-12-27

### Fixed
- Fix GraphQL `LinkType` using the translated link type label.
- Fix a migration error for other link fields when renaming field instance handles.
- Fix `Db::prepareForJsonColumn` deprecation and handling.
- Fix content migration for some link plugins (LinkIt) for certain versions.
- Fix field change warnings for Custom or URL link types.

## 2.2.1 - 2024-12-02

### Added
- Add `LinkInterface::customAttributes` for GraphQL queries.
- Element links now have a “Show Site Menu” setting for multi-sites.

### Fixed
- Fix an error with Typed Link migration.
- Fix “copy field handle” button style issue.
- Fix field changes being triggered for element-based links.

## 2.2.0 - 2024-11-16

### Added
- Add migration for [Linkit](https://plugins.craftcms.com/linkit?craft5) for Craft 5.
- Add migration for [Typed Link Field](https://plugins.craftcms.com/typedlinkfield?craft5) for Craft 5.
- Element links now have a “Show Site Menu” setting for multi-sites.

## 2.1.2 - 2024-10-20

### Added
- Add support for Solspace Calendar Event links.

### Changed
- Custom Attributes can now override all default link attributes.

### Fixed
- Fix Hyper element links not being propagated correctly when adding new sites.
- Fix `rel` attribute not working correctly.
- Fix toggling “New Window” not persisting.

## 2.1.1 - 2024-10-10

### Fixed
- Fix en error with element links in Craft 5.4.7+.

## 2.1.0 - 2024-10-09

### Added
- Add a more descriptive warning when Hyper is initialized before Craft is.
- Link types now can specify any required plugins via `getRequiredPlugins()`.
- Add the ability to merge identical Hyper fields via `fields/merge` and `fields/auto-merge`.
- Add support for ElementEditor.js serialization event (introduced in Craft 5.5) to improve change detection of Hyper field content.

### Changed
- Improve handling of link types that are invalid (removed or unavailable).
- Hyper will now throw a fatal error if an element query is made before Craft is initialized (as per Craft best practices).

### Fixed
- Fix en error with element links in Craft 5.4.7+.

## 2.0.5 - 2024-09-07

### Added
- Add extra error logging for Matrix and Super Table fields for Typed Link field migration.
- Add “safe” attributes for various link properties to allow `setAttributes` correctly.
- Add `linkUri` to the GraphQL `LinkInterface` class.

### Fixed
- Fix use of `initialSerializedValue` changes that were meant to address draft change behaviour.
- Fix some properties of a link block being serialized when they don’t need to be.

## 2.0.4 - 2024-08-11

### Fixed
- Fix compatibility with Vizy.

## 2.0.3 - 2024-07-21

### Added
- Add `Link::linkUri`.

### Changed
- Change element-based links properly checking if their linked-to element is “empty”. For example, linking to a disabled element will now make `isEmpty` return true.

### Fixed
- Fix an error for multi-site installs where element links were being incorrectly propagated.
- Fix element links not having their `linkSiteId` value reset when removing a linked element.

## 2.0.2 - 2024-06-15

### Added
- Add `Link::lowerDisplayName`.

### Changed
- Change `Link::lowerDisplayName` to `Link::lowerClassDisplayName`.
- Change `Link::displayNameSlug` to `Link::classDisplayNameSlug`.

### Fixed
- Fix an error where min/max links are validated for non-multi link fields.
- Fix an error for not handling invalid link content correctly.
- Fix some JS not initializing for some fields when switching link types.
- Fix an error for Feed Me.

## 2.0.1 - 2024-05-31

### Changed
- Update non-English translations.
- Update English translations.
- Update French translations. (thanks @pascalminator).
- Update German translations. (thanks @MoritzLost).
- Improve instructions text contrast for sub-fields.

### Fixed
- Fix link text returning a value when an invalid link.
- Fix an error when determining the link text automatically when the `linkText` field is excluded from the link type.
- Fix link type placeholder not being able to be overwritten.
- Fix Link Type labels not being translated.
- Fix link type translations.
- Fix incompatibility issues with Matrix fields
- Fix multi-link Hyper fields showing the incorrect “more” button for a single tab link type
- Fix link type slide-out button not working correctly

## 2.0.0 - 2024-05-17

### Added
- Add `Link::getLinkType()` to return the `LinkInterface` for the link’s type.
- Add Formie forms as a link type.

### Changed
- Now requires PHP `8.2.0+`.
- Now requires Craft `5.0.0+`.
- New element-based links on a multi-site now propagate the linked-to element for the same owner site.

### Fixed
- Fix an error where custom text set on a link is retained next time the same link is rendered (without custom text).
- Fix an error with custom fields retaining values after initial creation.
- Fix link type dropdown styling on Safari.
- Fix field changes being triggered when no changes had been made.

### Removed
- Remove migrations for other plugin (not supported in Craft 5).

## 1.3.14 - 2026-07-15

### Added
- Add guides to docs.

## 1.3.13 - 2026-06-27

### Fixed
- Fix Typed Link phone migration by preserving digit-only link values as strings.

## 1.3.12 - 2026-05-30

### Fixed
- Fix an error for some field migrations in some setups when run from the command line.

## 1.3.11 - 2026-01-23

### Fixed
- Fix initialization of Hyper fields with Vue, in certain circumstances.

## 1.3.10 - 2025-09-16

### Changed
- Update migration-mode check.

### Fixed
- Fix an issue when propagating Hyper field values within Super Table fields on multi-site installs.

## 1.3.9 - 2025-09-02

### Fixed
- Fix an issue when propagating Hyper field values within Matrix fields on multi-site installs.

## 1.3.8 - 2025-07-18

### Changed
- Update English translations.

## 1.3.7 - 2025-05-01

### Added
- Add placeholder to list of sites for Site link types.

## 1.3.6 - 2025-02-02

### Fixed
- Fix GraphQL link type definitions for custom link types.

## 1.3.5 - 2024-12-27

### Fixed
- Fix GraphQL `LinkType` using the translated link type label.
- Backport propagation fix from Hyper 2.

## 1.3.4 - 2024-12-02

### Added
- Add `LinkInterface::customAttributes` for GraphQL queries.
- Element links now have a “Show Site Menu” setting for multi-sites.

### Fixed
- Fix an error with Typed Link migration.

## 1.3.3 - 2024-10-20

### Added
- Add support for Solspace Calendar Event links.

### Fixed
- Fix Hyper element links not being propagated correctly when adding new sites.

## 1.3.2 - 2024-10-09

### Added
- Typed Link field migrations now include an “Update Legacy Fields” button as a first-step in the migration process to fix incorrect Typed Link fields

### Changed
- Typed Link Field Content Migration now prioritize `linkedSiteId` over `siteId` to support cross site relations. (thanks @internetztube).

### Fixed
- Fix link types from initializing too early.

## 1.3.1 - 2024-09-17

### Fixed
- Add back handling for when Hyper is initialised before Craft is ready, but log exception and stack trace.

## 1.3.0 - 2024-09-14

### Added
- Add a more descriptive warning when Hyper is initialized before Craft is.
- Link types now can specify any required plugins via `getRequiredPlugins()`.

### Changed
- Improve handling of link types that are invalid (removed or unavailable).
- Hyper will now throw a fatal error if an element query is made before Craft is initialized (as per Craft best practices).

## 1.2.2 - 2024-09-07

### Added
- Add extra error logging for Matrix and Super Table fields for Typed Link field migration.
- Add “safe” attributes for various link properties to allow `setAttributes` correctly.
- Add `linkUri` to the GraphQL `LinkInterface` class.

## 1.2.1 - 2024-08-08

### Fixed
- Fix a compatibility issue with Craft 4.11.x.

## 1.2.0 - 2024-07-21

### Added
- Add `Link::linkUri`.
- Add “Create backup” checkbox for migrations.
- Add `create-backup` console command option for migrations.
- Add missing descriptions for console commands.

### Changed
- Change element-based links properly checking if their linked-to element is “empty”. For example, linking to a disabled element will now make `isEmpty` return true.
- Improve GraphQL Schema generation performance. (thanks @markhuot).
- Handle migration of anchor-only URLs for Typed Link fields.

### Fixed
- Fix Typed Link migration for Site link types.
- Fix parsing emoji's in link URLs. (thanks @sfsmfc).

## 1.1.32 - 2024-06-15

### Added
- Add `Link::lowerDisplayName`.

### Changed
- Change `Link::lowerDisplayName` to `Link::lowerClassDisplayName`.
- Change `Link::displayNameSlug` to `Link::classDisplayNameSlug`.

### Fixed
- Fix an error where min/max links are validated for non-multi link fields.
- Fix an error for not handling invalid link content correctly.
- Fix some JS not initializing for some fields when switching link types.

## 1.1.31 - 2024-05-31

### Changed
- Update non-English translations.
- Update English translations.
- Improve instructions text contrast for sub-fields.

### Fixed
- Fix link text returning a value when an invalid link.
- Fix an error when determining the link text automatically when the `linkText` field is excluded from the link type.
- Fix link type placeholder not being able to be overwritten.
- Fix Link Type labels not being translated.
- Fix link type translations.

## 1.1.30 - 2024-05-18

### Changed
- Hyper link’s `text` now uses the placeholder for the field if defined, otherwise falling back to “Read more”.

## 1.1.29 - 2024-05-11

### Added
- Add console migration for Typed Link fields (legacy) for older Typed Link installs.

### Changed
- Update French translations.
- Changed the default text for links to `Read more` when text cannot be resolved. This improves URL-based links not relying on text to be defined to render the link at all.

### Fixed
- Fix an error when setting the element cache. (thanks @boboldehampsink).
- Fix an error where custom text set on a link is retained next time the same link is rendered (without custom text).

## 1.1.28 - 2024-04-29

### Changed
- Update non-English translations.
- Update English translations.

### Fixed
- Fix an error with custom fields retaining values after initial creation.
- Fix other link plugin migrations where owner fields like Matrix and Super Table were incorrectly referenced.
- Fix `Link::getText()` not using a defined fallback text value correctly.
- Fix programmatically creating links not working for some link types.

## 1.1.27 - 2024-04-10

### Added
- Add `Link::getLinkType()` to return the `LinkInterface` for the link’s type.

### Changed
- New element-based links on a multi-site now propagate the linked-to element for the same owner site.

### Fixed
- Fix link type dropdown styling on Safari.
- Fix field changes being triggered when no changes had been made.

## 1.1.26 - 2024-03-29

### Added
- Add Formie forms as a link type.

### Fixed
- Fix an error when limiting link types and removing the current link type of a link.
- Fix Shopify Product link type label.
- Fix Typed Link migration not including suffixes for element link types.
- Fix an error where other field content would be cleared when Hyper field content was initialized at the same time.
- Fix Typed Link migration not including suffixes for element link types.

## 1.1.25 - 2024-03-23

### Fixed
- Fix validation not working correctly for link blocks.

## 1.1.24 - 2024-03-22

### Fixed
- Fix an error when creating new link blocks, not respecting the default link type.

## 1.1.23 - 2024-03-22

### Added
- Add field migration note for when no fields are found to migrate.
- Add counter to field migration utility to make it easier to troubleshoot any failed fields.

### Changed
- Link blocks no longer show a border around the block for single links, when the header is hidden.
- Link block headers now hide the header when not required.

### Fixed
- Fix an error if an existing link block is set to a type that’s no longer in its allowed types.
- Fix an error with Embed links with image processing.
- Fix an error when rendering Commerce Variant links.
- Fix UI overflow for field.
- Fix Typed Link migration for multi-site installs.

## 1.1.22 - 2024-03-18

### Added
- Add `backupOnMigrate` plugin setting to control whether backup are performed when migrating from another link plugin.

## 1.1.21 - 2024-03-04

### Added
- Add the ability to set the column type for Hyper fields.

### Changed
- Embed link types now create `<iframe>` elements when embed responses don’t contain them.

### Fixed
- Fix custom attributes not saving correctly.
- Fix Selectize fields not working properly when re-ordering link blocks which Hyper was contained in a Matrix/Super Table field.

## 1.1.20 - 2024-01-30

### Added
- Add the ability to make the `linkValue` a required field.

### Fixed
- Fix element-based link types not validating correctly when a non-uri element is selected.
- Fix being unable to select User elements for User link type.
- Fix when making changes to a link, switching between link types would not retain any changes.

## 1.1.19 - 2023-12-20

### Added
- Add validation support for Embed fields, when supplied with an invalid URL.
- Add `imageWidth` and `imageHeight` to embed data for Embed fields, when `resolveHiResEmbedImage` is enabled.

### Fixed
- Fix an error when fetching an invalid URL for Embed links.

## 1.1.18 - 2023-12-08

### Added
- Add “allowed domains” plugin setting, to control what domains are allowed to be used in Embed link types.
- Add `resolveHiResEmbedImage` for Embed fields to resolve hi-resolution images for embed data.
- Add “Embed Preview” field layout UI element.
- Add `linkValue` to GraphQL queries for Hyper fields for the raw value of the link (useful for embed link types).
- Add extra logging when unable to render a Hyper field block.
- Add error logging to Embed link types.

### Changed
- Improve Embed link type performance when saving elements.
- Embed link types now fetch the most hi-res image available.
- Embed links now include the `description` for the link’s `title` attribute, if “Link Title” field is enabled.

### Fixed
- Fix Embed link type fetching extra times when the link’s URL hasn’t changed.
- Fix support for Embed v3 for Embed links, when other plugins (`spicyweb/craft-embedded-assets`) still use it.
- Fix an error when deleting link blocks.
- Fix Assets fields rendering the “Upload files” button multiple times when re-rendering.
- Fix styles when dragging link blocks.

## 1.1.17 - 2023-11-25

### Added
- Add blocktype errors for Matrix and Super Table fields when migrating from Typed Link fields.

### Fixed
- Fix an error when invalid `linkValue` was set for element link types.
- Fix an error with linkField `autofocus` being incorrectly set.
- Fix an issue with setting custom `linkText` when rendering fields. `text` should now be used.

### Deprecated
- Deprecate setting `linkText` when calling `getLink()`. Use `text` instead.

## 1.1.16 - 2023-10-26

### Fixed
- Fix an error when deleting a link block.
- Fix an error for non-multiple links and some fields in the slide-out editor.

## 1.1.15 - 2023-10-12

### Fixed
- Fix missing templates for Shopify Product link types.

## 1.1.14 - 2023-10-03

### Fixed
- Fix some visual inconsistencies with link blocks.
- Fix an error for nested Hyper fields.
- Fix save button for plugin settings.
- Fix an error when re-ordering link blocks.

## 1.1.13 - 2023-09-25

### Fixed
- Fix missing translations.
- Fix link block background clip.
- Fix field handles not showing for link attributes and custom fields.
- Fix an issue when re-ordering multiple links.

## 1.1.12 - 2023-09-15

### Added
- Add support for Shopify Product links.

### Changed
- Update cache after slug/uri changes. (thanks @nateiler).

### Fixed
- Fix an error for some field setups and failing linktypes.
- Fix fields in the settings slideout not saving correctly in some cases.
- Fix a visual bug when dragging multiple Hyper link blocks in the element slideout.
- Fix multi-link “Add link” buttons not working correctly for nested Hyper fields.
- Fix field not initializing correctly in Super Table or Matrix field settings.
- Fix being unable to pick Variants for Variant link type.

## 1.1.11 - 2023-08-10

### Added
- Add `Link::checkElementUri()`.

### Fixed
- Fix some fields not having their JS initialized when used in the link type “Content” tab.
- Fix an error with Matrix (and some other fields) caused by incorrect Linktype validation calls when saving a Hyper field.
- Fix incorrect results when trying to eager-load Hyper fields.
- Fix an error when Hyper fields are initialized too early, before Craft and Hyper are ready.
- Fix lightswitch UI on Craft 4.4.16+.
- Fix “fresh” check for blocks, affecting some defaults for some fields (Button Box) saving over content.

## 1.1.10 - 2023-07-21

### Added
- Add support for `rel` in custom attributes field value, when also enabling “new window”.
- Add extra debugging message for Linkit migration when link types cannot be migrated.
- Add support for migrating Product link type for LinkIt.

### Changed
- The Link type dropdown now shows as disabled if only a single link type.

### Fixed
- Fix nested Hyper fields not working correctly.
- Fix an error where checking if Craft was initialized too early results in empty Hyper fields.

## 1.1.9 - 2023-07-11

### Added
- Add French translations. (thanks @scandella).
- Add custom link type checks to migrations.
- Add cache utility to clear caches for element links.

### Changed
- Update link field migrations to disable any link types that weren’t present in the respective original link plugin (e.g. Embed).
- Field settings now no longer open the settings for the first link type automatically.

### Fixed
- Fix LinkIt migration for social media URLs (Facebook, Twitter, etc), not migrating correctly.
- Fix translations for some strings.
- Fix an error when Hyper fields are initialized too early, before Craft and Hyper are ready.
- Fix default new window setting for multiple link version not working correctly. (thanks @JeroenOnstuimig).

## 1.1.8 - 2023-06-25

### Added
- Add link types to GraphQL queries.
- Add `Link::isElement()`.

### Changed
- Element links now only return an element value when the linked-to element is enabled.

### Fixed
- Fix GraphQL queries containing `isElement` and `isEmpty`.
- Fix `LinkInterface` not being registered properly as a GraphQL interface.
- Fix some field layout elements not allowing custom instructions text.
- Fix an error when uninstalling third-party elements that register a link type.

## 1.1.7 - 2023-05-27

### Fixed
- Fix Feed Me support for older Feed Me versions (pre 5.1.1.1).

## 1.1.6 - 2023-05-17

### Fixed
- Fix a migration error with Typed Link fields in Vizy fields.
- Fix an issue where Hyper fields weren’t working in Vizy fields.

## 1.1.5 - 2023-05-11

### Added
- Add compatibility with Vizy 2.1.x.

### Changed
- Allow `text` and `linkText` options to override link text for `getLink()` calls.
- Link attributes defined in the field settings can now be overridden in templates.

### Fixed
- Fix an error in some cases with an empty element select modal.
- Fix place link type settings not saving correctly.
- Fix an issue using Smith to clone Matrix fields containing Hyper fields.
- Fix classes define in templates not merging with field settings classes.

## 1.1.4 - 2023-04-07

### Added
- `LinkCollection` now implements `ArrayAccess` to allow index-access for Hyper field values.

### Fixed
- Fix some HTML characters being stripped incorrectly due to LitEmoji processing.
- Fix HTML characters not being encoded/decoded correctly for field values.

## 1.1.3 - 2023-04-04

### Fixed
- Fix empty link states for Email and Phone links.
- Fix an error when creating the field cache for new fields.
- Increase z-index for tooltips when in live preview or editor slide-out.

## 1.1.2 - 2023-03-14

### Fixed
- Fix an error with Commerce Product/Variant link types.

## 1.1.1 - 2023-03-07

### Fixed
- Fix an issue registering link types when Hyper isn’t fully initialized.
- Fix an error with element caches for Asset links.

## 1.1.0 - 2023-03-05

### Added
- Add Commerce Product and Variant link types.
- Add `hyper/migrate/typed-link-field` console command for migration.
- Add `hyper/migrate/typed-link-content` console command for migration.
- Add `hyper/migrate/linkit-field` console command for migration.
- Add `hyper/migrate/linkit-content` console command for migration.
- Add `hyper/migrate/link-field` console command for migration.
- Add `hyper/migrate/link-content` console command for migration.
- Add `embedDetectorsSettings` to pass to embed settings. (thanks @kylecotter).
- Add `embedHeaders` plugin setting to provide settings for Embed link fetching.
- Add `embedClientSettings` plugin setting to provide settings for Embed link fetching.

### Changed
- Improve third-party link field content migration. You can now run the migration for the field and content separately and safely multiple times, and per-environment.
- Update multi-link fields to not show a link type dropdown when only one link type is available.

### Fixed
- Fix select fields not working for link blocks when re-ordered for Craft 4.4+.
- Fix Redactor not working correctly for link blocks when re-ordering.
- Fix an visual overflow issue for link blocks.
- Fix asset link types not working correctly to select assets.
- Fix multi-link fields not allowing all links to be removed.
- Fix a infinite loop issue when link types contain custom fields.
- Fix an error when Hyper hasn’t been fully initialised yet, setting link type objects.
- Fix an issue where a disabled link type could be chosen as the default for the field.

## 1.0.5.2 - 2023-03-01

### Fixed
- Fix settings icon not appearing for multi-link fields.
- Fix a potential error with field layout config when saving fields.

## 1.0.5.1 - 2023-03-01

### Fixed
- Fix settings icon not appearing for multi-link fields.

## 1.0.5 - 2023-03-01

### Added
- Add error text when unable to render the link’s HTML for general errors.
- Add error text when unable to render the link’s HTML due to field layout issues.

### Fixed
- Fix an error with invalid field layout data..
- Fix multi-link fields with a single tab for linktype settings throwing an error.
- Fix project config change inconsistencies for link types.
- Fix element cache for element links not working correctly for multi-site installs.
- Fix incorrect `valueType()` for field.
- Fix an error when deleting a Matrix or Super Table block type throwing an error with Hyper fields.
- Fix link type field layouts not persisting once edited.
- Fix link types not saving a custom order in the field settings.
- Fix an error when running project config rebuild.

## 1.0.4 - 2023-02-21

### Fixed
- Fix classes not applying with `getLink({ class: ‘…’ })`.
- Fix a migration issue for Vizy fields containing Super Table/Matrix fields with links.

## 1.0.3 - 2023-02-18

### Fixed
- Fix an error migrating Typed Link fields for element-based links with cache data.
- Fix an error when migrating Typed Link fields, when multiple ones are in a Matrix field.
- Fix a visual gap for new link button for multi-link fields.
- Fix an error when rendering fields that used to have an element for the link value, not being `null`.

## 1.0.2 - 2023-02-16

### Added
- Add `asString` as a param to `Link::getLinkAttributes()`.

### Fixed
- Fix custom link text not overriding for Element or Site link types.

## 1.0.1 - 2023-02-16

### Added
- Add more logging more failed content table migrations.
- Add UID to field migration output for fields.

### Fixed
- Fix an unhandled error when migrating, where a corresponding Hyper link type cannot be found.
- Fix a potential error when migrating fields.
- Fix an error when migrating empty field content.
- Fix an error with field settings not having their enabled link type state set correctly.
- Fix a validation error when saving element drafts.

## 1.0.0 - 2023-02-14

### Added
- Initial release
