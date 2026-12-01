const log = (...a: any[]) => console.log(a.map(x => typeof x === "string" ? x : JSON.stringify(x)).join(" "))
interface Shape { area(): number }
abstract class Base implements Shape {
  static count = 0
  protected id: number
  readonly kind: string = "base"
  private tags: string[] = []
  constructor(public name: string, private secret?: number) { Base.count++; this.id = Base.count }
  abstract area(): number
  describe(): string { return `${this.name}#${this.id} area=${this.area()}` }
  tag(t: string): this { this.tags.push(t); return this }
  get tagList(): string { return this.tags.join(",") }
  set first(v: string) { this.tags.unshift(v) }
  static create(n: string) { return new Circle(n, 1) }
  toString() { return "Shape(" + this.name + ")" }
}
class Circle extends Base {
  kind2 = this.name + "!"
  constructor(name: string, private r: number) { super(name); }
  area(): number { return Math.round(Math.PI * this.r ** 2) }
  describe(): string { return "Circle " + super.describe() }
}
class Sq extends Base {
  side = 2
  area() { return this.side * this.side }
}
const c = new Circle("c", 2), s = new Sq("s", 42)
log(c.describe(), s.describe(), Base.count, c.kind, c.kind2)
log(c.tag("a").tag("b").tagList); c.first = "z"; log(c.tagList)
log(c instanceof Circle, c instanceof Base, s instanceof Circle, Base.create("x").describe())
log(`${c}`, String(s), c + "", JSON.stringify(s))
log(Object.keys(c), typeof Circle, Circle.name, (c as any).secret, (s as any).secret)
class Counter { #n = 0; static #made = 0; inc() { this.#n++; return this } get value() { return this.#n } }
log(new Counter().inc().inc().value)
class Temp { static from(c: number) { const t = new Temp(); t.c = c; return t } c = 0; get f() { return this.c * 9 / 5 + 32 } }
log(Temp.from(100).f)
const Anon = class { hi() { return "anon" } }
log(new Anon().hi())
class A { who() { return "A" } hello() { return "hello " + this.who() } }
class B extends A { who() { return "B" } }
class C extends B { hello() { return super.hello() + "!" } }
log(new C().hello(), new A().hello())
class Stack<T> { private items: T[] = []; push(x: T): void { this.items.push(x) } pop(): T | undefined { return this.items.pop() } get size(): number { return this.items.length } }
const st = new Stack<number>(); st.push(1); st.push(2); log(st.pop(), st.size)
class Pt { constructor(public x = 0, public y = 0) { } eq(o: Pt) { return this.x === o.x && this.y === o.y } }
log(new Pt(1, 2).eq(new Pt(1, 2)), new Pt(), new Pt(3))
try { (Circle as any)() } catch (e) { log(e instanceof TypeError) }
