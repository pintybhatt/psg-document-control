import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import en from '../../resources/js/localization/en.js';
import lo from '../../resources/js/localization/lo.js';
import NumberingManagement from '../../resources/js/components/NumberingManagement.vue';
import AdministrationPage from '../../resources/js/pages/AdministrationPage.vue';
import LanguageSwitcher from '../../resources/js/components/LanguageSwitcher.vue';
import { createLocalization } from '../../resources/js/localization/index.js';
import { settle, swalConfirm, swalPopup, swalText } from './swal.js';

const endpoint = '/numbering-series';
const scope = { scope_key: 'site:7', scope_type: 'site', company_id: 4, site_id: 7, permissions: ['numbering.view', 'numbering.manage'] };
const registers = [{ id: 11, register_key: 'outgoing', active: true }, { id: 12, register_key: 'incoming', active: true }];
const configuration = { id: 5, version: 1, prefix: 'EXAMPLE/OUT', padding: 6, active: true, effective_at: '2026-10-26T00:00:00Z', created_by: 2, change_reason: 'Initial configuration' };
const series = { id: 1, register_id: 11, register_key: 'outgoing', purpose: 'internal_register', reset_policy: 'annual', effective: true, configuration };
const descriptors = Object.getOwnPropertyDescriptors(HTMLDialogElement.prototype);
enableAutoUnmount(afterEach);
beforeEach(() => localStorage.clear());
afterEach(() => { document.body.replaceChildren(); vi.unstubAllGlobals(); });
beforeAll(() => Object.defineProperties(HTMLDialogElement.prototype, {
    showModal: { configurable: true, value() { this.setAttribute('open', ''); } },
    close: { configurable: true, value() { if (this.open) { this.removeAttribute('open'); this.dispatchEvent(new Event('close')); } } },
}));
afterAll(() => {
    for (const name of ['showModal', 'close']) {
        if (descriptors[name]) { Object.defineProperty(HTMLDialogElement.prototype, name, descriptors[name]); }
        else { delete HTMLDialogElement.prototype[name]; }
    }
});
function response(data, status = 200) { return { ok: status < 400, status, json: async () => structuredClone(data) }; }
function server({ rows = [series], error = null, registerRows = registers, history = [configuration], previewNumber = null, ambiguous = false, withoutSeries = false, letterTypes = [{ id: 32, scope_id: 9, code: 'LTR', name_en: 'Letter', name_lo: 'ຈົດໝາຍ' }] } = {}) {
    const state = structuredClone(rows);
    let policy = null;
    const correspondencePolicies = {};
    const fetch = vi.fn(async (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        const method = options.method ?? 'GET';
        if (path === '/contexts') { return response({ data: [{ ...scope, company: { name_en: 'Example Company', name_lo: 'ບໍລິສັດຕົວຢ່າງ' }, site: { name_en: 'Example Site', name_lo: 'ສະຖານທີ່ຕົວຢ່າງ' } }] }); }
        if (path.endsWith('/xppl/activate')) { const kind = JSON.parse(options.body).register_kind; if (kind) { correspondencePolicies[kind] = { activated_by: 2 }; } else { policy = { activated_by: 2 }; } return response({ policy_available: true, policy, correspondence_policies: correspondencePolicies, departments: [], types: [], series: [], history: [], mappings: [] }); }
        if (path.endsWith('/xppl/options')) { return response({ policy_available: true, policy, correspondence_policies: correspondencePolicies, departments: [{ id: 21, site_id: 7, code: 'ADM', name_en: 'Administration', name_lo: 'ບໍລິຫານ' }, { id: 22, site_id: 8, code: 'ENG', name_en: 'Engineering', name_lo: 'ວິສະວະກຳ' }], types: [{ id: 31, site_id: 7, scope_id: 8, code: 'SOP', name_en: 'Procedure', name_lo: 'ລະບຽບ' }, ...letterTypes], series: withoutSeries ? [] : [{ id: 1, site_id: 7, scope_id: 8, register: 'controlled', purpose: 'internal_register' }, { id: 2, site_id: 8, scope_id: 9, register: 'outgoing', purpose: 'official_outgoing' }], history: [] }); }
        if (/\/xppl\/(review|confirm)$/.test(path)) { if (JSON.parse(options.body).format === 'xppl_letter') { return response({ preview: 'XPPL-ENG-LTR-26-0043', format: 'xppl_letter', next_sequence: 43, historical_maximum: 42, ambiguous, collision_count: 0, token: 'letter-token' }); } return response({ prefix: 'XPPL-ADM-SOP', format: 'xppl_controlled', preview: 'XPPL-ADM-SOP-0043', historical_maximum: 42, next_sequence: 43, ambiguous, collision_count: 0, token: 'review-token' }); }
        if (method === 'GET' && path === endpoint) { return response({ data: state, meta: { total: state.length } }); }
        if (method === 'GET' && path.endsWith('/registers')) { return response({ data: registerRows }); }
        if (method === 'GET' && path.endsWith('/history')) { return response({ data: history, total: history.length }); }
        if (path.endsWith('/preview')) {
            const body = JSON.parse(options.body);
            if (body.series_id) { return response({ number: 'EXAMPLE/OUT/2026/000008' }); }
            return response({ number: previewNumber ?? `${body.prefix}/${body.year}/${'1'.padStart(body.padding, '0')}` });
        }
        if (error) { return response(error.body, error.status); }
        const body = JSON.parse(options.body);
        if (method === 'POST') { state.push({ ...series, id: 2, ...body, configuration: { ...configuration, ...body } }); }
        if (method === 'PATCH') { state[0].configuration = { ...configuration, ...body, version: 2 }; }
        return response({ data: state[0] }, method === 'POST' ? 201 : 200);
    });
    vi.stubGlobal('fetch', fetch);
    return fetch;
}
async function render(currentScope = scope) {
    const wrapper = mount({
        components: { NumberingManagement, LanguageSwitcher },
        props: { scope: Object },
        setup: () => ({ endpoint }),
        template: '<div id="dcms-app"><LanguageSwitcher /><NumberingManagement :scope="scope" :endpoint="endpoint" csrf-token="sample-csrf" /></div>',
    }, { props: { scope: structuredClone(currentScope) }, attachTo: document.body, global: { plugins: [createLocalization()] } });
    await flushPromises();
    return wrapper;
}
function button(wrapper, text) { const result = wrapper.findAll('button').find(item => item.text() === text); expect(result, text).toBeDefined(); return result; }
function control(wrapper, text) {
    const label = wrapper.findAll('label').find(item => item.text().replace('(required)', '').replace('*', '').trim() === text);
    expect(label, text).toBeDefined();
    return wrapper.get(`#${label.attributes('for')}`);
}
async function expand(wrapper, selector) { wrapper.get(selector).element.open = true; await wrapper.get(selector).trigger('toggle'); }
async function confirmSave(wrapper) {
    await wrapper.get('form').trigger('submit');
    await flushPromises();
    await swalConfirm();
    await flushPromises();
}

describe('numbering administration', () => {
    it.each(['incoming', 'outgoing'])('activates %s only after its explicit company-level confirmation', async kind => {
        const fetch = server({ withoutSeries: true });
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4' });
        const panel = wrapper.get(`section[aria-labelledby="xppl-policy-${kind}"]`);
        expect(panel.text()).toContain(en.rbacInactive);
        expect(panel.find('[data-numbering-policy-formats]').exists()).toBe(false);
        expect(button(panel, en[`numberingPolicyActivate-${kind}`]).element.disabled).toBe(true);
        expect(fetch.mock.calls.some(([url]) => url.endsWith('/xppl/activate'))).toBe(false);
        await control(panel, en[`numberingPolicyConfirm-${kind}`]).setValue(true);
        await button(panel, en[`numberingPolicyActivate-${kind}`]).trigger('click'); await flushPromises();
        const calls = fetch.mock.calls.filter(([url]) => url.endsWith('/xppl/activate'));
        expect(calls).toHaveLength(1);
        expect(JSON.parse(calls[0][1].body)).toEqual({ scope_type: 'company', company_id: 4, site_id: null, confirm: true, register_kind: kind });
        expect(panel.text()).toContain(en.rbacActive);
        expect(panel.get('[data-numbering-policy-formats]').text()).toContain(kind === 'incoming' ? 'XPPL-IN-YYYY-NNNN' : 'XPPL-OUT-YYYY-NNNN');
        expect(wrapper.get('section[aria-labelledby="xppl-policy-title"]').text()).toContain(en.rbacInactive);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(panel.text()).toContain(lo[`numberingPolicy-${kind}`]);
        expect(panel.text()).toContain(lo.rbacActive);
    });
    it('activates company-wide numbering once only after confirmation with bilingual status', async () => {
        const fetch = server({ withoutSeries: true });
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4' });
        const policyPanel = wrapper.get('section[aria-labelledby="xppl-policy-title"]');
        expect(policyPanel.text()).toContain(en.rbacInactive);
        const activate = button(wrapper, en.numberingPolicyActivate);
        expect(activate.element.disabled).toBe(true);
        expect(fetch.mock.calls.some(([url]) => url.endsWith('/xppl/activate'))).toBe(false);
        await control(wrapper, en.numberingPolicyConfirm).setValue(true);
        await activate.trigger('click'); await flushPromises();
        const calls = fetch.mock.calls.filter(([url]) => url.endsWith('/xppl/activate'));
        expect(calls).toHaveLength(1);
        expect(JSON.parse(calls[0][1].body)).toEqual({ scope_type: 'company', company_id: 4, site_id: null, confirm: true });
        expect(policyPanel.text()).toContain(en.rbacActive);
        expect(wrapper.findAll('button').some(item => item.text() === en.numberingPolicyActivate)).toBe(false);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(policyPanel.text()).toContain(lo.numberingPolicyStatus);
        expect(policyPanel.text()).toContain(lo.rbacActive);
    });
    it('shows bilingual policy guidance with number series available and technical setup collapsed', async () => {
        const fetch = server();
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4' });
        expect(wrapper.get('[data-numbering-context]').text()).toBe(en.adminNumberPolicyHelp);
        expect(wrapper.find('[data-numbering-policy-formats]').exists()).toBe(false);
        expect(wrapper.text()).toContain('Document numbers are generated automatically');
        expect(wrapper.get('[data-numbering-advanced]').element.open).toBe(false);
        expect(wrapper.get('[data-numbering-legacy]').element.open).toBe(true);
        expect(wrapper.get('[data-numbering-legacy] > summary').text()).toBe('Number series');
        expect(wrapper.get('[data-numbering-legacy]').findAll('button').some(item => item.text() === en.numberingCreate)).toBe(true);
        expect(wrapper.findAll('label').some(item => item.text().includes(en.numberingXpplSeries))).toBe(false);
        await expand(wrapper, '[data-numbering-advanced]');
        expect(wrapper.findAll('label').some(item => item.text().includes(en.numberingSetupType))).toBe(true);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.text()).toContain(lo.numberingAutomaticHelp);
        expect(wrapper.get('[data-numbering-advanced] > summary').text()).toBe(lo.numberingAdvancedDetails);
        expect(wrapper.get('[data-numbering-legacy] > summary').text()).toBe(lo.numberingLegacySettings);
        expect(fetch.mock.calls.every(([, options]) => !options.method || options.method === 'GET')).toBe(true);
    });

    it('shows only letter settings and sends the existing LTR type without changing any configuration', async () => {
        const fetch = server();
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4' });
        await expand(wrapper, '[data-numbering-advanced]');
        await control(wrapper, en.numberingSetupType).setValue('xppl_letter');
        const series = control(wrapper, en.numberingXpplSeries);
        expect(series.find('option[value="1"]').exists()).toBe(false);
        await series.setValue(2);
        expect(wrapper.findAll('label').some(item => item.text() === en.numberingXpplType)).toBe(false);
        await control(wrapper, en.numberingXpplDepartment).setValue(22);
        await button(wrapper, en.numberingXpplReview).trigger('click'); await flushPromises();
        expect(wrapper.text()).toContain('XPPL-ENG-LTR-26-0043');
        expect(wrapper.text()).not.toContain('XPPL-ENG-LTR-26-0043-R00');
        const [, options] = fetch.mock.calls.find(([url]) => url.endsWith('/xppl/review'));
        expect(JSON.parse(options.body)).toMatchObject({ series_id: 2, department_id: 22, type_id: 32, format: 'xppl_letter' });
        expect(fetch.mock.calls.some(([url]) => url.endsWith('/xppl/confirm'))).toBe(false);
        await control(wrapper, en.numberingSetupType).setValue('xppl_controlled');
        expect(wrapper.text()).not.toContain('XPPL-ENG-LTR-26-0043');
        expect(wrapper.findAll('label').some(item => item.text() === en.numberingXpplSeries)).toBe(false);
    });

    it.each([{ letterTypes: [] }, { letterTypes: [{ id: 32, scope_id: 9, code: 'LTR' }, { id: 33, scope_id: 9, code: 'LTR' }] }])('keeps letter review unavailable without a unique LTR master entry (%j)', async ({ letterTypes }) => {
        server({ letterTypes });
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4' });
        await expand(wrapper, '[data-numbering-advanced]');
        await control(wrapper, en.numberingSetupType).setValue('xppl_letter');
        await control(wrapper, en.numberingXpplSeries).setValue(2);
        await control(wrapper, en.numberingXpplDepartment).setValue(22);
        expect(wrapper.text()).toContain(en.numberingLetterTypeMissing);
        expect(button(wrapper, en.numberingXpplReview).element.disabled).toBe(true);
    });

    it('keeps preview access read-only and closes setup when the company context changes', async () => {
        const fetch = server();
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4', permissions: ['numbering.view'] });
        await expand(wrapper, '[data-numbering-advanced]');
        await control(wrapper, en.numberingSetupType).setValue('xppl_controlled');
        await control(wrapper, en.numberingXpplDepartment).setValue(21);
        await control(wrapper, en.numberingXpplType).setValue(31);
        await button(wrapper, en.numberingXpplReview).trigger('click'); await flushPromises();
        expect(wrapper.text()).toContain('XPPL-ADM-SOP-0043-R00');
        expect(wrapper.findAll('button').some(item => item.text() === en.numberingXpplConfirm)).toBe(false);
        expect(wrapper.findAll('input[type="checkbox"]')).toHaveLength(0);
        await wrapper.setProps({ scope: { ...scope, scope_type: 'company', company_id: 5, site_id: null, scope_key: 'company:5', permissions: ['numbering.view'] } });
        await flushPromises();
        expect(wrapper.get('[data-numbering-advanced]').element.open).toBe(false);
        expect(wrapper.text()).not.toContain('XPPL-ADM-SOP-0043-R00');
        expect(fetch.mock.calls.some(([url]) => url.endsWith('/xppl/confirm'))).toBe(false);
    });

    it('integrates independently of roles and master-data administration and translates numbering terminology', async () => {
        server();
        const wrapper = mount(AdministrationPage, { props: { endpoints: { contexts: '/contexts', numbering: endpoint }, csrfToken: 'sample-csrf' }, global: { plugins: [createLocalization()] } });
        await flushPromises();
        expect(wrapper.text()).toContain('Document numbering');
        expect(wrapper.text()).not.toContain('Create role');
        expect(wrapper.text()).not.toContain('Document Master Data');
        wrapper.unmount();
        const bilingual = await render();
        await bilingual.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(bilingual.text()).toContain('ການອອກເລກເອກະສານ');
        expect(bilingual.text()).toContain('ເລກທະບຽນພາຍໃນ');
        expect(bilingual.text()).toContain('ເລີ່ມເລກໃໝ່ປະຈຳປີ');
    });

    it('previews a format with an explicit year without creating a series or sending a sequence', async () => {
        const fetch = server({ rows: [] });
        const wrapper = await render();
        await expand(wrapper, '[data-numbering-legacy]');
        expect(wrapper.text()).toContain('No records to display.');
        await button(wrapper, 'Create numbering series').trigger('click');
        await control(wrapper, 'Prefix').setValue('EXAMPLE/DOC');
        await control(wrapper, 'Minimum number of digits (1–12)').setValue('4');
        await control(wrapper, 'Preview year').setValue('2027');
        await button(wrapper, 'Preview format without allocation').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('EXAMPLE/DOC/2027/0001');
        const calls = fetch.mock.calls.filter(([, options]) => options.method === 'POST');
        expect(calls).toHaveLength(1);
        expect(calls[0][0]).toBe(`${endpoint}/preview`);
        expect(JSON.parse(calls[0][1].body)).toEqual({ scope_type: 'site', company_id: 4, site_id: 7, prefix: 'EXAMPLE/DOC', padding: 4, year: 2027, reset_policy: 'annual' });
        await control(wrapper, 'Prefix').setValue('CHANGED');
        expect(wrapper.text()).not.toContain('EXAMPLE/DOC/2027/0001');
    });

    it('previews the saved series counter independently of unsaved format edits', async () => {
        const fetch = server();
        const wrapper = await render();
        await expand(wrapper, '[data-numbering-legacy]');
        await button(wrapper, 'Edit').trigger('click');
        await control(wrapper, 'Prefix').setValue('UNSAVED');
        await button(wrapper, en.numberingNextPreview).trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('EXAMPLE/OUT/2026/000008');
        const [, options] = fetch.mock.calls.find(([url]) => url.endsWith('/preview'));
        expect(JSON.parse(options.body)).toEqual({ scope_type: 'site', company_id: 4, site_id: 7, series_id: 1 });
        expect(wrapper.text()).toContain('does not reserve a number');
    });

    it('requires an explicit reviewed baseline confirmation without a legacy series and translates XPPL controls', async () => {
        const fetch = server({ withoutSeries: true });
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4' });
        await expand(wrapper, '[data-numbering-advanced]');
        await control(wrapper, 'Numbering type').setValue('xppl_controlled');
        await control(wrapper, 'Originating department').setValue('21');
        await control(wrapper, 'Document type').setValue('31');
        await button(wrapper, 'Check existing numbers and preview').trigger('click');
        await flushPromises();
        expect(wrapper.text()).toContain('XPPL-ADM-SOP-0043-R00');
        const confirm = button(wrapper, 'Confirm numbering setup');
        expect(confirm.element.disabled).toBe(true);
        await control(wrapper, 'I have reviewed the existing numbers and approve this setup and starting value.').setValue(true);
        await confirm.trigger('click');
        await flushPromises();
        const [, options] = fetch.mock.calls.find(([url]) => url.endsWith('/xppl/confirm'));
        expect(JSON.parse(options.body)).not.toHaveProperty('series_id');
        expect(JSON.parse(options.body)).toMatchObject({ token: 'review-token', next_sequence: 43, confirm: true, format: 'xppl_controlled', department_id: 21, type_id: 31 });
        expect(confirm.element.disabled).toBe(true);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.text()).toContain(lo.numberingAdvanced);
    });

    it('blocks ambiguous mappings and clears a reconciliation when its master selection changes', async () => {
        server({ ambiguous: true });
        const wrapper = await render({ ...scope, scope_type: 'company', site_id: null, scope_key: 'company:4' });
        await expand(wrapper, '[data-numbering-advanced]');
        await control(wrapper, 'Numbering type').setValue('xppl_controlled');
        await control(wrapper, 'Originating department').setValue('21');
        await control(wrapper, 'Document type').setValue('31');
        await button(wrapper, 'Check existing numbers and preview').trigger('click');
        await flushPromises();
        expect(button(wrapper, 'Confirm numbering setup').element.disabled).toBe(true);
        expect(control(wrapper, 'I have reviewed the existing numbers and approve this setup and starting value.').element.disabled).toBe(true);
        await control(wrapper, 'Document type').setValue('');
        expect(wrapper.text()).not.toContain('XPPL-ADM-SOP-0043-R00');
    });

    it('creates a continuous official series only after confirmation with scope and CSRF', async () => {
        const fetch = server({ rows: [] });
        const wrapper = await render();
        await expand(wrapper, '[data-numbering-legacy]');
        await button(wrapper, 'Create numbering series').trigger('click');
        await control(wrapper, 'Register').setValue(11);
        await control(wrapper, 'Numbering purpose').setValue('official_outgoing');
        await control(wrapper, 'Reset policy').setValue('continuous');
        await control(wrapper, 'Prefix').setValue('EXAMPLE/OFFICIAL');
        await wrapper.get('form').trigger('submit');
        await flushPromises();
        await settle();
        expect(swalPopup()).not.toBeNull();
        expect(fetch.mock.calls.some(([url, options]) => url === endpoint && options.method === 'POST')).toBe(false);
        await swalConfirm();
        await flushPromises();
        const [, options] = fetch.mock.calls.find(([url, options]) => url === endpoint && options.method === 'POST');
        expect(options.headers['X-CSRF-TOKEN']).toBe('sample-csrf');
        expect(options.credentials).toBe('same-origin');
        expect(JSON.parse(options.body)).toMatchObject({ register_id: 11, purpose: 'official_outgoing', reset_policy: 'continuous', prefix: 'EXAMPLE/OFFICIAL', company_id: 4, site_id: 7 });
        await settle();
        expect(swalText()).toContain('No number was allocated.');
    });

    it('locks permanent identity fields while allowing audited formatting and inactive-state edits', async () => {
        const fetch = server();
        const wrapper = await render();
        await expand(wrapper, '[data-numbering-legacy]');
        await button(wrapper, 'Edit').trigger('click');
        for (const name of ['Register', 'Numbering purpose', 'Reset policy']) { expect(control(wrapper, name).element.disabled).toBe(true); }
        await control(wrapper, 'Prefix').setValue('EXAMPLE/NEW');
        await control(wrapper, 'Active').setValue(false);
        await control(wrapper, 'Reason for change (optional)').setValue('Deactivate configuration');
        await confirmSave(wrapper);
        const [, options] = fetch.mock.calls.find(([, options]) => options.method === 'PATCH');
        expect(JSON.parse(options.body)).toMatchObject({ prefix: 'EXAMPLE/NEW', active: false, change_reason: 'Deactivate configuration' });
        expect(JSON.parse(options.body)).not.toHaveProperty('reset_policy');
        expect(JSON.parse(options.body)).not.toHaveProperty('counter');
        expect(wrapper.text()).toContain('Inactive');
    });

    it('keeps history read-only and safely renders untrusted change reasons', async () => {
        server({ history: [{ ...configuration, effective_at: '2026-10-26T18:35:00Z', change_reason: '<img src=x onerror=alert(1)>' }] });
        const wrapper = await render({ ...scope, permissions: ['numbering.view'] });
        await expand(wrapper, '[data-numbering-legacy]');
        expect(wrapper.text()).not.toContain('Create numbering series');
        await button(wrapper, 'Configuration history').trigger('click');
        await flushPromises();
        expect(wrapper.get('section[aria-labelledby="numbering-history"]').text()).toContain('<img src=x onerror=alert(1)>');
        expect(wrapper.find('img').exists()).toBe(false);
        expect(wrapper.get('section[aria-labelledby="numbering-history"]').text()).toContain('27/10/2026, 01:35');
        expect(wrapper.text()).not.toMatch(/\bUTC\b/);
        await button(wrapper, 'Details').trigger('click');
        expect(control(wrapper, 'Prefix').element.readOnly).toBe(true);
        expect(wrapper.find('button[type="submit"]').exists()).toBe(false);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.text()).toContain('27/10/2026, 01:35');
        expect(wrapper.text()).not.toMatch(/\bUTC\b/);
    });

    it('marks inactive-register configurations unavailable and disables official numbering for incoming registers', async () => {
        server({ rows: [{ ...series, effective: false }], registerRows: registers.map(row => ({ ...row, active: row.id !== 11 })) });
        const wrapper = await render();
        await expand(wrapper, '[data-numbering-legacy]');
        expect(wrapper.text()).toContain('Active, unavailable');
        await button(wrapper, 'Create numbering series').trigger('click');
        await control(wrapper, 'Register').setValue(12);
        const purpose = control(wrapper, 'Numbering purpose');
        expect(purpose.find('option[value="official_outgoing"]').element.disabled).toBe(true);
        expect(control(wrapper, 'Register').find('option[value="11"]').element.disabled).toBe(true);
    });

    it('shows a configuration conflict in English/Lao and hides stale controls when authority is revoked', async () => {
        server({ error: { status: 422, body: { errors: { prefix: ['numberingConflict'] } } } });
        const wrapper = await render();
        await expand(wrapper, '[data-numbering-legacy]');
        await button(wrapper, 'Edit').trigger('click');
        await confirmSave(wrapper);
        expect(wrapper.findAll('[role="alert"]').some(item => item.text().includes('already reserved'))).toBe(true);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.findAll('[role="alert"]').some(item => item.text().includes('ຖືກສະຫງວນ'))).toBe(true);
        wrapper.unmount(); localStorage.clear();
        server({ error: { status: 403, body: { message: 'rbacForbidden' } } });
        const revoked = await render();
        await expand(revoked, '[data-numbering-legacy]');
        await button(revoked, 'Edit').trigger('click');
        await confirmSave(revoked);
        expect(revoked.text()).toContain('You do not have permission');
        expect(revoked.text()).not.toContain('EXAMPLE/OUT');
        expect(revoked.text()).not.toContain('Create numbering series');
    });

    it('clears preview and history and ignores late preview responses after a scope change', async () => {
        const fetch = server();
        const original = fetch.getMockImplementation();
        let finish;
        const delayed = new Promise(resolve => { finish = resolve; });
        fetch.mockImplementation(async (url, options) => url.endsWith('/preview') ? delayed : original(url, options));
        const wrapper = await render();
        await expand(wrapper, '[data-numbering-legacy]');
        await button(wrapper, 'Edit').trigger('click');
        await button(wrapper, 'Preview format without allocation').trigger('click');
        await wrapper.setProps({ scope: { ...scope, scope_key: 'site:8', site_id: 8 } });
        finish(response({ number: 'STALE-PREVIEW' }));
        await flushPromises();
        expect(wrapper.find('form').exists()).toBe(false);
        expect(wrapper.text()).not.toContain('STALE-PREVIEW');
        expect(fetch.mock.calls.some(([url]) => url.includes('site_id=8'))).toBe(true);
    });
});

it('loads, previews and saves a custom definition and presents each historical format', async () => {
    const format = { pattern: '{company}-{department}-{document_type}-{year2}-{sequence}', company: 'EXAMPLE', department: 'DEPT', document_type: 'TYPE' };
    const custom = { ...configuration, version: 2, format, padding: 4 };
    const fetch = server({ rows: [{ ...series, configuration: custom }], history: [custom, { ...configuration, format: null }], previewNumber: 'EXAMPLE-DEPT-TYPE-27-0001' });
    const wrapper = await render();
    expect(wrapper.text()).toContain(format.pattern);
    await button(wrapper, 'Configuration history').trigger('click'); await flushPromises();
    const history = wrapper.get('section[aria-labelledby="numbering-history"]');
    expect(history.text()).toContain(JSON.stringify(format, null, 2));
    expect(history.text()).toContain('Standard series format: PREFIX/YYYY/SEQUENCE');
    await button(wrapper, 'Edit').trigger('click');
    expect(control(wrapper, 'Use custom format').element.checked).toBe(true);
    expect(control(wrapper, 'Format pattern').element.value).toBe(format.pattern);
    expect(control(wrapper, 'Department code (if used)').element.value).toBe('DEPT');
    await control(wrapper, 'Preview year').setValue('2027');
    await button(wrapper, 'Preview format without allocation').trigger('click'); await flushPromises();
    const [, options] = fetch.mock.calls.find(([url]) => url.endsWith('/preview'));
    expect(JSON.parse(options.body)).toMatchObject({ format, reset_policy: 'annual', year: 2027, padding: 4 });
    expect(JSON.parse(options.body)).not.toHaveProperty('sequence');
    expect(wrapper.text()).toContain('EXAMPLE-DEPT-TYPE-27-0001');
    await control(wrapper, 'Company code (if used)').setValue('CHANGED');
    expect(wrapper.text()).not.toContain('EXAMPLE-DEPT-TYPE-27-0001');
    await confirmSave(wrapper);
    expect(JSON.parse(fetch.mock.calls.find(([, options]) => options.method === 'PATCH')[1].body).format).toEqual({ ...format, company: 'CHANGED' });
});

it('allows an explicit return to the standard series format and leaves custom definitions read-only for viewers', async () => {
    const custom = { ...series, configuration: { ...configuration, format: { pattern: 'EXAMPLE-{year}-{sequence}' } } };
    const fetch = server({ rows: [custom] });
    const reader = await render({ ...scope, permissions: ['numbering.view'] });
    await button(reader, 'Details').trigger('click');
    expect(control(reader, 'Use custom format').element.matches(':disabled')).toBe(true);
    expect(control(reader, 'Format pattern').element.matches(':disabled')).toBe(true);
    expect(reader.find('button[type="submit"]').exists()).toBe(false);
    reader.unmount();
    const editor = await render(); await button(editor, 'Edit').trigger('click');
    await control(editor, 'Use custom format').setValue(false);
    expect(editor.text()).toContain('Standard series format: PREFIX/YYYY/SEQUENCE');
    await confirmSave(editor);
    expect(JSON.parse(fetch.mock.calls.find(([, options]) => options.method === 'PATCH')[1].body).format).toBeNull();
    await editor.get('[data-language-switcher] input[value="lo"]').setValue(true);
    expect(editor.text()).toContain('ຮູບແບບຊຸດເລກມາດຕະຖານ: PREFIX/YYYY/SEQUENCE');
});

it('renders Create and Edit modals outside the Number Series card with directly visible fields and footer actions', async () => {
    server();
    const wrapper = await render();

    await button(wrapper, en.numberingCreate).trigger('click');
    await flushPromises();
    const createModal = wrapper.get('[data-form-modal]');
    expect(wrapper.get('[data-numbering-legacy]').find('[data-form-modal]').exists()).toBe(false);
    expect(createModal.element.closest('.bg-white')).toBeNull();
    expect(createModal.classes()).toContain('fixed');
    expect(createModal.find('details').exists()).toBe(false);
    for (const label of [en.masterRegister, en.numberingPurpose, en.numberingPolicy, en.numberingPrefix, en.numberingYearFormat, en.numberingPadding, en.numberingCustomFormat, en.rbacActive, en.numberingReason]) {
        expect(control(createModal, label).exists(), label).toBe(true);
    }
    expect(createModal.get('[data-numbering-modal-footer]').text()).toContain(en.uiCancel);
    expect(createModal.get('[data-numbering-modal-footer]').text()).toContain(en.numberingSave);
    await button(createModal, en.uiCancel).trigger('click');
    expect(wrapper.find('[data-form-modal]').exists()).toBe(false);

    await button(wrapper, en.rbacEdit).trigger('click');
    await flushPromises();
    const editModal = wrapper.get('[data-form-modal]');
    expect(wrapper.get('[data-numbering-legacy]').find('[data-form-modal]').exists()).toBe(false);
    expect(editModal.element.closest('.bg-white')).toBeNull();
    expect(editModal.find('details').exists()).toBe(false);
    await button(editModal, en.uiCancel).trigger('click');
    expect(wrapper.find('[data-form-modal]').exists()).toBe(false);
});

it('updates the live preview through the authoritative preview endpoint when prefix, year format, and digits change, with EN/LO translations', async () => {
    vi.useFakeTimers();
    try {
        const fetch = server({ rows: [], previewNumber: 'XPPL-OUT-26-0001' });
        const wrapper = await render();
        await button(wrapper, en.numberingCreate).trigger('click');
        const modal = wrapper.get('[data-form-modal]');

        await control(modal, en.numberingPrefix).setValue('XPPL-OUT');
        await control(modal, en.numberingYearFormat).setValue('year2');
        await control(modal, en.numberingPadding).setValue('4');
        await control(modal, en.numberingPreviewYear).setValue('2026');
        expect(control(modal, en.numberingCustomFormat).element.checked).toBe(true);
        expect(control(modal, en.numberingFormatPattern).element.value).toBe('{prefix}-{year2}-{sequence}');

        await vi.advanceTimersByTimeAsync(250);
        await flushPromises();

        const previewCalls = fetch.mock.calls.filter(([url]) => url.endsWith('/preview'));
        expect(previewCalls).toHaveLength(1);
        expect(JSON.parse(previewCalls[0][1].body)).toEqual({
            scope_type: 'site',
            company_id: 4,
            site_id: 7,
            prefix: 'XPPL-OUT',
            padding: 4,
            year: 2026,
            reset_policy: 'annual',
            format: { pattern: '{prefix}-{year2}-{sequence}' },
        });
        expect(modal.get('[data-numbering-preview-value]').text()).toBe('XPPL-OUT-26-0001');
        expect(modal.get('[data-numbering-preview]').text()).toContain(en.numberingLivePreviewNotice);

        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(modal.text()).toContain(lo.numberingYearFormat);
        expect(modal.text()).toContain(lo.numberingLivePreview);
        expect(modal.text()).toContain(lo.numberingLivePreviewNotice);
        for (const key of ['numberingYearFormat', 'numberingYearFormat-year', 'numberingYearFormat-year2', 'numberingYearFormat-none', 'numberingYearFormatHelp', 'numberingPaddingHelp', 'numberingLivePreview', 'numberingLivePreviewNotice', 'numberingLivePreviewEmpty', 'numberingLivePreviewSavedBadge']) {
            expect(lo[key], key).toBeTruthy();
            expect(lo[key], key).not.toBe(en[key]);
        }
    } finally {
        vi.useRealTimers();
    }
});
