/**
 * '@prisma/client' の別名。中身は NodePHP の DB ドライバ(lib/db.ts)と同じ。Prisma 社とは関係ない。
 * スキーマは、アプリの最上位の schema.nodephp(Prisma の書式)を読む。
 */
import { DB, Prisma as P, Decimal as D } from 'nodephp:db'

export class PrismaClient extends DB {}
export const Prisma = P
export const Decimal = D
