import { afterAll, afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import IncomingCorrespondence from '../../resources/js/components/IncomingCorrespondence.vue';
import IncomingPage from '../../resources/js/pages/IncomingPage.vue';
import LanguageSwitcher from '../../resources/js/components/LanguageSwitcher.vue';
import { createLocalization } from '../../resources/js/localization/index.js';
import en from '../../resources/js/localization/en.js';
import lo from '../../resources/js/localization/lo.js';

const scope = { key: '7:12', company_id: 4, site_id: 7, department_id: 12, department: { id: 12, name_en: 'Administration', name_lo: 'ບໍລິຫານ' }, permissions: ['incoming.drafts.manage', 'incoming.register', 'numbering.issue'] };
const type = { id: 9, name_en: 'Letter', name_lo: 'ຈົດໝາຍ', category: { id: 8, name_en: 'Correspondence', name_lo: 'ເອກະສານ' } };
const draft = { id: 1, type_id: 9, type, category: type.category, subject: '<script>test</script>', sender_organization: 'Example sender', sender_contact: 'Example contact', external_reference: 'EXT/22', correspondence_date: '2026-10-25', received_date: '2026-10-26', priority: 'normal', classification: 'normal', status: 'draft', internal_number: null };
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
function server({ mutationError = null, detailError = null, contexts = [scope], relatedOutgoing = [], listTotal = 1 } = {}) {
    let record = structuredClone(draft);
    const fetch = vi.fn(async (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        const method = options.method ?? 'GET';
        if (path.endsWith('/contexts')) { return response({ data: contexts.map(item => ({ ...item, company: { name_en: 'Example company' }, site: { name_en: 'Example site' } })) }); }
        if (path.endsWith('/lookups')) { return response({ data: [type] }); }
        if (method === 'GET' && path === '/incoming') { return response({ data: [record], meta: { total: listTotal } }); }
        if (method === 'GET') { return detailError ? response(detailError.body, detailError.status) : response({ data: record, related_outgoing: relatedOutgoing, audits: [{ id: 1, action: 'created', created_at: '2026-10-26', actor_id: 5 }] }); }
        if (mutationError) { return response(mutationError.body, mutationError.status); }
        const body = JSON.parse(options.body);
        if (path.endsWith('/register')) { record = { ...record, status: 'registered', internal_number: 'TEST/IN/2026/000001', registered_by: 5, registered_at: '2026-10-26T00:00:00Z' }; }
        else { record = { ...record, ...body }; }
        return response({ data: record }, method === 'POST' && path === '/incoming' ? 201 : 200);
    });
    vi.stubGlobal('fetch', fetch);
    return fetch;
}
async function render(currentScope = scope) {
    const wrapper = mount({
        components: { IncomingCorrespondence, LanguageSwitcher }, props: { scope: Object },
        template: '<div id="dcms-app"><LanguageSwitcher /><IncomingCorrespondence :scope="scope" endpoint="/incoming" csrf-token="sample-csrf" /></div>',
    }, { props: { scope: structuredClone(currentScope) }, attachTo: document.body, global: { plugins: [createLocalization()] } });
    await flushPromises(); return wrapper;
}
function button(wrapper, text) { const found = wrapper.findAll('button').find(item => item.text() === text); expect(found, text).toBeDefined(); return found; }
async function openDetail(wrapper) { await button(wrapper, 'Details').trigger('click'); await flushPromises(); }

describe('incoming correspondence', () => {
    it('shows the authorized outgoing document number and subject in details', async () => {
        server({ relatedOutgoing: [{ id: 5, official_number: 'XPPL-ADM-LTR-26-0001', internal_number: 'OUT/1', subject: '<script>Reply subject</script>' }] });
        const wrapper = await render(); await openDetail(wrapper);
        expect(wrapper.text()).toContain('XPPL-ADM-LTR-26-0001');
        expect(wrapper.text()).toContain('<script>Reply subject</script>');
        expect(wrapper.find('script').exists()).toBe(false);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.text()).toContain(lo.incomingRelatedOutgoing);
    });

    it('keeps manual revision optional under Additional Information and preserves it through draft editing', async () => {
        const fetch = server(); const wrapper = await render();
        await button(wrapper, en.incomingCreate).trigger('click');
        const input = wrapper.get('#incoming-document_revision');
        expect(input.element.value).toBe('');
        expect(input.attributes('maxlength')).toBe('30');
        expect(input.attributes('required')).toBeUndefined();
        expect(input.element.closest('details')).not.toBeNull();
        await button(wrapper, en.uiCancel).trigger('click');
        await openDetail(wrapper);
        await button(wrapper, en.incomingEdit).trigger('click');
        await wrapper.get('#incoming-document_revision').setValue('Rev A');
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.text()).toContain(lo['incoming-document_revision']);
        await wrapper.get('#incoming-draft-form').trigger('submit'); await flushPromises();
        const mutation = fetch.mock.calls.find(([, options]) => options?.method === 'PATCH');
        expect(JSON.parse(mutation[1].body).document_revision).toBe('Rev A');
        expect(wrapper.text()).toContain('Rev A');
    });

    it('filters the register and supplies native report downloads with the selected scope and filters', async () => {
        const fetch = server(); const wrapper = await render();
        await wrapper.get('#incoming-filter-search').setValue('Example');
        await wrapper.get('#incoming-filter-status').setValue('in_progress');
        await wrapper.get('#incoming-filter-channel').setValue('email');
        await button(wrapper, 'Apply filters').trigger('submit'); await flushPromises();
        expect(fetch.mock.calls.at(-1)[0]).toContain('filter_status=in_progress');
        expect(fetch.mock.calls.at(-1)[0]).toContain('filter_channel=email');
        expect(wrapper.get('a[href*="/export"]').attributes('href')).toContain('search=Example');
        expect(wrapper.get('a[href*="/export"]').attributes('href')).toContain('format=xlsx');
        expect(button(wrapper, 'Preview PDF')).toBeDefined();
        expect(wrapper.find('a[target="_blank"]').exists()).toBe(false);
    });
    it('preserves applied server sorting through paging, filters and Back, then clears it on reset or workspace change', async () => {
        const fetch = server({ listTotal: 21 });
        const wrapper = await render();
        const listQuery = () => new URL(fetch.mock.calls.filter(([url]) => new URL(url, 'http://localhost').pathname === '/incoming').at(-1)[0], 'http://localhost').searchParams;
        const sortSubject = () => wrapper.get(`th button[aria-label^="Sort ${en['incoming-subject']}"]`);

        await button(wrapper, en.uiNext).trigger('click'); await flushPromises();
        expect(listQuery().get('page')).toBe('2');
        await sortSubject().trigger('click'); await flushPromises();
        expect(Object.fromEntries(listQuery())).toMatchObject({ page: '1', sort_by: 'subject', sort_direction: 'asc' });
        await sortSubject().trigger('click'); await flushPromises();
        expect(listQuery().get('sort_direction')).toBe('desc');
        await wrapper.get('#incoming-filter-search').setValue('Applied value');
        await button(wrapper, 'Apply filters').trigger('submit'); await flushPromises();
        await wrapper.get('#incoming-filter-search').setValue('Unapplied value');
        const exportQuery = new URL(wrapper.get('a[href*="/export"]').attributes('href'), 'http://localhost').searchParams;
        expect(Object.fromEntries(exportQuery)).toMatchObject({ search: 'Applied value', sort_by: 'subject', sort_direction: 'desc' });
        await button(wrapper, en.uiNext).trigger('click'); await flushPromises();
        await openDetail(wrapper);
        await wrapper.get('[data-page-back]').trigger('click'); await flushPromises();
        expect(Object.fromEntries(listQuery())).toMatchObject({ page: '2', search: 'Applied value', sort_by: 'subject', sort_direction: 'desc' });
        expect(sortSubject().element.closest('th').getAttribute('aria-sort')).toBe('descending');

        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true); await flushPromises();
        expect(Object.fromEntries(listQuery())).toMatchObject({ page: '1', sort_by: 'subject', language: 'lo' });
        expect(wrapper.get('th[aria-sort="descending"] button').attributes('aria-label')).toContain(lo['incoming-subject']);
        await wrapper.get('#incoming-reset-filters').trigger('click'); await flushPromises();
        expect(listQuery().has('sort_by')).toBe(false);
        expect(listQuery().has('search')).toBe(false);

        await wrapper.get('th button').trigger('click'); await flushPromises();
        await wrapper.setProps({ scope: { ...scope, key: '8:site', site_id: 8, department_id: null } }); await flushPromises();
        expect(Object.fromEntries(listQuery())).toMatchObject({ site_id: '8', page: '1', all_departments: '1' });
        expect(listQuery().has('sort_by')).toBe(false);
    });

    it('loads exact scope, renders escaped metadata and opens authorized detail', async () => {
        const fetch = server(); const wrapper = await render();
        expect(fetch.mock.calls[0][0]).toContain('company_id=4&site_id=7');
        expect(wrapper.text()).toContain(draft.subject); expect(wrapper.find('script').exists()).toBe(false);
        await openDetail(wrapper);
        expect(wrapper.text()).toContain('EXT/22'); expect(wrapper.text()).toContain('Draft created');
        expect(wrapper.text()).toContain('Document typeLetter');
        expect(wrapper.text()).toContain('Document categoryCorrespondence');
    });
    it('creates a draft with CSRF and without a generated number then shows the saved detail', async () => {
        const fetch = server(); const wrapper = await render();
        await button(wrapper, 'Create incoming draft').trigger('click');
        expect(wrapper.get('#incoming-department').element.value).toBe(scope.key);
        expect(wrapper.get('#incoming-department option').text()).toBe('Administration');
        expect(wrapper.findAll('#incoming-department option')).toHaveLength(1);
        expect(wrapper.get('#incoming-department').attributes('readonly')).toBeUndefined();
        expect(wrapper.get('#incoming-type option[value="9"]').text()).toBe('Letter');
        await wrapper.get('#incoming-type').setValue('9');
        expect(wrapper.get('#incoming-category').element.value).toBe('Correspondence');
        expect(wrapper.get('#incoming-category').attributes('readonly')).toBeDefined();
        await wrapper.get('#incoming-channel').setValue('email');
        await wrapper.get('#incoming-sender_organization').setValue('Example sender');
        await wrapper.get('#incoming-subject').setValue('New subject');
        await wrapper.get('#incoming-correspondence_date').setValue('2026-10-25');
        await wrapper.get('#incoming-received_date').setValue('2026-10-26');
        await wrapper.get('#incoming-draft-form').trigger('submit'); await flushPromises();
        const call = fetch.mock.calls.find(([, options]) => options.method === 'POST');
        expect(call[1].headers['X-CSRF-TOKEN']).toBe('sample-csrf');
        expect(JSON.parse(call[1].body)).toMatchObject({ subject: 'New subject', classification: 'normal', site_id: 7, department_id: 12 });
        expect(JSON.parse(call[1].body)).not.toHaveProperty('internal_number');
        expect(wrapper.find('#incoming-draft-form').exists()).toBe(false); expect(document.querySelector('.swal2-container .swal2-popup')?.textContent).toContain('Draft saved.');
    });
    it('edits a draft without changing its security classification', async () => {
        const fetch = server(); const wrapper = await render(); await openDetail(wrapper);
        await button(wrapper, 'Edit draft').trigger('click');
        expect(wrapper.find('#incoming-classification').exists()).toBe(false);
        await wrapper.get('#incoming-subject').setValue('Revised'); await wrapper.get('#incoming-draft-form').trigger('submit'); await flushPromises();
        const call = fetch.mock.calls.find(([, options]) => options.method === 'PATCH');
        expect(JSON.parse(call[1].body).subject).toBe('Revised'); expect(JSON.parse(call[1].body)).not.toHaveProperty('classification');
    });
    it('confirms registration and displays the issued number with read-only history', async () => {
        const fetch = server(); const wrapper = await render(); await openDetail(wrapper);
        await button(wrapper, 'Register formally').trigger('click'); await flushPromises();
        expect(fetch.mock.calls.some(([url]) => url.includes('/register?'))).toBe(false);
        await button(wrapper.get('dialog'), 'Confirm').trigger('click'); await flushPromises();
        expect(wrapper.text()).toContain('TEST/IN/2026/000001'); expect(wrapper.text()).toContain('Registration numbers, issuance, ownership, document type and classification remain protected');
        expect(wrapper.findAll('button').some(item => item.text() === 'Edit draft')).toBe(false);
    });
    it('shows translated validation errors and retains the draft form', async () => {
        server({ mutationError: { status: 422, body: { errors: { subject: ['incomingValidation'] } } } });
        const wrapper = await render(); await button(wrapper, 'Create incoming draft').trigger('click');
        await wrapper.get('#incoming-draft-form').trigger('submit'); await flushPromises();
        expect(wrapper.find('#incoming-draft-form').exists()).toBe(true); expect(wrapper.get('#incoming-subject').attributes('aria-invalid')).toBe('true');
        expect(wrapper.text()).toContain('Check this field and try again.');
    });
    it.each([403, 404])('clears protected records after detail access fails with %s', async status => {
        server({ detailError: { status, body: {} } }); const wrapper = await render(); await openDetail(wrapper);
        expect(wrapper.text()).not.toContain(draft.subject); expect(wrapper.text()).not.toContain('EXT/22');
    });
    it('hides mutations for readers', async () => {
        server(); const wrapper = await render({ ...scope, permissions: [] }); await openDetail(wrapper);
        for (const text of ['Create incoming draft', 'Edit draft', 'Register formally']) { expect(wrapper.findAll('button').some(item => item.text() === text)).toBe(false); }
    });
    it('translates all incoming labels and switches list and detail to Lao', async () => {
        for (const key of Object.keys(en).filter(key => key.startsWith('incoming'))) { expect(lo[key], key).toBeTruthy(); expect(lo[key]).not.toBe(en[key]); }
        server(); const wrapper = await render(); await openDetail(wrapper);
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.get('[data-page-back]').attributes('title')).toContain('ທະບຽນເອກະສານຂາເຂົ້າ'); expect(wrapper.text()).toContain('ຈົດໝາຍ');
        expect(wrapper.text()).toContain(lo.incomingReceivingDepartment); expect(wrapper.text()).toContain(lo.documentCategory);
        expect(wrapper.text()).not.toContain('incomingStatus-');
        expect(wrapper.find('table').exists()).toBe(false);
    });
    it('aborts old scope reads and ignores their late response', async () => {
        const fetch = server(); let resolveOld;
        fetch.mockImplementationOnce((url, options) => new Promise(resolve => { resolveOld = () => resolve(response({ data: [draft], meta: { total: 1 } })); }));
        const wrapper = await render(); const oldSignal = fetch.mock.calls[0][1].signal;
        await wrapper.setProps({ scope: { ...scope, key: '8:site', site_id: 8 } }); await flushPromises();
        expect(oldSignal.aborted).toBe(true);
        const before = fetch.mock.calls.length; resolveOld(); await flushPromises();
        expect(fetch.mock.calls.length).toBe(before);
    });
    it('clears an in-flight mutation result when receiving context changes', async () => {
        const fetch = server(); const wrapper = await render(); await button(wrapper, 'Create incoming draft').trigger('click');
        let finish;
        fetch.mockImplementationOnce(() => new Promise(resolve => { finish = () => resolve(response({ data: { ...draft, subject: 'Old scope secret' } })); }));
        await wrapper.get('#incoming-draft-form').trigger('submit');
        await wrapper.setProps({ scope: { ...scope, key: '8:site', site_id: 8 } }); await flushPromises();
        finish(); await flushPromises(); expect(wrapper.text()).not.toContain('Old scope secret');
    });
    it('integrates authorized receiving contexts into the incoming page', async () => {
        server(); const wrapper = mount(IncomingPage, { props: { endpoints: { endpoint: '/incoming', contexts: '/incoming/contexts' }, csrfToken: 'sample-csrf' }, global: { plugins: [createLocalization()] } });
        await flushPromises(); expect(wrapper.find('#incoming-context').exists()).toBe(false);
        expect(wrapper.text()).toContain('Example sender');
    });
    it('selects only authorized receiving departments inside a fresh form and clears stale fields on change', async () => {
        const finance = { ...scope, key: '7:13', department_id: 13, department: { id: 13, name_en: 'Finance', name_lo: 'ການເງິນ' } };
        const siteWide = { ...scope, key: '7:site', department_id: null, department: null };
        localStorage.setItem('dcms.workspace.standalone', JSON.stringify({ site: '4:7', unit: scope.key }));
        const fetch = server({ contexts: [scope, finance, siteWide] });
        const wrapper = mount(IncomingPage, { props: { endpoints: { endpoint: '/incoming', contexts: '/incoming/contexts' }, csrfToken: 'sample-csrf' }, global: { plugins: [createLocalization()] } });
        await flushPromises();

        expect(wrapper.get('[data-more-filters]').attributes('open')).toBeUndefined();
        expect(wrapper.get('label[for="incoming-context"]').text()).toBe(en.incomingReceivingDepartment);
        expect(wrapper.get('#incoming-context').element.value).toBe('all');
        expect(wrapper.findAll('#incoming-context option').map(option => option.text())).toEqual([en.reportAllUnits, 'Administration', 'Finance', en.siteWideDepartment]);
        await button(wrapper, en.incomingCreate).trigger('click');
        expect(wrapper.find('#incoming-context').exists()).toBe(false);
        expect(wrapper.findAll('#incoming-department option').map(option => option.text())).toEqual(['Administration', 'Finance', en.siteWideDepartment]);
        await wrapper.get('#incoming-subject').setValue('Safe entered value');
        await wrapper.get('#incoming-type').setValue(9);
        const formElement = wrapper.get('#incoming-draft-form').element;
        let finishOldLookup;
        fetch.mockImplementationOnce((url, options) => new Promise(resolve => {
            finishOldLookup = () => resolve(response({ data: [{ ...type, id: 99 }], people: [] }));
        }));
        await wrapper.get('#incoming-department').setValue('7:13'); await flushPromises();

        expect(wrapper.get('#incoming-department').element.value).toBe('7:13');
        expect(wrapper.get('#incoming-subject').element.value).toBe('Safe entered value');
        expect(wrapper.get('#incoming-draft-form').element).toBe(formElement);
        expect(wrapper.get('#incoming-type').element.value).toBe('');
        expect(wrapper.get('#incoming-draft-form > p[role="status"]').text()).toBe(en.documentDepartmentLoading);
        expect(wrapper.get('#incoming-draft-form button[type="submit"]').element.disabled).toBe(true);
        await wrapper.get('#incoming-draft-form').trigger('submit');
        expect(fetch.mock.calls.some(([, options]) => options.method === 'POST')).toBe(false);
        expect(fetch.mock.calls.some(([url]) => url.includes('/incoming/lookups?') && url.includes('department_id=13'))).toBe(true);

        await wrapper.get('#incoming-department').setValue('7:site'); await flushPromises();
        finishOldLookup(); await flushPromises();
        expect(wrapper.find('#incoming-type option[value="99"]').exists()).toBe(false);
        expect(wrapper.get('#incoming-draft-form').element).toBe(formElement);
        expect(wrapper.get('#incoming-draft-form button[type="submit"]').element.disabled).toBe(false);
        fetch.mockImplementationOnce(async () => response({}, 500));
        await wrapper.get('#incoming-department').setValue('7:13'); await flushPromises();
        expect(wrapper.get('#incoming-draft-form').element).toBe(formElement);
        expect(wrapper.get('[role="alert"]').text()).toContain(en.rbacRequestFailed);
        expect(wrapper.get('#incoming-draft-form button[type="submit"]').element.disabled).toBe(true);
        await wrapper.get('#incoming-draft-form').trigger('submit');
        expect(fetch.mock.calls.some(([, options]) => options.method === 'POST')).toBe(false);
        expect(wrapper.get('#incoming-department').element.value).toBe('7:13');
        expect(fetch.mock.calls.some(([url]) => {
            const requestUrl = new URL(url, 'http://localhost');
            return requestUrl.pathname === '/incoming/lookups' && requestUrl.searchParams.get('site_id') === '7' && !requestUrl.searchParams.has('department_id');
        })).toBe(true);
    });
    it('shows request failure separately from a genuine empty register', async () => {
        const fetch = server();
        fetch.mockImplementationOnce(async () => response({ message: 'Server error' }, 500));
        const wrapper = await render();
        expect(wrapper.text()).toContain(en.rbacRequestFailed);
        expect(wrapper.text()).not.toContain(en.uiEmpty);
        expect(wrapper.findAll('tbody tr')).toHaveLength(1);
    });
    it('defaults to all authorized departments, keeps optional filters collapsed with active badge, aligns columns, uses applied filters for exports, opens concrete detail, and resets on workspace switch', async () => {
        const siteWide = { ...scope, key: '7:site', department_id: null, department: null };
        const itDept = { ...scope, key: '7:15', department_id: 15, department: { id: 15, code: 'IT', name_en: 'IT Department', name_lo: 'ພະແນກໄອທີ' } };
        const admDept = { ...scope, key: '7:12', department_id: 12, department: { id: 12, code: 'ADM', name_en: 'Administration', name_lo: 'ພະແນກບໍລິຫານ' } };
        const listRecords = [
            { ...draft, id: 201, internal_number: 'XPPL-IN-2026-0001', company_id: 4, site_id: 7, department_id: 15, department: itDept.department, subject: 'IT Vendor Letter', status: 'registered', operations: { status: 'received', due_date: '2026-11-10' } },
            { ...draft, id: 202, internal_number: null, company_id: 4, site_id: 7, department_id: null, department: null, subject: 'Site-wide Draft Letter', status: 'draft' },
        ];
        const fetch = vi.fn(async (url) => {
            const parsed = new URL(url, 'http://localhost');
            const path = parsed.pathname;
            if (path.endsWith('/contexts')) { return response({ data: [siteWide, itDept, admDept].map(item => ({ ...item, company: { name_en: 'XPPL', name_lo: 'XPPL' }, site: { name_en: 'Head Office', name_lo: 'ສຳນັກງານໃຫຍ່' } })) }); }
            if (path.endsWith('/lookups')) { return response({ data: [type] }); }
            if (path === '/incoming') {
                const dept = parsed.searchParams.get('department_id');
                const filtered = parsed.searchParams.get('all_departments') === '1'
                    ? listRecords
                    : listRecords.filter(item => String(item.department_id ?? '') === String(dept ?? ''));
                return response({ data: filtered, meta: { total: filtered.length, current_page: Number(parsed.searchParams.get('page') ?? 1), per_page: 10 } });
            }
            const record = listRecords.find(item => path.endsWith(`/${item.id}`)) ?? listRecords[0];
            return response({ data: record, audits: [], related_outgoing: [] });
        });
        vi.stubGlobal('fetch', fetch);

        const wrapper = mount({ components: { IncomingPage, LanguageSwitcher }, template: '<div><LanguageSwitcher /><IncomingPage :endpoints="{ endpoint: \'/incoming\', contexts: \'/incoming/contexts\' }" csrf-token="sample-csrf" /></div>' }, { attachTo: document.body, global: { plugins: [createLocalization()] } });
        await flushPromises();

        expect(wrapper.get('[data-more-filters]').attributes('open')).toBeUndefined();
        expect(wrapper.get('#incoming-context').element.value).toBe('all');
        expect(wrapper.find('[data-active-filters]').exists()).toBe(false);
        expect(wrapper.findAll('#incoming-filter-type option')[0].text()).toBe(en.controlledAllTypes);
        expect(fetch.mock.calls.some(([url]) => {
            const u = new URL(url, 'http://localhost');
            return u.pathname === '/incoming' && u.searchParams.get('all_departments') === '1' && !u.searchParams.has('department_id');
        })).toBe(true);
        expect(wrapper.text()).toContain('XPPL-IN-2026-0001');
        expect(wrapper.text()).toContain('IT Department');
        expect(wrapper.text()).toContain(en.siteWideDepartment);

        // Verify consistent column alignment.
        const headers = wrapper.findAll('thead th');
        const firstRowCells = wrapper.findAll('tbody tr')[0].findAll('td');
        expect(headers[0].classes()).not.toContain('text-center');
        expect(headers[4].classes()).toContain('text-center');
        expect(headers[5].classes()).toContain('text-center');
        expect(headers[6].classes()).toContain('text-center');
        expect(headers[7].classes()).toContain('text-center');
        expect(firstRowCells[4].classes()).toContain('text-center');
        expect(firstRowCells[5].classes()).toContain('text-center');
        expect(firstRowCells[6].classes()).toContain('text-center');
        expect(firstRowCells[7].classes()).toContain('text-center');

        // Unapplied filter changes do NOT mutate export URLs until Apply filters is submitted.
        expect(wrapper.get('a[href*="/export"]').attributes('href')).toContain('all_departments=1');
        await wrapper.get('#incoming-context').setValue('7:15');
        await wrapper.get('#incoming-filter-search').setValue('Vendor');
        await wrapper.get('#incoming-filter-type').setValue('9');
        await wrapper.get('#incoming-filter-status').setValue('received');
        expect(wrapper.get('a[href*="/export"]').attributes('href')).toContain('all_departments=1');
        expect(wrapper.get('a[href*="/export"]').attributes('href')).not.toContain('search=Vendor');

        await wrapper.get('form').trigger('submit'); await flushPromises();
        const exportHref = wrapper.get('a[href*="/export"]').attributes('href');
        expect(exportHref).toContain('department_id=15');
        expect(exportHref).toContain('type_id=9');
        expect(exportHref).toContain('filter_status=received');
        expect(exportHref).toContain('search=Vendor');
        expect(exportHref).not.toContain('all_departments=1');
        expect(wrapper.get('[data-active-filters]').text()).toContain('IT Department');

        // Opening detail uses the record's concrete department scope and Back restores applied filters.
        await openDetail(wrapper);
        const detailCall = fetch.mock.calls.find(([url]) => new URL(url, 'http://localhost').pathname === '/incoming/201');
        const detailUrl = new URL(detailCall[0], 'http://localhost');
        expect(detailUrl.searchParams.get('department_id')).toBe('15');
        expect(detailUrl.searchParams.has('all_departments')).toBe(false);

        await wrapper.get('[data-page-back]').trigger('click'); await flushPromises();
        expect(wrapper.get('#incoming-context').element.value).toBe('7:15');
        expect(wrapper.get('#incoming-filter-search').element.value).toBe('Vendor');
        expect(wrapper.get('#incoming-filter-type').element.value).toBe('9');
        expect(wrapper.get('[data-active-filters]').text()).toContain('IT Department');

        // Reset filters returns to default All authorized departments and updates export URL.
        await wrapper.get('#incoming-reset-filters').trigger('click'); await flushPromises();
        expect(wrapper.get('#incoming-context').element.value).toBe('all');
        expect(wrapper.find('[data-active-filters]').exists()).toBe(false);
        expect(wrapper.get('a[href*="/export"]').attributes('href')).toContain('all_departments=1');
        expect(wrapper.get('a[href*="/export"]').attributes('href')).not.toContain('search=Vendor');

        // Lao localization translates unified register controls and department names.
        await wrapper.get('[data-language-switcher] input[value="lo"]').setValue(true);
        expect(wrapper.findAll('#incoming-context option')[0].text()).toBe(lo.reportAllUnits);
        expect(wrapper.findAll('#incoming-filter-type option')[0].text()).toBe(lo.controlledAllTypes);
        expect(wrapper.get('#incoming-reset-filters').text()).toBe(lo.controlledResetFilters);
        expect(wrapper.text()).toContain('ພະແນກໄອທີ');
    });
    it('resets stale department and register filters when switching workspaces', async () => {
        const siteA = { ...scope, key: '7:12', company_id: 4, site_id: 7, department_id: 12, department: { id: 12, name_en: 'Administration', name_lo: 'ບໍລິຫານ' } };
        const siteASiteWide = { ...scope, key: '7:site', company_id: 4, site_id: 7, department_id: null, department: null };
        const siteB = { ...scope, key: '8:20', company_id: 4, site_id: 8, department_id: 20, department: { id: 20, name_en: 'Operations', name_lo: 'ປະຕິບັດການ' } };
        const siteBSiteWide = { ...scope, key: '8:site', company_id: 4, site_id: 8, department_id: null, department: null };
        const fetch = server({ contexts: [siteA, siteASiteWide, siteB, siteBSiteWide] });
        const wrapper = mount({ components: { IncomingCorrespondence }, props: { scope: Object, contexts: Array, departmentOptions: Array }, template: '<IncomingCorrespondence :scope="scope" :contexts="contexts" :department-options="departmentOptions" endpoint="/incoming" csrf-token="sample-csrf" />' }, {
            props: { scope: siteA, contexts: [siteA, siteASiteWide], departmentOptions: [{ value: '7:12', label: 'Administration' }, { value: '7:site', label: en.siteWideDepartment }] },
            attachTo: document.body, global: { plugins: [createLocalization()] },
        });
        await flushPromises();
        await wrapper.get('#incoming-context').setValue('7:12');
        await wrapper.get('#incoming-filter-search').setValue('Old query');
        await wrapper.get('form').trigger('submit'); await flushPromises();
        expect(wrapper.get('[data-active-filters]').text()).toContain('Administration');

        await wrapper.setProps({ scope: siteB, contexts: [siteB, siteBSiteWide], departmentOptions: [{ value: '8:20', label: 'Operations' }, { value: '8:site', label: en.siteWideDepartment }] });
        await flushPromises();
        expect(wrapper.get('#incoming-context').element.value).toBe('all');
        expect(wrapper.find('[data-active-filters]').exists()).toBe(false);
        expect(wrapper.get('#incoming-filter-search').element.value).toBe('');
        expect(fetch.mock.calls.some(([url]) => {
            const u = new URL(url, 'http://localhost');
            return u.pathname === '/incoming' && u.searchParams.get('site_id') === '8' && u.searchParams.get('all_departments') === '1' && !u.searchParams.has('department_id');
        })).toBe(true);
    });
});
