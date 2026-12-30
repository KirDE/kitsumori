<?php

declare(strict_types=1);

return [
    'unavailable' => 'Error: the wallet module is unavailable.',
    'debit_failed' => 'Could not debit {currency}. Please try again later.',
    'no_earnings' => 'Nobody has earned {currency} in this chat yet.',
    'no_debt' => 'Nobody in this chat has a negative balance. Well done!',
    'no_spending' => 'Nobody has spent {currency} in this chat yet.',
    'no_fines' => 'Nobody has been fined in this chat yet.',
    'no_swearing' => 'Nobody has used profanity in this chat yet.',
    'no_transactions' => 'You have no transactions in this chat yet.',
    'rebuilt' => '✅ Wallets rebuilt successfully from ledger.',
    'balance' => '{emoji} Your balance: <code>{balance}</code> <b>{currency}</b>
',
    'reserved' => 'Reserved: <code>{amount}</code>
',
    'available' => 'Available: <code>{amount}</code>
',
    'top' => '{emoji} <b>Highest balances in this chat ({currency})</b>

',
    'spenders' => '{emoji} <b>Top spenders in this chat ({currency})</b>

',
    'debtors' => '{emoji} <b>Largest debts ({currency})</b>

',
    'fines' => '{emoji} <b>Top offenders</b>

',
    'unit' => '<i>in {currency}</i>

',
    'profanity' => '💩 <b>Top profanity users ({currency})</b>

',
    'profanity_row' => '{medal}{name} — <code>{count}</code> times (<code>{amount}</code>)
',
    'details' => ' <b>Transaction breakdown ({currency})</b>

',
    'earned' => ' <b>Earned:</b>
',
    'spent' => ' <b>Spent:</b>
',
    'total_earned' => '<b>Total earned:</b> <code>{amount}</code>

',
    'total_spent' => '<b>Total spent:</b> <code>{amount}</code>

',
    'net' => '{emoji} <b>Net balance:</b> <code>{amount}</code>',
    'type_text' => 'Messages',
    'type_photo' => 'Photos',
    'type_video' => 'Videos',
    'type_animation' => 'GIFs / Animations',
    'type_voice' => 'Voice messages',
    'type_audio' => 'Audio',
    'type_sticker' => 'Stickers',
    'type_document' => 'Documents',
    'type_emoji' => 'Emoji',
    'type_dice' => 'Dice / Games',
    'type_poll' => 'Polls',
    'type_video_note' => 'Video messages',
    'type_location' => 'Location',
    'type_contact' => 'Contacts',
    'type_reaction' => 'Reactions received',
    'type_IMAGE_GEN' => 'Image generation',
    'type_IMAGE_EDIT' => 'Image editing',
    'type_CHAT_CHECK_VIOLATION' => 'Rudeness fine',
    'type_COMBO_BREAK_PENALTY' => 'Combo break (fine)',
    'type_COMBO_STREAK_REWARD' => 'Combo participation (reward)',
    'type_CHAT_REWARD' => 'Other chat activity',
    'type_TREAT_SPEND' => 'Treats',
    'currency' => 'coins',
];
