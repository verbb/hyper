# Migrating from oEmbed
Migrate [wrav/oembed](https://plugins.craftcms.com/oembed) fields to Hyper’s **Embed** link type.

## Control Panel
1. Backup your database and project config.
2. With `allowAdminChanges` enabled, open **Settings → Hyper → Migrations → oEmbed**.
3. Run **Migrate Fields**, deploy project config, then run **Migrate Content** on each environment.

## Console

```bash
php craft hyper/migrate/oembed --step=field
php craft hyper/migrate/oembed --step=content
php craft hyper/migrate/oembed --step=content --dry-run=1
```

## What Gets Mapped

| oEmbed | Hyper |
| --- | --- |
| Field type | Hyper field with Embed enabled (other types disabled) |
| Stored URL / `{ url: … }` | Embed `linkValue` (URL only) |

The migration saves each URL without contacting the provider, so migrated links render as plain links until Hyper has fetched their embed metadata. After running **Migrate Content** on an environment, fetch it there with [`hyper/content/refresh-embeds`](/developers/console-commands#hyper-content-refresh-embeds):

```shell
php craft hyper/content/refresh-embeds --dry-run=0
```

## Embedded Assets
[Spicy Web Embedded Assets](https://plugins.craftcms.com/embeddedassets) does not ship a separate field type — embeds live as Craft **Assets**. Prefer Hyper’s **Asset** link type for those volumes, or re-author as **Embed** URLs. There is no automatic Assets→Embed field swap (mixed image libraries are common).
