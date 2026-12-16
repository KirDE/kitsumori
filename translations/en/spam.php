<?php

declare(strict_types=1);

return [
    'help' => 'Reply /spam to spam to delete it and learn a rule. The author is banned if the bot has known them for less than 24 hours or received fewer than 20 messages from them. /unspam ID disables a rule.',
    'admin_only' => 'Only this chat’s admins and bot superadmins may use this command.',
    'unspam_usage' => 'Use /unspam ID — the rule ID is shown in the confirmation and antispam settings.',
    'rule_disabled' => 'Rule {id} disabled; pending actions cancelled. Previously banned members are not automatically unbanned.',
    'rule_missing' => 'Rule not found in this chat.',
    'disabled' => 'Antispam is disabled. Enable it in /chatsettings before using /spam.',
    'reply_required' => 'Reply /spam to a member’s message in this chat. Messages sent as channels or anonymous senders are not supported.',
    'roles_unknown' => 'Could not verify the author’s role. Nobody was banned; please try again.',
    'protected' => 'This command does not ban administrators, superadmins or the bot itself.',
    'missing_rights' => '⚠️ Antispam requires confirmed permissions for the bot to ban members and delete messages.',
    'trained' => 'Author banned and message deleted. {reason} Rule: <code>{id}</code>. Disable: /unspam {id}',
    'trained_no_ban' => 'Message deleted and rule saved without a new ban. {reason} Rule: <code>{id}</code>. Disable: /unspam {id}',
    'ban_reason_recent_acquaintance' => 'The bot has known the author for less than 24 hours.',
    'ban_reason_few_messages' => 'The author has sent fewer than 20 messages.',
    'ban_reason_established' => 'The author has sent at least 20 messages and does not meet the under-24-hours condition.',
    'ban_reason_duplicate' => 'A copy of the message targeted by /spam was deleted.',
    'ban_reason_already_banned' => 'The author was already banned.',
    'ban_reason_unavailable' => 'No reason was recorded.',
    'debug_banned' => '🚫 Banned for spam',
    'debug_deleted' => '🗑 Spam deleted without a new ban',
    'debug_notice' => "{outcome} · {bot}\nChat: {source} [{chat}]\nAuthor: {author} [id {user}]\nCheck: {method}\nReason: {reason}\nDeleted message:",
    'debug_profile_evidence' => 'Profile evidence: {evidence}',
    'undo_ban' => 'Undo ban',
    'ban_undone' => 'Ban lifted.',
    'undo_failed' => 'Could not lift the ban. Try again.',
    'recorded' => 'The action was recorded but is not fully completed. See status and retries for rule <code>{id}</code> in /chatsettings.',
    'sample_inactive' => 'Rule {id} is inactive: the sample contains a quotation, has no distinguishable fingerprint, or the active-rule limit was reached. It will not block new messages.',
    'rules_button' => '🚫 Antispam rules',
    'rules_title' => '<b>Antispam rules in this chat: {count}</b>',
    'no_rules' => 'No rules yet. An admin can reply /spam to a spam message.',
    'back_settings' => '← Chat settings',
    'enabled' => 'Enabled',
    'inactive' => 'Disabled',
    'enable_rule' => '✅ Enable rule',
    'disable_rule' => '⛔ Disable rule',
    'rule_details' => '<b>Rule {id}</b> — {status}

<pre>{sample}</pre>

Completed: {done}; pending: {pending}; failed: {failed}.
Disabling a rule does not automatically unban members.',
    'anonymous_admin' => 'I cannot verify an anonymous sender’s identity. Send the command as yourself.',
];
