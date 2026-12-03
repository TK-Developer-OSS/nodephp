/**
 * NodePHP の DB ドライバ(組み込みの TS)。import { DB } from 'nodephp:db'
 * Prisma 互換の入口だけを持ち、実際の処理(SQL の組み立て・PDO での実行)は NodePHP の PHP 側(db/*.php)が行う。
 * '@prisma/client' はこのドライバの別名(lib/prisma.ts)。Prisma 社とは関係ない。
 */
import * as native from 'nodephp:db/native'

const CLIENT_VERSION = 'nodephp-db 0.1.0'

// ------------------------------------------------------------------ エラー

export class PrismaClientKnownRequestError extends Error {
  code: string
  meta: Record<string, unknown> | undefined
  clientVersion: string
  constructor(message: string, opts: { code: string; meta?: Record<string, unknown>; clientVersion: string }) {
    super(message)
    this.name = 'PrismaClientKnownRequestError'
    this.code = opts.code
    this.meta = opts.meta
    this.clientVersion = opts.clientVersion
  }
}

export class PrismaClientValidationError extends Error {
  clientVersion: string
  constructor(message: string, opts: { clientVersion: string }) {
    super(message)
    this.name = 'PrismaClientValidationError'
    this.clientVersion = opts.clientVersion
  }
}

export class PrismaClientInitializationError extends Error {
  errorCode: string | undefined
  clientVersion: string
  constructor(message: string, clientVersion: string, errorCode?: string) {
    super(message)
    this.name = 'PrismaClientInitializationError'
    this.clientVersion = clientVersion
    this.errorCode = errorCode
  }
}

export class PrismaClientUnknownRequestError extends Error {
  clientVersion: string
  constructor(message: string, opts: { clientVersion: string }) {
    super(message)
    this.name = 'PrismaClientUnknownRequestError'
    this.clientVersion = opts.clientVersion
  }
}

/** PHP 側のエラー(kind・code・meta つき)を、Prisma のエラーのクラスにする。 */
function mapError(e: any): unknown {
  if (!(e instanceof Error) || typeof (e as any).kind !== 'string') return e
  const k = (e as any).kind
  if (k === 'known') return new PrismaClientKnownRequestError(e.message, { code: (e as any).code, meta: (e as any).meta, clientVersion: CLIENT_VERSION })
  if (k === 'validation') return new PrismaClientValidationError(e.message, { clientVersion: CLIENT_VERSION })
  if (k === 'init') return new PrismaClientInitializationError(e.message, CLIENT_VERSION, (e as any).code)
  return e // unsafe: 鬼のエラーはそのまま
}

// ------------------------------------------------------------------ Decimal

/** 桁数に上限のない 10 進数(Prisma.Decimal と同じ使い方の一部)。計算は PHP 側で行う。 */
export class Decimal {
  __decimal: string
  constructor(v: string | number | Decimal) {
    this.__decimal = native.decimal('norm', v instanceof Decimal ? v.__decimal : String(v))
  }
  static isDecimal(v: unknown): v is Decimal {
    return v instanceof Decimal
  }
  plus(v: string | number | Decimal): Decimal { return new Decimal(native.decimal('add', this.__decimal, String(v))) }
  add(v: string | number | Decimal): Decimal { return this.plus(v) }
  minus(v: string | number | Decimal): Decimal { return new Decimal(native.decimal('sub', this.__decimal, String(v))) }
  sub(v: string | number | Decimal): Decimal { return this.minus(v) }
  times(v: string | number | Decimal): Decimal { return new Decimal(native.decimal('mul', this.__decimal, String(v))) }
  mul(v: string | number | Decimal): Decimal { return this.times(v) }
  dividedBy(v: string | number | Decimal): Decimal { return new Decimal(native.decimal('div', this.__decimal, String(v))) }
  div(v: string | number | Decimal): Decimal { return this.dividedBy(v) }
  comparedTo(v: string | number | Decimal): number { return native.decimal('cmp', this.__decimal, String(v)) }
  cmp(v: string | number | Decimal): number { return this.comparedTo(v) }
  equals(v: string | number | Decimal): boolean { return this.comparedTo(v) === 0 }
  eq(v: string | number | Decimal): boolean { return this.equals(v) }
  lessThan(v: string | number | Decimal): boolean { return this.comparedTo(v) < 0 }
  lt(v: string | number | Decimal): boolean { return this.lessThan(v) }
  greaterThan(v: string | number | Decimal): boolean { return this.comparedTo(v) > 0 }
  gt(v: string | number | Decimal): boolean { return this.greaterThan(v) }
  isZero(): boolean { return this.__decimal === '0' }
  isNegative(): boolean { return this.__decimal.startsWith('-') }
  toNumber(): number { return Number(this.__decimal) }
  toString(): string { return this.__decimal }
  toJSON(): string { return this.__decimal }
  valueOf(): string { return this.__decimal }
  toFixed(digits = 0): string {
    const [i, f = ''] = this.__decimal.replace('-', '').split('.')
    const sign = this.__decimal.startsWith('-') ? '-' : ''
    if (digits === 0) return sign + i
    return sign + i + '.' + (f + '0'.repeat(digits)).slice(0, digits)
  }
}

// ------------------------------------------------------------------ 生の SQL

/** Prisma.sql`...` で作る SQL の断片。文字列の部分は本物のタグ付きテンプレートでなければ PHP 側が拒否する。 */
export class Sql {
  strings: TemplateStringsArray
  values: unknown[]
  constructor(strings: TemplateStringsArray, values: unknown[]) {
    this.strings = strings
    this.values = values
  }
}

export function sql(strings: TemplateStringsArray, ...values: unknown[]): Sql {
  return new Sql(strings, values)
}

/** 値の並び(IN の中など)。区切りは ',' ', ' ' AND ' ' OR ' ' ' '; ' だけ。 */
export function join(values: unknown[], separator?: string): unknown {
  return native.join(values, separator)
}

export const empty: Sql = sql``

/** Prisma.raw は文字列を SQL にするので使えない(呼ぶと止まる)。 */
export function raw(_text: string): never {
  return native.unsafe('Prisma.raw')
}

// ------------------------------------------------------------------ 遅延実行の Promise(Prisma と同じく、await したときに実行する)

export class PrismaPromise<T> {
  #run: () => T
  #p: Promise<T> | undefined
  constructor(run: () => T) {
    this.#run = run
    this.#p = undefined
  }
  #exec(): Promise<T> {
    if (this.#p === undefined) {
      this.#p = new Promise<T>((resolve, reject) => {
        try {
          resolve(this.#run())
        } catch (e) {
          reject(mapError(e))
        }
      })
    }
    return this.#p
  }
  then<A = T, B = never>(onFulfilled?: ((v: T) => A | PromiseLike<A>) | null, onRejected?: ((e: any) => B | PromiseLike<B>) | null): Promise<A | B> {
    return this.#exec().then(onFulfilled, onRejected)
  }
  catch<B = never>(onRejected?: ((e: any) => B | PromiseLike<B>) | null): Promise<T | B> {
    return this.#exec().catch(onRejected)
  }
  finally(f?: (() => void) | null): Promise<T> {
    return this.#exec().finally(f)
  }
}

// ------------------------------------------------------------------ モデル

const ACTIONS = [
  'findMany', 'findFirst', 'findFirstOrThrow', 'findUnique', 'findUniqueOrThrow',
  'count', 'aggregate', 'groupBy',
  'create', 'createMany', 'update', 'updateMany', 'upsert', 'delete', 'deleteMany',
] as const

class ModelDelegate {
  constructor(h: number, model: string) {
    for (const action of ACTIONS) {
      ;(this as any)[action] = (args?: object) => new PrismaPromise(() => native.run(h, model, action, args ?? {}))
    }
    ;(this as any).createManyAndReturn = () => native.unsupported('createManyAndReturn')
  }
}

export interface ClientOptions {
  /** Prisma の接続 URL(file:./x.sqlite / mysql://… / postgresql://…) */
  datasourceUrl?: string
  datasources?: { [name: string]: { url?: string } }
  /** DB の名前で使うとき: TS のオブジェクトで書いたスキーマ(省略すると schema.nodephp) */
  schema?: object
  log?: unknown
  errorFormat?: unknown
}

function lcfirst(s: string): string {
  return s.charAt(0).toLowerCase() + s.slice(1)
}

export class DB {
  #h: number
  #txQueue: Promise<unknown> = Promise.resolve()
  constructor(options: ClientOptions = {}) {
    let url = options.datasourceUrl
    if (url === undefined && options.datasources) {
      for (const k of Object.keys(options.datasources)) {
        if (options.datasources[k]?.url) url = options.datasources[k].url
      }
    }
    try {
      this.#h = native.open({ url, schema: options.schema }, Decimal)
    } catch (e) {
      throw mapError(e)
    }
    for (const name of native.models(this.#h)) {
      ;(this as any)[lcfirst(name)] = new ModelDelegate(this.#h, name)
    }
  }

  $connect(): Promise<void> {
    return Promise.resolve()
  }

  $disconnect(): Promise<void> {
    return Promise.resolve()
  }

  /** 配列(まとめて 1 つのトランザクション)か、関数(対話的なトランザクション)。 */
  $transaction(arg: any, _options?: unknown): Promise<any> {
    if (!Array.isArray(arg) && typeof arg !== 'function') {
      return Promise.reject(new PrismaClientValidationError('$transaction expects an array or a function', { clientVersion: CLIENT_VERSION }))
    }
    // 1 つの接続で動くので、トランザクションは 1 つずつ順に動かす(並行させると入れ子のセーブポイントになり、片方の取り消しがもう片方を巻き込む)
    const run = this.#txQueue.then(() => this.#runTransaction(arg))
    this.#txQueue = run.then(() => undefined, () => undefined)
    return run
  }

  #runTransaction(arg: any): Promise<any> {
    const h = this.#h
    if (Array.isArray(arg)) {
      return (async () => {
        native.tx(h, 'begin')
        try {
          const out: unknown[] = []
          for (const p of arg) out.push(await p)
          native.tx(h, 'commit')
          return out
        } catch (e) {
          native.tx(h, 'rollback')
          throw e
        }
      })()
    }
    return (async () => {
      native.tx(h, 'begin')
      try {
        const r = await arg(this)
        native.tx(h, 'commit')
        return r
      } catch (e) {
        native.tx(h, 'rollback')
        throw e
      }
    })()
  }

  $queryRaw(strings: TemplateStringsArray | Sql, ...values: unknown[]): PrismaPromise<any> {
    const q = strings instanceof Sql ? strings : new Sql(strings, values)
    return new PrismaPromise(() => native.raw(this.#h, true, q))
  }

  $executeRaw(strings: TemplateStringsArray | Sql, ...values: unknown[]): PrismaPromise<number> {
    const q = strings instanceof Sql ? strings : new Sql(strings, values)
    return new PrismaPromise(() => native.raw(this.#h, false, q))
  }

  /** 文字列から SQL を作る口。安全のため、呼ぶと必ず止まる。 */
  $queryRawUnsafe(..._args: unknown[]): never {
    return native.unsafe('$queryRawUnsafe')
  }

  $executeRawUnsafe(..._args: unknown[]): never {
    return native.unsafe('$executeRawUnsafe')
  }

  $use(): never {
    return native.unsupported('$use')
  }

  $on(): never {
    return native.unsupported('$on')
  }

  $extends(): never {
    return native.unsupported('$extends')
  }
}

export const Prisma = {
  sql,
  join,
  empty,
  raw,
  Sql,
  Decimal,
  PrismaClientKnownRequestError,
  PrismaClientValidationError,
  PrismaClientInitializationError,
  PrismaClientUnknownRequestError,
}
