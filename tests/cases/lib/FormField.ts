/**
 * Form System - Unified Validator, Sanitizer & Base Field
 */

export type ValidationRule = 
    | { type: 'required'; message?: string }
    | { type: 'minLength'; value: number; message?: string }
    | { type: 'maxLength'; value: number; message?: string }
    | { type: 'pattern'; value: RegExp; message?: string }
    | { type: 'email'; message?: string }
    | { type: 'numeric'; message?: string }
    | { type: 'custom'; validator: (value: any) => boolean; message: string };

export interface FieldConfig {
    name: string; label: string;
    type?: 'text'|'email'|'password'|'number'|'select'|'textarea'|'checkbox'|'radio'|'hidden';
    required?: boolean; placeholder?: string; defaultValue?: any;
    options?: { value: string; label: string }[];
    rules?: ValidationRule[]; attributes?: Record<string, string>;
}

export interface ValidationResult { valid: boolean; errors: string[]; }
export interface FieldState { value: any; errors: string[]; touched: boolean; dirty: boolean; }

// Validator
class Validator {
    static validate(v: any, rules: ValidationRule[]): ValidationResult {
        const errors: string[] = [];
        for (const r of rules) { const e = this.check(v, r); if (e) errors.push(e); }
        return { valid: errors.length === 0, errors };
    }
    private static check(v: any, r: ValidationRule): string | null {
        if (r.type === 'required') {
            if (v === undefined || v === null || v === '' || (Array.isArray(v) && v.length === 0))
                return r.message || 'このフィールドは必須です';
            return null;
        }
        if (v === undefined || v === null || v === '') return null;
        const s = String(v);
        switch (r.type) {
            case 'minLength': if (s.length < r.value) return r.message || `${r.value}文字以上で入力してください`; break;
            case 'maxLength': if (s.length > r.value) return r.message || `${r.value}文字以内で入力してください`; break;
            case 'pattern': if (!r.value.test(s)) return r.message || '形式が正しくありません'; break;
            case 'email': if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(s)) return r.message || 'メールアドレスの形式で入力してください'; break;
            case 'numeric': if (!/^\d+$/.test(s)) return r.message || '数値で入力してください'; break;
            case 'custom': if (!r.validator(v)) return r.message; break;
        }
        return null;
    }
}

// Sanitizer
class Sanitizer {
    static sanitize(v: any, t: string): any {
        if (v === undefined || v === null) return v;
        const s = String(v);
        switch (t) {
            case 'text': case 'textarea': return this.esc(s.trim());
            case 'email': return s.trim().toLowerCase();
            case 'numeric': return s.replace(/[^\d]/g, '');
            case 'alphanumeric': return s.replace(/[^a-zA-Z0-9]/g, '');
            default: return this.esc(s.trim());
        }
    }
    static esc(t: string): string {
        const m: Record<string,string> = {'&':'&','<':'<','>':'>','"':'"',"'":'&#039;'};
        return t.replace(/[&<>"']/g, c => m[c]);
    }
}

// Base Field
export abstract class FormField {
    protected config: FieldConfig;
    protected state: FieldState;

    constructor(config: FieldConfig) {
        this.config = { type: 'text', required: false, rules: [], ...config };
        this.state = { value: this.config.defaultValue ?? '', errors: [], touched: false, dirty: false };
        if (this.config.required) this.config.rules!.unshift({ type: 'required' });
    }
    setValue(v: any): this { this.state.value = Sanitizer.sanitize(v, this.config.type || 'text'); this.state.dirty = true; return this; }
    getValue(): any { return this.state.value; }
    getRawValue(): any { return this.state.value; }
    validate(): ValidationResult { const r = Validator.validate(this.state.value, this.config.rules || []); this.state.errors = r.errors; this.state.touched = true; return r; }
    isValid(): boolean { return this.validate().valid; }
    getErrors(): string[] { return this.state.errors; }
    getFirstError(): string | null { return this.state.errors[0] || null; }
    hasError(): boolean { return this.state.errors.length > 0; }
    markTouched(): this { this.state.touched = true; return this; }
    reset(): this { this.state = { value: this.config.defaultValue ?? '', errors: [], touched: false, dirty: false }; return this; }
    abstract render(): string;

    protected attrs(): string {
        const a = [`name="${this.config.name}"`,`id="${this.config.name}"`];
        if (this.config.placeholder) a.push(`placeholder="${Sanitizer.esc(this.config.placeholder)}"`);
        if (this.config.required) a.push('required');
        if (this.config.attributes) for (const [k,v] of Object.entries(this.config.attributes)) a.push(`${k}="${Sanitizer.esc(v)}"`);
        const c = ['form-field']; if (this.hasError()) c.push('has-error'); else if (this.state.touched) c.push('valid');
        a.push(`class="${c.join(' ')}"`);
        return a.join(' ');
    }
    protected label(): string { return `<label for="${this.config.name}" class="form-label">${this.config.label}${this.config.required?'<span class="required" aria-hidden="true">*</span>':''}</label>`; }
    protected errors(): string { if (!this.hasError() || !this.state.touched) return ''; return `<div class="form-errors">${this.state.errors.map(e=>`<span class="error">${e}</span>`).join('')}</div>`; }
    getName(): string { return this.config.name; }
    getConfig(): FieldConfig { return {...this.config}; }
    getState(): FieldState { return {...this.state}; }
}
// ============================================
// Concrete Field Classes
// ============================================

export class TextField extends FormField {
    render(): string { return `<div class="form-group">${this.label()}<input type="text" value="${Sanitizer.esc(String(this.state.value))}" ${this.attrs()}/>${this.errors()}</div>`; }
}

export class EmailField extends FormField {
    constructor(config: FieldConfig) { super({...config, type: 'email', rules: [{type:'email'}, ...(config.rules||[])]}) }
    render(): string { return `<div class="form-group">${this.label()}<input type="email" value="${Sanitizer.esc(String(this.state.value))}" ${this.attrs()}/>${this.errors()}</div>`; }
}

export class PasswordField extends FormField {
    constructor(config: FieldConfig) { super({...config, type: 'password', rules: [{type:'minLength',value:8,message:'パスワードは8文字以上で入力してください'}, ...(config.rules||[])]}) }
    render(): string { return `<div class="form-group">${this.label()}<input type="password" value="${Sanitizer.esc(String(this.state.value))}" ${this.attrs()}/>${this.errors()}<div class="form-hint">8文字以上</div></div>`; }
}

export class NumberField extends FormField {
    constructor(config: FieldConfig) { super({...config, type: 'number', rules: [{type:'numeric'}, ...(config.rules||[])]}) }
    render(): string { return `<div class="form-group">${this.label()}<input type="number" value="${Sanitizer.esc(String(this.state.value))}" ${this.attrs()}/>${this.errors()}</div>`; }
}

export class SelectField extends FormField {
    constructor(config: FieldConfig) { if (!config.options?.length) throw new Error('SelectField requires options'); super({...config, type:'select'}); }
    render(): string { const o = this.config.options!.map(x => `<option value="${Sanitizer.esc(x.value)}"${this.state.value===x.value?' selected':''}>${Sanitizer.esc(x.label)}</option>`).join(''); return `<div class="form-group">${this.label()}<select ${this.attrs()}><option value="">選択してください</option>${o}</select>${this.errors()}</div>`; }
}

export class TextareaField extends FormField {
    constructor(config: FieldConfig) { super({...config, type:'textarea'}); }
    render(): string { return `<div class="form-group">${this.label()}<textarea ${this.attrs()}>${Sanitizer.esc(String(this.state.value))}</textarea>${this.errors()}</div>`; }
}

export class CheckboxField extends FormField {
    constructor(config: FieldConfig) { super({...config, type:'checkbox', defaultValue: config.defaultValue??false}); }
    setValue(v: any): this { this.state.value = Boolean(v); this.state.dirty = true; return this; }
    render(): string { const c = this.state.value?'checked':''; return `<div class="form-group form-checkbox"><label class="checkbox-label"><input type="checkbox" value="1" ${c} ${this.attrs()}/><span class="checkbox-text">${this.config.label}</span></label>${this.errors()}</div>`; }
}

export class RadioField extends FormField {
    constructor(config: FieldConfig) { if (!config.options?.length) throw new Error('RadioField requires options'); super({...config, type:'radio'}); }
    render(): string { const i = this.config.options!.map(x => `<label class="radio-option"><input type="radio" name="${this.config.name}" value="${Sanitizer.esc(x.value)}"${this.state.value===x.value?' checked':''} ${this.attrs()}/><span class="radio-text">${Sanitizer.esc(x.label)}</span></label>`).join(''); return `<div class="form-group">${this.label()}<div class="radio-group" role="radiogroup" aria-label="${this.config.label}">${i}</div>${this.errors()}</div>`; }
}

export class HiddenField extends FormField {
    constructor(config: FieldConfig) { super({...config, type:'hidden'}); }
    render(): string { return `<input type="hidden" name="${this.config.name}" value="${Sanitizer.esc(String(this.state.value))}"/>`; }
}

// Factory
export function createField(config: FieldConfig): FormField {
    switch (config.type) {
        case 'email': return new EmailField(config);
        case 'password': return new PasswordField(config);
        case 'number': return new NumberField(config);
        case 'select': return new SelectField(config);
        case 'textarea': return new TextareaField(config);
        case 'checkbox': return new CheckboxField(config);
        case 'radio': return new RadioField(config);
        case 'hidden': return new HiddenField(config);
        default: return new TextField(config);
    }
}