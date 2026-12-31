<?php

declare(strict_types=1);

namespace kirde\KobametalBot\Helpers;

use DateTimeImmutable;
use RuntimeException;

/** One chronological scan of one group's local year. Only fingerprints and evidence enter the buckets. */
final class ChatWrappedLexicon
{
    // Mixed-language chats need the same exclusions regardless of the interface locale.
    private const STOP = [
        'ru' => 'это этот эта эти этих этого этому том тот той таки что чтобы или если как какой какая какие '
            .'который кто где когда почему зачем чего чем кому пока уже ещё еще для без над под про при между '
            .'после через мне меня тебя тебе его него неё нее нас вас мой твой наш ваш она они оно себе свой '
            .'было были была был будет будут есть быть стало давай давайте просто так тут там вот все всё всем '
            .'тоже нет да ну один одна одно одну одни два две три раз раза разу разы первый второй дело деле '
            .'самом самый самая самое только очень можно нужно надо спасибо привет доброе утро добрый день '
            .'вечер хорошо сейчас даже вообще вчера сегодня завтра дальше потом всегда теперь тогда большой '
            .'большое конечно точно такой такая такие совсем ничего может больше лучше думаю прямо потому '
            .'правда люди типа вроде ладно понятно короче хотя здесь кажется например поэтому значит сказать '
            .'могу знаю время часть общем вообще-то выходит получается вопрос ответ смысле любом случае этом '
            .'этим лишь именно наверное почему-то как-то какой-то что-то кто-то куда откуда сколько сразу '
            .'пусть что-нибудь иногда равно итоге весь вся всей всех',
        'en' => 'a an the this that those these there here how and but for with from about you your they them she '
            .'him her its our out some not what when who why are was were has had have just all now like can '
            .'could would should then very yes really please thanks hello good morning night today still think '
            .'much day everyone more only back right thank because which into their than too don’t know say '
            .'said going where also does did doing other over under after before one two first time times way '
            .'fact course well same every any many get got been something actually sure pretty maybe want need '
            .'people see thing matter point part end days anyone everybody someone anything everything nothing '
            .'lot having saying things probably feel doesn’t isn’t didn’t that’s it’s you’re there’s '
            .'they’re would’ve wasn’t hasn’t couldn’t won’t should’ve can’t what’s here’s i’m you’ve we’re '
            .'they’ve i’ve',
        'es' => 'el la los las un una unos unas al que qué quien quién quienes cual cuál cuales cuyo cuya por '
            .'para con del sin desde entre sobre hasta hacia tras contra según más muy como cómo pero sino '
            .'también hay este esta esto estos estas ese esa eso esos esas aquel aquella aquello sus mis tus '
            .'nos les ellos ellas usted ustedes vosotros nosotros aquí ahí allí donde dónde cuando cuándo '
            .'porque pues aunque mientras entonces solo sólo siempre nunca nada nadie algo alguien cada todo '
            .'todos toda todas otro otros otra otras uno dos tres vez veces mucho mucha muchas muchos poco tan '
            .'tanto tampoco así mismo misma ahora hoy ayer mañana ser soy eres somos son era eras eran sido '
            .'sea sean estar estoy estás está estamos están estaba estaban tener tengo tienes tiene tienen '
            .'tenemos haber había hacer hago hace hacen puede puedo puedes quiero quiere quieres creo parece '
            .'dice decir saber sabes ver voy vas van vamos verdad hecho claro bueno buena bien mal hola '
            .'gracias favor buenos días buenas noches día tiempo cosa cosas gente parte final pasa pasar pasó '
            .'siento menos mejor razón acuerdo tal tanta tantos tantas siendo estáis estaría estado fuimos '
            .'tuve tenían tenía tendremos pueden podía podríamos podría hacía hizo dicen digo digamos demás '
            .'nosotras vosotras suyo suya algunos algunas algún alguna ningún ninguna cualquier durante '
            .'después antes luego igual casi todavía aún embargo realidad ejemplo caso cuenta forma',
    ];

    // These can open a longer refrain, but make poor keywords on their own.
    private const OPENERS = ['снова', 'опять', 'never', 'always', 'again'];
    // Six local 32-bit token IDs, flags, local day of year, author and source message.
    private const KEY_BYTES = 24;
    private const RECORD = self::KEY_BYTES + 19;
    private const LENGTH_MASK = 7;
    private const PROFILE_ONLY = 32;
    private const LONG_TERM = 64;
    private const PROFILE = 128;
    private array $streams = [];
    private array $pending = [];
    private array $dates = [];
    private array $months = [];
    private array $profile = [];
    private array $stop;
    private array $shortlist = [];
    private array $selected = [];
    private int $sharedWords = 0;
    private int $profilePosts = 0;
    private array $tokenIds = [];
    // Indexed by token ID. Null marks a connector, never a content word.
    private array $frequency = [null];

    public function __construct(array $profileWords = [])
    {
        $this->stop = array_fill_keys(explode(' ', implode(' ', self::STOP)), true);
        foreach ($profileWords as $word) {
            $word = self::lower(self::normalize($word));
            if ($word !== '' && mb_strlen($word) <= 48) { $this->profile[self::key($word)] = true; }
        }
    }

    private static function normalize(string $text): string
    {
        return trim(preg_replace('/\h+/u', ' ', $text) ?? '');
    }

    private static function lower(string $text): string
    {
        return str_replace("'", '’', mb_strtolower($text));
    }

    private static function key(string $text): string
    {
        return substr(hash('sha256', $text, true), 0, 16);
    }

    /** One vote per message, both for the expression and for each component word. */
    private function terms(#[\SensitiveParameter] string $text, bool $index = false): array
    {
        $text = self::normalize($text);
        if ($text === '' || str_starts_with($text, '/') || str_contains($text, '`')) { return []; }
        $text = preg_replace('~(?<!\S)\S*(?:[@#/\d_=]|\w\.\w)\S*~u', '|', $text) ?? '';
        // Break the run at this discourse marker without excluding either word in other contexts.
        $text = preg_replace('/\b(?:по )?крайней мере\b/iu', '|', $text) ?? '';
        $terms = $seen = [];
        foreach (preg_split('/[^\p{Latin}\p{Cyrillic} \x{2019}\x27-]+/u', $text) as $run) {
            $words = explode(' ', trim($run));
            $ids = $edges = [];
            foreach ($words as $i => $word) {
                if (mb_strlen($word) > 24 || !preg_match('/^\p{L}+(?:[-\x{2019}\x27]\p{L}+)*$/uD', $word)) { continue; }
                $lower = self::lower($word);
                $hash = self::key($lower);
                $content = mb_strlen($word) >= 3 && !isset($this->stop[$lower]);
                if (!isset($this->tokenIds[$hash])) {
                    if (!$index) { continue; }
                    $this->tokenIds[$hash] = count($this->frequency);
                    $this->frequency[] = $content ? 0 : null;
                }
                $id = $ids[$i] = $this->tokenIds[$hash];
                $edges[$i] = $content && !in_array($lower, self::OPENERS, true);
                if ($index && $content && !isset($seen[$id])) {
                    ++$this->frequency[$id];
                    $seen[$id] = true;
                }
            }
            foreach ($ids as $i => $id) {
                $key = $term = '';
                $anchors = [];
                for ($j = $i; $j < $i + 6 && isset($ids[$j]); ++$j) {
                    $term .= ($j === $i ? '' : ' ').$words[$j];
                    if (mb_strlen($term) > 48) { break; }
                    $key .= pack('V', $ids[$j]);
                    $length = $j - $i + 1;
                    if (isset($this->frequency[$ids[$j]])) { $anchors[$ids[$j]] = true; }
                    $profile = $this->profile && isset($this->profile[self::key(self::lower($term))]);
                    // Keep internal connectors (e.g. "luna de cobre"), never dangling articles.
                    $opener = $length >= 4 && isset($this->frequency[$id]);
                    $eligible = $edges[$j] && ($edges[$i] || $opener)
                        && count($anchors) >= min(2, $length) && count($anchors) * 2 >= $length;
                    if (!$profile && !$eligible) { continue; }
                    $flags = $length | ($profile ? self::PROFILE : 0);
                    if (!$eligible) { $flags |= self::PROFILE_ONLY; }
                    if (mb_strlen($term) > 18) { $flags |= self::LONG_TERM; }
                    $terms[$key] ??= [$flags, $term];
                }
            }
        }
        return $terms;
    }

    public function record(#[\SensitiveParameter] string $text, int $user, int $id, DateTimeImmutable $time): void
    {
        if ($id <= 0 || $text === '') { return; }
        $day = (int)$time->format('z');
        $month = (int)$time->format('n');
        $this->dates[$day] ??= $time->format('Y-m-d');
        $this->months[$month] = ($this->months[$month] ?? 0) + 1;
        $inProfile = false;
        foreach ($this->terms($text, true) as $key => [$flags]) {
            if ($flags & self::PROFILE) { $inProfile = true; }
            $bucket = crc32($key) % 64;
            $this->pending[$bucket] ??= '';
            $this->pending[$bucket] .= pack('a24CvPP', $key, $flags, $day, $user, $id);
            if (strlen($this->pending[$bucket]) >= 256 * self::RECORD) { $this->flush($bucket); }
        }
        if ($inProfile) { ++$this->profilePosts; }
    }

    private function flush(int $bucket): void
    {
        // Batch writes after the stream spills to a private temporary file.
        $stream = $this->streams[$bucket] ??= fopen('php://temp/maxmemory:65536', 'w+b');
        $bytes = $this->pending[$bucket];
        if (!$stream || fwrite($stream, $bytes) !== strlen($bytes)) {
            throw new RuntimeException('Cannot buffer Wrapped evidence');
        }
        unset($this->pending[$bucket]);
    }

    /** Keep compact chronological postings for one partition at a time. */
    private function postings($stream): \Generator
    {
        if (!rewind($stream)) { throw new RuntimeException('Cannot read Wrapped evidence'); }
        $lists = [];
        while (!feof($stream)) {
            $bytes = fread($stream, self::RECORD * 1024);
            if ($bytes === false || strlen($bytes) % self::RECORD !== 0) {
                throw new RuntimeException('Incomplete Wrapped evidence');
            }
            for ($offset = 0; $offset < strlen($bytes); $offset += self::RECORD) {
                $length = ord($bytes[$offset + self::KEY_BYTES]) & self::LENGTH_MASK;
                $key = substr($bytes, $offset, $length * 4);
                $lists[$key] ??= '';
                $lists[$key] .= substr($bytes, $offset + self::KEY_BYTES, self::RECORD - self::KEY_BYTES);
            }
        }
        foreach ($lists as $key => $list) {
            if (strlen($list) >= 2 * (self::RECORD - self::KEY_BYTES)) { yield $key => $list; }
        }
    }

    private function consider(string $group, string $key, array $rank, array $fact, array $people = []): void
    {
        $items = &$this->shortlist[$group];
        $items ??= [];
        // Keep alternatives until we can suppress subphrases in global score order.
        $limit = match ($group) { 'phrases'=>48, 'words'=>24, 'profile'=>6, default=>1 };
        if (count($items) === $limit && end($items)['rank'] > $rank) { return; }
        $items[] = compact('key', 'rank', 'fact', 'people');
        uasort($items, static fn($a, $b) => $b['rank'] <=> $a['rank'] ?: strcmp($a['key'], $b['key']));
        if (count($items) > $limit) { array_pop($items); }
    }

    /** Compare contiguous token sequences, not byte substrings or matching source dates. */
    private static function nested(string $a, string $b): bool
    {
        if (strlen($a) > strlen($b)) { [$a, $b] = [$b, $a]; }
        for ($i = 0; $i <= strlen($b) - strlen($a); $i += 4) {
            if (substr_compare($b, $a, $i, strlen($a)) === 0) { return true; }
        }
        return false;
    }

    /** Compare expression document frequency to independent use of its distinct content words. */
    private function association(string $key, int $count): float
    {
        $tokens = unpack('V*', $key);
        $anchors = array_filter(array_unique($tokens), fn($id) => isset($this->frequency[$id]));
        $n = count($anchors);
        if ($n < 2) { return 0.0; }

        // Geometric mean of P(expression | word), counting each message only once.
        $logCohesion = 0.0;
        foreach ($anchors as $id) { $logCohesion += log($count / $this->frequency[$id]); }
        $logCohesion /= $n;
        $cohesion = exp($logCohesion);
        // Normalized pointwise mutual information, scaled to 1 for perfect co-occurrence.
        // One empty observation keeps the denominator positive in a tiny, uniform archive.
        $surprise = log((array_sum($this->months) + 1) / $count);
        $npmi = 1 + $n * $logCohesion / (($n - 1) * $surprise);
        if ($npmi < 0.15 || $cohesion < 0.12) { return 0.0; }

        $density = $n / count($tokens);
        $specificity = min(1.0, $surprise / log(8));
        return sqrt($cohesion * $npmi) * (0.6 + 0.4 * $specificity)
            * (0.6 + 0.4 * $density) * (1 + 0.22 * ($n - 2));
    }

    private function score(string $key, string $list): void
    {
        $flags = ord($list[0]);
        $words = $flags & self::LENGTH_MASK;
        $authors = $months = [];
        $last = $previous = null;
        $days = $gap = $peak = $daily = 0;
        $count = intdiv(strlen($list), self::RECORD - self::KEY_BYTES);
        $profile = (bool)($flags & self::PROFILE);
        $topic = !($flags & self::LONG_TERM) && ($words <= 2 || $profile);
        if ($count < 3 && !$topic && !$profile) { return; }
        $quality = $words > 1 ? $this->association($key, $count) : 1.0;
        if (!$quality && !$profile) { return; }
        if (!$quality || ($flags & self::PROFILE_ONLY)) { $topic = false; }
        for ($offset = 0; $offset < strlen($list); $offset += self::RECORD - self::KEY_BYTES) {
            [$day, $user, $id] = array_values(unpack('vday/Puser/Pid', $list, $offset + 1));
            if (!$authors) { $first = $day; $start = $id; $origin = $user; }
            if (count($authors) === 1 && !isset($authors[$user])) {
                $pickup = $id;
                $picked = $user;
                $pickupDay = $day;
            }
            $authors[$user] = true;
            if ($last !== $day) {
                if ($last !== null && $day - $last > $gap) {
                    $gap = $day - $last;
                    $before = $previous;
                    $return = $id;
                    $back = $user;
                    $returnDay = $day;
                }
                ++$days;
                $daily = 0;
            }
            if (++$daily > $peak) {
                $peak = $daily;
                $peakDay = $day;
                $peakSource = $id;
                $peakTies = 1;
            } elseif ($daily === $peak) {
                ++$peakTies;
            }
            if ($topic) {
                $month = (int)substr($this->dates[$day], 5, 2);
                $months[$month] ??= ['count'=>0, 'days'=>0, 'users'=>[], 'start'=>$id];
                ++$months[$month]['count'];
                if ($last !== $day) { ++$months[$month]['days']; }
                $months[$month]['users'][$user] = true;
            }
            $previous = $id;
            $last = $day;
        }
        $users = count($authors);
        if ($users < 2 || $days < 2) { return; }
        $summary = compact('start', 'count', 'days') + ['authors'=>$users, 'end'=>$previous];
        if ($profile) {
            $this->consider('profile', $key, [$users, $days, $count, -$start], $summary);
        }
        foreach ($months as $month => $m) {
            $breadth = count($m['users']);
            if ($breadth < 2 || $m['days'] < 2) { continue; }
            // Compare the share of all mentions with the month's share of all text.
            // A word used steadily throughout the year is a poor month-specific topic.
            $share = $m['count'] / $count;
            $baseline = $this->months[$month] / array_sum($this->months);
            if ($baseline < 1 && $share - $baseline < 0.25 * min($baseline, 1 - $baseline)) { continue; }
            $strength = $share * $breadth * sqrt($m['days']) * ($words > 1 ? 1.25 * $quality : 1);
            $this->consider('month'.$month, $key, [$strength, $m['count'], -$m['start']], [
                'month'=>$month, 'start'=>$m['start'], 'count'=>$m['count'], 'authors'=>$breadth,
                'days'=>$m['days'], 'annual'=>$count, 'messages'=>$this->months[$month],
            ]);
        }
        if ($users < 3 || $days < 3 || ($flags & self::PROFILE_ONLY)) { return; }
        if ($words === 1) {
            ++$this->sharedWords;
            if (!$profile) { $this->consider('words', $key, [$users, $days, $count, -$start], $summary); }
            return;
        }
        if (!$quality) { return; }
        // Breadth helps, but even a very large crowd cannot rescue an incidental collocation.
        $support = 1 + 0.2 * log(min(30, $users) / 3) + 0.1 * log(min(30, $days) / 3);
        $rank = [$quality * $support, $days, $users, $count, -$start];
        // A maximum date difference of one means every observed date is consecutive.
        // In that case the second credit belongs to the final use, not a comeback.
        $pause = $gap > 1 ? ['before'=>$before, 'return'=>$return, 'return_day'=>$this->dates[$returnDay]] : [];
        $this->consider('phrases', $key, $rank, $summary + $pause + [
            'words'=>$words, 'first'=>$this->dates[$first], 'last'=>$this->dates[$last],
            'pickup'=>$pickup, 'pickup_day'=>$this->dates[$pickupDay],
            'peak'=>$peak, 'peak_ties'=>$peakTies, 'peak_day'=>$this->dates[$peakDay], 'peak_source'=>$peakSource,
            'gap'=>$gap,
        ], [$origin, $gap > 1 ? $back : $user, $picked]);
    }

    /** Return only aggregate facts and source references. Keep lookup keys private. */
    public function result(): array
    {
        foreach (array_keys($this->pending) as $bucket) { $this->flush($bucket); }
        foreach ($this->streams as $stream) {
            foreach ($this->postings($stream) as $key => $list) { $this->score($key, $list); }
            fclose($stream);
        }
        $this->streams = [];
        $dna = ['phrases'=>[], 'words'=>[], 'months'=>[], 'profile'=>null,
            'shared_words'=>$this->sharedWords, 'profile_posts'=>$this->profilePosts];
        $credits = [];
        $used = [];
        foreach (['phrases'=>3,'profile'=>1,'words'=>2] as $group => $limit) {
            $i = 0;
            foreach ($this->shortlist[$group] ?? [] as $item) {
                if (array_any($used, static fn($key) => self::nested($key, $item['key']))) { continue; }
                $used[] = $item['key'];
                $label = $group.$i;
                $this->selected[$label] = [$item['key'], $item['fact']['start']];
                if ($group === 'profile') { $dna['profile'] = $item['fact']; }
                else { $dna[$group][] = $item['fact']; }
                if ($label === 'phrases0') { $credits = $item['people']; }
                if (++$i === $limit) { break; }
            }
        }
        // Retain aggregate profile evidence even when its label is already part of a winning expression.
        $dna['profile'] ??= $this->shortlist['profile'][0]['fact'] ?? null;
        foreach (array_keys($this->months) as $month) {
            $label = 'month'.$month;
            $item = array_values($this->shortlist[$label] ?? [])[0] ?? null;
            if (!$item) { continue; }
            $this->selected[$label] = [$item['key'], $item['fact']['start']];
            $dna['months'][$month] = $item['fact'];
        }
        return [$dna, $credits];
    }

    /** Only the local preview caller supplies the shortlisted, scoped source messages. */
    public function previewSources(): array
    {
        return array_unique(array_column($this->selected, 1));
    }

    public function previewLabels(#[\SensitiveParameter] array $sources): array
    {
        $labels = [];
        foreach ($this->selected as $label => [$key, $id]) {
            if (isset($sources[$id])) {
                $terms = $this->terms($sources[$id]);
                if (isset($terms[$key])) { $labels[$label] = $terms[$key][1]; }
            }
        }
        return $labels;
    }
}
