ALTER TABLE `{{prefix}}bot_platform_jobs`
    ADD INDEX IF NOT EXISTS `platform_retention` (`state`, `finished_at`, `slot`);
