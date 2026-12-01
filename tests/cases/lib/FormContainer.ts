/**
 * Form System - FormContainer (Core)
 * フォームコンテナ：フィールドをスタック管理、一括バリデーション、送信処理
 */

import { FormField, type FieldConfig, createField } from './FormField.ts';

export interface FormConfig {
    action?: string; method?: 'GET'|'POST';
    enctype?: 'application/x-www-form-urlencoded'|'multipart/form-data';
    onSubmit?: (data: Record<string,any>) => Promise<void>|void;
    onError?: (errors: Record<string,string[]>) => void;
    attributes?: Record<string,string>;
}
export interface FormData { [k:string]: any; }
export interface FormErrors { [k:string]: string[]; }

export class FormContainer {
    private fields: Map<string, FormField> = new Map();
    private config: FormConfig;
    private submitted = false;
    private submitting = false;

    constructor(config: FormConfig = {}) {
        this.config = { method: 'POST', enctype: 'application/x-www-form-urlencoded', ...config };
    }

    addField(config: FieldConfig): this { this.fields.set(config.name, createField(config)); return this; }
    getField(name: string): FormField|undefined { return this.fields.get(name); }
    removeField(name: string): this { this.fields.delete(name); return this; }
    addFields(configs: FieldConfig[]): this { configs.forEach(c=>this.addField(c)); return this; }

    setValue(name: string, v: any): this { this.fields.get(name)?.setValue(v); return this; }
    setValues(v: FormData): this { Object.entries(v).forEach(([n,val])=>this.setValue(n,val)); return this; }
    getValue(name: string): any { return this.fields.get(name)?.getValue(); }
    getValues(): FormData { const d:FormData={}; this.fields.forEach((f,n)=>d[n]=f.getValue()); return d; }
    getRawValues(): FormData { const d:FormData={}; this.fields.forEach((f,n)=>d[n]=f.getRawValue()); return d; }

    validate(): {valid:boolean; errors:string[]} {
        let ok=true; const errs:string[]=[];
        this.fields.forEach(f=>{ const r=f.validate(); if(!r.valid){ok=false; errs.push(...r.errors.map(e=>`[${f.getConfig().label}] ${e}`));} });
        return {valid:ok, errors:errs};
    }
    getErrors(): FormErrors { const e:FormErrors={}; this.fields.forEach((f,n)=>{if(f.hasError())e[n]=f.getErrors();}); return e; }
    getFirstErrors(): Record<string,string> { const e:Record<string,string>={}; this.fields.forEach((f,n)=>{const x=f.getFirstError(); if(x)e[n]=x;}); return e; }
    hasError(n:string): boolean { return this.fields.get(n)?.hasError()??false; }
    touchAll(): this { this.fields.forEach(f=>f.markTouched()); return this; }
    reset(): this { this.fields.forEach(f=>f.reset()); this.submitted=false; return this; }
    isSubmitted(): boolean { return this.submitted; }
    isSubmitting(): boolean { return this.submitting; }

    render(): string {
        const html = Array.from(this.fields.values()).map(f=>f.render()).join('\n');
        const a = [`action="${this.config.action||''}"`,`method="${this.config.method}"`,`enctype="${this.config.enctype}"`,'novalidate'];
        if(this.config.attributes) Object.entries(this.config.attributes).forEach(([k,v])=>a.push(`${k}="${v}"`));
        return `<form ${a.join(' ')}>${html}</form>`;
    }
    renderFields(): string { return Array.from(this.fields.values()).map(f=>f.render()).join('\n'); }
    renderField(name: string): string { return this.fields.get(name)?.render()||''; }

    async handleSubmit(e?: Event): Promise<void> {
        if(e) e.preventDefault(); if(this.submitting) return;
        this.submitting=true; this.touchAll();
        const r=this.validate();
        if(!r.valid){ this.submitting=false; this.config.onError?.(this.getErrors()); return; }
        this.submitted=true; const d=this.getValues();
        try{ await this.config.onSubmit?.(d); }catch(e){ console.error(e); }finally{ this.submitting=false; }
    }
    setServerErrors(errs: FormErrors): this { Object.entries(errs).forEach(([n,ms])=>{const f=this.fields.get(n); if(f){f.markTouched(); (f as any).state.errors=ms;}}); return this; }
    getFieldNames(): string[] { return Array.from(this.fields.keys()); }
    getFieldCount(): number { return this.fields.size; }
}
// ============================================
// Preset Forms
// ============================================

export function createMemberForm(config: Partial<FormConfig> = {}): FormContainer {
    return new FormContainer({ ...config, onSubmit: async (d)=>console.log('Member:',d) }).addFields([
        { name: 'username', label: 'ユーザー名', type: 'text', required: true, placeholder: '英数字3-20文字', rules: [
            { type: 'minLength', value: 3 }, { type: 'maxLength', value: 20 },
            { type: 'pattern', value: /^[a-zA-Z0-9]+$/, message: '英数字のみ使用可能です' }
        ]},
        { name: 'email', label: 'メールアドレス', type: 'email', required: true, placeholder: 'example@domain.com' },
        { name: 'password', label: 'パスワード', type: 'password', required: true },
        { name: 'passwordConfirm', label: 'パスワード確認', type: 'password', required: true, rules: [
            { type: 'custom', validator: (v) => v === '', message: 'パスワードを入力してください' }
        ]},
        { name: 'age', label: '年齢', type: 'number', required: true, placeholder: '20', rules: [
            { type: 'custom', validator: (v) => { const n=parseInt(v); return n>=13&&n<=120; }, message: '13歳以上120歳以下で入力してください' }
        ]},
        { name: 'gender', label: '性別', type: 'radio', required: true, options: [
            { value: 'male', label: '男性' }, { value: 'female', label: '女性' }, { value: 'other', label: 'その他' }
        ]},
        { name: 'prefecture', label: '都道府県', type: 'select', required: true, options: [
            { value: '', label: '選択してください' }, { value: 'tokyo', label: '東京都' },
            { value: 'osaka', label: '大阪府' }, { value: 'kyoto', label: '京都府' },
            { value: 'hokkaido', label: '北海道' }, { value: 'fukuoka', label: '福岡県' }
        ]},
        { name: 'bio', label: '自己紹介', type: 'textarea', required: false, placeholder: '簡単な自己紹介', rules: [
            { type: 'maxLength', value: 500 }
        ]},
        { name: 'terms', label: '利用規約に同意する', type: 'checkbox', required: true }
    ]);
}

export function createLoginForm(config: Partial<FormConfig> = {}): FormContainer {
    return new FormContainer({ ...config, onSubmit: async (d)=>console.log('Login:',d) }).addFields([
        { name: 'email', label: 'メールアドレス', type: 'email', required: true, placeholder: 'example@domain.com' },
        { name: 'password', label: 'パスワード', type: 'password', required: true },
        { name: 'remember', label: 'ログイン状態を保持', type: 'checkbox', required: false }
    ]);
}

export function createContactForm(config: Partial<FormConfig> = {}): FormContainer {
    return new FormContainer({ ...config, onSubmit: async (d)=>console.log('Contact:',d) }).addFields([
        { name: 'name', label: 'お名前', type: 'text', required: true, placeholder: '山田 太郎' },
        { name: 'email', label: 'メールアドレス', type: 'email', required: true, placeholder: 'example@domain.com' },
        { name: 'subject', label: '件名', type: 'select', required: true, options: [
            { value: '', label: '選択してください' }, { value: 'inquiry', label: 'お問い合わせ' },
            { value: 'bug', label: '不具合報告' }, { value: 'feature', label: '機能要望' }, { value: 'other', label: 'その他' }
        ]},
        { name: 'message', label: 'メッセージ', type: 'textarea', required: true, placeholder: '詳細をご記入ください', rules: [
            { type: 'minLength', value: 10 }, { type: 'maxLength', value: 2000 }
        ]}
    ]);
}