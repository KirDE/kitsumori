# Theme content

Add content to the selected entry in `profiles` in the
[single external configuration](single-deployment-migration.md). Commands use
the current chat's profile. Scheduled jobs use the bot's default profile. A
theme supplies content only. Existing module, activation and AI policies apply.

## Keyword restrictions

For a matching keyword rule with positive `mute_seconds`, the requested duration
is the base duration times one plus the number of confirmed keyword restrictions
for this user in this chat by this bot today. The counter resets at midnight in
the chat's configured time zone, independently of statistics alerts. The existing
Telegram minimum and safety buffer still apply.

The engine records the first matching restriction attempt per message for 24
hours, even across midnight. Skipped administrators, failures and uncertain
responses never increase the count. Legacy `mute_count_*` entries lack a chat
identity and are left untouched.

## Scheduled jobs

Set the profile fields before enabling a job. An enabled feed without
`feed.terms` or a scheduled
shop alert without `shop.group_code` reports a configuration error. Jobs are
optional. Leave them unscheduled if the profile does not use them.

## Example

Here are optional settings for an existing profile. The values are illustrative.

```php
'prompts' => [
    'image.txt' => 'Write only an illustration prompt.',
    'image_default' => ['A rooftop garden at dawn', 'A moonlit greenhouse'],
    'image_edit_default' => 'Add soft window light.',
    'image_edit' => 'Describe only the requested changes to the picture.',
    'meme_default' => ['The first day of a holiday', 'A lost umbrella'],
    'meme' => 'Write a short four-panel exchange with a silent third panel.',
    'psycho' => 'Explain the appeal of this song to its listener.',
    'game' => 'Identify the song shown in the picture.',
],
'songs' => [
    ['id'=>'sample-a', 'title'=>'Example title', 'asset'=>'Collection/First.mp3'],
    ['id'=>'sample-b', 'title'=>'Another title', 'asset'=>'Second.flac'],
],
'stats_words' => ['example', 'example festival'],
'feed' => [
    'terms' => ['Example', 'Example Festival'],
    'search_queries' => ['Example live', 'Example Festival'],
    'relevant_channels' => ['Example Official'],
    'excluded_channels' => ['Unrelated uploader'],
    'excluded_video_terms' => ['reaction', 'unboxing'],
    'priority_channel_ids' => [],
    'excluded_news_authors' => [],
    'excluded_news_terms' => [],
    'excluded_web_domains' => [],
    'excluded_web_terms' => [],
],
'shop' => ['group_code' => 'G008'],
```

- Keep the existing inline `*.txt` entries as strings. Each new prompt key
  accepts a string or a list of alternatives. Empty options fall back to
  theme-neutral instructions. Explicit user requests take precedence over
  random topics. The engine appends the meme JSON and game token protocols.
- Configure the [shared music library](single-deployment-migration.md#shared-music-library)
  through the active profile's `songs` list. Without a list, `/song`, `/music`
  and an empty `/psycho` report an unavailable library. Users can still
  provide a title to `/psycho`.
- For the original four-panel picture set `legacy_meme_template` to `true`.
  Otherwise the engine draws two neutral faces. Use profile translation
  mappings and the shared inline catalogues for branded greetings and labels.
  The custom report row still uses the `stats.word_babymetal` translation key.
- For `--alert=hanabie`, set the shop group code from the former shop URL's
  `cd` parameter. A new shop records its first snapshot without broadcasting
  the catalogue. If the original shop's unscoped snapshot is still present,
  only its owning profile may opt into `shop.import_legacy`. The file remains
  untouched. Subsequent snapshots are isolated by bot and group in `bot_state`.

## Feed policy and history

Keep `babymetalFeedEnabled` and `babymetalFeedChatId` on the intended bot.
The imported `video_title_pattern` replaces literal title matching by `terms`.
The optional `excluded_video_pattern` works alongside `excluded_video_terms`.
Both accept full PCRE expressions including delimiters and flags. The collector
validates them before fetching data. With neither pattern configured, use the
literal lists above. `query` overrides
the default OR-joined terms for web and news, `api_query` overrides the
pipe-joined YouTube API terms, and `search_queries` replaces the former page
query list. Copy approved uploader IDs from the old priority list to
`priority_channel_ids`. Only exact, case-sensitive channel IDs grant priority.

The optional API key is `shared.youtubeApiKey`. One Pacific-day quota of 80
attempts covers all bots, including failed and dry-run requests. Polls overlap
by five minutes and run at most once per 30 minutes after success. The first
existing job inherits the historical cursor. Run it before enabling additional
feeds. Each new bot starts from now and keeps its own cursor in the common
state file. A failed page does not discard other results. The cursor advances
only after successful delivery or priming and storage of seen keys.

The database table `bot_babymetal_feed_seen` keeps existing bot-scoped history.
ASCII and YouTube ID keys stay stable. Since an old key may describe several
Unicode titles, the first matching batch records their distinct keys without
reposting them. Later headlines are checked individually. A dry run leaves
the cursor and seen keys unchanged.

## Guess the song

`/game` starts or stops the game only in the current chat. Use
`/game_secret title` in that chat, or send `/game_secret -12345 title` to the
bot privately, replacing the example number with a negative group ID. The
private form requires the group's creator or an administrator and checks the
target group's policy. Confirmation goes to the sender's chat. Unscoped old
game records remain untouched. Set the secret and start each group game again
after upgrading. Photos with or without a caption use the same local or remote
Bot API download path. A command in the caption belongs to its command handler.
