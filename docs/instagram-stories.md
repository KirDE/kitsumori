# Instagram Story downloads

The [shared Stories switch](downloader-api.md#selection-and-rollback)
`shared.instagramStoriesDownloader` defaults to `rapidapi`, independently of
Instagram posts, Reels and Spotify. LibreGet CLI v1.0.1 cannot verify a single
story by media ID. Set the switch to `disabled` to pause Stories without
contacting either provider. Retry becomes usable after restoring `rapidapi`.

Story URLs resolve the numeric media ID to its lossless Instagram base-64
shortcode and use the existing v3 media-details endpoint. No profile-story
listing is requested. Tracking query parameters do not affect the selected ID.
Only one content entry with a matching `metadata.additionalData.pk` is accepted.
Missing or mismatched IDs and whole story reels are rejected before publication.
Changing only the share parameters cannot resend a Story already delivered
for that message.
Expired/private stories remain subject to upstream availability and access.
The same existing configured key pool, retries, media validation, chat controls,
and source-message deduplication apply. No new provider or credentials are needed.

Each chat can start up to 12 Story lookups per bot in a rolling hour.
The bot reserves a slot before contacting RapidAPI. Failed lookups, manual
retries and queued lookups count against the original chat. A lookup can
include the client's existing key rotation or same-key recheck.
Once the chat reaches the limit, new requests keep Retry and queued Stories
wait for a slot. Other chats, posts and Reels can still proceed.

Offline tests cover metadata in `tests/test_social_media_v3.php` and
`tests/test_instagram_post_recovery.php`, and delivery in `tests/test_libreget_routing.php`.
