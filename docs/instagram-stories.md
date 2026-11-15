# Instagram Story downloads

Story URLs resolve the numeric media ID to its lossless Instagram base-64
shortcode and use the existing v3 media-details endpoint. No profile-story
listing is requested. Tracking query parameters do not affect the selected ID.
Only one content entry with a matching `metadata.additionalData.pk` is accepted;
missing or mismatched IDs and whole story reels are rejected before publication.
Expired/private stories remain subject to upstream availability and access.
The same existing configured key pool, retries, media validation, chat controls,
and source-message deduplication apply. No new provider or credentials are needed.

Regression: `php scratch/test_social_media_v3.php`.
