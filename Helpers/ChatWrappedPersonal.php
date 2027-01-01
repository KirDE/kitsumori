<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use kirde\KobametalBot\{Bot, Stats};

/** No group edition, editor or group transport is involved in this projection. */
final class ChatWrappedPersonal
{
    public function __construct(private Bot $bot) {}

    public function edition(int $chat, int $user, int $year): ?array
    {
        $source = $this->bot->incomingMessage->data['message'] ?? [];
        if (($source['from']['id'] ?? null) !== $user || ($source['chat']['id'] ?? null) !== $chat
            || ($source['from']['is_bot'] ?? true) !== false || isset($source['sender_chat'])
            || !in_array($source['chat']['type'] ?? null,['group','supergroup'],true)) { return null; }
        $scope = new ChatWrappedArchive($this->bot->db->pdo, $this->bot->getDbPrefix(), $this->bot->botName,
            (int)explode(':', $this->bot->botApiToken, 2)[0]);
        if ($user !== (int)$this->bot->userId || $chat !== (int)$this->bot->chatId
            || !$scope->eligible($user,'text')) { return null; }
        $settings = $this->bot->chatSettingsRepository();
        $group = $settings->get($chat);
        $storage = new DateTimeZone($settings->defaultTimezone());
        $local = new DateTimeZone($group['timezone']);
        [$from,$until] = ChatWrappedArchive::bounds($chat,$year,$storage,$local);
        $details = new ChatWrappedDetails();
        $lexicon = new ChatWrappedLexicon();
        $authors = $partners = $days = $monthly = $hours = $emoji = [];
        $outgoing = $incoming = $night = $burst = $peak = $questions = 0;
        $first = $minute = null;
        foreach ($scope->rows($chat,$from,$until,$user) as [$date,$sender,$type,,$id,$body,$recipient,$parentType]) {
            $sender = (int)$sender;
            $recipient = (int)$recipient;
            if (!$scope->eligible($sender,$type)) { continue; }
            $authors[$sender] = ($authors[$sender] ?? 0) + 1;
            if ($sender !== $recipient && ($sender === $user || $recipient === $user)
                && $scope->eligible($recipient,$parentType)) {
                $partner = $sender === $user ? $recipient : $sender;
                $partners[$partner] = ($partners[$partner] ?? 0) + 1;
                if ($sender === $user) { ++$outgoing; } else { ++$incoming; }
            }
            $first ??= $date;
            $last = $date;
            if ($sender !== $user) { continue; }
            $time = (new DateTimeImmutable($date,$storage))->setTimezone($local);
            $day = $time->format('Y-m-d');
            $hour = (int)$time->format('G');
            $month = (int)$time->format('n');
            $days[$day] = ($days[$day] ?? 0) + 1;
            $monthly[$month] = ($monthly[$month] ?? 0) + 1;
            $hours[$hour] = ($hours[$hour] ?? 0) + 1;
            if ($hour < 6) { ++$night; }
            if ($minute !== substr($date,0,16)) { $minute = substr($date,0,16); $burst = 0; }
            if (++$burst > $peak) { $peak = $burst; $peakSource = (int)$id; $peakTime = $time->format('d.m H:i'); }
            $details->record((int)$id,$month,$type,(string)$body);
            if (!$body || $type === 'voice') { continue; }
            $text = $type === 'emoji' ? explode('|',$body,2)[0] : StringsHelper::getPlainMessageText($body,$type);
            if ($type !== 'emoji') { $lexicon->record($text,$user,(int)$id,$time,personal:true); }
            if (preg_match('/[?？]\s*$/u',$text)) { ++$questions; }
            foreach (ChatWrappedDetails::emoji($text) as $symbol) {
                $emoji[$symbol] = ($emoji[$symbol] ?? 0) + 1;
            }
        }
        if (!isset($authors[$user])) { return null; }
        $count = $authors[$user];
        $rank = 1 + count(array_filter($authors, static fn($n) => $n > $count));
        $run = $streak = $peakDayCount = 0;
        $prev = null;
        foreach ($days as $day => $posts) {
            $time = new DateTimeImmutable($day,$local);
            if ($posts > $peakDayCount) {
                $peakDayCount = $posts;
                $peakDay = $time->format('d.m');
            }
            $run = $prev && $prev->modify('+1 day') == $time ? $run + 1 : 1;
            $streak = max($run,$streak);
            $prev = $time;
        }
        $rx = $scope->reactions($chat,$from,$until,$user);
        arsort($partners);
        arsort($emoji);
        [$dna,,, $habits] = $lexicon->result();
        $names = ChatWrappedStories::displayNames($this->bot,array_slice(array_keys($partners),0,3));
        $t = fn($key,$params=[]) => Localization::text('wrapped.'.$key,$params,$group['locale'],$this->bot->languages());
        $dateLabel = static fn($date) => (new DateTimeImmutable($date,$storage))->setTimezone($local)->format('d.m');
        $period = $t($dateLabel($first) === $dateLabel($last) ? 'period_day' : 'period',
            ['first'=>$dateLabel($first),'last'=>$dateLabel($last)]);
        $role = match (true) {
            $outgoing >= 3 && $outgoing * 3 >= $count => 'connector',
            $night >= 3 && $night * 2 >= $count => 'nightshift',
            $questions >= 3 && $questions * 3 >= $count => 'explorer',
            $streak >= 7 => 'resident',
            default => 'contributor',
        };
        $metrics = $details->result($scope,$chat,$year,$storage,$local,
            (new DateTimeImmutable($first,$storage))->setTimezone($local)->format('Y-m-d'),
            (new DateTimeImmutable($last,$storage))->setTimezone($local)->format('Y-m-d'),$monthly,$rx,$user);
        $pages = [];
        $pages[] = ['section'=>'awards','title'=>$t('me_'.$role),'note'=>$period,'rows'=>[
            ['#'.$rank.' / '.count($authors),$t('me_rank',['count'=>$count,'days'=>count($days)])],
            [$t('phrase_streak',['count'=>$streak]),$t('me_streak',['date'=>$peakDay,'count'=>$peakDayCount])],
            [$peakTime,$t('me_minute',['count'=>$peak,'night'=>$night,'questions'=>$questions])],
        ]];
        $rows = [[$outgoing.' / '.$incoming,$t('me_replies',['total'=>count($partners)])]];
        if ($names) {
            $labels = [];
            foreach ($partners as $person => $n) {
                if (isset($names[$person])) { $labels[] = mb_substr($names[$person],0,12).' × '.$n; }
            }
            $rows[] = [implode(' · ',$labels),$t('me_friends')];
        }
        if ($rx['first']) {
            $rows[] = [($rx['count'] ?? '–').' / '.($rx['given'] ?? '–'),
                $t('me_votes',['max'=>$rx['leader']['n'] ?? '–'])];
        }
        $pages[] = ['section'=>'talk','title'=>$t('me_social'),'note'=>$t('me_vote_unit'),'rows'=>$rows];

        $rows = [[sprintf('%02d:00',array_search(max($hours),$hours,true)),$t('hour_summary',
            ['count'=>max($hours),'zone'=>$group['timezone']])]];
        $terms = [];
        foreach ($lexicon->topPersonalWords() as $word => $n) { if ($n >= 2) { $terms[] = $word.' × '.$n; } }
        if (mb_strlen(implode(' · ',$terms)) > 52) { array_pop($terms); }
        if ($terms) { $rows[] = [implode(' · ',$terms),$t('me_words')]; }
        $rows[] = [ChatWrappedStories::month($group['locale'],array_search(max($monthly),$monthly,true)).
            ' · '.$t('lines',['count'=>max($monthly)]), $t('me_trend')];

        $pages[] = ['section'=>'finale','title'=>$t('me_style'),'note'=>$t('me_badge_'.$role),'rows'=>$rows,'trend'=>$monthly];
        $extra = ChatWrappedDetails::rows($metrics,$t,$group['locale']);
        // Personal habits have direct proof in the group. Never resolve a verbatim phrase for a DM.
        foreach ($habits as $role=>$fact) {
            $extra[$role] = [$t('link_'.$role),$t($role,['count'=>$fact['value']]+$fact['params']),$fact['sources']];
        }
        if (!$metrics['voice'] && !$metrics['edits'] && !$metrics['comparison']
            && empty($metrics['feedback']['total']) && empty($metrics['feedback']['sent'])) {
            if ($metrics['text']) { $pages[0]['note'] .= ' '.$t('ink',$metrics['text']); }
            foreach ($habits as $role=>$fact) {
                $pages[2]['note'] .= ' · '.$t('link_'.$role).' × '.$fact['value'];
            }
        } else {
            foreach (array_chunk($extra,3) as $chunk) {
                $pages[] = ['section'=>'events','title'=>$t('detail_title'),'rows'=>$chunk,'note'=>$period];
            }
        }
        // Native Telegram emoji in a private, unindexed caption. The JPEG font lacks emoji glyphs.
        $symbols = [];
        foreach (array_slice($emoji,0,3,true) as $symbol => $n) { $symbols[] = $symbol.' × '.$n; }
        $caption = htmlspecialchars($t('me_title',['year'=>(string)$year]),ENT_QUOTES);
        if (isset($dna['limit'])) {
            $pages[2]['note'] = $t('lexicon_limited');
            $caption .= "\n".htmlspecialchars($pages[2]['note'],ENT_QUOTES);
        }
        if ($symbols) { $caption .= "\n".implode('  ·  ',$symbols); }
        foreach (['minute'=>$peakSource,'applause'=>(int)($rx['leader']['message_id'] ?? 0)] as $key=>$id) {
            if ($url = Stats::buildMessageLink($chat,$id)) {
                $caption .= "\n".'<a href="'.$url.'">'.htmlspecialchars($t('link_'.$key),ENT_QUOTES).'</a>';
            }
        }
        foreach ($extra as $key=>[,, $ids]) {
            $label = isset($habits[$key]) ? 'link_'.$key : 'proof_'.preg_replace('/[0-9]+$/','',$key);
            foreach ($ids as $id) {
                $url = Stats::buildMessageLink($chat,$id);
                if (!$url || str_contains($caption,'"'.$url.'"')) { continue; }
                $caption .= "\n".'<a href="'.$url.'">'.htmlspecialchars($t($label),ENT_QUOTES).'</a>';
            }
        }
        return compact('pages','caption');
    }
}
