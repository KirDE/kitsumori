# Outbound YouTube download worker

`shared.youtubeNas` enables a single installation-wide queue for eligible YouTube links, including edits, manual retries and pending quota work. Without it, the existing provider selection applies. Other sites, the Telegram webhook, scheduler and SQL schema are unchanged.

Use only public videos you have permission to download and share. The NAS receives an 11-character video ID and a random lease, not an arbitrary URL, bot identity, chat ID or Telegram token. It uses the same pinned yt-dlp as LibreGet directly, without cookies, login, plugins, playlists or FFmpeg. The current worker selects a single public HTTPS stream containing video and audio up to 1080p. Separate-only streams, live, restricted, adult and DRM-protected videos are not supported. The server validates media, copies compatible streams, and transcodes only incompatible tracks to H.264/AAC before sending the MP4.

## Server

1. Install the normal Composer dependencies, Node.js 24+ with npm, FFmpeg with libx264 and AAC, ffprobe, GNU timeout and prlimit. Use a single host with a persistent local `shared.runtimeRoot` supporting flock, atomic rename and inotify. The dispatcher and web service need the same private runtime access.
2. Generate an independent random secret in a protected file (e.g. 32 random bytes encoded as hex). Provision only this secret on both sides. Set `shared.youtubeNas` in the private platform configuration with `token` (43–128 characters from `A-Za-z0-9_-`), `port` (a free loopback TCP port) and `path` (an operator-chosen absolute WSS path). For database-owned settings use the [platform editor](platform-config.md#resolution-and-management) with private stdin. Never put secrets in source, logs, images, URLs or process arguments.
3. Install dependencies and run a single dispatcher as the platform service user with the scheduler's `BOT_PLATFORM_CONFIG_FILE`. Use a supervisor that restarts on failure and stops the entire process group. Keep dependencies outside the public tree using `NODE_PATH` if needed. Refresh the installed dependencies and restart the dispatcher after upgrades or secret rotation.

```sh
npm ci --prefix scripts/libreget --omit=dev --ignore-scripts --no-audit --no-fund
php cli_youtube.php --serve
```

Terminate TLS at the server reverse proxy. Forward **only** the configured path to `127.0.0.1` on the chosen port using HTTP/1.1 with the same path, `Authorization`, `Upgrade` and `Connection: upgrade`. Set idle timeouts above 70 seconds, use a valid certificate and do not log headers. Do not change the Telegram webhook or its secret checks. The dispatcher accepts one authenticated NAS connection.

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

The server stores private `.job` files in `runtimeRoot/data/youtube`. Every producer holds the same `admission.lock` while checking outstanding work and publishing a new file. The limits apply to all bots in the installation.

| Scope | Maximum outstanding jobs |
| --- | ---: |
| One requester across all chats and bots | 2 |
| One chat within a bot | 4 |
| One bot across all chats | 8 |
| Entire installation | 16 |

Each distinct video uses one slot at every level. For example, a sender with no outstanding work can queue up to two videos from a ten-link message. A duplicate for the same bot, chat, source message and video consumes no additional slot. The bot releases rejected source claims for manual retry. It never switches download providers when the queue is full.

The server derives a requester key from the Telegram sender ID. Channel and anonymous posts use the sending chat. Manual retries count against the person pressing Retry. Older records without sender information share a fallback budget for their source chat. The requester key stays on the server. Existing jobs keep their place and count toward capacity, including leased jobs and uploads awaiting processing. A slot opens when the server retires the `.job` file for delivery or cancellation.

The dispatcher gives each bot with pending work one turn per round, taking its oldest eligible job first. New arrivals cannot interrupt an active lease. Completed uploads have priority and use a separate rotation across bots, including while the NAS is offline. Reconnecting the NAS preserves both rotations. Restarting the dispatcher rebuilds each rotation from the oldest eligible file.

## Delivery and recovery

- The worker sends `sync` once on connect or reconnect. The server watches the spool before scanning and pushes jobs sequentially. Idle connections use 25-second ping/pong for liveness without polling the queue. Reconnect backoff is bounded at one minute.
- The server checks ownership, activation, channel policy and job age before retrieval and delivery. A lease lasts 15 minutes and the download budget is 10 minutes. A disconnect invalidates the old lease. At most three dispatches are attempted.
- Binary chunks of at most 256 KiB use the same WSS connection. Only a file smaller than 1,900,000,000 bytes with matching length and SHA-256 can become a completed `.ready` result. Incomplete `.part` transfers are discarded on disconnect or dispatcher restart. Completed results can be processed while the NAS is offline.
- `youtube_job=deferred` means a job was held for the next sync. Check configuration, database availability, maintenance state and free space, then reconnect. A surviving `.sending` file means Telegram delivery may have occurred. Reconcile manually rather than replaying an uncertain send.
- To roll back, pause new admissions, drain the queue, stop the dispatcher and NAS, and remove `shared.youtubeNas`. Keep the shared runtime and history. Pending jobs remain on disk until re-enabled.

## Offline checks

After installing dependencies, run the following from the repository root. The transport test checks bot rotation, reconnects and recovery with an ephemeral certificate and in-memory TLS/WebSockets. The PHP queue test checks multi-link bursts, cross-bot budgets and two producers competing for the last slot using synthetic identities and fake Telegram delivery. The separate media test uses real FFmpeg fixtures.

```sh
node --test tests/youtube_wss.cjs
php tests/test_youtube_queue.php
php tests/test_libreget_media.php
php tests/test_libreget_routing.php
php tests/test_single_deployment.php
```
