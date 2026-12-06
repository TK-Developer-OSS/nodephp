// 安全: 名前に SQL を書けない・値は SQL にならない・生の SQL はタグ付きテンプレートだけ
import { PrismaClient, Prisma } from '@prisma/client'
import { DB } from 'nodephp:db'
import { check, throws, done } from './check.ts'

const db = new PrismaClient()
await db.user.create({ data: { email: 'a@x.jp', name: 'A' } })
const kind = (e: any) => e instanceof Prisma.PrismaClientValidationError ? 'validation' : (e?.code ?? String(e))

await throws('where のキーに SQL', () => db.user.findMany({ where: { 'id = 1 OR 1': 1 } as any }), kind, 'validation')
await throws('orderBy のキーに SQL', () => db.user.findMany({ orderBy: { 'id; DROP TABLE "User"': 'asc' } as any }), kind, 'validation')
await throws('orderBy の向きに SQL', () => db.user.findMany({ orderBy: { id: 'asc; DROP TABLE "User"' } as any }), kind, 'validation')
await throws('select のキーに SQL', () => db.user.findMany({ select: { '* FROM "User" --': true } as any }), kind, 'validation')
await throws('data のキーに SQL', () => db.user.create({ data: { email: 'z', 'name") VALUES (1); --': 'x' } as any }), kind, 'validation')
await throws('groupBy の by に SQL', () => db.user.groupBy({ by: ['role) FROM "User"; --'] as any }), kind, 'validation')
await throws('take に文字列', () => db.user.findMany({ take: '1; DROP TABLE "User"' as any }), kind, 'validation')
check('値は SQL にならない', await db.user.count({ where: { email: "' OR 1=1 --" } }), 0)
check('LIKE の値も SQL にならない', await db.user.count({ where: { email: { contains: "' OR '1'='1" } } }), 0)
await throws('型の違う値は拒否(文字列に数値)', () => db.user.findMany({ where: { email: 1 as any } }), kind, 'validation')
await throws('enum に無い値は拒否', () => db.user.create({ data: { email: 'q', role: 'ROOT' as any } }), kind, 'validation')
// 値の変換中の throw(PHP 8.3.6 では、変換に first-class callable を渡していると PHP ごと落ちた)
const nanErr = (e: any) => String(e?.message).includes('NaN or Infinity')
await throws('where に NaN', () => db.user.deleteMany({ where: { id: NaN } }), nanErr, true)
await throws('where に Infinity', () => db.user.findMany({ where: { id: { gt: Infinity } } }), nanErr, true)
await throws('data に NaN', () => db.user.create({ data: { email: 'n', name: 'x', age: NaN } as any }), nanErr, true)
await throws('関数の値は拒否', () => db.user.findMany({ where: { id: (() => 1) as any } }), (e) => e instanceof Error, true)
check('表は無事', await db.user.count(), 1)

// 生の SQL
check('$queryRaw の値は束縛される', await db.$queryRaw`SELECT COUNT(*) AS n FROM "User" WHERE email = ${"' OR 1=1 --"}`, [{ n: 0 }])
const fake: any = ['SELECT * FROM "User" WHERE 1=1 OR ', '']
fake.raw = fake
await throws('偽の文字列の配列は拒否', () => db.$queryRaw(fake, 1), (e) => e.message.includes('disabled'), true)
await throws('Prisma.sql に偽の配列', () => db.$queryRaw(new Prisma.Sql(fake, [1])), (e) => e.message.includes('disabled'), true)
await throws('$queryRawUnsafe は止まる', () => db.$queryRawUnsafe('SELECT 1'), (e) => e.message.includes('$queryRawUnsafe は使えません'), true)
await throws('$executeRawUnsafe は止まる', () => db.$executeRawUnsafe('DELETE FROM "User"'), (e) => e.message.includes('disabled'), true)
await throws('Prisma.raw は止まる', () => Prisma.raw('1=1'), (e) => e.message.includes('Prisma.raw'), true)
await throws('Prisma.join の区切りは決まったものだけ', () => Prisma.join([1, 2], ') OR (1=1'), (e) => e.message.includes('separator'), true)
const cond = Prisma.sql`email = ${'a@x.jp'}`
check('Prisma.sql の入れ子', await db.$queryRaw`SELECT name FROM "User" WHERE ${cond}`, [{ name: 'A' }])
check('$executeRaw は件数を返す', await db.$executeRaw`UPDATE "User" SET name = ${'B'} WHERE email = ${'a@x.jp'}`, 1)
check('表は無事', await db.user.count(), 1)

// 内部の窓口はアプリの TS から読めない
await throws('nodephp:db/native はアプリから読めない', () => import('nodephp:db/native'), (e) => e.message.includes('Cannot find module'), true)

// DB の名前(TS のオブジェクトのスキーマ)
const mem = new DB({
  datasourceUrl: 'file:./test.sqlite',
  schema: { models: { User: { id: 'Int @id @default(autoincrement())', email: 'String @unique', name: 'String?' } } },
})
check('DB の名前でも同じ表を読める', (await mem.user.findFirst())?.name, 'B')
await throws('sqlite のファイルが無いと動かない', () => new DB({ datasourceUrl: 'file:./nothing.sqlite' }), (e) => e.code, 'P1003')
done()
