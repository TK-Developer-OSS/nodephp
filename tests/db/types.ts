// 型の変換: DateTime・Json・Decimal・Boolean・Float
import { PrismaClient, Prisma } from '@prisma/client'
import { check, throws, done } from './check.ts'

const db = new PrismaClient()
const when = new Date('2026-12-01T10:20:30.456Z')
const u = await db.user.create({ data: { email: 'a@x.jp', createdAt: when, profile: { a: [1, 'x', null, true], b: {}, c: 1.5 }, balance: '1234567890.12345', score: 0.1 } })
check('DateTime: 往復', u.createdAt.toISOString(), '2026-12-01T10:20:30.456Z')
check('DateTime: 条件', await db.user.count({ where: { createdAt: { gte: new Date('2026-12-01T00:00:00Z'), lt: new Date('2026-12-02T00:00:00Z') } } }), 1)
check('DateTime: ISO の文字列も可', await db.user.count({ where: { createdAt: '2026-12-01T10:20:30.456Z' } }), 1)
check('Json: 往復', u.profile, { a: [1, 'x', null, true], b: {}, c: 1.5 })
check('Decimal: 往復(sqlite は 15 桁まで)', u.balance.toString(), '1234567890.12345')
check('Decimal: 計算', new Prisma.Decimal('0.1').plus('0.2').toString(), '0.3')
check('Decimal: 比較', [new Prisma.Decimal('10').gt(9), new Prisma.Decimal('1.50').equals('1.5')], [true, true])
check('Decimal: 割り算', new Prisma.Decimal(1).dividedBy(3).toString(), '0.33333333333333333333')
check('Decimal: 指数表記', new Prisma.Decimal('1e-7').toString(), '0.0000001')
check('Float', u.score, 0.1)
check('Boolean', (await db.user.update({ where: { id: u.id }, data: { active: false } })).active, false)
await throws('Int に小数は拒否', () => db.post.create({ data: { title: 'x', views: 1.5 } }), (e) => e instanceof Prisma.PrismaClientValidationError, true)
await throws('DateTime に変な文字列は拒否', () => db.user.findMany({ where: { createdAt: 'yesterday-ish' } }), (e) => e instanceof Prisma.PrismaClientValidationError, true)
check('null で Json を空に', (await db.user.update({ where: { id: u.id }, data: { profile: null } })).profile, null)
done()
