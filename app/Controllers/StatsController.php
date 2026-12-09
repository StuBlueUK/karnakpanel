<?php
declare(strict_types=1);
class StatsController extends Controller {
    private const MAX_LINES = 400000;      // across every log file read
    private const FILE_BYTES = 12582912;   // per file (OLS rolls at ~10MB)
    public const RANGES = [1, 7, 14, 30, 90];

    public function index(): void {
        Auth::requireLogin();
        $u = Auth::user();
        $domains = ($u['role']==='admin') ? DomainModel::all() : DomainModel::forUser((int)$u['id']);
        $names = array_column($domains, 'domain');
        $domain = strtolower(trim($_GET['domain'] ?? ''));
        if (!in_array($domain, array_map('strtolower', $names), true)) $domain = strtolower($names[0] ?? '');
        $days = (int)($_GET['days'] ?? 14);
        if (!in_array($days, self::RANGES, true)) $days = 14;
        $stats = null;
        if ($domain !== '' && Helpers::validDomain($domain)) $stats = $this->parse($domain, $days);
        $owner = null;
        foreach ($domains as $d) if (strtolower((string)$d['domain']) === $domain) $owner = (int)$d['user_id'];
        $usage = $this->accountUsage($u, $owner);
        $isAdmin = $u['role'] === 'admin';
        $this->view('stats', compact('domains','domain','days','stats','usage','isAdmin'));
    }

    // AI crawlers refused on a domain (vhost-aiblock.sh). CSRF + owner-or-admin;
    // the script owns the vhost block and the domains.ai_block flag itself,
    // exactly like DomainController::noexec does for its block.
    public function aiBlock(): void {
        Auth::requireLogin();
        if (!Helpers::checkCsrf()) { Helpers::flash('err','Bad CSRF'); Helpers::redirect('/stats'); }
        $u = Auth::user();
        $id = (int)($_POST['id'] ?? 0);
        $d = DomainModel::find($id);
        if (!$d || ($u['role'] !== 'admin' && (int)$d['user_id'] !== (int)$u['id'])) {
            Helpers::flash('err','Domain not found'); Helpers::redirect('/stats');
        }
        $back = '/stats?domain='.urlencode((string)$d['domain']).'&days='.max(1, (int)($_POST['days'] ?? 14));
        $on = !empty($_POST['ai_block']);
        $r = ServiceManager::run('vhost-aiblock.sh', [$d['domain'], $on ? 'on' : 'off']);
        if (($r['code'] ?? 1) !== 0) Helpers::flash('err','Not changed: '.trim($r['out']));
        else Helpers::flash('ok', $on ? "AI crawlers are refused on {$d['domain']}" : "AI crawlers are allowed again on {$d['domain']}");
        Helpers::redirect($back);
    }

    // Per-account usage graphs (bandwidth + disk history vs quotas, with a
    // burn projection). Admin may pass ?user= to inspect a tenant; everyone
    // else sees their own account. All math in whole units, trends only
    // shown with 3+ points and positive slope (else "—", never a fake date).
    private function accountUsage(array $u, ?int $ownerId): array {
        $view = $u;
        if (($u['role'] ?? '') === 'admin') {
            $want = trim((string)($_GET['user'] ?? ''));
            try {
                $r = $want !== '' ? User::findByName($want)
                    : ($ownerId ? User::find($ownerId) : null);
                if ($r) $view = $r;
            } catch (Throwable $e) {}
        }
        $uid = (int)$view['id'];
        $out = ['user' => $view['username'], 'bw' => [], 'disk' => [],
            'bwQuotaGb' => (int)($view['bandwidth_quota_gb'] ?? 0), 'diskQuotaMb' => (int)($view['disk_quota_mb'] ?? 0),
            'bwMonthGb' => 0.0, 'bwPace' => null, 'diskBurnDays' => null, 'diskNowMb' => 0, 'bwDomains' => []];
        try {
            $rows = StatsModel::bandwidthDays($uid);
            foreach ($rows as $r) $out['bw'][(string)$r['day']] = (int)$r['b'];
            $drows = StatsModel::diskDays($uid);
            foreach ($drows as $r) $out['disk'][(string)$r['day']] = (int)$r['mb'];
            $out['bwMonthGb'] = round(StatsModel::monthBytes($uid) / 1073741824, 2);
            $dr = StatsModel::monthByDomain($uid);
            foreach ($dr as $r) $out['bwDomains'][(string)$r['domain']] = (int)$r['b'];
            $elapsed = max(1, (int)date('j'));
            $dim = (int)date('t');
            if ($out['bwQuotaGb'] > 0) $out['bwPace'] = round($out['bwMonthGb'] / $out['bwQuotaGb'] * 100 * $dim / $elapsed, 1);
            $pts = array_values($out['disk']);
            $n = count($pts);
            if ($n >= 3) {
                $slope = ($pts[$n-1] - $pts[0]) / ($n - 1); // MB/day, endpoints (robust enough for a hint)
                if ($slope > 0 && $out['diskQuotaMb'] > 0) {
                    $left = $out['diskQuotaMb'] - end($pts);
                    if ($left > 0) $out['diskBurnDays'] = (int)floor($left / $slope);
                }
            }
            $out['diskNowMb'] = $n ? end($pts) : (int)($view['disk_used_mb'] ?? 0);
        } catch (Throwable $e) {}
        return $out;
    }

    // The domain's log files: the live one plus every rolled .YYYY_MM_DD that
    // can still hold lines for the window. OLS rolls at rollingSize and keeps
    // the old files, so history lives there — reading only the live file made
    // "last 30/90 days" quietly cover one roll (fixed 2026-11-23).
    /** @return list<string> */
    private function logFiles(string $domain, int $from): array {
        $base = "/var/log/karnakpanel/$domain.access.log";
        $out = [];
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- log path from the domain allowlist (user's own domains only)
        if (is_file($base)) $out[] = $base;
        // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- same allowlisted log path as above
        foreach ((glob("$base.2*") ?: []) as $f) {
            if (!preg_match('/\.(20\d\d)_([01]\d)_([0-3]\d)$/', $f, $m)) continue;
            if ((int)mktime(23, 59, 59, (int)$m[2], (int)$m[3], (int)$m[1]) >= $from - 86400) $out[] = $f;
        }
        // oldest first, so a line from the same second keeps its order
        usort($out, fn($a, $b) => [filemtime($a), $a] <=> [filemtime($b), $b]);
        return $out;
    }

    // Read the files (budgeted) and bucket the lines per day.
    // Returns [dayBuckets, firstAny, linesSeen, truncated, filesRead].
    /**
     * @param list<string> $files
     * @return array{0:array<string,array<string,mixed>>,1:int|null,2:int,3:bool,4:int}
     */
    private function readBuckets(array $files, int $days, int $now, string $domain): array {
        $lines = []; $trunc = false; $used = 0;
        foreach ($files as $f) {
            // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- same allowlisted log path as above
            $size = (int)(filesize($f) ?: 0);
            $off = max(0, $size - self::FILE_BYTES);
            // nosemgrep: php.lang.security.injection.tainted-filename.tainted-filename -- same allowlisted log path as above
            $chunk = (string)file_get_contents($f, false, null, $off, min(self::FILE_BYTES, $size));
            if ($off > 0) {
                $trunc = true;
                $nl = strpos($chunk, "\n"); // first line is cut mid-way
                if ($nl !== false) $chunk = substr($chunk, $nl + 1);
            }
            foreach (explode("\n", $chunk) as $l) if ($l !== '') $lines[] = $l;
            $used++;
        }
        if (count($lines) > self::MAX_LINES) { $lines = array_slice($lines, -self::MAX_LINES); $trunc = true; }
        [$byDay, $firstAny, $n] = AccessStats::buckets($lines, $days, $now, $domain);
        return [$byDay, $firstAny, $n, $trunc, $used];
    }

    // History comes from the stats_daily rollups; the log is re-read only for
    // days that are not cached yet. Today is always live (and so is yesterday,
    // which can still be growing across a timezone boundary), so the page
    // never shows a stale "today".
    private function parse(string $domain, int $days): array {
        $now = time();
        $s = AccessStats::totals($days, $now);
        $yday = date('Y-m-d', strtotime('-1 day', $now));
        $startDay = date('Y-m-d', $s['start']);
        $cache = [];
        try { $cache = StatsModel::rollups($domain, date('Y-m-d', $s['pstart']), $yday); } catch (Throwable $e) {}
        $pastMissing = false;
        for ($t = (int)$s['pstart']; $t < (int)strtotime($yday); $t = (int)strtotime('+1 day', $t))
            if (!isset($cache[date('Y-m-d', $t)])) { $pastMissing = true; break; }
        $files = $this->logFiles($domain, (int)$s['pstart']);
        if (!$pastMissing) {
            // nothing before yesterday is missing: the live file plus whatever
            // OLS rolled today/yesterday holds every line that can still change
            $keep = ['.'.date('Y_m_d'), '.'.date('Y_m_d', strtotime('-1 day', $now))];
            $files = array_values(array_filter($files,
                fn($f) => !preg_match('/\.20\d\d_[01]\d_[0-3]\d$/', $f) || in_array(substr($f, -11), $keep, true)));
        }
        [$byDay, $firstAny, $n, $trunc, $used] = $this->readBuckets($files, $days, $now, $domain);
        foreach ($byDay as $day => $b) {
            if ($day >= $yday || isset($cache[$day])) continue; // today/yesterday can still grow
            try { StatsModel::rollupSave($domain, $day, $b); } catch (Throwable $e) {}
            $cache[$day] = $b;
        }
        $earliest = null;
        for ($t = (int)$s['pstart']; $t <= $now; $t = (int)strtotime('+1 day', $t)) {
            $day = date('Y-m-d', $t);
            // the two live days prefer the log (a cached copy may be short);
            // older days prefer the cache (the live read may only hold a tail)
            $b = $day >= $yday ? ($byDay[$day] ?? $cache[$day] ?? null) : ($cache[$day] ?? $byDay[$day] ?? null);
            if (!$b) continue;
            if ($earliest === null || $day < $earliest) $earliest = $day;
            if ($day >= $startDay) AccessStats::mergeDay($s, $b, $day);
            else AccessStats::mergePrev($s, $b);
        }
        $s['firstAny'] = $firstAny;
        if ($earliest !== null) {
            $e = (int)strtotime($earliest.' 00:00:00');
            if ($s['firstAny'] === null || $e < $s['firstAny']) $s['firstAny'] = $e;
        }
        $s['lines'] = $n;
        $s['files'] = $used;
        $s['truncated'] = $trunc;
        $s['prevOk'] = $s['firstAny'] !== null && $s['firstAny'] < $s['pstart'] + 3600;
        AccessStats::finish($s);
        $s['empty'] = $s['hits'] === 0;
        try { StatsModel::rollupPrune(date('Y-m-d', strtotime('-400 days'))); } catch (Throwable $e) {}
        return $s;
    }
}
