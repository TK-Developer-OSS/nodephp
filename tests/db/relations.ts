// 関連: include / select の入れ子 / some・every・none / is・isNot / 入れ子の書き込み / 多対多 / 1 対 1 / _count
import { PrismaClient } from '@prisma/client'
import { check, throws, done } from './check.ts'

const db = new PrismaClient()
const u = await db.user.create({
  data: {
    email: 'a@x.jp', name: 'A',
    posts: { create: [{ title: 'p1', views: 5, tags: { create: [{ name: 'kyoto' }] } }, { title: 'p2', published: true, tags: { connectOrCreate: [{ where: { name: 'kyoto' }, create: { name: 'kyoto' } }] } }] },
  },
  include: { posts: { orderBy: { id: 'asc' }, include: { tags: true } } },
})
check('入れ子の create(1 対多・多対多)', u.posts.map((p: any) => [p.title, p.tags.map((t: any) => t.name)]), [['p1', ['kyoto']], ['p2', ['kyoto']]])
const v = await db.user.create({ data: { email: 'b@x.jp' } })
await db.post.create({ data: { title: 'p3', author: { connect: { email: 'b@x.jp' } }, tags: { create: { name: 'osaka' } } } })
await db.post.create({ data: { title: 'orphan' } })

check('include: 1 件の関連', (await db.post.findMany({ include: { author: true }, orderBy: { id: 'asc' } })).map((p: any) => p.author?.email ?? null), ['a@x.jp', 'a@x.jp', 'b@x.jp', null])
check('select の入れ子', await db.user.findUnique({ where: { id: u.id }, select: { email: true, posts: { select: { title: true }, where: { published: true } } } }), { email: 'a@x.jp', posts: [{ title: 'p2' }] })
check('include の take', (await db.user.findMany({ include: { posts: { take: 1, orderBy: { id: 'desc' } } }, orderBy: { id: 'asc' } })).map((x: any) => x.posts.map((p: any) => p.title)), [['p2'], ['p3']])
check('_count', (await db.user.findMany({ select: { email: true, _count: { select: { posts: true } } }, orderBy: { id: 'asc' } })), [{ email: 'a@x.jp', _count: { posts: 2 } }, { email: 'b@x.jp', _count: { posts: 1 } }])
check('_count: true', (await db.tag.findFirst({ where: { name: 'kyoto' }, include: { _count: true } }))._count, { posts: 2 })
check('some', (await db.user.findMany({ where: { posts: { some: { published: true } } } })).map((x: any) => x.email), ['a@x.jp'])
check('every', (await db.user.findMany({ where: { posts: { every: { published: false } } }, orderBy: { id: 'asc' } })).map((x: any) => x.email), ['b@x.jp'])
check('none', (await db.user.findMany({ where: { posts: { none: {} } } })).length, 0)
check('多対多の some', (await db.post.findMany({ where: { tags: { some: { name: 'osaka' } } } })).map((p: any) => p.title), ['p3'])
check('is / isNot / null', [
  (await db.post.count({ where: { author: { is: { email: 'b@x.jp' } } } })),
  (await db.post.count({ where: { author: { isNot: { email: 'b@x.jp' } } } })), // 著者なしの投稿も含む(NOT EXISTS)
  (await db.post.count({ where: { author: null } })),
  (await db.post.count({ where: { author: { email: 'a@x.jp' } } })),
], [1, 3, 1, 2])

const p3 = await db.post.findFirst({ where: { title: 'p3' } })
await db.post.update({ where: { id: p3.id }, data: { author: { connect: { id: u.id } }, tags: { connect: [{ name: 'kyoto' }], disconnect: [{ name: 'osaka' }] } } })
check('update: connect / disconnect', await db.post.findUnique({ where: { id: p3.id }, select: { authorId: true, tags: { select: { name: true } } } }), { authorId: u.id, tags: [{ name: 'kyoto' }] })
await db.post.update({ where: { id: p3.id }, data: { author: { disconnect: true } } })
check('update: 1 件の関連を外す', (await db.post.findUnique({ where: { id: p3.id } })).authorId, null)
await db.user.update({ where: { id: v.id }, data: { posts: { connect: [{ id: p3.id }] } } })
check('update: 1 対多の connect', (await db.user.findUnique({ where: { id: v.id }, include: { posts: true } })).posts.map((p: any) => p.title), ['p3'])
await db.user.update({ where: { id: v.id }, data: { posts: { set: [] } } })
check('update: 1 対多の set []', await db.post.count({ where: { authorId: v.id } }), 0)
await db.user.update({ where: { id: u.id }, data: { posts: { updateMany: { where: { published: false }, data: { views: 100 } } } } })
check('update: 入れ子の updateMany', (await db.post.findFirst({ where: { title: 'p1' } })).views, 100)
await db.user.update({ where: { id: u.id }, data: { posts: { deleteMany: { published: false } } } })
check('update: 入れ子の deleteMany', (await db.post.findMany({ where: { authorId: u.id } })).map((p: any) => p.title), ['p2'])
check('多対多: 消した投稿は中間の表からも消える', (await db.tag.findFirst({ where: { name: 'kyoto' }, include: { _count: true } }))._count.posts, 2)

// 1 対 1(外部キーは Profile の側)
const m = await db.member.create({ data: { group: 'g', code: 'x', profile: { create: { bio: 'hi' } } }, include: { profile: true } })
check('1 対 1: 入れ子の create', m.profile.bio, 'hi')
check('1 対 1: 逆側から include', (await db.profile.findFirst({ include: { user: true } })).user.code, 'x')
check('1 対 1: 逆側の条件', await db.member.count({ where: { profile: { bio: 'hi' } } }), 1)
await db.member.delete({ where: { id: m.id } })
check('onDelete: Cascade', await db.profile.count(), 0)
await throws('必須の関連は外せない', () => db.post.create({ data: { title: 'x', author: { connect: { id: 999 } } } }), (e) => e.code, 'P2025')
done()
