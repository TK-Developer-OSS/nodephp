const s = "Hello, 世界! こんにちは"
console.log(s.length, s[7], s.charAt(8), s.at(-1), s.indexOf("世界"), s.indexOf("zz"), s.lastIndexOf("l"), s.includes("こん"))
console.log(s.slice(7), s.slice(-5, -2), s.substring(7, 0), s.substring(3), s.toUpperCase(), s.toLowerCase())
console.log("  pad ".trim() + "|", "  pad ".trimStart() + "|", "  pad ".trimEnd() + "|", "5".padStart(3, "0"), "ab".padEnd(5, "xy"), "ab".repeat(3))
console.log("a,b,,c".split(","), "abc".split(""), "a b".split(), "a,b,c".split(",", 2), "x".concat("y", 1 as any))
console.log("aXbXc".replace("X", "-"), "aXbXc".replaceAll("X", "-"), "abc".replace("b", "[$&]"), "abc".replace("b", (m) => m.toUpperCase()))
console.log("abc".startsWith("ab"), "abc".endsWith("bc"), "abc".startsWith("bc", 1), "a".charCodeAt(0), "あ".charCodeAt(0), String.fromCharCode(65, 12354))
const name = "TK", n = 3
console.log(`Hi ${name}, you have ${n * 2} items ${n > 2 ? `(many: ${n})` : ""} \${literal} \`tick\``)
console.log(`multi
line`, 'q\'uo"te', "tab\there", "uniあ\u{1F600}", "\x41")
console.log("b" > "a", "abc" < "abd", "Z" < "a", "a".localeCompare("b"))
console.log(JSON.stringify("a\"b\\c\n/日本"), "x".length, "".length, [..."héllo"].length)
console.log("abc"[5], "abc"["length"], "a-b-c".split("-").join("+"), "abc".at(5))
console.log(encodeURIComponent("a b&c=d/é!'()*"), decodeURIComponent("%E3%81%82%20b"))
