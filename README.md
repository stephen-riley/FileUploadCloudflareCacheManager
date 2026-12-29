# FileUploadCloudflareCacheManager

A lightweight MediaWiki 1.45+ extension that keeps local thumbnails and Cloudflare's edge cache in sync when an existing uploaded file is overwritten:

- **Overwrite-only:** Checks primary DB file history via `FileSelectQueryBuilder::newForOldFile()` (compatible with both legacy `oldimage` and normalized `file`/`filerevision` schemas). Brand-new uploads with no prior version are skipped.
- **Local thumbnail cleanup:** Recursively collects all thumbnail/variant files inside the file's hash directory in `thumb` storage and deletes them (plus empty variant directories) *before* queuing the Cloudflare purge, so a subsequent cache `MISS` cannot re-populate Cloudflare from a stale render.
- **Free-tier safe exact-URL purges:** Uses `POST https://api.cloudflare.com/client/v4/zones/{zoneId}/purge_cache` with `{"files": [...]}` in batches of at most 30 URLs.
- **Non-blocking:** Queues a `cloudflarePurgeFileCache` job on MediaWiki's job queue (e.g., Redis) after DB transaction commit so uploads are never blocked by HTTP requests to Cloudflare.

## Installation

1. Ensure this repository is placed at `extensions/FileUploadCloudflareCacheManager/`.
2. Enable and configure it in `LocalSettings.php`:

```php
wfLoadExtension( 'FileUploadCloudflareCacheManager' );

$wgCloudflareCacheManagerEnabled = true;
$wgCloudflareCacheManagerZoneId = 'YOUR_CLOUDFLARE_ZONE_ID';
$wgCloudflareCacheManagerApiToken = 'YOUR_ZONE_CACHE_PURGE_API_TOKEN';

// Optional overrides:
$wgCloudflareCacheManagerBaseUrl = ''; // Falls back to $wgCanonicalServer, then $wgServer
$wgCloudflareCacheManagerPurgeFilePage = true;
$wgCloudflareCacheManagerPurgeLocalThumbs = true;
$wgCloudflareCacheManagerDebugLog = false;
```

Keep real credentials in `LocalSettings.php` (or environment variables read there) and never commit them to this repository.

## Configuration

| Variable | Type | Default | Description |
| --- | --- | --- | --- |
| `$wgCloudflareCacheManagerEnabled` | `bool` | `false` | Master toggle (keep `false` on staging/sandbox wikis if desired). |
| `$wgCloudflareCacheManagerZoneId` | `string` | `""` | Cloudflare Zone ID. |
| `$wgCloudflareCacheManagerApiToken` | `string` | `""` | Cloudflare API token scoped to **Zone → Cache Purge**. |
| `$wgCloudflareCacheManagerBaseUrl` | `string` | `""` | Public origin URL used to build absolute purge URLs. Falls back to `$wgCanonicalServer`, then `$wgServer`. |
| `$wgCloudflareCacheManagerPurgeFilePage` | `bool` | `true` | Include the `File:<DBkey>` description page URL in the purge list. |
| `$wgCloudflareCacheManagerPurgeLocalThumbs` | `bool` | `true` | Delete existing local thumbnails before queuing the Cloudflare purge. |
| `$wgCloudflareCacheManagerDebugLog` | `bool` | `false` | Emit verbose debug logs on channel `FileUploadCloudflareCacheManager`. |

## Logging

The extension logs on the `FileUploadCloudflareCacheManager` channel. To capture debug output in `LocalSettings.php`:

```php
$wgDebugLogGroups['FileUploadCloudflareCacheManager'] = '/var/log/mediawiki/cf-file-purge.log';
```

Non-2xx responses, invalid JSON, transport errors, and `"success": false` responses from Cloudflare are logged as warnings without stalling the job queue. API tokens are never logged.

## Notes on Thumbnail Cleanup Timing

During standard web uploads (`Special:Upload` / `action=upload`), `UploadComplete` runs inside the DB transaction before MediaWiki's `PRESEND` deferred update invokes `LocalFile::purgeThumbnails()`, so existing thumbnails are still present for both URL collection and deletion.

For CLI uploads where deferred updates may have already purged thumbnails before `UploadComplete` fires, any missing thumbnail directory is handled gracefully and the original file URL (plus optional `File:` description page URL) is still purged.

## Verification

1. **Brand-new upload:** Upload a new filename and confirm no `cloudflarePurgeFileCache` job is queued.
2. **Overwrite upload:** Re-upload under the same filename and confirm:
   - Existing files under `images/thumb/<hash>/<name>/` are removed.
   - A `cloudflarePurgeFileCache` job is queued.
3. **Run/monitor job queue:**
   ```bash
   php maintenance/run.php runJobs --type=cloudflarePurgeFileCache
   ```
   (or check `mw-jobrunner` logs).
4. **Verify Cloudflare headers:**
   ```bash
   curl -sI https://your-wiki.example/images/<hash>/<filename> | grep -i cf-cache-status
   curl -sI https://your-wiki.example/images/thumb/<hash>/<filename>/<size>px-<filename> | grep -i cf-cache-status
   ```
   Confirm `cf-cache-status` transitions from `HIT` to `MISS` (or `DYNAMIC`) after overwriting.
