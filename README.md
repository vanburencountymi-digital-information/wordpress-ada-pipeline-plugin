# wordpress-ada-pipeline-plugin

Submits uploaded PDFs to [dice-document-pipeline-api](https://github.com/vanburencountymi-digital-information/dice-document-pipeline-api),
an external ADA remediation pipeline, for accessibility checking, then shows a color-coded status
badge in the Media Library once the result comes back. Works on any WordPress site — no dependency
on any other plugin.

## Requirements

- PHP 7.4 or higher — the floor WordPress will allow activation on (`Requires PHP` in the
  plugin header, mirrored in `composer.json`).
- Actively tested against PHP 8.3 only, matching the current production target. 7.4–8.2 are
  allowed to install but are not verified by CI (see `Dockerfile`) — if you hit a version-specific
  bug on one of those, please report it.

## Installation

Install like any normal WordPress plugin: copy this repo into `wp-content/plugins/`, then activate
it from the WordPress admin (Plugins screen). It does nothing until configured (below).

## Configuration

Add these to `wp-config.php`:

```php
define('ADA_REMEDIATION_API_BASE_URL', 'https://pipeline.example.org');
define('ADA_REMEDIATION_API_TOKEN', '...');        // token for this site's ServiceAccount
define('ADA_REMEDIATION_WEBHOOK_SECRET', '...');   // must match that ServiceAccount's webhook secret
```

All three are required — the plugin stays completely inactive until every one of them is set. Ask
whoever manages the remediation pipeline for a token and webhook secret for your site.

Optional:

```php
define('ADA_REMEDIATION_AUTO_REPLACE_FILE', true); // default false
```

When enabled, the plugin automatically overwrites a PDF's file in place once remediation finishes,
so the Media Library always serves the fixed version. Leave this off if you'd rather review results
manually before replacing anything, or if your site has a more specific integration that handles
file replacement itself (see "For developers" below).

```php
define('ADA_REMEDIATION_RETRY_INTERVAL_SECONDS', 1200);       // default 1200 (20 minutes)
define('ADA_REMEDIATION_RETRY_FINAL_INTERVAL_SECONDS', 7200); // default 7200 (2 hours)
```

If you've hit your pipeline usage limit because too many files are in progress at once, the plugin
tries again 4 times, waiting the first number of seconds each time, then once more after the second
number. If that fails too, the file shows as failed. If the limit is for a period of time (such as
files per day), the plugin waits until the pipeline says it resets.

- **First number:** about as long as the pipeline takes to start its next batch of files. 20 minutes
  suits a pipeline that runs every 15 to 20 minutes.
- **Second number:** long enough for your longest document. 2 hours covers most.

Leave both out to use the defaults. A number above one day (86400) counts as one day. Anything
that isn't a whole number above zero is ignored.

## Usage

Upload a PDF through the normal Media Library. A colored dot appears in the "ADA Remediation
Status" column, updating automatically as the file moves through checking:

| Color | Meaning |
|---|---|
| ⚪ Light blue | Queued — waiting to be sent to the pipeline |
| 🟣 Purple | Retrying — you've hit your pipeline usage limit; the plugin will try again automatically |
| 🔵 Blue | In progress — the pipeline is checking/remediating it |
| 🟢 Dark green | Compliant |
| 🟢 Light green | Remediated, minor issues remain |
| 🟡 Yellow | Remediated, major issues remain |
| 🔴 Red | Remediated, critical or unclassified issues remain |
| ⚫ Gray | No result available (check failed, or was skipped) |

Hover over the dot for the same information as text. For a file that failed to send, it also says
why, and so does `sync-results` when it reports the file as failed.

## For developers

- `AdaRemediationClient\Client::submit_attachment(int $attachment_id, array $context = [])` — call
  this directly to submit any attachment, instead of waiting for the automatic upload trigger.
- `ada_remediation_auto_trigger_on_upload` (filter, `bool`) — return `false` to stop the plugin from
  automatically submitting a PDF on upload, e.g. if your own code calls `submit_attachment()` from a
  richer hook instead.
- `ada_remediation_bulk_sources` (filter, `array`) — add a named list of attachments for a bulk
  command to work through: `$sources['myplugin_documents'] = fn( array $args ): array => [ 12, 15 ];`.
  Use a name starting with your plugin's, so two plugins can't overwrite each other. The function
  returns attachment IDs **from lowest to highest, each once**, and only IDs above `$args['after_id']`
  when it is set. It must sort before it applies `$args['limit']`, so "the first ten" is the same ten
  every time; the plugin throws if the order is wrong. If you put `after_id` in a SQL query, use
  `$wpdb->prepare()`. Work in batches by passing `limit`, then
  `after_id` = the last ID of the batch before. With no source registered, a bulk command selects
  nothing. If your function can't read its list, throw a `RuntimeException` with a message (don't
  return an empty list): the command prints it and stops.
- `ada_remediation_result` (action, `int $attachment_id, array $result`) — fires once per processed
  webhook, after the badge is updated. `$result` includes `status`, `badge`, `pipeline_version`,
  `verification_results`, and `download_url` (the remediated file, when one exists).
- `ada_remediation_suppress_file_replacement` (filter, `bool`) — return `true` to stop the plugin's
  own `ADA_REMEDIATION_AUTO_REPLACE_FILE` behavior for a given result, e.g. if you're replacing the
  file yourself in a hook on `ada_remediation_result`.
- `AdaRemediationClient\Media_Library_Badge_Column::BADGE_COLORS` / `::TOOLTIP_LABELS` — the badge
  color/label maps from the table above, as PHP arrays keyed by badge state. Public so they can be read directly and repurposed, extended, etc.
  (e.g. `county-ada-pipeline-adapter`'s Document-edit-screen metabox does this).

## Fetching finished results in bulk

`wp ada-remediation sync-results` asks the pipeline for the finished result of each file in a batch,
and never starts a new job. A file with no finished result is reported as "not imported" and left
alone. A file that already has a result here is counted and not sent again.

```
wp ada-remediation sync-results <source> --limit=10 --dry-run   # see what would happen
wp ada-remediation sync-results <source> --limit=10             # do it
wp ada-remediation sync-results <source> --limit=10 --after-id=1234   # the next batch
wp ada-remediation sync-results --ids=12,15,40                  # an exact list
```

- Files come from a source another plugin registers (see `ada_remediation_bulk_sources` above), lowest
  ID first, so the same options pick the same files. To repeat an exact batch, keep its IDs and use
  `--ids`.
- A source needs `--limit=<number>` or `--all`, so a forgotten `--limit` can't start a huge run.
- It stops at once if the pipeline's rate limit is reached, and after `--max-failures` (default 5)
  failures in a row. It then prints the `--after-id` to carry on from.
- `--sleep=<seconds>` waits between files. The exit code is 1 if any file failed or it stopped early.

### Listing files for the local backfill

```
wp ada-remediation sync-results <source> --all --dry-run --format=csv > ~/manifest-2026-12-23.csv
```

This writes one line per file the sync would send: `sequence,key,external_id,content_hash`, lowest
attachment ID first, with no header. The pipeline's `remediate_manifest_pdfs_local` command reads it.

- The files must be in a bucket through Advanced Media Offloader; `key` is each file's path there.
- A file that can't be listed is named on screen with the reason, and the command exits with 1.
- Write it outside the web root, as above, so nobody can download the list.
- Once a backfill has started, keep its manifest unchanged: a new list counts as a new backfill, so
  write it to a new file name.
- A file with no local copy is downloaded to work out its hash, so a large site takes a while.

## Fetching results that never arrived

The pipeline normally sends each result to your site. If one is lost, the file stays "pending" or
shows an error. `reconcile` asks the pipeline about each waiting file and applies any finished result.
It never starts a new job.

```
wp ada-remediation reconcile --dry-run          # list the files it would check
wp ada-remediation reconcile --limit=20         # check 20 of them
wp ada-remediation reconcile                    # check them all
wp ada-remediation reconcile --ids=12,15,40     # check these
```

- It checks PDFs marked queued, retrying, pending or error. A file still waiting to be sent is left alone.
- It is also the quick way to finish off after `sync-results`, without waiting for results to be sent.
- "Pipeline still working" means run it again later. "Pipeline has no record of the file" means the
  file was never received, so submit it again.
- "Result applied" means the result was recorded and the file swap was tried. If the swap failed, the
  remediation log has a warning. To redo it, force a resubmit (the Resubmit button on county sites);
  a plain submit does not redo the swap.
- It waits 1 second between files (`--sleep`), and stops at the rate limit or after `--max-failures`
  (default 5) failures in a row. Carry on with `--after-id`.

Both commands first wait up to two minutes for the pipeline to start.

## Testing

```
make build    # build the Docker image (once)
make install  # install Composer dependencies (once, and after editing composer.json)
make test     # run the test suite
```
