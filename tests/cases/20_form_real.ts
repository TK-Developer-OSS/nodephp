// 既存の sitepress の Form 系 TS(FormField.ts / FormContainer.ts)をそのまま読み込んで動かす
import { createMemberForm, createLoginForm, FormContainer } from "./lib/FormContainer.ts"
import { createField, TextField } from "./lib/FormField.ts"

const login = createLoginForm({ action: "/login" })
console.log(login.getFieldNames().join(","), login.getFieldCount())
console.log(login.validate().errors.join(" | "))
login.setValues({ email: "  USER@Example.com ", password: "secret123", remember: 1 })
console.log(JSON.stringify(login.getValues()), login.validate().valid)
console.log(login.render())

const member = createMemberForm()
member.setValues({ username: "ab", email: "bad", password: "short", age: "abc", gender: "male", prefecture: "kyoto", bio: "<script>" })
const r = member.touchAll().validate()
console.log(r.valid, r.errors.length)
for (const e of r.errors) console.log(" -", e)
console.log(JSON.stringify(member.getFirstErrors()))
console.log(member.renderField("username"))
console.log(member.renderField("gender").length, member.getField("bio")!.getValue())
const f = createField({ name: "n", label: "L", type: "number", required: true })
console.log(f instanceof TextField, f.setValue("12a").getValue(), f.isValid(), f.getState())
const fc = new FormContainer().addField({ name: "t", label: "T" }).setValue("t", " x ").reset()
console.log(fc.getValue("t") === "", fc.isSubmitted())
