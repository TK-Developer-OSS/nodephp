/**
 * NodePHP の DB ドライバの型(エディターの補完と型検査のため)。
 * 'nodephp:db' と、その別名の '@prisma/client' の両方を宣言する。
 * モデルの型はスキーマから生成しないので、モデルの操作は any を返す。
 */
type Args = Record<string, unknown>

interface PrismaPromise<T> extends Promise<T> {}

interface ModelDelegate {
  findMany(args?: Args): PrismaPromise<any[]>
  findFirst(args?: Args): PrismaPromise<any | null>
  findFirstOrThrow(args?: Args): PrismaPromise<any>
  findUnique(args: Args): PrismaPromise<any | null>
  findUniqueOrThrow(args: Args): PrismaPromise<any>
  count(args?: Args): PrismaPromise<any>
  aggregate(args: Args): PrismaPromise<any>
  groupBy(args: Args): PrismaPromise<any[]>
  create(args: Args): PrismaPromise<any>
  createMany(args: Args): PrismaPromise<{ count: number }>
  update(args: Args): PrismaPromise<any>
  updateMany(args: Args): PrismaPromise<{ count: number }>
  upsert(args: Args): PrismaPromise<any>
  delete(args: Args): PrismaPromise<any>
  deleteMany(args?: Args): PrismaPromise<{ count: number }>
}

interface ClientOptions {
  datasourceUrl?: string
  datasources?: { [name: string]: { url?: string } }
  /** DB の名前で使うときだけ: TS のオブジェクトで書いたスキーマ */
  schema?: {
    datasource?: { provider: string; url: string }
    enums?: Record<string, string[]>
    models: Record<string, Record<string, string>>
  }
  log?: unknown
  errorFormat?: unknown
}

declare class Sql {
  readonly strings: TemplateStringsArray
  readonly values: unknown[]
  constructor(strings: TemplateStringsArray, values: unknown[])
}

declare class Decimal {
  constructor(v: string | number | Decimal)
  static isDecimal(v: unknown): v is Decimal
  plus(v: string | number | Decimal): Decimal
  minus(v: string | number | Decimal): Decimal
  times(v: string | number | Decimal): Decimal
  dividedBy(v: string | number | Decimal): Decimal
  comparedTo(v: string | number | Decimal): number
  equals(v: string | number | Decimal): boolean
  lessThan(v: string | number | Decimal): boolean
  greaterThan(v: string | number | Decimal): boolean
  isZero(): boolean
  isNegative(): boolean
  toNumber(): number
  toFixed(digits?: number): string
  toString(): string
  toJSON(): string
}

declare class Client {
  constructor(options?: ClientOptions)
  [model: string]: ModelDelegate | any
  $connect(): Promise<void>
  $disconnect(): Promise<void>
  $transaction<T>(fn: (tx: any) => Promise<T>, options?: unknown): Promise<T>
  $transaction<P extends PrismaPromise<any>[]>(ops: [...P]): Promise<{ [K in keyof P]: Awaited<P[K]> }>
  $queryRaw<T = unknown>(strings: TemplateStringsArray | Sql, ...values: unknown[]): PrismaPromise<T>
  $executeRaw(strings: TemplateStringsArray | Sql, ...values: unknown[]): PrismaPromise<number>
  /** 使えない(呼ぶと止まる)。$queryRaw のタグ付きテンプレートを使う */
  $queryRawUnsafe(...args: unknown[]): never
  /** 使えない(呼ぶと止まる)。$executeRaw のタグ付きテンプレートを使う */
  $executeRawUnsafe(...args: unknown[]): never
}

declare class KnownError extends Error {
  code: string
  meta: Record<string, unknown> | undefined
  clientVersion: string
}

declare const PrismaNamespace: {
  sql(strings: TemplateStringsArray, ...values: unknown[]): Sql
  join(values: unknown[], separator?: ',' | ', ' | ' AND ' | ' OR ' | ' ' | '; '): Sql
  empty: Sql
  /** 使えない(呼ぶと止まる) */
  raw(text: string): never
  Sql: typeof Sql
  Decimal: typeof Decimal
  PrismaClientKnownRequestError: typeof KnownError
  PrismaClientValidationError: typeof Error
  PrismaClientInitializationError: typeof Error
  PrismaClientUnknownRequestError: typeof Error
}

declare module 'nodephp:db' {
  export class DB extends Client {}
  export const Prisma: typeof PrismaNamespace
  export { Decimal, Sql }
}

declare module '@prisma/client' {
  export class PrismaClient extends Client {}
  export const Prisma: typeof PrismaNamespace
  export { Decimal }
}
