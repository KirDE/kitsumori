# Shared downloader API

## Selection and rollback

An optional [shared NAS queue](youtube-nas.md) takes precedence over the
social downloader for YouTube and Threads. Without `shared.youtubeNas`,
the following defaults apply.

Three independent platform settings apply to all bots, including new downloads,
edits, Retry callbacks and queued work. There is no automatic provider fallback.

| Key | Default | Other value |
| --- | --- | --- |
| `shared.mediaDownloader` | `libreget` for Instagram posts and Reels, Threads, TikTok, YouTube, Facebook, X/Twitter and Pinterest | `rapidapi` restores the legacy social client and skips Threads |
| `shared.instagramStoriesDownloader` | `rapidapi` for [individual Instagram Stories](instagram-stories.md) with the existing `shared.instaDownloaderRapidApiKeys` pool | `disabled` pauses Story downloads |
| `shared.spotifyDownloader` | `rapidapi` with the existing `shared.rapidApiSpotifyKey` | `disabled` pauses Spotify downloads, including short links |

Each link in a message uses its own route. LibreGet never reads the social key
pool or calls RapidAPI. Paused Stories and Spotify links keep an explanatory
failure and Retry. Changing the social client leaves both switches untouched.

To restore the legacy social client, obtain the current revision with
`php cli_platform_settings.php --status`, then use the
[platform editor](platform-config.md#resolution-and-management) as the service account.

```sh
php cli_platform_settings.php --patch --revision="$revision" <<'JSON'
[{"path":["shared","mediaDownloader"],"value":"rapidapi"}]
JSON
```

Set the value to `libreget` with the next revision to switch back. To pause
Stories only, use the same command with this patch and a fresh revision.

```json
[{"path":["shared","instagramStoriesDownloader"],"value":"disabled"}]
```

To pause Spotify only, use the following patch. Set either switch to
`rapidapi` to resume that service.

```json
[{"path":["shared","spotifyDownloader"],"value":"disabled"}]
```

Version 2 installations edit the same shared keys in the single private file.
The next request or worker sees the change. Keep the existing social keys for
Stories and rollback. No new bot settings, migration, webhook, cron or restart is required.
Existing delivery records, queued work and historical logs remain.

## Linux installation and smoke test

The [container build](../scripts/libreget/Dockerfile) pins the standalone
[LibreGet v1.0.1 Linux x86-64 archive](https://github.com/OpenSelena/libreget/releases/tag/v1.0.1)
and [yt-dlp 2026.12.12](https://github.com/yt-dlp/yt-dlp/releases/tag/2026.12.12)
by SHA-256. The CLI reports `libreget 0.1.0` for this release. The extracted
CLI digest is `86d7f607266baa4ac342d8e061726e792ed5c438a09e422568448bcea5003f9e`.
The image includes Node 26.13.0, PHP 8.4 with cURL, GD and POSIX process
controls, CA certificates, GNU timeout, util-linux prlimit, ffmpeg and ffprobe.
The adapter selects LibreGet's bundled tool mode to avoid per-job engine updates.

Run from the repository root on Linux or in WSL. Supply a private file with one
authorized public post URL per line. Only the code needed for verification is
mounted. The smoke command has no platform bootstrap or Telegram client. It
reports sample numbers, media types, byte totals or safe diagnostics and exits
nonzero on an empty input or any failure. A successful smoke test removes all media.

```sh
docker build --platform linux/amd64 -t kitsumori-libreget:1.0.1 scripts/libreget
docker run --rm --network none kitsumori-libreget:1.0.1 libreget-cli --version
docker run --rm -i --init --read-only --cap-drop=ALL --security-opt=no-new-privileges \
  --pids-limit=180 --cpus=2 --memory=5g --tmpfs /tmp:exec,size=4G \
  -v "$PWD/Helpers:/engine/Helpers:ro" -v "$PWD/Instagram.php:/engine/Instagram.php:ro" \
  -v "$PWD/scripts/libreget:/engine/scripts/libreget:ro" \
  kitsumori-libreget:1.0.1 php /engine/scripts/libreget/smoke.php < "$authorized_urls"
```

For a containerized engine, copy the `bundle` stage into the PHP image's
`/usr/local/bin/` and include the listed system dependencies. For host PHP,
export only the three pinned binaries to an operator-owned directory outside
the public tree. Workers and deployment checks prepend `/opt/libreget/bin`
to the child process PATH. To use another directory set `LIBREGET_BIN_DIR`
in **both** PHP-FPM and CLI worker environments. Keep that directory
read-only to the bot. Use a Linux x86-64 glibc runtime.

```sh
private_bin=/opt/libreget/bin
docker build --platform linux/amd64 --target bundle \
  --output "type=local,dest=$private_bin" scripts/libreget
```

PHP invokes the tools directly. It needs no Docker socket or privileges.
The runtime temp filesystem must allow the standalone yt-dlp bundle to
unpack and execute. Allow outbound HTTPS to the enabled services and their
media CDNs. Verify on the deployment network before switching. Deployment
checks the selected engine's executables and process controls from CLI and
web PHP before replacing files. Select `rapidapi` in advance if the host
is still awaiting installation.

## LibreGet behavior

The adapter admits single-post URLs after the usual chat/channel checks.
It follows at most three short-link redirects within the original service
and strips tracking and playlist options. It uses argument arrays and a
private working directory per job. The two nonblocking slots are shared
across the installation. Each job gets 180 seconds including up to 40 for
metadata, a per-file size limit and a monitored 4 GB workspace. Use an
additional filesystem quota for a hard aggregate disk ceiling.

CLI downloads require a completed result with matching output files.
Numbered slides must be complete and unique, with at most 40 items. The
TikTok extractor appends a suffix after truncating long captions. To avoid
the Linux filename limit on those posts, the adapter reads LibreGet's
native list of up to 15 photo formats, fetches only the listed TikTok CDN
images over HTTPS without redirects and validates them under short local
names. Signed links never go into logs or process arguments.

Video must be strictly below 1,900,000,000 bytes. ffprobe verifies H.264,
AAC when present, duration and display dimensions. FFmpeg remuxes for
fast start and converts incompatible audio to AAC. Silent clips stay
silent. Size and codec failures can request 720p and 480p within the
original deadline. Sites may ignore a quality request. Missing media,
unsupported outputs and partial albums retain Retry. Acknowledged groups
are skipped on retry, including when a single final item failed.

For Instagram posts and Reels, FFmpeg converts non-H.264 video to H.264
at the original resolution. Compatible video and AAC tracks are copied.
Only video encoding requires admission. Across bots, one post can encode
at a time, leaving the other LibreGet slot available. In a rolling ten-minute
window each requester may start two such posts and each chat may start six.
An attempt counts even if encoding fails. Manual Retry charges the person
pressing the button. The shared temporary directory holds the lock and a
bounded record of timestamps and hashed requester and chat IDs.

All encoded slides and quality attempts in a post share 180 seconds of
source video, 7,200 frames and 12,441,600,000 decoded pixels. The pixel
budget covers 100 seconds at 1080×1920 and 60 fps. Before decoding, ffprobe
must establish a duration, dimensions up to 4096 per side and a frame rate
of at most 60 fps. The larger of the reported frame count and the estimate
from duration and frame rate counts against the budget. The encoding phase
has a 75-second wall deadline. Each FFmpeg encoder process gets at most
90 CPU seconds and 2 GiB of address space. A workload rejection ends the
attempt without automatic quality retries. The standalone smoke command
checks the same workload limits without Telegram admission.

Temporary files are removed after the job. Verified files for Telegram
use the existing shared media storage and video rotation. Captions use
the CLI title, which may be shorter than the source description.
`libreget_download` records in the bot-scoped Instagram log contain the
service, elapsed time and item count or a controlled failure reason.
Offline coverage lives in `tests/test_libreget*.php`, `tests/test_instagram_photo.php`
and `tests/test_instagram_video.php`.

### Instagram audience restrictions

When yt-dlp explicitly reports that Instagram limits a post or Reel to
certain audiences, the bot releases the source claim and explains that
the post is unavailable for public download. It skips the photo lookup
and offers no Retry for that restriction. An existing Retry warning is
updated in place without a button. Pending work leaves the queue.

An exit code alone, missing video or a generic availability error does
not establish an audience restriction. If another link in the same
message has a recoverable failure, its error takes priority and the
message keeps its shared Retry button.

### Single Instagram photos

For an Instagram `/p/<code>/` link, yt-dlp can report `No video in this post`
during LibreGet metadata extraction even when the public post contains a
photo. Only this failure triggers one anonymous page lookup in the existing
LibreGet job. It uses `KitsuMori/1.0`, `Accept: text/html` and
`Accept-Language: en-GB,en;q=0.9`. The lookup uses the remaining metadata
budget and reads at most 8 MiB.

The adapter reads only `application/json` scripts. Both
`result.data.xig_polaris_media.code` and the code inside
`if_not_gated_logged_out` must match the requested shortcode exactly.
Only a single photo (`media_type = 1`) qualifies. Recommendations,
video covers, carousels and gated data cannot supply a substitute.

The adapter selects the largest eligible `image_versions2.candidates`
entry or uses `display_uri` if no eligible candidate exists. It requests
one image over HTTPS from a subdomain of `cdninstagram.com` or `fbcdn.net`.
Neither request follows redirects. The 10,000,000-byte photo limit, GD
validation, shared storage, delivery acknowledgements and manual Retry
still apply. No provider switch or additional credentials are involved.

### Threads

The bot handles public Threads posts at `/@example/post/Ab_C-02` and
short links at `/t/Ab_C-02` and `/share/Ab_C-02`. All three forms work on
`threads.com` and `threads.net` with or without `www.`. The bot recognizes
these paths locally, strips tracking parameters and fragments and preserves
the case of the link ID. Profiles, searches and other paths are ignored.

With `shared.youtubeNas` configured, the [NAS worker](youtube-nas.md#threads)
resolves links and acquires media after chat and channel checks. The server
validates and delivers the entire post. An offline NAS leaves the job queued.
There is no fallback to a server-side lookup. An explicit Threads region
restriction ends the job with a notice and no Retry prompt. A page missing
post data alone still permits the public embed lookup and manual Retry.

Without the NAS, LibreGet resolves short links after chat and channel checks.
It follows up to three HTTPS redirects within the allowed Threads hosts.
The CLI receives only a validated direct post URL. A failed lookup releases
the claim and offers Retry. Short and direct links that resolve to the same
post share delivery acknowledgements for the source message, including edits.

The shared social module uses the independent `media_threads` switch
in chat settings. Migration 032 enables missing bot defaults and records
the change in the runtime settings audit. It preserves explicit opt-outs
and chat overrides. Older database policies without this key keep Threads
off until the migration runs.

For server-side acquisition, availability depends on access from the server.
A missing redirect, transient connection failure, HTTP 408, 429 or selected
5xx responses allow one extra HEAD request across the entire chain. The bot
waits two seconds or honors a longer Retry-After up to five seconds. Longer
delays go straight to manual Retry. Redirect targets still pass all checks.

If LibreGet reports a rate limit during `info`, the bot waits three seconds
and retries metadata once within the same 40-second budget. Both retries
stay in the original job and hold its claim. Neither repeats media transfer
or delivery. On failure the bot releases the claim and offers manual Retry.

### Compatibility check on 2026-12-30

Headless Debian container, ffmpeg 7.1.6. Read-only sampling of recent
successful lookups from December 29–30. No private links, media, chat
identities or credentials are stored here. Metadata success alone does
not establish delivery. No messages were sent to Telegram.

| Source and media | CLI info | Download and validation |
| --- | --- | --- |
| TikTok photos | 2/2 | Single image and all five slides recovered. Stock CLI failed on the long caption before the fix above. |
| TikTok video | 3/3 | Two complete H.264/AAC MP4 files passed at 576×1024 (25.59 s and 20.70 s). The third post had no separate video-only rendition. |
| Instagram photos | 1/2 | One image passed. The other post failed extraction, including on retry. |
| Instagram video | 3/3 | One complete H.264/AAC MP4 passed at 720×1280 (79.83 s). Two video-only streams passed a separate decode check. |
| Instagram Stories | Unsupported | CLI cannot verify the requested story ID. The separate RapidAPI route is covered by offline tests. |
| YouTube video | 3/3 | One short video tested with an AVC stream selector, MP4 validated. Other two metadata only. |
| X/Twitter video | 1/1 | Metadata only |
| Facebook and Pinterest | No recent authorized sample | Offline URL checks only |
| Spotify track | Rejected | Both CLI commands rejected a synthetic track offline. The separate RapidAPI route was tested with stubs. |
| Generated H.264 clips on isolated loopback | 2/2 | Real CLI downloaded both. ffprobe confirmed silent and AAC variants. |

The three complete social videos went through `LibreGet::download`, ffprobe
and full FFmpeg decoding. One TikTok post initially returned HEVC at
1080×1920, including on quality retries. Preferring muxed H.264 variants
before the generic MP4 fallback fixed it. For the other three posts the
test requested only isolated video streams from the bundled yt-dlp after
CLI metadata lookup. Both Instagram streams decoded as VP9 at 1080×1920.
Those checks do not establish Telegram compatibility or audio support.

The [1,800+ sites](https://github.com/OpenSelena/libreget/blob/v1.0.1/README.md#what-libreget-downloads)
include yt-dlp extractors. The [standalone CLI registry](https://github.com/OpenSelena/libreget/blob/v1.0.1/src-tauri/libreget-cli/src/commands/common.rs#L81-L99)
does not load desktop plugins. LibreGet's [Spotify tools](https://github.com/OpenSelena/libreget/blob/v1.0.1/README.md#L424-L434)
cover Spicetify and listening history. Both [Marketplace index URLs](https://github.com/OpenSelena/libreget/blob/v1.0.1/src-tauri/src/commands/plugins.rs#L250-L253)
returned HTTP 404 during the check. No compatible Spotify full-track
plugin was confirmed. The [pinned extractor](https://github.com/yt-dlp/yt-dlp/blob/2026.12.12/yt_dlp/extractor/unsupported.py#L21-L35)
explicitly rejects Spotify track URLs.

Mixed carousels, excessive size, lower quality, timeouts, file rejection,
bot isolation and concurrent delivery are covered by offline tests.

## RapidAPI mode

The remaining sections describe the retained legacy social v3 and Spotify
clients, including interpretation of old logs and quota handling.

## Credentials

The single private platform `config.php` owns `shared.instaDownloaderRapidApiKeys`,
a non-empty array of RapidAPI key strings. Thin bot entrypoints flatten this
shared configuration through `PlatformConfig`; they store no credentials. Only independently verified v3 keys belong in this active pool; failed
candidates remain in private backups only. Rotation stays enabled between the
verified keys. No downloader keys are embedded in source. The legacy singular config field is no longer used by this client.

The last successful key is kept in the existing per-bot
`instaDownloaderRapidApiKey` database state. It is accepted only while it remains
in the configured list. Removing a key from config revokes it immediately for
new requests. Configure the list once in the platform shared section; never copy it into
bot records, profiles, entrypoint files or the database-owned operational policy.

Only authentication/subscription-version failures and monthly exhaustion rotate
keys. Rotation visits each configured key at most once per lookup. Per-second
rate limits, transient failures and content restrictions do not cycle the pool.
No successful key means the existing error/quota recovery path remains active.

## Metadata request counts

The shared `instaLog_YYYY-MM.txt` records one `rapidapi_metadata_attempt` event
per metadata request, including same-key retries, rotation and pending-queue
rechecks. The key fingerprint stays stable across pool reordering and bot
instances. Events are grouped by request start month in UTC. The quota timestamp
records when the provider rejection was observed. An HTTP 429 without an
explicit monthly quota rejection is recorded as `rate_limit`.

Run `php scripts/rapidapi-monthly-report.php /path/to/instaLog_YYYY-MM.txt` to
see request, success and failure counts and the first observed monthly quota
rejection per key across the shared downloader pool. The report counts new
attempt events only. Provider billing and any missing historical attempts
cannot be inferred from these counts.

RapidAPI subscriptions are version-bound per application. The public endpoint
host is `social-media-video-downloader.p.rapidapi.com`; the different default
host in example OpenAPI documents is not an instruction to change production.
A key tied to the retired version returns a route error on v3. A real successful
media extraction, not a health check or an unrecognised endpoint, validates v3
access.

## Response logging rules

Record the complete provider response before normalization in the same attempt's
`response_body`. Keep every media variant and provider error. Use
`transport_error` only when no response arrives. An empty HTTP body is still
a response.

Preserve both `renderConfig.executionUrl` and `renderConfig.sseStatusUrl` in
`instaLog` and **Instagram Logs**. Keep the host, path and all non-secret query
parameters visible, even for signed URLs. Mask only credential values such as
API keys, access tokens, cookies and signatures. Never replace the entire render
URL with a placeholder. Apply masking only to the log and dashboard copies.

Expand an attempt in the authenticated viewer to inspect JSON or plain text.
Use its UTC timestamp, lookup ID and attempt number to follow retries across
key slots. Older summaries have no recorded body. Treat these logs as private
since they include media metadata and provider error details.

## Media contract

The adapter translates `error`, `contents[]` and `metadata` into the downloader's
internal links/photos format. It retains slide order, separate audio/video,
resolution, codec and file size. Instagram image sizes are alternatives;
TikTok photo-mode images are separate photos. Video covers are not sent as
extra photos. Ready files and assembled streams still undergo H.264/AAC,
size and ffprobe validation before sending to Telegram.

The trigger and provider adapter use the same normalized source URL.
Instagram mirrors and YouTube's privacy-enhanced embed host map to their
original domains. Facebook watch URLs accept a trailing slash and TikTok
accepts both video and photo posts. Audio streams with a slide index belong
only to that slide. A first clip without its own audio can use an unindexed
stream. It stays silent if the only audio belongs to later slides.

YouTube requests proxied links plus a high-resolution render fallback (at most
two provider credits per details call under the documented current contract).
The downloader uses the original render execution and SSE URLs with bounded
timeouts. Failed direct streams can fall back to a server render.

For a supported media URL, documented `not_found`, `unavailable`,
`signin_required` and `age_restricted` failures retain an error notice and Retry,
just like route/auth/transport errors. HTTP 200 without media is not success.
Instagram stories use the [single-media lookup](instagram-stories.md).

References:
- https://docs.smvd.xyz/api/
- https://docs.smvd.xyz/api/schema
- https://docs.rapidapi.com/docs/hub-listing-versioning-an-api.md

## X/Twitter and Pinterest

X/Twitter uses `/twitter/v3/post/details` with a status URL (including mobile,
photo/video suffixes and `t.co` short links). Pinterest uses
`/pinterest/v3/pin/details` with the pin URL, including regional domains and
`pin.it`, plus a high-resolution MP4 render option. Both reuse the same shared
verified v3 key pool; there are no per-platform or per-bot credential copies.

`media_twitter` and `media_pinterest` are normal database-backed chat/runtime
features and appear in chat settings for all bot themes. Migration 021 adds
missing bot-default flags with an audit revision; it preserves explicit false
values and all destination overrides. New code accepts older DB rows during the
additive rollout but treats the new capabilities as OFF until DB initialization.
Publish the feature definitions and compatibility validator before applying the
migration, then publish the handlers.

Photos, ordered mixed attachments, H.264 videos and silent MP4 GIFs are supported.
Raw HLS playlists are not uploaded as video; choose a compatible ready MP4 or
provider render, then validate the actual file. A failed render preparation must
not hide a legitimate photo pin. A supported post/short-link request that produces
no downloadable media keeps the error and Retry UI; auth/quota/transient errors
retain normal recovery. Profiles, boards and search pages are not download triggers.

## Error details and Spotify duration

First failure, every retry and exhausted-attempt notices include the current
concrete provider/HTTP/download/processing error, alongside the existing retry
count. Spotify upload rejections are retained as errors rather than treated as
success. Unknown causes have an explicit fallback. Only URL shapes without
a supported endpoint are ignored without API work. Telegram error notices are
bounded, localized at the presentation boundary, HTML-escaped and stripped of
credentials, signed URLs and private filesystem paths.

Spotify records one JSON event per metadata lookup in the monthly Spotify log.
It includes the bot, canonical track URL, available title, artists and album,
HTTP status, link availability and a sanitized failure reason. A successful
lookup does not confirm delivery to Telegram. The writer omits the download
URL and provider credentials. Older records with only a result and HTTP code
remain searchable, but cannot supply track names.

Spotify audio duration must be measured from the downloaded file (ffprobe, then
ID3 fallback), never copied from the original provider response: that response
can contain milliseconds or stale values. Pass measured integer seconds to
Telegram on initial send and retries. If the measurement is unavailable, omit
the parameter and let Telegram inspect the file. The Spotify client also uses
only the shared configured credential, with no embedded fallback key or verbose
credential-bearing cURL logs.

Spotify track URLs use the canonical track ID, including localized links with
tracking parameters. Only recognized short-link hosts trigger resolution.
Downloads stream to unique files in the runtime temporary directory with a
50,000,000-byte limit, a 10-second connection timeout and a 120-second total
timeout. The upload filename uses the artist and title and limits the stem to
200 UTF-8 bytes. The local file is removed after upload, rejection, cancellation
or transfer failure.

## Edits, retries and quota recovery

The social and Spotify modules reserve each normalized link for the original
bot, chat and message before requesting the provider. Confirmed deliveries
keep their reservations across edits. A Retry button covers all outstanding
links for its module in that message, including hidden links in captions.
Overlapping taps share a nonblocking lock. A retry tries every remaining link
and keeps its warning if any delivery fails.

Monthly quota recovery retains the source claim while the work is queued.
The social queue accepts up to 10 pending links per chat and 100 per bot.
If either limit is reached, new links keep Retry and older entries stay in
place. The five-minute cooldown starts at the initial quota rejection.
After handling a normal incoming message, the bot can retry one queued source
using its original chat, message and forum topic. Continued quota rejection
keeps the existing five-minute cooldown unless the configured key changes.
During this cooldown, the worker can process a queued LibreGet link without
resetting the RapidAPI timer. Paused Stories leave the queue with a Retry button.
Stories waiting for the [chat's hourly allowance](instagram-stories.md) stay
queued without blocking another eligible chat.

## Recoverable Instagram post processing

A missing/unavailable extraction response must not leave a permanent successful
source-message claim. Release its reservation and expose an error plus Retry
so a later edit/retry can recover when the provider becomes able to extract it.
For Instagram only, a `not_found`/`unavailable` error inside HTTP 200 receives one
bounded recheck on the **same verified key** through the existing rate limiter.
This is not credential rotation; explicit sign-in/private restrictions and other
platforms are not rechecked by this rule.

A download is not a delivered message. Single-photo, single-video and album
paths must inspect Telegram's acknowledgment. A rejection, empty response or
exception retains its concrete error and releases the failed source claim;
callbacks must not delete their warning on failed delivery. Successful delivery
still retains deduplication. Pending-queue cleanup must release the original
item's chat/message scope, not the current incoming message.


## Bounded video preparation

Video candidates retain resolution-first H.264 selection and ready-file priority at equal resolution. Each distinct signed source is fetched at most once per video attempt; successful streams are reused across audio combinations, failed or malformed videos do not trigger audio downloads, and temporary files are cleaned on completion/failure. No HEAD/Range preflight is assumed supported by the provider.

After metadata, each video gets a 180-second preparation budget, covering transfers, render requests, probing and FFmpeg. Transfers stop after 12 seconds without media-body bytes (headers alone do not count), after sustained speed below 16 KiB/s for 15 seconds, or on their remaining deadline/size limit. Active rate-limit waits cannot exceed that deadline. After 45 seconds of unsuccessful exploration, an untried ready format is prioritized; adaptive attempts reserve up to 45 seconds for a remaining ready fallback. Quality is not capped: a working higher-resolution assembled candidate still wins initially. Metadata and Telegram publication have separate limits; carousel budgets are per video. The final presentation-dimensions probe is separately capped at 10 seconds.

Renderer execution and SSE waits share the caller's remaining budget (at most 45 seconds per render attempt). Local FFmpeg/ffprobe run under the system `timeout` utility, checked at deployment. Existing unrelated rate-limit callers retain their original spacing.

Video processing events (`video_start`, `video_transfer`, `video_plan_failed`, `video_render`, `video_selected` and `video_finished`) record the request trace, hashed source identity, plan/stage, response headers/media-body timing, elapsed seconds, HTTP/cURL status, bytes and controlled failure reasons. Only the metadata attempt carries the provider response. Failed-source caching is request-local so a user-requested retry can obtain fresh metadata and try again.
