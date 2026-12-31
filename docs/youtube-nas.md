# Outbound YouTube and Threads download worker

`shared.youtubeNas` enables a single installation-wide queue for eligible YouTube and Threads links, including edits, manual retries and pending quota work. Without it, the existing provider selection applies. Other sites, the Telegram webhook, scheduler and SQL schema are unchanged.

Use only public media you have permission to download and share. Both services use the same NAS, admission budgets, queue directory, dispatcher and private configuration. The server keeps all Telegram and tenant context. The NAS receives only a random lease and a service-specific source identifier.

## YouTube

The YouTube identifier is an 11-character video ID. The NAS runs the pinned yt-dlp directly without cookies, login, plugins, playlists or FFmpeg. Live, restricted, adult and DRM-protected videos remain excluded.

The NAS selects the highest available video-only HTTPS stream up to 1080p and the best audio-only HTTPS stream for the same video. For video only, `-S height,vcodec:h264` ranks resolution first and prefers H.264 at equal height to avoid unnecessary server transcoding. A 1080p AV1 track still takes precedence over 720p H.264.

If the NAS cannot acquire both tracks within the size budget, it discards the partial pair and tries a combined HTTPS stream up to 1080p within the remaining time. A 1080p video track with separate audio takes precedence over a 360p combined stream.

The server probes both inputs, maps video from the first and audio from the second, and creates a fast-start MP4. FFmpeg copies H.264 video and AAC audio independently. It encodes other video codecs to H.264 and other audio codecs to AAC. The server checks the finished file before Telegram delivery. A missing or invalid track in a split result causes a processing failure and follows the existing Retry policy.

## Threads

The server recognizes direct posts and short links on `threads.com` and `threads.net` locally. It checks the independent `media_threads` policy and sends only a normalized path such as `/@example/post/Ab_C-02`, `/share/Share_01` or `/t/Id_2`. No tracking parameters or fragments reach the worker. The server makes no Threads request, including during Retry. Short and direct aliases share Telegram delivery acknowledgements once the post is resolved.

The worker makes anonymous HTTPS requests at `www.threads.com` and validates up to three short-link redirects. It reconstructs each target from a permitted path. The worker identifies itself as `KitsuMori/1.0`. It sets `Accept: text/html` and `Accept-Language: en-GB,en;q=0.9` only for post and embed pages. Short-link and CDN requests keep their original headers. A transient lookup failure permits one extra request across the chain after two seconds, honoring a longer Retry-After up to five seconds. Longer delays go to manual Retry. The worker uses no browser session, cookies, credentials or private APIs.

The NAS reads public JSON data blocks, matching both the case-sensitive post code and the account. It selects the largest available video or photo candidate for each slide, preserving carousel order. A matching JSON-LD SocialMediaPosting can also supply explicit media objects with content URLs.

An HTTP 200 response with the explicit Threads marker `BarcelonaGeoBlockRoute` or `BarcelonaGeoBlockedErrorRoot` ends acquisition immediately. The worker sends only the `region` failure code and skips further lookups. The server releases the claim and replies in the original topic with a regional availability notice, without a Retry button or a suggestion to try again.

If a successful HTML response contains no matching post data and no restriction marker, the worker tries the same post's public `/embed` page once. This is a best-effort lookup. HTTP 200 without post data does not establish whether the post is private. Unrelated replies, preview images and video thumbnails cannot substitute for missing attachments. A missing post, an incomplete album or a rate limit releases the source claim and offers Retry subject to the original policy.

Page bodies are limited to 8 MiB each. Media comes only from HTTPS subdomains of `cdninstagram.com` and `fbcdn.net` without redirects. Signed download URLs stay on the NAS. Each post has a single ten-minute acquisition budget and may contain 1–40 photos and videos totaling strictly less than 1,900,000,000 bytes. Photos are limited to 10,000,000 bytes each.

The NAS streams one ordered album under one lease. The broker validates `beginAlbum` with the resolved direct post path, title, types and sizes. It assigns filenames locally and checks the length and SHA-256 at each `endItem`. Only a fully verified album becomes a recoverable `.ready` directory. A disconnect discards the entire partial album. The server validates photos with GD and prepares videos with the existing bounded FFmpeg pipeline, including the Instagram transcode limits for incompatible video. It validates every item before sending the first Telegram group. Acquisition failure codes are limited to redirect, rate limit, missing post data, regional restriction and unsupported media, with a generic fallback.

## Server

1. Install the normal Composer dependencies, PHP GD, Node.js 24+ with npm, FFmpeg with libx264 and AAC, ffprobe, GNU timeout and prlimit. Use a single host with a persistent local `shared.runtimeRoot` supporting flock, atomic rename and inotify. The dispatcher and web service need the same private runtime access.
2. Generate an independent random secret in a protected file (e.g. 32 random bytes encoded as hex). Provision only this secret on both sides. Set `shared.youtubeNas` in the private platform configuration with `token` (43–128 characters from `A-Za-z0-9_-`), `port` (a free loopback TCP port) and `path` (an operator-chosen absolute WSS path). For database-owned settings use the [platform editor](platform-config.md#resolution-and-management) with private stdin. Never put secrets in source, logs, images, URLs or process arguments.
3. Install dependencies and run a single dispatcher as the platform service user with the scheduler's `BOT_PLATFORM_CONFIG_FILE`. Use a supervisor that restarts on failure and stops the entire process group. Keep dependencies outside the public tree using `NODE_PATH` if needed. Refresh the installed dependencies and restart the dispatcher after upgrades or secret rotation.

```sh
npm ci --prefix scripts/libreget --omit=dev --ignore-scripts --no-audit --no-fund
php cli_youtube.php --serve
```

Terminate TLS at the server reverse proxy. Forward **only** the configured path to `127.0.0.1` on the chosen port using HTTP/1.1 with the same path, `Authorization`, `Upgrade` and `Connection: upgrade`. Set idle timeouts above 70 seconds, use a valid certificate and do not log headers. Do not change the Telegram webhook or its secret checks. The dispatcher accepts one authenticated NAS connection.

Update the server and restart the dispatcher before replacing the NAS image. The dispatcher advertises split support in `synced`. An older worker can still send a combined file, and the new worker uses combined mode with an older dispatcher. A worker advertises Threads support in `sync` and the dispatcher confirms it in `synced`. With a YouTube-only worker, Threads jobs wait without spending attempts, starting the processing deadline or blocking YouTube. Upgrade both ends for Threads. Drain Threads jobs and split results before rolling back the server.

## NAS

Build on Linux amd64. Set `YOUTUBE_NAS_URL` to the complete `wss://` URL without query parameters and `NAS_SECRET` to the absolute path of the dedicated secret file readable by UID 65534. Use a private, bounded, disk-backed temporary volume for large videos. The yt-dlp bundle must be able to unpack and execute in `/tmp`. Do not mount personal shares, the Docker socket or the bot configuration. No inbound port is needed.

```sh
docker build --platform linux/amd64 --target nas -t youtube-nas scripts/libreget
docker run -d --init --restart unless-stopped --read-only --cap-drop=ALL \
  --security-opt=no-new-privileges --pids-limit=128 --memory=1536m --cpus=1 \
  --mount type=volume,source=youtube-tmp,target=/tmp \
  --mount "type=bind,source=$NAS_SECRET,target=/run/secrets/nas,readonly" \
  -e YOUTUBE_NAS_URL -e YOUTUBE_NAS_TOKEN_FILE=/run/secrets/nas youtube-nas
```

## Admission and scheduling

With `shared.youtubeNas` configured, the server writes a private `.job` file in `runtimeRoot/data/youtube` even when the dispatcher is down or the NAS is busy or disconnected. Waiting jobs contain only metadata. They keep the original message time for activation checks. The 24-hour processing deadline starts on the first dispatch. Existing jobs with an assigned deadline retain it.

Every producer holds the installation-wide `admission.lock` through deduplication, capacity checks and atomic publication. Each distinct supported link in a message can enter the queue under the shared limits below. There is no separate per-message cap. A duplicate for the same bot, chat, source message and canonical link remains a success even at capacity.

| Scope | Maximum stored jobs | Download starts per rolling minute |
| --- | ---: | ---: |
| One requester across all chats and bots | 32 | 2 |
| One chat within a bot | 64 | 4 |
| One bot across all chats | 128 | 8 |
| Entire installation | 256 | 16 |

With enough storage slots, ten distinct links in one message create ten jobs. If two downloads for that requester start within a minute, the remaining jobs wait on disk until eligible. A processing limit never sends Retry or switches providers. If a storage limit rejects a link, the bot releases that link's source claim and offers Retry. Retrying the message skips links already queued or delivered. Storage counts include leased jobs and uploads until the server retires the `.job` file.

The requester key comes from the Telegram sender ID. Channel and anonymous posts use the sending chat. Manual retries count against the person pressing Retry. Older records without sender information share the source chat's budget. Requester and chat keys stay on the server.

The dispatcher rotates between bots and then between requesters within each bot, taking each requester's oldest eligible job first. Completed uploads have priority and use a separate rotation even offline. Reconnecting preserves both rotations. A dispatcher restart rebuilds the rotations from the oldest eligible files and restores the bounded start history from `starts.json`. Resuming a lease within the same window uses its original charge. An upload held for server processing keeps its charge until it is retired, even after the minute ends.

When all pending work is temporarily limited, the broker schedules one wake-up at the earliest eligible time. A new file or a reconnect can trigger an earlier decision. There is no periodic queue scan.

## Delivery and recovery

- The worker sends `sync` once on connect or reconnect. The server watches the spool before scanning and pushes jobs sequentially. Idle connections use 25-second ping/pong for liveness without polling the queue. Reconnect backoff is bounded at one minute.
- The server checks ownership, activation, channel policy and job age before retrieval and delivery. Each YouTube video or Threads album uses one queue slot, a 15-minute lease and a 10-minute download budget including any fallback. A disconnect invalidates the old lease. At most three dispatches are attempted.
- For YouTube, the sum of both inputs must be strictly below 1,900,000,000 bytes. The same limit applies to a combined input and to the final MP4. The worker sends video followed by audio over the same WSS connection in chunks of at most 256 KiB. The dispatcher verifies each track's declared length and SHA-256 separately. It atomically publishes the entire `.ready` directory and acknowledges the lease only after both checks pass.
- A disconnect or dispatcher restart discards the whole incomplete `.part` directory, even if the video already passed verification. The next sync starts a fresh attempt. Complete `.ready` results containing either `video` and `audio` or the legacy `media` file can be processed while the NAS is offline.
- `youtube_job=deferred` means a job was held for the next sync. Check configuration, database availability, maintenance state and free space, then reconnect. A surviving `.sending` file means Telegram delivery may have occurred. Reconcile manually rather than replaying an uncertain send.
- To roll back, pause new admissions, drain the queue, stop the dispatcher and NAS, and remove `shared.youtubeNas`. Keep the shared runtime and history. Pending jobs remain on disk until re-enabled.

## Offline checks

After installing dependencies, run the following from the repository root. The transport test checks requester and bot rotation, timed dispatch, reconnects and restart recovery with an ephemeral certificate and in-memory TLS/WebSockets. The PHP queue test checks rapid individual messages, multi-link bursts, long outages, cross-bot capacity and two producers competing for the last storage slot using synthetic identities and fake Telegram delivery. The Threads extraction test uses synthetic HTTP responses, including a 301 redirect to a post with video, a region restriction, an empty page followed by a populated embed and two empty pages. The separate media test uses real FFmpeg fixtures.

```sh
node --test tests/youtube_wss.cjs tests/threads_nas.cjs
php tests/test_youtube_queue.php
php tests/test_libreget_media.php
php tests/test_libreget_routing.php
php tests/test_single_deployment.php
```
