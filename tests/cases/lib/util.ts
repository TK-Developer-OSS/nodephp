export type Unused = number
export const PI2 = Math.PI * 2
export let counter = 0
export function bump(): number { return ++counter }
export class Greeter { constructor(private who: string) { } greet() { return "Hello " + this.who } }
const hidden = "h"
function helper(x: number) { return x + hidden.length }
export { helper as plusOne, hidden }
export default function main(x: number) { return helper(x) * 2 }
console.log("util loaded")
