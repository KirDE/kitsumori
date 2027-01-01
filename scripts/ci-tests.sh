#!/bin/sh
set -eu
unset BOT_PLATFORM_CONFIG_FILE BOT_CONFIG_FILE BOT_ID

# Both suites below use one explicit command per test. Catch omissions even
# when an unlisted test would otherwise never be loaded by the runner.
tracked=$(git ls-files -- 'tests/test_*.php' 'scratch/test_*.php')
listed=$(awk '$1 == "php" && NF == 2 { print $2 }' "$0")
missing=0
while IFS= read -r path; do
    if ! printf '%s\n' "$listed" | grep -Fxq "$path"; then
        printf 'Tracked test missing from scripts/ci-tests.sh: %s\n' "$path" >&2
        missing=1
    fi
done <<EOF
$tracked
EOF
[ "$missing" -eq 0 ] || exit 1

case "${1:-}" in
    --check) exit 0 ;;
    --mariadb)
        php tests/test_platform_registry.php
        TEST_SETTINGS_MYSQL=1 php tests/test_platform_settings_store.php
        php tests/test_clean_install.php
        TEST_AI_USAGE_MYSQL=1 php tests/test_ai_usage_ledger.php
        php tests/test_reaction_statistics.php
        TEST_JOIN_MYSQL=1 php tests/test_join_requests.php
        TEST_MEMORY_MYSQL=1 php tests/test_layered_memory.php
        php tests/test_shared_platform.php
        php tests/test_wallet_integrity.php
        php tests/test_chat_economy.php
        exit 0 ;;
    '') ;;
    *) echo 'Usage: scripts/ci-tests.sh [--check|--mariadb]' >&2; exit 2 ;;
esac

export BOT_PROFILE_ROOT="$PWD/scratch/fixtures/profiles"
export BOT_TRANSLATIONS_ROOT="$PWD/scratch/fixtures/translations"
php tests/test_webhook_subscription.php
php tests/test_platform_settings_editor.php
php tests/test_platform_settings_store.php
php tests/test_keyword_mutes.php
php tests/test_update_routes.php
php tests/test_chat_mentions.php
php tests/test_join_requests.php
php tests/test_command_menus.php
php tests/test_message_pipeline.php
php tests/test_telegram_api_client.php
php tests/test_module_registry.php
php tests/test_language_catalogue.php
php tests/test_economy_presentation.php
php tests/test_log_bot_scope.php
php tests/test_ai_model_catalogue.php
php tests/test_ai_usage.php
php tests/test_ai_usage_ledger.php
php tests/test_ai_provider_usage.php
php tests/test_music_catalogue_sync.php
php tests/test_configured_alias.php
php tests/test_callback_routing.php
php tests/test_help_command_copy.php
php tests/test_kurwa_reply.php
php tests/test_profanity_filter.php
php tests/test_rich_html_line_breaks.php
php tests/test_edited_media_download_dedup.php
php tests/test_q_ai_chat_access.php
php tests/test_q_service_reply_chain.php
php tests/test_dispatch_topics.php
php tests/test_media_reliability.php
php tests/test_libreget.php
php tests/test_instagram_photo.php
php tests/test_instagram_video.php
php tests/test_libreget_media.php
php tests/test_libreget_routing.php
php tests/test_youtube_queue.php
php tests/test_theme_game.php
php tests/test_theme_feed.php
php tests/test_babymetal_feed.php
php tests/test_message_reaction.php
php tests/test_stats_social_highlights.php
php tests/test_chat_wrapped.php
php tests/test_chat_wrapped_stories.php
php tests/test_chat_wrapped_coverage.php
php tests/test_chat_wrapped_dna.php
php tests/test_chat_wrapped_ranking.php
php tests/test_chat_wrapped_streak.php
php tests/test_chat_wrapped_editions.php
php tests/test_chat_wrapped_extended.php
php tests/test_chat_wrapped_names.php
php tests/test_chat_wrapped_review.php
php tests/test_chat_wrapped_limits.php
php tests/test_chat_member_user_sync.php
php tests/test_user_registration.php
php tests/test_bot_guard.php
php tests/test_spotify_trigger.php
php tests/test_spotify_log.php
php tests/test_chat_settings.php
php tests/test_chat_ai_policy.php
php tests/test_bot_profiles.php
php tests/test_runtime_policy.php
php tests/test_join_settings.php
php tests/test_localization.php
php tests/test_translate_album.php
php tests/test_antispam.php
php tests/test_ephemeral_admin_replies.php
php tests/test_chatsettings_delivery.php
php tests/test_security_hardening.php
sh tests/test_public_entrypoints.sh
php tests/test_deploy_runtime.php
php tests/test_profile_spam.php
php tests/test_message_cleanup.php
php tests/test_q_provider_fallback.php
php tests/test_openai_models.php
php tests/test_keyword_replies.php
php tests/test_q_user_metadata.php
php tests/test_q_reply_chain_context.php
php tests/test_social_context_retriever.php
php tests/test_earliest_social_context.php
php tests/test_q_duration_counters.php
php tests/test_day_counter_tools.php
php tests/test_lyrics.php
php tests/test_lyrics_discovery.php
php tests/test_lyrics_resolution.php
php tests/test_lyrics_format.php
php tests/test_lyrics_delivery.php
php tests/test_participant_search.php
php tests/test_history_tools.php
php tests/test_history_search_completeness.php
php tests/test_membership_history.php
php tests/test_membership_counts.php
php tests/test_layered_memory.php
php tests/test_memory_worker_schedule.php
php tests/test_memory_qdrant.php
php tests/test_archived_media.php
php tests/test_response_tool_runner.php
php tests/test_transport_limits.php
php tests/test_shared_platform.php
php tests/test_c_history_tools.php
php tests/test_user_all_chats.php
php tests/test_long_rich_delivery.php
php tests/test_table_delivery.php
php tests/test_reply_preview.php
php tests/test_social_claim_extractor.php
php tests/test_q_reply_policy.php
php tests/test_q_reply_decision.php
php tests/test_q_memory_structured.php
php tests/test_image_provider_fallback.php
php tests/test_image_errors.php
php tests/test_image_edit_chat_settings.php
php tests/test_image_edit_album_caption.php
php tests/test_q_media.php
php tests/test_music_library.php
php tests/test_song_audio.php
php tests/test_transcription_retry.php
php tests/test_original_audio_track.php
php tests/test_message_storage.php
php tests/test_media_storage.php
php tests/test_eva_pagination.php
php tests/test_video_download_plans.php
php tests/test_video_download_latency.php
php tests/test_channel_downloads.php
php tests/test_unsupported_downloads.php
php tests/test_social_media_v3.php
php tests/test_platform_config.php
php tests/test_single_deployment.php
php tests/test_platform_lock_lifetime.php
php tests/test_migration_checksums.php
php tests/test_shared_table_merger.php
php tests/test_extended_downloads.php
php tests/test_download_retry_details.php
php tests/test_pending_download_concurrency.php
php tests/test_instagram_post_recovery.php
php tests/test_rapidapi_viewer.php
php tests/test_log_preview.php
php tests/test_log_viewer_login.php
php tests/test_spotify_duration.php
php tests/test_original_media.php
php tests/test_original_media_log_backfill.php

php tests/test_delayed_message_cleanup.php
