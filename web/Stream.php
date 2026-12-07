<?php
/**
 * ページ(html`...` の値)を出力する。defer() があれば流して出力し、部分の要求には region の中身だけを返す。
 *
 * 流して出力する(defer がある)とき:
 *   1. 骨組みを先に送る。defer の位置には <np-slot id="np-dN">仮の表示</np-slot> を置き、flush する。
 *   2. defer の関数を全部走らせ、終わった順に <template id="np-t-dN">中身</template><script>(直前の template を差し込む固定の 1 文)</script> を追記する。
 *      中身にさらに defer があれば、それも同じように続ける。
 *   3. 全部終わったら終わり。失敗した部分はエラーの表示に差し替え、理由はログに書く(画面には出さない)。
 *
 * 部分の要求(要求ヘッダー X-NodePHP-Region: 名前)のとき:
 *   その region の中身だけを返す。応答ヘッダー X-NodePHP-Region に名前、X-NodePHP-Boundary に区切りの印を付け、
 *   defer の中身は「<!--np:印:dN-->中身」の形で後ろに追記する。ブラウザ側は、最初の region と一緒に流した差し替えの処理(client())が読む。
 *   その region がページに無ければ、ページ全体を返す(ブラウザ側は普通の画面遷移に切り替える)。
 *
 * CSP: 差し込む script は 3 種類で、どれも中身が固定(defer の番号は script に書かず、直前の template の id から読む)。
 *   cspHashes() が返すハッシュを script-src に並べれば、nonce も 'unsafe-inline' も要らない。
 *   ヘッダーが応答ごとに変わらないので、ページを丸ごとキャッシュしても CSP は弱くならない。
 */
declare(strict_types=1);

namespace NodePHP\Web;

use LogicPHP\LogicChain\Async;
use LogicPHP\LogicChain\JsObject;
use LogicPHP\LogicChain\JsThrow;
use LogicPHP\LogicChain\Rt;
use LogicPHP\LogicChain\Undef;

final class Stream
{
    public const REGION_HEADER = 'X-NodePHP-Region';
    public const PREFETCH_HEADER = 'X-NodePHP-Prefetch';

    /** defer の中身を差し込む関数(流して出力するときに 1 回だけ出す)。変えると cspHashes() の値も変わる。 */
    private const BOOT = 'window.__np=function(i){var t=document.getElementById("np-t-"+i),s=document.getElementById("np-"+i);if(t&&s)s.replaceWith(t.content);if(t)t.remove();document.dispatchEvent(new CustomEvent("np:fill",{detail:i}))}';
    /** 直前の <template id="np-t-dN"> を差し込む。番号を書かないので、どの defer でも同じ文字列になる。 */
    private const FILL = '(function(){var t=document.currentScript.previousElementSibling;if(t&&t.id.indexOf("np-t-")===0)__np(t.id.slice(5))})()';

    private \Closure $write;
    private \Closure $onError;
    private int $seq = 0;
    private int $open = 0;
    /** @var list<array{0:string,1:int,2:mixed}> 終わった defer [id, 1 成功 / 2 失敗, 値] */
    private array $done = [];
    private ?JsObject $tick = null;
    /** @var array<string,true> まだ終わっていない defer の id */
    private array $waiting = [];
    /** @var list<array{0:string,1:Deferred}> 出力した後で走らせる defer(骨組みを先に送るため、走らせるのは書き出した後) */
    private array $toStart = [];
    /** 部分差し替えの処理を出したか(最初の region の直後に 1 回だけ出す) */
    private bool $clientSent = false;
    /** 部分の応答では出さない(ページに既にある) */
    private bool $partial = false;

    /**
     * @param ?\Closure $write   出力先 function(string): void(既定は echo して flush)
     * @param ?string   $nonce   CSP の nonce(差し替えの script に付ける)。cspHashes() を使うなら要らない
     * @param ?\Closure $onError 失敗した defer の理由を受け取る function(string): void(既定は error_log)
     * @param string    $errorHtml 失敗した defer の代わりに出す HTML
     */
    public function __construct(
        ?\Closure $write = null,
        private ?string $nonce = null,
        ?\Closure $onError = null,
        private string $errorHtml = '<span class="np-error" role="alert">Failed to load this part.</span>',
    ) {
        $this->write = $write ?? static function (string $s): void {
            echo $s;
            if (ob_get_level() > 0) {
                @ob_flush();
            }
            flush();
        };
        $this->onError = $onError ?? static fn(string $m) => error_log('nodephp: defer failed: ' . $m);
        if ($nonce !== null && !preg_match('/^[A-Za-z0-9+\/=_-]{8,128}$/', $nonce)) {
            throw new \InvalidArgumentException('invalid nonce');
        }
    }

    /**
     * マウスが乗った時点の先読みの要求か(まだクリックされていない)。
     * 先読みで状態を変えてはいけない処理(セッションの書き込みなど)は、これを見て拒む。
     * 先読みが失敗しても、クリックのときに普通の要求で取り直す。
     */
    public static function isPrefetch(): bool
    {
        return ($_SERVER['HTTP_X_NODEPHP_PREFETCH'] ?? null) === '1';
    }

    /**
     * CSP の script-src に並べる値('sha256-…' の形、引用符つき)。Stream が差し込む script はこの 3 つだけ。
     * 値は script の文字列から計算する(手で書かない)。
     * @return list<string>
     */
    public static function cspHashes(): array
    {
        static $h = null;
        return $h ??= array_map(
            static fn(string $js) => "'sha256-" . base64_encode(hash('sha256', $js, true)) . "'",
            [self::BOOT, self::FILL, self::client()],
        );
    }

    /** ブラウザが求めている region の名前(部分の要求でなければ null)。 */
    public static function requestedRegion(): ?string
    {
        $r = $_SERVER['HTTP_X_NODEPHP_REGION'] ?? null;
        return is_string($r) && preg_match(Html::NAME, $r) ? $r : null;
    }

    /**
     * ページを出力する。$headers が true なら Content-Type などのヘッダーも送る。
     * @param mixed $page html`...` の値(SafeHtml の JsObject)
     */
    public function send(mixed $page, ?string $region = null, bool $headers = true): void
    {
        if (!Html::isSafe($page)) {
            throw new \InvalidArgumentException('Stream::send expects an html`...` value');
        }
        /** @var SafeHtml $safe */
        $safe = $page->in;
        $target = $region !== null ? self::find($safe->parts, $region) : null;
        if ($headers && !headers_sent()) {
            header('Content-Type: text/html; charset=UTF-8');
            header('Vary: ' . self::REGION_HEADER . ', ' . self::PREFETCH_HEADER, false);
        }
        if ($target !== null) {
            $this->sendRegion($target, $headers);
            return;
        }
        $shell = $this->walk($safe->parts);
        $n = $this->nonceAttr();
        if ($this->open === 0) {
            ($this->write)($shell);
            return;
        }
        if ($headers) {
            self::prepareStreaming();
        }
        ($this->write)($shell . '<script' . $n . '>' . self::BOOT . '</script>');
        $this->startAll();
        $this->drain(function (string $id, string $html) use ($n): void {
            ($this->write)('<template id="np-t-' . $id . '">' . $html . '</template><script' . $n . '>' . self::FILL . '</script>');
        });
    }

    private function sendRegion(Region $r, bool $headers): void
    {
        $boundary = bin2hex(random_bytes(12));
        if ($headers && !headers_sent()) {
            header(self::REGION_HEADER . ': ' . $r->name);
            header('X-NodePHP-Boundary: ' . $boundary);
            header('Cache-Control: no-store');
        }
        $this->partial = true;
        $body = $this->walk($r->parts);
        if ($this->open > 0 && $headers) {
            self::prepareStreaming();
        }
        ($this->write)($body);
        $this->startAll();
        $this->drain(function (string $id, string $html) use ($boundary): void {
            ($this->write)('<!--np:' . $boundary . ':' . $id . '-->' . $html);
        });
    }

    /** 出力が途中で溜められないようにする(PHP の圧縮・nginx・Apache の mod_deflate)。 */
    private static function prepareStreaming(): void
    {
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        if (function_exists('apache_setenv')) {
            @apache_setenv('no-gzip', '1');
        }
        if (!headers_sent()) {
            header('X-Accel-Buffering: no');
        }
    }

    private function nonceAttr(): string
    {
        return $this->nonce !== null ? ' nonce="' . $this->nonce . '"' : '';
    }

    /** @param list<string|Deferred|Region> $parts */
    private static function find(array $parts, string $name): ?Region
    {
        foreach ($parts as $p) {
            if ($p instanceof Region) {
                if ($p->name === $name) {
                    return $p;
                }
                $r = self::find($p->parts, $name);
                if ($r !== null) {
                    return $r;
                }
            }
        }
        return null;
    }

    /**
     * 部分の並びを HTML にする。defer はここで走らせ、仮の表示を置く。
     * @param list<string|Deferred|Region> $parts
     */
    private function walk(array $parts): string
    {
        $s = '';
        foreach ($parts as $p) {
            if (is_string($p)) {
                $s .= $p;
            } elseif ($p instanceof Region) {
                $s .= '<np-region name="' . $p->name . '" style="display:contents">' . $this->walk($p->parts) . '</np-region>';
                if (!$this->clientSent && !$this->partial) {
                    $this->clientSent = true;
                    $s .= '<script' . $this->nonceAttr() . '>' . self::client() . '</script>';
                }
            } else {
                $id = 'd' . (++$this->seq);
                $this->open++;
                $this->waiting[$id] = true;
                $this->toStart[] = [$id, $p];
                $s .= '<np-slot id="np-' . $id . '" style="display:contents">' . implode('', $p->fallback) . '</np-slot>';
            }
        }
        return $s;
    }

    /** 書き出した後で、溜めておいた defer を走らせる。 */
    private function startAll(): void
    {
        while ($this->toStart) {
            [$id, $d] = array_shift($this->toStart);
            $this->start($id, $d);
        }
    }

    private function start(string $id, Deferred $d): void
    {
        try {
            $v = Async::callable($d->fn) ? Rt::call($d->fn, Undef::U, []) : $d->fn;
        } catch (JsThrow $t) {
            $this->done[] = [$id, 2, $t->value];
            return;
        } catch (\Throwable $e) {
            // 呼び出し側(PHP)の例外も、ページ全体を壊さずにこの defer だけの失敗にする
            $this->done[] = [$id, 2, get_class($e) . ': ' . $e->getMessage()];
            return;
        }
        $p = Async::resolved($v);
        Async::subscribe(
            $p,
            function (mixed $v) use ($id): void {
                $this->done[] = [$id, 1, $v];
                $this->wake();
            },
            function (mixed $e) use ($id): void {
                $this->done[] = [$id, 2, $e];
                $this->wake();
            },
        );
    }

    private function wake(): void
    {
        if ($this->tick !== null) {
            Async::settle($this->tick, 1, true);
        }
    }

    /** defer が終わった順に $emit(id, html) を呼ぶ。中身の中の defer も続けて処理する。 */
    private function drain(\Closure $emit): void
    {
        while ($this->open > 0) {
            if (!$this->done) {
                $this->tick = Async::newPromise();
                try {
                    Rt::runLoop($this->tick);
                } catch (\Throwable $e) {
                    ($this->onError)(get_class($e) . ': ' . $e->getMessage());
                } finally {
                    $this->tick = null;
                }
                if (!$this->done) {
                    // もう何も決着しない(待っている Promise が永遠に終わらない・上限で止まった)
                    foreach (array_keys($this->waiting) as $id) {
                        ($this->onError)("defer {$id} never settled");
                        $emit($id, $this->errorHtml);
                    }
                    $this->waiting = [];
                    $this->open = 0;
                    return;
                }
            }
            $batch = $this->done;
            $this->done = [];
            foreach ($batch as [$id, $state, $v]) {
                $this->open--;
                unset($this->waiting[$id]);
                $html = $this->errorHtml;
                if ($state === 1) {
                    try {
                        $parts = [];
                        Html::append($parts, $v);
                        $html = $this->walk($parts);
                    } catch (JsThrow $t) {
                        ($this->onError)(Rt::describeThrow($t));
                    }
                } else {
                    ($this->onError)(Rt::describeThrow(new JsThrow($v)));
                }
                $emit($id, $html);
                $this->startAll();
            }
        }
    }

    /**
     * 部分差し替えの処理(ブラウザで動く部分)。.js のファイルや URL は作らず、region を出すときに出力の流れの中で生成する。
     *   <a href="/news?page=2" data-np-nav="list">  クリックで region('list') の中身だけを取り替える
     *   <form method="get" data-np-nav="list">      送信でも同じ
     * - 同じ URL を要求ヘッダー X-NodePHP-Region を付けて取りに行く。応答の X-NodePHP-Region が一致しなければ普通の画面遷移にする。
     * - 後から届く defer の中身(<!--np:印:dN-->中身)は、届いた順に <np-slot id="np-dN"> を差し替える。
     * - URL は history.pushState で変える。戻る・進むでも region だけを取り替える。
     * - リンクにマウスが乗ったら先読みし、少しの間覚えておく。View Transitions API があれば切り替えをなめらかにする。
     * - JS が動かなければ、普通のリンク・フォームとして動く。
     * - イベント: np:navigate・np:load(detail: { url, region })、np:fill(defer の id)
     */
    public static function client(): string
    {
        static $js = null;
        if ($js === null) {
            // コメントと字下げを落とす(処理の中の文字列に '/*'・' // ' は無い)
            $lines = [];
            foreach (explode("\n", (string)preg_replace('#/\*.*?\*/#s', '', self::CLIENT)) as $line) {
                $t = trim((string)preg_replace('#\s//\s.*$#', '', $line));
                if ($t !== '' && !str_starts_with($t, '//')) {
                    $lines[] = $t;
                }
            }
            $js = str_replace('</', '<\\/', implode("\n", $lines));
        }
        return $js;
    }

    private const CLIENT = <<<'JS'
(function () {
  'use strict'
  if (window.__npClient) return
  window.__npClient = true

  var HEADER = 'X-NodePHP-Region'
  var TTL = 60000
  var MAX_CACHE = 30
  var cache = new Map() // key → { at, promise: Promise<{ url, region, text, boundary }> }
  var current = null // 進行中の画面切り替え(新しいものが来たら古いものは捨てる)

  function key(url, region) { return region + ' ' + url }

  function sameOrigin(url) {
    try { return new URL(url, location.href).origin === location.origin } catch (e) { return false }
  }

  function regionEl(name) {
    return document.querySelector('np-region[name="' + (window.CSS && CSS.escape ? CSS.escape(name) : name) + '"]')
  }

  function fragment(html) {
    var t = document.createElement('template')
    t.innerHTML = html
    return t.content
  }

  function fill(id, html) {
    var s = document.getElementById('np-' + id)
    if (s) s.replaceWith(fragment(html))
    document.dispatchEvent(new CustomEvent('np:fill', { detail: id }))
  }

  function fire(name, url, region) {
    document.dispatchEvent(new CustomEvent(name, { detail: { url: url, region: region } }))
  }

  /** 取りに行く。onChunk(text) は届くたびに呼ぶ(累積した全文)。結果は { url, region, text, boundary }。 */
  function load(url, region, onHead, pre) {
    var h = { 'X-NodePHP-Region': region }
    if (pre) h['X-NodePHP-Prefetch'] = '1'
    return fetch(url, { headers: h, credentials: 'same-origin' }).then(function (res) {
      var got = res.headers.get(HEADER)
      var boundary = res.headers.get('X-NodePHP-Boundary') || ''
      var info = { url: res.url || url, region: got, ok: res.ok || res.status === 404, boundary: boundary, text: '' }
      if (got !== region || !boundary || !/^text\/html/.test(res.headers.get('Content-Type') || '')) {
        info.region = null
        return info
      }
      if (!res.body || !window.TextDecoder) {
        return res.text().then(function (t) { info.text = t; if (onHead) onHead(info); return info })
      }
      var reader = res.body.getReader()
      var dec = new TextDecoder()
      function pump() {
        return reader.read().then(function (r) {
          if (r.done) { info.text += dec.decode(); if (onHead) onHead(info, true); return info }
          info.text += dec.decode(r.value, { stream: true })
          if (onHead) onHead(info, false)
          return pump()
        })
      }
      return pump()
    })
  }

  /** 届いた全文を「region の中身」と「defer の中身の並び」に分ける。最後の 1 つは未完のことがある。 */
  function split(info) {
    var mark = '<!--np:' + info.boundary + ':'
    var pieces = info.text.split(mark)
    var head = pieces.shift()
    var fills = pieces.map(function (p) {
      var i = p.indexOf('-->')
      return i < 0 ? null : { id: p.slice(0, i), html: p.slice(i + 3) }
    })
    return { head: head, fills: fills, more: pieces.length > 0 }
  }

  /** 画面に反映する。done=false のあいだは、確定した部分だけを出す。 */
  function Applier(region, push) {
    var headDone = false
    var swapped = false
    var queued = []
    var filled = 0
    this.apply = function (info, done) {
      var parts = split(info)
      if (!headDone && (parts.more || done)) {
        headDone = true
        var el = regionEl(region)
        if (!el) { location.assign(info.url); return }
        // View Transitions の差し替えは非同期。差し替えが終わるまで、defer の中身は溜めておく
        var swap = function () {
          el.replaceChildren(fragment(parts.head))
          el.removeAttribute('aria-busy')
          swapped = true
          queued.splice(0).forEach(function (f) { fill(f.id, f.html) })
        }
        if (document.startViewTransition && !matchMedia('(prefers-reduced-motion: reduce)').matches) {
          document.startViewTransition(swap)
        } else {
          swap()
        }
        if (push) {
          history.pushState({ np: region }, '', info.url)
          if (el.getBoundingClientRect().top < 0) el.scrollIntoView({ block: 'start' })
        }
        fire('np:load', info.url, region)
      }
      if (!headDone) return
      // 最後の 1 つは、全部届くまで未完のことがある
      var ready = done ? parts.fills.length : parts.fills.length - 1
      for (; filled < ready; filled++) {
        var f = parts.fills[filled]
        if (!f) continue
        if (swapped) fill(f.id, f.html)
        else queued.push(f)
      }
    }
  }

  function navigate(url, region, push) {
    var el = regionEl(region)
    if (!el) { location.assign(url); return }
    var token = {}
    current = token
    fire('np:navigate', url, region)
    el.setAttribute('aria-busy', 'true')
    var k = key(url, region)
    var hit = cache.get(k)
    var applier = new Applier(region, push)
    var guard = function (info, done) { if (current === token) applier.apply(info, done) }
    var p
    if (hit && Date.now() - hit.at < TTL) {
      p = hit.promise.then(function (info) { if (info.region) guard(info, true); return info })
    } else {
      p = load(url, region, function (info, done) { guard(info, done) })
      remember(k, p)
    }
    p.then(function (info) {
      if (current !== token) return
      if (!info.region) location.assign(info.url)
    }, function () {
      if (current === token) location.assign(url)
    })
  }

  function remember(k, p) {
    cache.set(k, { at: Date.now(), promise: p })
    p.then(function (info) { if (!info.region) cache.delete(k) }, function () { cache.delete(k) })
    while (cache.size > MAX_CACHE) cache.delete(cache.keys().next().value)
  }

  function prefetch(url, region) {
    var k = key(url, region)
    var hit = cache.get(k)
    if (hit && Date.now() - hit.at < TTL) return
    remember(k, load(url, region, null, true))
  }

  function target(e) {
    var a = e.target && e.target.closest ? e.target.closest('a[data-np-nav]') : null
    if (!a || !a.href || a.target && a.target !== '_self' || a.hasAttribute('download') || !sameOrigin(a.href)) return null
    return a
  }

  document.addEventListener('click', function (e) {
    if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return
    var a = target(e)
    if (!a) return
    var u = new URL(a.href)
    if (u.pathname === location.pathname && u.search === location.search && u.hash) return // ページ内の移動
    e.preventDefault()
    remember0(a.getAttribute('data-np-nav'))
    navigate(a.href, a.getAttribute('data-np-nav'), true)
  })

  document.addEventListener('submit', function (e) {
    var f = e.target
    if (e.defaultPrevented || !f || !f.matches || !f.matches('form[data-np-nav]') || (f.method || 'get').toLowerCase() !== 'get') return
    var u = new URL(f.action || location.href, location.href)
    if (!sameOrigin(u.href)) return
    u.search = new URLSearchParams(new FormData(f, e.submitter)).toString()
    e.preventDefault()
    remember0(f.getAttribute('data-np-nav'))
    navigate(u.href, f.getAttribute('data-np-nav'), true)
  })

  var hoverTimer = null
  document.addEventListener('mouseover', function (e) {
    var a = target(e)
    if (!a) return
    clearTimeout(hoverTimer)
    hoverTimer = setTimeout(function () { prefetch(a.href, a.getAttribute('data-np-nav')) }, 65)
  })
  document.addEventListener('mouseout', function () { clearTimeout(hoverTimer) })
  document.addEventListener('touchstart', function (e) {
    var a = target(e)
    if (a) prefetch(a.href, a.getAttribute('data-np-nav'))
  }, { passive: true })

  /** 最初の画面の履歴にも region の名前を入れておく(戻ったときに region だけを取り替えるため)。 */
  function remember0(region) {
    if (!history.state || !history.state.np) history.replaceState({ np: region }, '', location.href)
  }

  window.addEventListener('popstate', function (e) {
    if (e.state && e.state.np) navigate(location.href, e.state.np, false)
  })
})()
JS;
}
