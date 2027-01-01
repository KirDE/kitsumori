<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use DateTimeZone;
use IntlChar;

/** Same units in the personal edition and the group edition. No free text in results. */
final class ChatWrappedDetails
{
    private int $texts = 0;
    private int $words = 0;
    private int $characters = 0;
    private int $voices = 0;
    private int $timed = 0;
    private int $seconds = 0;
    private array $symbols = [];
    private array $evidence = [];

    public function record(int $id,int $month,string $type,#[\SensitiveParameter] string $body): void
    {
        $this->evidence[$month] ??= $id;
        if ($type === 'voice') {
            ++$this->voices;
            $this->evidence['voice'] ??= $id;
            $seconds = json_decode($body,true,16)['media']['voice']['duration'] ?? null;
            if (is_string($seconds) && preg_match('/^[0-9]{1,10}$/D',$seconds)) { $seconds = (int)$seconds; }
            if (is_int($seconds) && $seconds > 0 && $seconds <= 2147483647) {
                if (!$this->timed) { $this->evidence['voice'] = $id; }
                ++$this->timed;
                $this->seconds += $seconds;
            }
        }
        if (!in_array($type,['text','rich_message','emoji'],true) || $body === '') { return; }
        $plain = $type === 'emoji' ? explode('|',$body,2)[0] : StringsHelper::getPlainMessageText($body,$type);
        if ($plain === '') { return; }
        ++$this->texts;
        $this->evidence['text'] ??= $id;
        $this->characters += mb_strlen($plain);
        $this->words += (int)preg_match_all('/[\p{L}\p{M}]+(?:[-’\x27][\p{L}\p{M}]+)*/u',$plain);
        foreach (self::emoji($plain) as $icon) {
            $this->symbols[$icon] = ($this->symbols[$icon] ?? 0)+1;
            $this->evidence[$icon] ??= $id;
        }
    }

    public static function emoji(#[\SensitiveParameter] string $plain): array
    {
        preg_match_all('/\p{Extended_Pictographic}[\x{FE0F}\p{Emoji_Modifier}]*(?:\x{200D}\p{Extended_Pictographic}[\x{FE0F}\p{Emoji_Modifier}]*)*|\p{Regional_Indicator}{2}/u',$plain,$matches);
        return array_filter($matches[0], static fn($symbol) => mb_strlen($symbol) <= 16);
    }

    public function result(ChatWrappedArchive $scope,int $chat,int $year,DateTimeZone $storage,DateTimeZone $local,
        string $first,string $last,array $months,array $rx,?int $user=null): array
    {
        [$from,$until] = ChatWrappedArchive::bounds($chat,$year,$storage,$local);
        $edits = $scope->edits($chat,$from,$until,$user);
        $date = static fn($stamp) => (new DateTimeImmutable($stamp,$storage))->setTimezone($local)->format('Y-m-d');
        if ($edits) {
            $edits['first'] = $date($edits['first']);
            $edits['last'] = $date($edits['last']);
        }
        unset($rx['awards'],$rx['leader']);
        if ($rx['first']) {
            $rx['first'] = $date($rx['first']);
            $rx['last'] = $date($rx['last']);
        }
        arsort($this->symbols);
        $icon = array_key_first($this->symbols);
        $peak = array_search(max($months),$months,true);
        return [
            'text'=>$this->texts ? ['words'=>$this->words,'characters'=>$this->characters,'texts'=>$this->texts,
                'source'=>$this->evidence['text']] : null,
            'peak'=>['month'=>$peak,'count'=>$months[$peak],'source'=>$this->evidence[$peak]],
            'emoji'=>$icon ? ['total'=>array_sum($this->symbols),'different'=>count($this->symbols),'top'=>$icon,
                'count'=>$this->symbols[$icon],'source'=>$this->evidence[$icon]] : null,
            'voice'=>$this->voices ? ['messages'=>$this->voices,'known'=>$this->timed,
                'seconds'=>$this->timed ? $this->seconds : null,'source'=>$this->evidence['voice']] : null,
            'edits'=>$edits,'feedback'=>$rx['first'] ? $rx : null,
            'comparison'=>$scope->comparison($chat,$year,$storage,$local,$first,$last,$months,$user),
        ];
    }

    /** Roboto has no emoji glyphs. Show the Unicode name on cards, native symbols in private captions. */
    private static function symbol(string $icon,callable $t): string
    {
        $label = match (str_replace("\u{FE0F}",'',$icon)) {
            '🌚'=>'new_moon','❤‍🔥'=>'burning','🌟'=>'glowing',
            '👍'=>'like','👎'=>'dislike','❤'=>'heart','🔥'=>'fire','👏'=>'clap','😁'=>'grin','🤣'=>'laugh',
            '😂'=>'tears','🥰'=>'hearts','🤔'=>'think','😢'=>'cry','🎉'=>'party','🤯'=>'mind',
            '🙏'=>'pray','💯'=>'hundred','😍'=>'eyes','🤩'=>'star','🚀'=>'rocket','🌙'=>'moon',
            '🌞'=>'sun','🪐'=>'planet','🤝'=>'shake','🤡'=>'clown','⚡'=>'bolt','🫡'=>'salute',
            default=>null,
        };
        if ($label) { return $t('icon_'.$label); }
        // Keep the standardized character name for less common symbols.
        $parts = [];
        foreach (mb_str_split($icon) as $char) {
            if (in_array($char,["\u{FE0F}","\u{200D}"],true)) { continue; }
            $parts[] = IntlChar::charName($char) ?: sprintf('U+%04X',IntlChar::ord($char));
        }
        return mb_substr(implode(' + ',$parts),0,44);
    }

    /** Each optional observation owns its source, so moderation can remove the entire row. */
    public static function rows(array $details, callable $t, string $locale): array
    {
        $rows = [];
        foreach (array_filter($details) as $key=>$d) {
            $source = [$d['source']];
            switch ($key) {
                case 'text':
                    $rows[$key] = [$d['words'].' / '.$d['characters'],$t('volume_text',$d),$source];
                    break;
                case 'peak':
                    $rows[$key] = [ChatWrappedStories::month($locale,$d['month']),$t('volume_month',$d),$source];
                    break;
                case 'voice':
                    $seconds = $d['seconds'];
                    $rows[$key] = [$seconds === null ? $t('untimed') : sprintf('%d:%02d:%02d',
                        intdiv($seconds,3600),intdiv($seconds,60)%60,$seconds%60),$t('sample_voice',array_filter($d,'is_scalar')),$source];
                    break;
                case 'emoji':
                    $rows[$key] = [self::symbol($d['top'],$t),$t('volume_emoji',$d),$source];
                    break;
                case 'edits':
                    $rows[$key] = [$d['count'],$t('edit_window',$d),$source];
                    break;
                case 'feedback':
                    $types = [];
                    foreach ($d['kinds'] as $icon=>$n) {
                        $types[$icon] = (in_array($icon,['custom','paid','other'],true) ? $t('rx_'.$icon) : self::symbol($icon,$t)).' × '.$n;
                    }
                    $params = array_filter($d,'is_scalar');
                    if ($d['actors']) {
                        $rows[$key] = [$d['total'] ?? $t('untallied'),$t('rx_window',$params),$source];
                    }
                    foreach (array_chunk($types,2,true) as $i=>$pair) {
                        $examples = array_values(array_unique(array_intersect_key($d['samples'],$pair)));
                        $rows['kinds'.$i] = [$t('rx_kind'),implode(' · ',$pair),$examples];
                    }
                    if ($d['sent']) { $rows['sent'] = [$d['sent'],$t('rx_sent',$params),[$d['sent_source']]]; }
                    break;
                case 'comparison':
                    $rows[$key] = [$d['previous'].' / '.$d['current'],$t('year_change',$d),$source];
                    break;
            }
        }
        return $rows;
    }
}
