# Optional group replies

A reply to bot output is a routing candidate, not an instruction to publish.
The shared question prompt decides whether a substantive response is needed.
General reactions, thanks, agreement, laughter and follow-up wordplay normally
return the exact `[SKIP]` sentinel. Direct requests, meaningful corrections,
answers to the assistant's questions, and attachment questions remain eligible.
No keyword blacklist or question-mark requirement is used.

Skipped turns do not publish, append dialogue, update user memory, or perform
legacy conversation backfill. The existing sentinel protocol and model choice
are unchanged. Explicit commands and configured mentions retain their routing.

Run `scratch/test_q_reply_decision.php` for executable skip-boundary checks and
`scratch/test_q_reply_policy.php` for the semantic contract. Model evaluation
should cover both idle chatter and substantive follow-ups; never publish
synthetic evaluation messages in a real group.
