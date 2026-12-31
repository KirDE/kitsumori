<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use kirde\KobametalBot\Bot;

/** Cross-partition aggregates exist only within the authenticated platform owner's private request. */
final class ChatWrappedOwner
{
    public function __construct(private Bot $bot) {}

    public function report(#[\SensitiveParameter] array $platform, int $year): ?array
    {
        $shared = $platform['shared'] ?? [];
        $owner = $shared['wrappedOwnerId'] ?? null;
        $message = $this->bot->incomingMessage->data['message'] ?? [];
        if (($platform['version'] ?? null) !== 2 || !is_int($owner) || $owner <= 0
            || !in_array($owner,ChatSettings::superAdmins($shared),true)
            || $this->bot->userId !== $owner || $this->bot->chatId !== $owner
            || ($message['chat']['type'] ?? null) !== 'private' || ($message['chat']['id'] ?? null) !== $owner
            || ($message['from']['id'] ?? null) !== $owner || !empty($message['from']['is_bot'])
            || ($shared['dbPrefix'] ?? null) !== $this->bot->getDbPrefix()) { return null; }

        $scopes = $known = [];
        $matched = false;
        foreach (array_keys($platform['bots']) as $id) {
            $config = PlatformConfig::forBot($platform,(string)$id);
            $name = RuntimeConfig::botName($config);
            $self = (int)explode(':',$config['botApiToken'],2)[0];
            if (!$self || isset($known[$self]) || isset($scopes[$name])) { return null; }
            $known[$self] = true;
            if ($name === $this->bot->botName && hash_equals($config['botApiToken'],$this->bot->botApiToken)) {
                $matched = true;
            }
            $scopes[$name] = ['id'=>(string)$id, 'self'=>$self, 'username'=>$config['botUsername'] ?? $config['botName'],
                'zone'=>new DateTimeZone($config['timezone'] ?? date_default_timezone_get())];
        }
        if (!$matched) { return null; }
        $groups = $bots = $authors = $chats = $multiBot = $multiGroup = [];
        $db = $this->bot->db->pdo;
        $prefix = $shared['dbPrefix'];
        foreach ($scopes as $name => $identity) {
            $archive = new ChatWrappedArchive($db,$prefix,(string)$name,$identity['self'],$known);
            $bot = $identity['id'];
            $bots[$bot] = ['messages'=>0,'demand'=>0,'groups'=>0,'answers'=>0];
            $users = [];
            $settings = $db->prepare("SELECT config_json FROM `{$prefix}bot_chat_settings` WHERE bot_name=? AND chat_id=?");
            foreach ($archive->candidates($year) as $chat) {
                $settings->execute([$name,$chat]);
                $group = json_decode($settings->fetchColumn() ?: '{}', true, 32, JSON_THROW_ON_ERROR);
                $zone = ChatSettings::validTimezone($group['timezone'] ?? null)
                    ? new DateTimeZone($group['timezone']) : $identity['zone'];
                [$from,$until] = ChatWrappedArchive::bounds($chat,$year,$identity['zone'],$zone);
                $messages = $night = $music = $memes = $demand = 0;
                $months = $days = [];
                foreach ($archive->rows($chat,$from,$until,0) as [$date,$user,$type,,,$body,$recipient,$parentType]) {
                    $user = (int)$user;
                    if (!$archive->eligible($user,'text')) { continue; }
                    if ($type === 'bot_command') {
                        if (preg_match('~^/([\p{L}\p{N}_]+)(?:@([A-Za-z0-9_]+))?(?:\s|$)~u',trim((string)$body),$match)
                            && isset($match[2]) && strcasecmp($match[2],ltrim($identity['username'],'@')) === 0) {
                            ++$demand;
                        }
                        continue;
                    }
                    if (!$archive->eligible($user,$type)) { continue; }
                    if ((int)$recipient === $identity['self'] && $archive->eligible($user,$parentType)) { ++$demand; }
                    $at = (new DateTimeImmutable($date,$identity['zone']))->setTimezone($zone);
                    $day = $at->format('Y-m-d');
                    $month = (int)$at->format('n');
                    $days[$day] = true;
                    $months[$month] = ($months[$month] ?? 0) + 1;
                    ++$messages;
                    if ((int)$at->format('G') < 6) { ++$night; }
                    if ($type === 'audio') { ++$music; }
                    if ($type === 'animation' || $type === 'sticker') { ++$memes; }
                    $users[$user] = true;
                    $authors[$user] ??= [$bot,$chat];
                    if ($authors[$user][0] !== $bot) { $multiBot[$user] = true; }
                    if ($authors[$user][1] !== $chat) { $multiGroup[$user] = true; }
                }
                $bots[$bot]['demand'] += $demand;
                $bots[$bot]['answers'] += iterator_count($archive->answers($chat,$from,$until));
                if (!$messages) { continue; }
                $bots[$bot]['messages'] += $messages;
                ++$bots[$bot]['groups'];
                $chats[$chat] = true;
                $first = array_key_first($days);
                $last = array_key_last($days);
                $span = (new DateTimeImmutable($first,$zone))->diff(new DateTimeImmutable($last,$zone))->days + 1;
                $activity = round($messages/$span,2);
                $feedback = $archive->reactions($chat,$from,$until);
                $votes = $feedback['count'];
                $reactions = $feedback['total'];
                // Compare observed interior months only. The archive can start and end mid-month.
                $growth = null;
                $interior = array_slice($months,1,-1,true);
                if (count($interior) >= 2) {
                    $growth = end($interior) - reset($interior);
                }
                $groups[] = compact('bot','chat','messages','first','last','activity','night','music','memes','votes','reactions','growth','demand')
                    + ['comparison'=>[array_key_first($interior),array_key_last($interior)]];
            }
            $bots[$bot]['authors'] = count($users);
        }
        return compact('groups','bots') + ['unique'=>count($authors),'groups_total'=>count($chats),
            'overlap_bots'=>count($multiBot),'overlap_groups'=>count($multiGroup),
            'observations'=>array_sum(array_column($bots,'messages'))];
    }

    /** Stable rankings, with the scope and date range printed for each observation. */
    public function pages(array $report): array
    {
        $locale = $this->bot->chatLocale();
        $t = fn($key,$params=[]) => Localization::text('wrapped.owner_'.$key,$params,$locale,$this->bot->languages());
        $pages = [['section'=>'awards','title'=>$t('title'),'note'=>$t('observed'),'rows'=>[
            [$report['unique'],$t('authors',['groups'=>$report['groups_total'],'bots'=>count($report['bots'])])],
            [$report['overlap_bots'].' / '.$report['overlap_groups'],$t('overlap')],
            [$report['observations'],$t('volume')],
        ]]];
        $bots = $report['bots'];
        uasort($bots,static fn($a,$b) => $b['demand'] <=> $a['demand']);
        foreach (array_chunk($bots,3,true) as $chunk) {
            $rows = [];
            foreach ($chunk as $id=>$item) { $rows[] = [(string)$id,$t('usage',$item)]; }
            $pages[] = ['section'=>'talk','title'=>$t('bots'),'note'=>$t('direct'),'rows'=>$rows];
        }
        $rows = [];
        foreach (['messages','activity','night','votes','reactions','music','memes','growth'] as $metric) {
            $groups = array_filter($report['groups'],static fn($g) => $g[$metric] !== null);
            usort($groups,static fn($a,$b) => $b[$metric] <=> $a[$metric]);
            $lines = [];
            // A second observer of the same group cannot occupy both comparison slots.
            foreach ($groups as $group) {
                if (isset($lines[$group['chat']])) { continue; }
                $dates = $metric === 'growth' ? implode('–',$group['comparison'])
                    : substr($group['first'],5).'…'.substr($group['last'],5);
                $lines[$group['chat']] = mb_substr($group['bot'],0,24).' / '.$group['chat'].' · '.$dates.' · '.$group[$metric];
                if (count($lines) === 2) { break; }
            }
            if ($lines) { $rows[] = [$t($metric),implode("\n",$lines)]; }
        }
        foreach (array_chunk($rows,3) as $chunk) {
            $pages[] = ['section'=>'events','title'=>$t('groups'),'rows'=>$chunk,'note'=>$t('scope')];
        }
        return $pages;
    }
}
