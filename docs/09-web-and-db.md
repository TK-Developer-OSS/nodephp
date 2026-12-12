# 9. Web and DB pieces

[← Safety](08-safety.md) · [Index](README.md) · Next: [Tests](10-tests.md)

Source: [`web/`](../web), [`db/`](../db), [`lib/`](../lib)

The web pieces and the DB driver are not special cases in the interpreter. They are ordinary modules that use the mechanisms from the earlier pages: a registered PHP module, a `NativeFunction` boundary, the event loop and `Bridge`.

## `nodephp:html` — `html`, `defer`, `region`

```ts
import { html, defer, region } from 'nodephp:html'

export async function render() {
  return html`<h1>News</h1>
    ${region('list', html`<ul>${items.map((n) => html`<li>${n.title}</li>`)}</ul>
      ${defer(async () => html`<p>${await weather()}</p>`, html`<p>loading…</p>`)}`)}`
}
```

### Data flow

```
TS:  html`<li>${title}</li>`
        │  tagged template: the tag receives (strings, ...values)
        ▼
TaggedTemplateNode::eval  →  Rt::call(htmlTag, undefined, [TemplateStrings, title])
        │                    TemplateStrings is created only from literal text in the source
        ▼
Web\Html (PHP): checks the strings are from the script source, then
        escapes each value  (htmlspecialchars)  unless the value is already a "safe HTML" object
        ▼
a "safe HTML" value  (a PHP-side object; TS can pass it around but cannot create one)
```

So `title = '<script>…'` becomes `&lt;script&gt;…` automatically, and a TS script cannot build a string and have it treated as trusted HTML.

### Streaming `defer`

`render()` returns a tree of safe-HTML pieces containing `defer` placeholders. `Web\Stream::send()` outputs it:

```
1. Send the shell now:     <h1>News</h1> … <np-slot id="np-d1">loading…</np-slot> …     (flush)
2. Run every defer function (they are async; their fetch() calls run in parallel in the event loop).
3. As each one finishes, append:
     <template id="np-t-d1"> <p>Sunny</p> </template>
     <script>(function(){ var t = document.currentScript.previousElementSibling; … __np(id) })()</script>
   The browser swaps the template content into the slot.
4. A defer that throws is replaced with an error message; the reason goes to `error_log`, not to the page.
```

The three scripts that `Stream` can emit are fixed strings, so `Stream::cspHashes()` returns their SHA-256 hashes for `script-src`; no nonce or `'unsafe-inline'` is required.

### `region` and partial updates

`region('list', body)` marks a piece of the page. A link with `data-np-nav="list"` is fetched with the request header `X-NodePHP-Region: list`; `Stream` renders the same page but returns only that region's content (and any `defer` results, tagged with a boundary marker). The browser-side code is streamed together with the first `region`; there is no `.js` file or URL.

## `fetch`

`fetch` is registered into `Rt::$global` as a `NativeFunction`, and its `Web\Fetch` object is also registered as an `IoSource` in `Rt::$io`:

```
await fetch(url)
   NativeFunction → check origin against allowFetch() → curl_multi_add_handle → returns a pending Promise
   AwaitNode → Fiber::suspend
   Rt::runLoop: microtasks empty → $io sources busy → Fetch::wait() = curl_multi_select / exec
   a transfer finishes → the Promise is resolved with a Response object → microtask → Fiber resumes
```

`Promise.all([fetch(a), fetch(b)])` adds two handles to the same `curl_multi`, so both transfers are in flight together.

## DB driver — `nodephp:db` and `@prisma/client`

Layers:

```
your script          import { DB } from 'nodephp:db'          (or '@prisma/client': an alias file)
                     await db.user.findMany({ where: { age: { gte: 18 } } })
                          │
lib/db.ts            TypeScript: the Prisma-shaped API, errors as classes
                          │   import * as native from 'nodephp:db/native'     ← internal module, usable only from lib/
                          ▼
db/Native.php        NativeFunctions: open, models, run, …
                          │   Bridge::to(args)       plain data only
                          ▼
db/Client.php        builds SQL from (model, action, args) using the schema
db/Schema.php        parses schema.nodephp (Prisma schema syntax)
                          │   PDO prepared statements, values bound as parameters
                          ▼
                     rows → Bridge::from → JsArray / JsObject → back to the script
```

A call travels like this:

```
TS    db.user.findMany({ where: { age: { gte: 18 } } })
 ↓ lib/db.ts
TS    native.run(handle, 'user', 'findMany', { where: { age: { gte: 18 } } })
 ↓ Bridge::to
PHP   ['where' => ['age' => ['gte' => 18]]]
 ↓ Client::run
SQL   SELECT … FROM user WHERE age >= ?              bound: [18]     (illustrative; quoting depends on the database)
 ↓ PDO
PHP   [['id' => 1, 'name' => 'Ann', 'age' => 30], …]
 ↓ Bridge::from
TS    [ { id: 1, name: 'Ann', age: 30 }, … ]
```

Key properties:

- Field and model names come from the **schema**, not from the script: an unknown column is a validation error.
- Values are always bound parameters. Raw SQL is available only through tagged templates (`$queryRaw`\`…${x}…\`), where each `${}` becomes a placeholder; there is no function that takes a SQL string.
- Create the tables with `php nodephp/bin/db.php push --schema schema.nodephp [--create]`.
- Only SQLite is verified; MySQL and PostgreSQL paths exist but are untested.
