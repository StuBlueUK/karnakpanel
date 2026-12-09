<?php
declare(strict_types=1);
// Pure access-log analyser for the Stats page (no I/O: the controller reads
// the allowlisted log and hands the lines in, so this stays unit-testable).
// Every field in a log line is visitor-controlled — callers must escape.
//
// Work happens per DAY bucket: buckets are what the stats_daily cache stores,
// so a fresh parse and a cache read produce identical output (see
// buckets()/mergeDay()).
class AccessStats {
    private const ASSET = '/\.(css|js|mjs|map|png|jpe?g|gif|webp|avif|svg|ico|bmp|woff2?|ttf|eot|otf|mp4|webm|mp3|ogg|txt|xml|json)$/';
    private const PROBE = '#(^|/)\.(env|git|svn|aws|ssh|ds_store|htpasswd)|wp-login\.php|xmlrpc\.php|wp-config|/wp-admin/(install|setup-config)\.php|phpmyadmin|/pma/|/cgi-bin/|phpunit|eval-stdin|/boaform|/actuator|/solr/|/owa/|/autodiscover|\.\./|/shell|/(backup|db|dump)\.(sql|zip|tar)|(^|/)\.(hg|bzr)/|(^|/)(php)?info\.php|server-status|___proxy_subdomain|wlwmanifest\.xml|/vendor/|/\.well-known/security\.txt\.bak#i';
    private const BOTS = [
        'Googlebot' => 'googlebot|google-inspectiontool|adsbot-google|mediapartners-google',
        'Bingbot' => 'bingbot|bingpreview|msnbot', 'Yandex' => 'yandex', 'Baidu' => 'baiduspider',
        'DuckDuckGo' => 'duckduckbot', 'Applebot' => 'applebot', 'GPTBot / OpenAI' => 'gptbot|chatgpt-user|oai-searchbot',
        'ClaudeBot' => 'claudebot|claude-web|anthropic', 'Perplexity' => 'perplexity', 'CCBot' => 'ccbot',
        'Bytespider' => 'bytespider', 'Ahrefs' => 'ahrefs', 'Semrush' => 'semrush', 'MJ12bot' => 'mj12bot',
        'DotBot' => 'dotbot', 'PetalBot' => 'petalbot', 'Meta / Facebook' => 'facebookexternalhit|meta-externalagent|facebookcatalog',
        'X / Twitter' => 'twitterbot', 'Uptime monitor' => 'uptime|pingdom|statuscake|betteruptime|monitor',
        'curl / wget' => '^curl|^wget', 'Scripts (Python, Go, …)' => 'python|go-http-client|okhttp|java/|libwww|httpclient|axios|node-fetch|scrapy|zgrab|masscan|nmap',
    ];
    private const BOTRX = '/bot|crawl|spider|slurp|scan|fetch|preview|headless/i';
    // ip - l - u [date] "GET /path HTTP/1.1" 200 1234 "referer" "ua"
    // referer + UA allow backslash-escaped quotes inside (OLS writes \" for them)
    private const LINE = '/^\x27?(\S+) \S+ \S+ \[([^\]]+)\] "([A-Z]+) (\S+)[^"]*" (\d{3}) (\S+)(?: "((?:[^"\\\\]|\\\\.)*)" "((?:[^"\\\\]|\\\\.)*)")?/';
    // bots that scrape content for AI models — shown as their own card
    public const AI_BOTS = ['GPTBot / OpenAI', 'ClaudeBot', 'Perplexity', 'CCBot', 'Bytespider'];
    private const IP_CAP = 10000; // per day; visitor counts stay exact below this

    // Browser / OS / device of a human UA, or the bot name ('' = not a bot).
    public static function agent(string $ua): array {
        $ua = trim(str_replace('\\"', '"', $ua), '" ');
        if ($ua === '' || $ua === '-') return ['bot' => 'No user agent'];
        foreach (self::BOTS as $name => $rx) if (preg_match("~$rx~i", $ua)) return ['bot' => $name];
        if (preg_match(self::BOTRX, $ua) || !preg_match('#^Mozilla/|^Opera#', $ua)) return ['bot' => 'Other bots & tools'];
        $b = preg_match('#Edg(e|A|iOS)?/#', $ua) ? 'Edge' : (preg_match('#OPR/|Opera#', $ua) ? 'Opera'
            : (preg_match('#SamsungBrowser#', $ua) ? 'Samsung Internet' : (preg_match('#Firefox/|FxiOS#', $ua) ? 'Firefox'
            : (preg_match('#Chrome/|CriOS#', $ua) ? 'Chrome' : (preg_match('#Safari/#', $ua) ? 'Safari' : 'Other')))));
        $o = preg_match('#iPhone|iPad|iPod#', $ua) ? 'iOS' : (preg_match('#Android#', $ua) ? 'Android'
            : (preg_match('#Windows#', $ua) ? 'Windows' : (preg_match('#Mac OS X|Macintosh#', $ua) ? 'macOS'
            : (preg_match('#CrOS#', $ua) ? 'ChromeOS' : (preg_match('#Linux|X11#', $ua) ? 'Linux' : 'Other')))));
        $d = preg_match('#iPad|Tablet#', $ua) || ($o === 'Android' && !preg_match('#Mobile#', $ua)) ? 'Tablet'
            : (preg_match('#Mobi|iPhone|iPod#', $ua) ? 'Mobile' : 'Desktop');
        return ['bot' => '', 'browser' => $b, 'os' => $o, 'device' => $d];
    }

    // Empty per-day bucket: the unit the stats_daily cache stores.
    /** @return array<string,mixed> */
    public static function dayBucket(): array {
        return ['hits' => 0, 'bytes' => 0, 'bots' => 0, 'humans' => 0, 'assets' => 0, 'probes' => 0,
            'status' => ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0], 'hours' => array_fill(0, 24, 0),
            'pages' => [], 'refs' => [], 'botnames' => [], 'browsers' => [], 'os' => [], 'devices' => [],
            'notfound' => [], 'errors' => [], 'probepaths' => [], 'ips' => [], 'first' => null, 'last' => null,
            'lines' => 0];
    }

    // The aggregate the view reads: $days calendar days ending today (server
    // time), plus the same elapsed span before it for the "vs previous"
    // deltas (only trusted when the log reaches back that far — 'prevOk').
    /** @return array<string,mixed> */
    public static function totals(int $days, int $now): array {
        $start = (int)strtotime(date('Y-m-d 00:00:00', $now).' -'.($days - 1).' days');
        $pstart = (int)strtotime(date('Y-m-d 00:00:00', $start).' -'.$days.' days');
        $s = ['hits' => 0, 'uniq' => 0, 'bytes' => 0, 'bots' => 0, 'humans' => 0, 'assets' => 0, 'probes' => 0,
            'status' => ['2xx' => 0, '3xx' => 0, '4xx' => 0, '5xx' => 0], 'hours' => array_fill(0, 24, 0),
            'wdays' => array_fill(0, 7, 0), 'daily' => [], 'pages' => [], 'refs' => [], 'botnames' => [],
            'browsers' => [], 'os' => [], 'devices' => [], 'notfound' => [], 'errors' => [], 'probepaths' => [],
            'topips' => [], 'ips' => [], '_prevIps' => [], 'first' => null, 'last' => null, 'firstAny' => null,
            'lines' => 0, 'prev' => ['hits' => 0, 'uniq' => 0, 'bytes' => 0], 'prevOk' => false,
            'start' => $start, 'pstart' => $pstart, 'days' => $days, 'ai' => ['hits' => 0, 'names' => []]];
        for ($t = $start, $i = 0; $i < $days; $i++, $t = (int)strtotime('+1 day', $t))
            $s['daily'][date('Y-m-d', $t)] = ['hits' => 0, 'bots' => 0, 'uniq' => 0, 'bytes' => 0];
        return $s;
    }

    // One already-regex-matched line into its day bucket.
    /**
     * @param array<string,mixed> $d
     * @param array<int|string,string> $m
     */
    private static function ingest(array &$d, array $m, int $t, string $self): void {
        $d['lines']++;
        if ($d['first'] === null || $t < $d['first']) $d['first'] = $t;
        if ($d['last'] === null || $t > $d['last']) $d['last'] = $t;
        $ip = $m[1]; $bytes = is_numeric($m[6]) ? (int)$m[6] : 0;
        $code = $m[5]; $cls = $code[0].'xx';
        $path = (string)preg_replace('#/{2,}#', '/', strtolower(explode('?', $m[4], 2)[0]));
        $d['hits']++; $d['bytes'] += $bytes;
        if (isset($d['status'][$cls])) $d['status'][$cls]++;
        $d['hours'][(int)date('G', $t)]++;
        if (isset($d['ips'][$ip])) $d['ips'][$ip][0]++;
        elseif (count($d['ips']) < self::IP_CAP) $d['ips'][$ip] = [1, 0, 0];
        $a = self::agent($m[8] ?? '');
        if ($a['bot'] !== '') {
            $d['bots']++;
            $d['botnames'][$a['bot']] = ($d['botnames'][$a['bot']] ?? 0) + 1;
        } else {
            $d['humans']++;
            foreach (['browser' => 'browsers', 'os' => 'os', 'device' => 'devices'] as $k => $bucket)
                $d[$bucket][$a[$k]] = ($d[$bucket][$a[$k]] ?? 0) + 1;
        }
        if (preg_match(self::PROBE, $path)) {
            $d['probes']++;
            $d['probepaths'][$path] = ($d['probepaths'][$path] ?? 0) + 1;
            if (isset($d['ips'][$ip])) $d['ips'][$ip][1]++;
        } else {
            $asset = (bool)preg_match(self::ASSET, $path);
            if ($asset) $d['assets']++;
            elseif ($cls === '2xx' && !str_starts_with($path, '/.well-known/')) $d['pages'][$path] = ($d['pages'][$path] ?? 0) + 1;
            if ($code === '404') $d['notfound'][$path] = ($d['notfound'][$path] ?? 0) + 1;
        }
        if ($cls === '5xx') $d['errors'][$path] = ($d['errors'][$path] ?? 0) + 1;
        if ($cls === '4xx' || $cls === '5xx') { if (isset($d['ips'][$ip])) $d['ips'][$ip][2]++; }
        $ref = str_replace('\\"', '"', $m[7] ?? '');
        if ($ref !== '' && $ref !== '-') {
            if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $ref)) $ref = 'http://'.$ref; // some clients send bare hosts
            $host = strtolower((string)(parse_url($ref, PHP_URL_HOST) ?: substr($ref, 7, 80)));
            $h = preg_replace('/^www\./', '', $host);
            if ($self === '' || ($h !== $self && !str_ends_with($h, ".$self")))
                $d['refs'][$host] = ($d['refs'][$host] ?? 0) + 1;
        }
    }

    // Lines -> per-day buckets covering the range AND the previous window.
    // Returns [buckets by Y-m-d, firstAny timestamp, lines seen].
    /**
     * @param list<string> $lines
     * @return array{0:array<string,array<string,mixed>>,1:int|null,2:int}
     */
    public static function buckets(array $lines, int $days, int $now, string $domain = ''): array {
        $start = (int)strtotime(date('Y-m-d 00:00:00', $now).' -'.($days - 1).' days');
        $pstart = (int)strtotime(date('Y-m-d 00:00:00', $start).' -'.$days.' days');
        $pend = $pstart + ($now - $start); // same elapsed span, so a half-finished today isn't compared with a whole day
        $out = []; $firstAny = null; $n = 0;
        $self = preg_replace('/^www\./', '', strtolower($domain));
        $tcache = [];
        foreach ($lines as $line) {
            if (!preg_match(self::LINE, $line, $m)) continue;
            $key = $m[2];
            if (!isset($tcache[$key])) {
                if (count($tcache) > 5000) $tcache = [];
                $dt = DateTime::createFromFormat('d/M/Y:H:i:s O', $key);
                $tcache[$key] = $dt ? $dt->getTimestamp() : 0;
            }
            $t = $tcache[$key];
            if (!$t) continue;
            $n++;
            if ($firstAny === null || $t < $firstAny) $firstAny = $t;
            if ($t > $now + 86400) continue;
            if ($t < $start && $t >= $pend) continue; // between the windows: not compared, not shown
            if ($t < $pstart) continue;
            $day = date('Y-m-d', $t);
            if (!isset($out[$day])) $out[$day] = self::dayBucket();
            self::ingest($out[$day], $m, $t, $self);
        }
        return [$out, $firstAny, $n];
    }

    // Fold one day's bucket into the range totals.
    /**
     * @param array<string,mixed> $s
     * @param array<string,mixed> $d
     */
    public static function mergeDay(array &$s, array $d, string $day): void {
        foreach (['hits', 'bytes', 'bots', 'humans', 'assets', 'probes', 'lines'] as $k) $s[$k] += (int)($d[$k] ?? 0);
        foreach (['2xx', '3xx', '4xx', '5xx'] as $k) $s['status'][$k] += (int)($d['status'][$k] ?? 0);
        for ($i = 0; $i < 24; $i++) $s['hours'][$i] += (int)($d['hours'][$i] ?? 0);
        $s['wdays'][(int)date('N', (int)strtotime($day)) - 1] += (int)($d['hits'] ?? 0);
        if (!isset($s['daily'][$day])) $s['daily'][$day] = ['hits' => 0, 'bots' => 0, 'uniq' => 0, 'bytes' => 0];
        $s['daily'][$day]['hits'] += (int)($d['hits'] ?? 0);
        $s['daily'][$day]['bots'] += (int)($d['bots'] ?? 0);
        $s['daily'][$day]['bytes'] += (int)($d['bytes'] ?? 0);
        $s['daily'][$day]['uniq'] = count($d['ips'] ?? []);
        foreach (['pages', 'refs', 'botnames', 'browsers', 'os', 'devices', 'notfound', 'errors', 'probepaths'] as $k)
            foreach (($d[$k] ?? []) as $x => $c) $s[$k][$x] = ($s[$k][$x] ?? 0) + (int)$c;
        foreach (($d['ips'] ?? []) as $ip => $r) {
            $r = is_array($r) ? $r : [(int)$r, 0, 0];
            $e = $s['ips'][$ip] ?? [0, 0, 0];
            $s['ips'][$ip] = [$e[0] + (int)$r[0], $e[1] + (int)$r[1], $e[2] + (int)$r[2]];
        }
        if (($d['first'] ?? null) !== null && ($s['first'] === null || (int)$d['first'] < $s['first'])) $s['first'] = (int)$d['first'];
        if (($d['last'] ?? null) !== null && ($s['last'] === null || (int)$d['last'] > $s['last'])) $s['last'] = (int)$d['last'];
    }

    // Fold one day's bucket into the previous-period comparison.
    /**
     * @param array<string,mixed> $s
     * @param array<string,mixed> $d
     */
    public static function mergePrev(array &$s, array $d): void {
        $s['prev']['hits'] += (int)($d['hits'] ?? 0);
        $s['prev']['bytes'] += (int)($d['bytes'] ?? 0);
        foreach (array_keys($d['ips'] ?? []) as $ip) $s['_prevIps'][$ip] = 1;
    }

    // Final ranks/limits once every day is merged.
    /** @param array<string,mixed> $s */
    public static function finish(array &$s): void {
        $s['uniq'] = count($s['ips']);
        $s['prev']['uniq'] = count($s['_prevIps']);
        unset($s['_prevIps']);
        arsort($s['ips']);
        foreach (array_slice($s['ips'], 0, 10, true) as $ip => $r)
            $s['topips'][(string)$ip] = ['hits' => (int)$r[0], 'probes' => (int)$r[1], 'errors' => (int)$r[2]];
        unset($s['ips']);
        foreach (['pages' => 15, 'refs' => 10, 'botnames' => 12, 'browsers' => 8, 'os' => 8, 'devices' => 3,
                  'notfound' => 10, 'errors' => 10, 'probepaths' => 8] as $k => $n) {
            arsort($s[$k]);
            $s[$k] = array_slice($s[$k], 0, $n, true);
        }
        // AI crawlers are a subset of the bot names already counted
        $s['ai'] = ['hits' => 0, 'names' => []];
        foreach (self::AI_BOTS as $name) if (!empty($s['botnames'][$name])) {
            $s['ai']['names'][$name] = (int)$s['botnames'][$name];
            $s['ai']['hits'] += (int)$s['botnames'][$name];
        }
    }

    // One-shot parse (tests, and anything that has the lines already).
    public static function parse(array $lines, int $days, int $now, string $domain = ''): array {
        [$byDay, $firstAny, $n] = self::buckets($lines, $days, $now, $domain);
        $s = self::totals($days, $now);
        $s['firstAny'] = $firstAny; $s['lines'] = $n;
        ksort($byDay);
        $startDay = date('Y-m-d', $s['start']);
        foreach ($byDay as $day => $b) {
            if ($day >= $startDay) self::mergeDay($s, $b, $day);
            else self::mergePrev($s, $b);
        }
        $s['prevOk'] = $firstAny !== null && $firstAny < $s['pstart'] + 3600;
        self::finish($s);
        return $s;
    }

    // Percentage change vs the previous period, or null when not comparable.
    public static function delta(int $now, int $prev): ?int {
        if ($prev <= 0) return null;
        return (int)round(($now - $prev) / $prev * 100);
    }
}
