<?php

declare(strict_types=1);

return [
    'file_reply' => 'Reply with /if to an image sent by Bot.',
    'original_missing' => 'The original file for this image was not found or is no longer available.',
    'send_failed' => 'Could not send the original file. Please try again.',
    'edit_disabled' => 'Image editing is disabled in this chat. A bot administrator can enable it with /settings_allow_image_edit.',
    'reply_required' => 'Please reply to the image you want to edit, or put the command in the caption of an album of images.',
    'album_unavailable' => 'The album did not arrive in full. Reply with the command to an image in the album and try again.',
    'no_image' => 'The replied-to message contains no image.',
    'fetch_failed' => 'Could not retrieve the image. Please try again.',
    'too_large' => 'The images are too large. The maximum is {each} MB per file and {total} MB in total.',
    'payment_failed' => 'The payment in {currency} failed, so no image was created. Try again later.',
    'wallet_missing' => 'You do not have a wallet yet. Write something in the chat to earn your first {currency}!',
    'insufficient' => 'Not enough {currency}. {emoji} Cost: <b>{cost}</b> {currency}.
Balance: <b>{balance}</b>',
    'error_safety' => '{provider} rejected this request through its safety filter{reason}. No image was created and no {currency} were charged.',
    'error_quota' => '{provider} has exhausted its API quota or balance. No image was created or {currency} charged. An administrator must check billing and limits.',
    'error_authentication' => '{provider} rejected API authentication. No image was created or {currency} charged. An administrator must check the API key and permissions.',
    'error_rate_limit' => '{provider} temporarily limited the request rate. Try again later. No {currency} were charged.',
    'error_transport' => 'The connection to {provider} failed or timed out. No image was received or {currency} charged. Try again later.',
    'error_temporary' => '{provider} encountered a temporary service error. No image was created or {currency} charged. Try again later.',
    'error_input' => '{provider} rejected the input image or request parameters. Check the file format and size. No {currency} were charged.',
    'error_provider' => '{provider} did not return an image in the expected format. No {currency} were charged. The failure was recorded for diagnosis.',
];
