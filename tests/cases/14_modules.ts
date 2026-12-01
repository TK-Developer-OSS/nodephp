import main, { PI2, bump, Greeter, plusOne, hidden as h, type Unused } from "./lib/util.ts"
import * as util from "./lib/util.ts"
import Thing, { fromOther } from "./lib/other.ts"
console.log(Math.round(PI2), bump(), bump(), new Greeter("TK").greet(), plusOne(1), h, main(1))
console.log(fromOther, new Thing().n, typeof util.bump, util.hidden, Object.keys(util).sort().join(","))
