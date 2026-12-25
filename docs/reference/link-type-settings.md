# Link Type Settings

Each link type has a definition containing its handle, label, enabled state, options and field layout. A Hyper field resolves these definitions from its selected shared config or its own Custom settings.

Editors see the layout when creating a link in the control panel. In templates, values are available on the [Link](/reference/link) object.

## Link Type Definition

::: reference
### `label`

**Type:** `string|null`

The label editors see when choosing a link type.
:::

::: reference
### `handle`

**Type:** `string|null`

The name used to identify this type in saved content (`linkTypeHandle`), GraphQL queries and links shared across sites. Built-in types use a short, read-only **type key** (`url`, `entry`, …). Custom instances generate an editable handle from their label. The settings builder includes a copy button for programmatic saves.
:::

::: reference
### `enabled`

**Type:** `bool`

Whether editors can select this type.
:::

::: reference
### `isCustom`

**Type:** `bool`

Whether this row is a custom instance (e.g. a second Entry type scoped to one section).
:::


Type-specific settings (element **sources**, selection label, URI filters, **selectable element conditions** for Entry/Asset/User, etc.) are stored on the definition and exposed on the registry link type class. See [Link Types](/feature-tour/link-types) for built-in types.

### Selectable Element Conditions

Entry, Asset, and User link types support Craft’s **Selectable {Type} Condition** builder to narrow the elements editors can select.

- Configured per link type under field settings, or via [link type configs](/feature-tour/link-type-configs).
- Applied to the CP element select modal and multi-link bulk-add picker.
- Stored as `selectionCondition` on the link type definition in project config.

Sources still limit *where* you pick from; the condition limits *which* elements within those sources are selectable.

## Native Layout Fields

These field layout elements ship with Hyper. Add them per link type under the Hyper field’s **Custom → Link Types → [type] → Link Fields** settings, or in its shared Link Type Config.

| Layout field | Link attribute | Template access | Notes |
| --- | --- | --- | --- |
| **Link** | `linkValue` | `linkValue`, type-specific helpers | Type-specific input (URL field, element selector, etc.). Value serialises into `linkValue`. |
| **Link Text** | `linkText` | `linkText`, `text`, `customLinkText` | `text` applies layout defaults and the element title fallback. `linkText` and `customLinkText` only return what the author entered. |
| **Link Title** | `linkTitle` | `linkTitle` | HTML `title` attribute. |
| **Aria Label** | `ariaLabel` | `ariaLabel` | HTML `aria-label` attribute. **Not** in the default layout — add via the field layout designer. |
| **Classes** | `classes` | `classes` | HTML `class` attribute. |
| **Url Suffix** | `urlSuffix` | `urlSuffix` | Appended to resolved URL (`?query`, `#fragment`, path segments). |
| **Custom Attributes** | `customAttributes` | `getCustomAttributes()`, `customAttributes` | HTML attribute name/value pairs. `getCustomAttributes()` and rendered links leave out invalid names and event-handler attributes. `customAttributes` holds the saved rows unvalidated. |
| **New Window** | `newWindow` | `newWindow`, `target` | Lightswitch in the layout. **Not** in the default layout (same as ARIA Label). When added, the header switch is hidden for that link type. Field setting **Enable New Window in Header** must still be on. |
| **Embed Preview** | — | — | CP-only preview for Embed link types. |

Custom Craft fields and UI elements can be added to the layout. Values serialise into the link’s custom field content keyed by layout element UID.

## Layout Tabs

When a layout has more than one tab, editors switch between those tabs in the link header.

### Where to Put `linkValue`

Keep the primary **Link** (`linkValue`) field on the **first tab**. Editors need to see the destination when they open a link. Moving `linkValue` to a later tab makes empty or incomplete links easy to miss.

Use additional tabs for secondary attributes (URL Suffix, classes, custom fields), not for the core target value.

::: tip
Manage shared link types in [Link Type Configs](/feature-tour/link-type-configs). Choose a named config to share settings, or **Custom** to keep settings on one field.
:::
