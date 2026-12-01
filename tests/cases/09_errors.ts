function risky(n: number) { if (n > 1) throw new Error("too big: " + n); return n }
try { risky(5) } catch (e) { const err = e as Error; console.log(err.message, err.name, err instanceof Error, String(err), `${err}`) }
try { throw "plain" } catch (e) { console.log(e) }
try { throw { code: 42 } } catch ({ code }: any) { console.log(code) }
function fin() { try { return "try" } finally { console.log("finally runs") } }
console.log(fin())
function fin2() { try { throw new Error("x") } catch { return "caught" } finally { console.log("f2") } }
console.log(fin2())
function fin3() { for (const i of [1, 2, 3]) { try { if (i === 2) continue; if (i === 3) break; console.log("body", i) } finally { console.log("fin", i) } } return "done" }
console.log(fin3())
class HttpError extends Error {
  constructor(public status: number, message: string) { super(message); this.name = "HttpError" }
  get isClient() { return this.status < 500 }
}
class NotFound extends HttpError { constructor(what: string) { super(404, what + " not found") } }
try { throw new NotFound("page") } catch (e) {
  if (e instanceof HttpError) console.log(e.name, e.status, e.message, e.isClient, e instanceof NotFound, e instanceof Error, e instanceof TypeError, String(e))
}
try { try { throw new TypeError("inner") } finally { console.log("cleanup") } } catch (e: any) { console.log("outer", e.name, e.message) }
try { nope() } catch (e: any) { console.log(e.name, e.message) }
try { const k = 1; (k as any) = 2 } catch (e: any) { console.log(e.name) }
try { null!.foo } catch (e: any) { console.log(e instanceof TypeError) }
try { new (class X { constructor() { throw new RangeError("r") } })() } catch (e: any) { console.log(e.name, e.message) }
const e2 = new Error("m"); console.log(Object.keys(e2), JSON.stringify(e2), e2.toString(), new Error().message === "")
function rethrow() { try { throw new Error("a") } catch (e) { throw new Error("b: " + (e as Error).message) } }
try { rethrow() } catch (e: any) { console.log(e.message) }
console.log([1, 2, 3].map(x => { try { if (x === 2) throw x; return x } catch (v) { return -1 } }))
