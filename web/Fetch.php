<?php
/**
 * fetch(グローバル)。Node.js と同じ使い方で、中身は PHP の curl_multi。
 *
 * - イベントループ(Rt::runLoop)に IoSource としてつながる。await Promise.all([fetch(a), fetch(b)]) は本当に並列に通信する。
 * - 呼べる相手は登録制。Engine::allowFetch() で許可した origin だけ(既定は何も呼べない)。
 *   '*' を許可したときは、どのホストでも呼べるが、名前を引いた結果が内部のアドレス(127.0.0.1・10.x・192.168.x など)なら拒む。
 * - リダイレクトはこちらで 1 回ずつたどり、行き先も毎回許可を確かめる。
 * - 上限: 時間・応答の大きさ・同時に走らせる数・1 回の実行で呼べる回数。
 *
 * Node.js と違う点: Request・Response・Headers のコンストラクタは無い(fetch が返すものだけ)。
 * 応答の本文は text() と json() だけ(arrayBuffer・blob・body のストリームは無い)。AbortSignal には対応しない。
 */
declare(strict_types=1);

namespace NodePHP\Web;

use LogicPHP\LogicChain\Async;
use LogicPHP\LogicChain\Json;
use LogicPHP\LogicChain\IoSource;
use LogicPHP\LogicChain\JsArray;
use LogicPHP\LogicChain\JsObject;
use LogicPHP\LogicChain\JsThrow;
use LogicPHP\LogicChain\NativeFunction;
use LogicPHP\LogicChain\Rt;
use LogicPHP\LogicChain\Undef;

final class Fetch implements IoSource
{
    /** @var list<string> 許可した origin('https://api.example.com')。'*' はどこでも(内部のアドレスを除く) */
    private array $allow = [];
    private int $timeoutMs = 10000;
    private int $maxBytes = 10485760;
    private int $maxConcurrent = 16;
    private int $maxRequests = 100;
    private int $maxRedirects = 5;

    private ?\CurlMultiHandle $mh = null;
    /** @var array<int,array{0:\CurlHandle,1:array}> 走っている通信(curl のハンドルの id => [ハンドル, 仕事]) */
    private array $active = [];
    /** @var list<array> 順番待ちの仕事 */
    private array $queue = [];
    private int $count = 0;

    /**
     * @param list<string> $origins 許可する origin の並び。'*' はどこでも(内部のアドレスを除く)。
     * @param array{timeout?:int,maxBytes?:int,maxConcurrent?:int,maxRequests?:int} $opt 時間はミリ秒
     */
    public function configure(array $origins, array $opt = []): void
    {
        $this->allow = [];
        foreach ($origins as $o) {
            if ($o === '*') {
                $this->allow[] = '*';
                continue;
            }
            $n = self::origin($o);
            if ($n === null) {
                throw new \InvalidArgumentException("allowFetch: not an http(s) origin: {$o}");
            }
            $this->allow[] = $n;
        }
        $this->timeoutMs = max(1, (int)($opt['timeout'] ?? $this->timeoutMs));
        $this->maxBytes = max(1, (int)($opt['maxBytes'] ?? $this->maxBytes));
        $this->maxConcurrent = max(1, (int)($opt['maxConcurrent'] ?? $this->maxConcurrent));
        $this->maxRequests = max(1, (int)($opt['maxRequests'] ?? $this->maxRequests));
    }

    /** 'https://Example.com:443/x' → 'https://example.com'。http(s) でなければ null。 */
    private static function origin(string $url): ?string
    {
        $u = parse_url($url);
        if (!is_array($u) || !isset($u['scheme'], $u['host'])) {
            return null;
        }
        $scheme = strtolower($u['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $host = strtolower($u['host']);
        $port = $u['port'] ?? null;
        if ($port === ($scheme === 'https' ? 443 : 80)) {
            $port = null;
        }
        return $scheme . '://' . $host . ($port !== null ? ':' . $port : '');
    }

    /** グローバルの fetch。 */
    public function global(): NativeFunction
    {
        return new NativeFunction('fetch', function (array $a): JsObject {
            $p = Async::newPromise();
            try {
                $job = $this->job(Rt::arg($a, 0), Rt::arg($a, 1));
                $job['promise'] = $p;
                $this->enqueue($job);
            } catch (JsThrow $t) {
                Async::settle($p, 2, $t->value);
            }
            return $p;
        });
    }

    // ------------------------------------------------------------ 要求の組み立て

    private function job(mixed $input, mixed $init): array
    {
        $url = Rt::toStr($input);
        $init = $init instanceof JsObject ? $init : new JsObject();
        $get = static fn(string $k) => $init->p[$k] ?? Undef::U;

        $method = $get('method');
        $method = $method === Undef::U ? 'GET' : strtoupper(Rt::toStr($method));
        if (!preg_match('/^[A-Z]{1,16}$/', $method) || in_array($method, ['CONNECT', 'TRACE', 'TRACK'], true)) {
            throw Rt::err('TypeError', "'{$method}' HTTP method is unsupported.");
        }

        $headers = [];
        $h = $get('headers');
        if ($h instanceof JsObject && is_array($h->in) && isset($h->in['np-headers'])) {
            $headers = $h->in['np-headers'];
        } elseif ($h instanceof JsArray) {
            foreach ($h->a as $pair) {
                if (!$pair instanceof JsArray || count($pair->a) !== 2) {
                    throw Rt::err('TypeError', 'Headers constructor: expected name/value pair to be length 2');
                }
                $headers[] = [Rt::toStr($pair->a[0]), Rt::toStr($pair->a[1])];
            }
        } elseif ($h instanceof JsObject) {
            foreach ($h->p as $k => $v) {
                $headers[] = [(string)$k, Rt::toStr($v)];
            }
        }
        foreach ($headers as $i => [$k, $v]) {
            // 改行の混入(ヘッダーの偽造)を拒む
            if (!preg_match('/^[!#$%&\'*+.^_`|~0-9A-Za-z-]{1,256}$/', $k) || preg_match('/[\r\n\0]/', $v)) {
                throw Rt::err('TypeError', "Headers: invalid header '{$k}'");
            }
            $headers[$i] = [strtolower($k), $v];
        }

        $body = $get('body');
        $hasType = (bool)array_filter($headers, static fn($x) => $x[0] === 'content-type');
        if ($body === Undef::U || $body === null) {
            $body = null;
        } else {
            if ($method === 'GET' || $method === 'HEAD') {
                throw Rt::err('TypeError', 'Request with GET/HEAD method cannot have body.');
            }
            $isParams = $body instanceof JsObject && $body->c !== null && $body->c === (Rt::$classes['URLSearchParams'] ?? null);
            $body = Rt::toStr($body);
            if (!$hasType) {
                $headers[] = ['content-type', $isParams ? 'application/x-www-form-urlencoded;charset=UTF-8' : 'text/plain;charset=UTF-8'];
            }
        }
        $redirect = $get('redirect');
        $redirect = $redirect === Undef::U ? 'follow' : Rt::toStr($redirect);
        if (!in_array($redirect, ['follow', 'manual', 'error'], true)) {
            throw Rt::err('TypeError', "fetch: redirect must be 'follow', 'manual' or 'error'");
        }
        return ['url' => $url, 'method' => $method, 'headers' => $headers, 'body' => $body, 'redirect' => $redirect, 'hops' => 0, 'redirected' => false];
    }

    /** 呼んでよい相手か確かめ、接続先の IP を固定するための CURLOPT_RESOLVE の値を返す。 */
    private function check(string $url): array
    {
        $o = self::origin($url);
        $u = parse_url($url);
        if ($o === null || !is_array($u) || isset($u['user']) || isset($u['pass'])) {
            throw Rt::err('TypeError', "fetch: invalid URL: {$url}");
        }
        if (in_array($o, $this->allow, true)) {
            return [];
        }
        if (!in_array('*', $this->allow, true)) {
            throw Rt::err('TypeError', "fetch: {$o} is not allowed (allow it with Engine::allowFetch())");
        }
        // どこでも許可: 名前を引き、内部のアドレスなら拒む。引いた IP に固定して、引き直しによるすり替えを防ぐ
        $host = trim(strtolower($u['host']), '[]');
        $port = $u['port'] ?? (strtolower($u['scheme']) === 'https' ? 443 : 80);
        $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
        if (!$ips) {
            throw Rt::err('TypeError', "fetch: cannot resolve {$host}");
        }
        foreach ($ips as $ip) {
            if (self::internal($ip)) {
                throw Rt::err('TypeError', "fetch: {$host} resolves to an internal address (allow the origin explicitly to call it)");
            }
        }
        return filter_var($host, FILTER_VALIDATE_IP) ? [] : ["{$host}:{$port}:{$ips[0]}"];
    }

    /**
     * 内部のアドレス(外から呼ばせてはいけない相手)か。PHP の検査(私用・予約の範囲)に加えて、
     * IPv4 を IPv6 の形で書いたもの(::ffff:a.b.c.d・::a.b.c.d・64:ff9b::/96・6to4・Teredo など)は中の IPv4 を取り出して同じ検査にかけ、
     * 100.64.0.0/10(CGNAT)・192.0.0.0/24・198.18.0.0/15・マルチキャストも内部として断る。
     */
    public static function internal(string $ip): bool
    {
        $b = @inet_pton($ip);
        if ($b === false) {
            return true;
        }
        if (strlen($b) === 16) {
            $v4 = null;
            $z10 = str_repeat("\0", 10);
            if (str_starts_with($b, $z10 . "\xff\xff") || str_starts_with($b, str_repeat("\0", 12))) {
                $v4 = substr($b, 12);                       // ::ffff:a.b.c.d(対応付け)・::a.b.c.d(互換)
            } elseif (str_starts_with($b, "\0\0\0\0\0\0\0\0\xff\xff\0\0")) {
                $v4 = substr($b, 12);                       // ::ffff:0:a.b.c.d(SIIT)
            } elseif (str_starts_with($b, "\x00\x64\xff\x9b")) {
                return true;                                // 64:ff9b::/96・64:ff9b:1::/48(NAT64。中身によらず断る)
            } elseif (str_starts_with($b, "\x20\x02")) {
                $v4 = substr($b, 2, 4);                     // 2002::/16(6to4)
            } elseif (str_starts_with($b, "\x20\x01\x00\x00")) {
                return true;                                // 2001::/32(Teredo。廃れた仕組みなので断る)
            } elseif (ord($b[0]) === 0xff) {
                return true;                                // マルチキャスト
            }
            if ($v4 !== null) {
                return self::internal((string)inet_ntop($v4));
            }
        } else {
            $n = unpack('N', $b)[1];
            if (($n & 0xFFC00000) === 0x64400000           // 100.64.0.0/10
                || ($n & 0xFFFFFF00) === 0xC0000000         // 192.0.0.0/24
                || ($n & 0xFFFE0000) === 0xC6120000         // 198.18.0.0/15
                || ($n & 0xF0000000) === 0xE0000000) {      // 224.0.0.0/4
                return true;
            }
        }
        return !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
    }

    // ------------------------------------------------------------ 実行

    private function enqueue(array $job): void
    {
        if (!function_exists('curl_multi_init')) {
            throw Rt::err('TypeError', 'fetch: the PHP curl extension is not installed');
        }
        if (++$this->count > $this->maxRequests) {
            throw Rt::err('RangeError', "fetch: too many requests in one run (max {$this->maxRequests})");
        }
        $job['resolve'] = $this->check($job['url']);
        $this->queue[] = $job;
        $this->startQueued();
    }

    private function startQueued(): void
    {
        while ($this->queue && count($this->active) < $this->maxConcurrent) {
            $job = array_shift($this->queue);
            $this->mh ??= curl_multi_init();
            $ch = curl_init();
            $job['status'] = 0;
            $job['reason'] = '';
            $job['rh'] = [];
            $job['buf'] = '';
            $job['big'] = false;
            $id = spl_object_id($ch);
            $opts = [
                CURLOPT_URL => $job['url'],
                CURLOPT_CUSTOMREQUEST => $job['method'],
                CURLOPT_NOBODY => $job['method'] === 'HEAD',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_TIMEOUT_MS => $this->timeoutMs,
                CURLOPT_CONNECTTIMEOUT_MS => min($this->timeoutMs, 5000),
                CURLOPT_ENCODING => '',
                CURLOPT_USERAGENT => 'nodephp-fetch',
                CURLOPT_HTTPHEADER => array_map(static fn($x) => $x[0] . ': ' . $x[1], $job['headers']),
                CURLOPT_HEADERFUNCTION => function ($ch, string $line) use ($id): int {
                    $t = rtrim($line, "\r\n");
                    if (preg_match('#^HTTP/\S+\s+(\d{3})\s*(.*)$#', $t, $m)) {
                        $this->active[$id][1]['status'] = (int)$m[1];
                        $this->active[$id][1]['reason'] = $m[2];
                        $this->active[$id][1]['rh'] = [];
                    } elseif (($c = strpos($t, ':')) !== false) {
                        $this->active[$id][1]['rh'][] = [strtolower(trim(substr($t, 0, $c))), trim(substr($t, $c + 1))];
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => function ($ch, string $data) use ($id): int {
                    if (strlen($this->active[$id][1]['buf']) + strlen($data) > $this->maxBytes) {
                        $this->active[$id][1]['big'] = true;
                        return 0; // 中断
                    }
                    $this->active[$id][1]['buf'] .= $data;
                    return strlen($data);
                },
            ];
            if ($job['body'] !== null) {
                $opts[CURLOPT_POSTFIELDS] = $job['body'];
            }
            if ($job['resolve']) {
                $opts[CURLOPT_RESOLVE] = $job['resolve'];
            }
            curl_setopt_array($ch, $opts);
            $this->active[$id] = [$ch, $job];
            curl_multi_add_handle($this->mh, $ch);
        }
    }

    public function busy(): bool
    {
        return $this->active !== [] || $this->queue !== [];
    }

    public function wait(bool $block): bool
    {
        if ($this->mh === null) {
            return false;
        }
        $this->startQueued();
        do {
            $st = curl_multi_exec($this->mh, $running);
        } while ($st === CURLM_CALL_MULTI_PERFORM);
        $done = $this->collect();
        if (!$done && $block && $this->active) {
            if (curl_multi_select($this->mh, 0.2) === -1) {
                usleep(1000);
            }
            do {
                $st = curl_multi_exec($this->mh, $running);
            } while ($st === CURLM_CALL_MULTI_PERFORM);
            $done = $this->collect();
        }
        $this->startQueued();
        return $done;
    }

    private function collect(): bool
    {
        $done = false;
        while ($info = curl_multi_info_read($this->mh)) {
            $ch = $info['handle'];
            $id = spl_object_id($ch);
            if (!isset($this->active[$id])) {
                continue;
            }
            $job = $this->active[$id][1];
            $url = (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
            $err = $info['result'] !== CURLE_OK ? curl_error($ch) : '';
            curl_multi_remove_handle($this->mh, $ch);
            unset($this->active[$id]);
            $done = true;
            $this->finish($job, $url !== '' ? $url : $job['url'], $info['result'], $err);
        }
        return $done;
    }

    private function finish(array $job, string $url, int $code, string $err): void
    {
        $p = $job['promise'];
        if ($job['big']) {
            Async::settle($p, 2, self::failed('response body is larger than ' . $this->maxBytes . ' bytes'));
            return;
        }
        if ($code !== CURLE_OK) {
            Async::settle($p, 2, self::failed($err !== '' ? $err : 'curl error ' . $code));
            return;
        }
        $status = $job['status'];
        $location = null;
        foreach ($job['rh'] as [$k, $v]) {
            if ($k === 'location') {
                $location = $v;
            }
        }
        if (in_array($status, [301, 302, 303, 307, 308], true) && $location !== null && $job['redirect'] !== 'manual') {
            if ($job['redirect'] === 'error') {
                Async::settle($p, 2, self::failed('unexpected redirect'));
                return;
            }
            if ($job['hops'] >= $this->maxRedirects) {
                Async::settle($p, 2, self::failed('redirect count exceeded'));
                return;
            }
            $next = $job;
            $next['url'] = self::resolveUrl($url, $location);
            $next['hops']++;
            $next['redirected'] = true;
            if ($status === 303 || (($status === 301 || $status === 302) && $job['method'] === 'POST')) {
                $next['method'] = $job['method'] === 'HEAD' ? 'HEAD' : 'GET';
                $next['body'] = null;
                $next['headers'] = array_values(array_filter($job['headers'], static fn($x) => $x[0] !== 'content-type' && $x[0] !== 'content-length'));
            }
            if (self::origin($next['url']) !== self::origin($url)) {
                // 別の相手へ移るときは、認証の情報を渡さない
                $next['headers'] = array_values(array_filter($next['headers'], static fn($x) => !in_array($x[0], ['authorization', 'cookie', 'proxy-authorization'], true)));
            }
            try {
                $next['resolve'] = $this->check($next['url']);
            } catch (JsThrow $t) {
                Async::settle($p, 2, $t->value);
                return;
            }
            $this->queue[] = $next;
            return;
        }
        Async::resolve($p, self::response($job, $url));
    }

    private static function resolveUrl(string $base, string $ref): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $ref)) {
            return $ref;
        }
        $b = parse_url($base);
        $origin = $b['scheme'] . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($ref, '//')) {
            return $b['scheme'] . ':' . $ref;
        }
        if (str_starts_with($ref, '/')) {
            return $origin . $ref;
        }
        $dir = preg_replace('#/[^/]*$#', '/', $b['path'] ?? '/');
        return $origin . $dir . $ref;
    }

    /** Node.js と同じ「TypeError: fetch failed」。理由は cause に入れる。 */
    private static function failed(string $why): JsObject
    {
        $e = Rt::err('TypeError', 'fetch failed')->value;
        $e->p['cause'] = Rt::err('Error', $why)->value;
        return $e;
    }

    // ------------------------------------------------------------ 応答

    private static function method(JsObject $o, string $name, \Closure $f): void
    {
        $o->p[$name] = new NativeFunction($name, $f);
        $o->hid[$name] = true;
    }

    /** @param list<array{0:string,1:string}> $list */
    public static function headers(array $list): JsObject
    {
        $h = new JsObject();
        $h->in = ['np-headers' => $list];
        $values = static function (string $name) use ($list): array {
            $name = strtolower($name);
            return array_values(array_map(static fn($x) => $x[1], array_filter($list, static fn($x) => $x[0] === $name)));
        };
        $pairs = static function () use ($list): array {
            // 名前の順に並べ、同じ名前は ', ' でつなぐ(set-cookie は別々)
            $m = [];
            $out = [];
            foreach ($list as [$k, $v]) {
                if ($k === 'set-cookie') {
                    $out[] = [$k, $v];
                    continue;
                }
                $m[$k] = isset($m[$k]) ? $m[$k] . ', ' . $v : $v;
            }
            foreach ($m as $k => $v) {
                $out[] = [(string)$k, $v];
            }
            usort($out, static fn($a, $b) => strcmp($a[0], $b[0]));
            return $out;
        };
        self::method($h, 'get', static function (array $a) use ($values) {
            $v = $values(Rt::toStr(Rt::arg($a, 0)));
            return $v ? implode(', ', $v) : null;
        });
        self::method($h, 'has', static fn(array $a) => $values(Rt::toStr(Rt::arg($a, 0))) !== []);
        self::method($h, 'getSetCookie', static fn() => new JsArray($values('set-cookie')));
        self::method($h, 'forEach', static function (array $a, mixed $self) use ($pairs) {
            $f = Rt::arg($a, 0);
            foreach ($pairs() as [$k, $v]) {
                Rt::call($f, Undef::U, [$v, $k, $self]);
            }
            return Undef::U;
        });
        $entries = static fn() => Async::listIterator(array_map(static fn($x) => new JsArray($x), $pairs()));
        self::method($h, 'entries', $entries);
        self::method($h, 'keys', static fn() => Async::listIterator(array_map(static fn($x) => $x[0], $pairs())));
        self::method($h, 'values', static fn() => Async::listIterator(array_map(static fn($x) => $x[1], $pairs())));
        $h->p[Async::ITERATOR] = new NativeFunction('entries', $entries);
        $h->hid[Async::ITERATOR] = true;
        $h->frozen = true;
        return $h;
    }

    private static function response(array $job, string $url): JsObject
    {
        $r = new JsObject();
        $status = $job['status'];
        $body = $job['buf'];
        if (!mb_check_encoding($body, 'UTF-8')) {
            $prev = mb_substitute_character();
            mb_substitute_character(0xFFFD);
            $body = mb_scrub($body, 'UTF-8');
            mb_substitute_character($prev);
        }
        $r->p = [
            'ok' => $status >= 200 && $status <= 299,
            'status' => $status,
            'statusText' => $job['reason'],
            'url' => $url,
            'redirected' => $job['redirected'],
            'type' => 'basic',
            'headers' => self::headers($job['rh']),
            'bodyUsed' => false,
        ];
        $take = static function () use ($r, $body): string {
            if ($r->p['bodyUsed'] === true) {
                throw Rt::err('TypeError', 'Body is unusable: Body has already been read');
            }
            $r->p['bodyUsed'] = true;
            return $body;
        };
        $promised = static function (\Closure $f): JsObject {
            $p = Async::newPromise();
            try {
                Async::resolve($p, $f());
            } catch (JsThrow $t) {
                Async::settle($p, 2, $t->value);
            }
            return $p;
        };
        self::method($r, 'text', static fn() => $promised($take));
        self::method($r, 'json', static fn() => $promised(static fn() => Json::parse($take())));
        return $r;
    }

    public function reset(): void
    {
        if ($this->mh !== null) {
            foreach ($this->active as [$ch]) {
                curl_multi_remove_handle($this->mh, $ch);
            }
            curl_multi_close($this->mh);
        }
        $this->mh = null;
        $this->active = [];
        $this->queue = [];
        $this->count = 0;
    }
}
