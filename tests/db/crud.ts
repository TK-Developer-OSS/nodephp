// 作成・読み出し・更新・削除・件数・集計
import { PrismaClient, Prisma } from '@prisma/client'
import { check, throws, done } from './check.ts'

const db = new PrismaClient()
const a = await db.user.create({ data: { email: 'a@x.jp', name: 'A', score: 1.5 } })
check('create: 自動採番', a.id, 1)
check('create: 既定値(enum・真偽・数値)', [a.role, a.active, a.score], ['USER', true, 1.5])
check('create: 日時は Date', [a.createdAt instanceof Date, a.updatedAt instanceof Date], [true, true])
check('create: 省略した任意の項目は null', a.profile, null)
await db.user.create({ data: { email: 'b@x.jp', name: 'B', role: 'ADMIN', score: 3 } })
await db.user.create({ data: { email: 'c@x.jp', score: 2 } })

check('findMany: 全件', (await db.user.findMany()).length, 3)
check('findMany: orderBy desc', (await db.user.findMany({ orderBy: { score: 'desc' } })).map((u: any) => u.email), ['b@x.jp', 'c@x.jp', 'a@x.jp'])
check('findMany: take / skip', (await db.user.findMany({ orderBy: { id: 'asc' }, take: 1, skip: 1 })).map((u: any) => u.id), [2])
check('findMany: select', await db.user.findMany({ select: { email: true }, where: { id: 1 } }), [{ email: 'a@x.jp' }])
check('findMany: null の条件', (await db.user.findMany({ where: { name: null } })).map((u: any) => u.email), ['c@x.jp'])
check('findMany: not null', (await db.user.findMany({ where: { name: { not: null } } })).length, 2)
check('findMany: in / notIn', [(await db.user.findMany({ where: { id: { in: [1, 3] } } })).length, (await db.user.findMany({ where: { id: { notIn: [1] } } })).length], [2, 2])
check('findMany: in [] は 0 件', (await db.user.findMany({ where: { id: { in: [] } } })).length, 0)
check('findMany: lt / gte', (await db.user.findMany({ where: { score: { gte: 2, lt: 3 } } })).map((u: any) => u.email), ['c@x.jp'])
check('findMany: startsWith / endsWith', [(await db.user.count({ where: { email: { startsWith: 'a@' } } })), (await db.user.count({ where: { email: { endsWith: '.jp' } } }))], [1, 3])
check('findMany: contains の % は文字', await db.user.count({ where: { email: { contains: '%' } } }), 0)
check('findMany: insensitive', await db.user.count({ where: { name: { equals: 'a', mode: 'insensitive' } } }), 1)
check('findMany: AND / OR / NOT', [
  await db.user.count({ where: { AND: [{ score: { gt: 1 } }, { score: { lt: 3 } }] } }),
  await db.user.count({ where: { OR: [{ role: 'ADMIN' }, { name: null }] } }),
  await db.user.count({ where: { NOT: { role: 'ADMIN' } } }),
  await db.user.count({ where: { OR: [] } }),
], [2, 2, 2, 0])
check('findMany: enum の条件', await db.user.count({ where: { role: 'ADMIN' } }), 1)
check('findFirst', (await db.user.findFirst({ where: { score: { gt: 1 } }, orderBy: { score: 'asc' } }))?.email, 'a@x.jp')
check('findFirst: 無ければ null', await db.user.findFirst({ where: { id: 99 } }), null)
check('findUnique: @unique', (await db.user.findUnique({ where: { email: 'b@x.jp' } }))?.id, 2)
check('findUnique: 複合の一意キー', (await db.member.create({ data: { group: 'g', code: '1' } })).id, 1)
check('findUnique: group_code', (await db.member.findUnique({ where: { group_code: { group: 'g', code: '1' } } }))?.id, 1)
await throws('findUniqueOrThrow', () => db.user.findUniqueOrThrow({ where: { id: 99 } }), (e) => e.code, 'P2025')
await throws('findUnique: 一意でない条件は不可', () => db.user.findUnique({ where: { name: 'A' } }), (e) => e instanceof Prisma.PrismaClientValidationError, true)

const u = await db.user.update({ where: { id: 1 }, data: { name: 'A2', score: { increment: 2 } } })
check('update', [u.name, u.score], ['A2', 3.5])
check('update: @updatedAt が進む', u.updatedAt.getTime() >= a.updatedAt.getTime(), true)
check('update: multiply / decrement', (await db.user.update({ where: { id: 1 }, data: { score: { multiply: 2 } } })).score, 7)
await throws('update: 無ければ P2025', () => db.user.update({ where: { id: 99 }, data: { name: 'x' } }), (e) => e.code, 'P2025')
check('updateMany', (await db.user.updateMany({ where: { role: 'USER' }, data: { active: false } })).count, 2)
check('updateMany の結果', (await db.user.findMany({ where: { active: false } })).length, 2)
check('upsert: 作る', (await db.user.upsert({ where: { email: 'd@x.jp' }, create: { email: 'd@x.jp' }, update: { name: 'no' } })).name, null)
check('upsert: 更新', (await db.user.upsert({ where: { email: 'd@x.jp' }, create: { email: 'd@x.jp' }, update: { name: 'yes' } })).name, 'yes')
check('createMany', (await db.tag.createMany({ data: [{ name: 't1' }, { name: 't2' }] })).count, 2)
check('createMany: skipDuplicates', (await db.tag.createMany({ data: [{ name: 't1' }, { name: 't3' }], skipDuplicates: true })).count, 1)
await throws('create: 一意制約は P2002', () => db.user.create({ data: { email: 'a@x.jp' } }), (e) => [e.code, e.meta.target], ['P2002', ['email']])
await throws('create: 必須の項目が無い', () => db.post.create({ data: {} }), (e) => e instanceof Prisma.PrismaClientValidationError, true)

check('count', await db.user.count(), 4)
check('count: select', await db.user.count({ select: { _all: true, name: true } }), { _all: 4, name: 3 })
check('aggregate', await db.user.aggregate({ _sum: { score: true }, _avg: { score: true }, _min: { email: true }, _max: { score: true }, _count: { _all: true } }),
  { _count: { _all: 4 }, _sum: { score: 12 }, _avg: { score: 3 }, _min: { email: 'a@x.jp' }, _max: { score: 7 } })
check('groupBy', await db.user.groupBy({ by: ['role'], _count: { _all: true }, _sum: { score: true }, orderBy: { role: 'asc' } }),
  [{ role: 'ADMIN', _count: { _all: 1 }, _sum: { score: 3 } }, { role: 'USER', _count: { _all: 3 }, _sum: { score: 9 } }])

const del = await db.user.delete({ where: { email: 'd@x.jp' } })
check('delete: 消した行を返す', del.email, 'd@x.jp')
await throws('delete: 無ければ P2025', () => db.user.delete({ where: { id: 99 } }), (e) => e.code, 'P2025')
check('deleteMany', (await db.tag.deleteMany({ where: { name: { startsWith: 't' } } })).count, 3)
check('deleteMany: 条件なしは全件', (await db.tag.deleteMany()).count, 0)

// 複合主キー(@@id)の表: updateMany・deleteMany は主キーの全部の列で行を特定する(1 列目だけで巻き込まない)
await db.grant.createMany({ data: [{ userId: 1, perm: 'read' }, { userId: 1, perm: 'write' }, { userId: 2, perm: 'read' }] })
check('複合主キー: updateMany は条件の行だけ', (await db.grant.updateMany({ where: { userId: 1, perm: 'write' }, data: { note: 'x' } })).count, 1)
check('複合主キー: 他の行は変わらない', (await db.grant.findMany({ where: { note: 'x' } })).map((g: any) => g.perm), ['write'])
check('複合主キー: deleteMany は条件の行だけ', (await db.grant.deleteMany({ where: { userId: 1, perm: 'write' } })).count, 1)
check('複合主キー: 残りの行', await db.grant.count(), 2)
check('複合主キー: findUnique', (await db.grant.findUnique({ where: { userId_perm: { userId: 1, perm: 'read' } } }))?.perm, 'read')
done()
