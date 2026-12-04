import { afterEach, expect, it, vi } from 'vitest';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import TemplateCatalogue from '../../resources/js/components/TemplateCatalogue.vue';
import PdfPreviewDialog from '../../resources/js/components/ui/PdfPreviewDialog.vue';
import AdministrationPage from '../../resources/js/pages/AdministrationPage.vue';
import { createLocalization } from '../../resources/js/localization/index.js';
import en from '../../resources/js/localization/en.js';
import lo from '../../resources/js/localization/lo.js';

const scope = {
    can_access_templates: true,
    can_manage_templates: true,
    can_publish_templates: false,
    scope_key: 'site:7',
    scope_type: 'site',
    company_id: 4,
    site_id: 7,
    company: { name_en: 'XPPL', name_lo: 'XPPL ລາວ' },
    site: { name_en: 'Head Office', name_lo: 'ສຳນັກງານໃຫຍ່' },
    permissions: ['templates.view', 'templates.manage'],
};
const entry = {
    id: 1,
    name_en: '<script>Synthetic template</script>',
    name_lo: 'ແບບທົດສອບ',
    description_en: 'Synthetic description',
    description_lo: 'ລາຍລະອຽດທົດສອບ',
    purpose: 'Synthetic purpose',
    attachment_version_id: 'version-a',
    status: 'inactive',
    version_number: 1,
    version_label: 'V1',
    source_type: 'controlled',
    has_file: true,
    previewable: false,
    source: {
        source_type: 'controlled',
        document_code: 'TEST/SOP/001',
        revision: 'R00',
        original_name: 'synthetic.docx',
        format: 'DOCX',
        size: 2048,
        is_current_source: true,
    },
};
const response = (body, status = 200) => ({ ok: status < 400, status, json: async () => structuredClone(body) });
enableAutoUnmount(afterEach);
afterEach(() => { document.body.replaceChildren(); localStorage.clear(); vi.unstubAllGlobals(); });

function server() {
    const rows = [structuredClone(entry)];
    const history = [{ id: 1, actor_id: 5, action: 'created', created_at: '2026-10-28T10:00:00Z' }];
    const fetch = vi.fn(async (url, options = {}) => {
        const path = new URL(url, 'http://localhost').pathname;
        if (path.endsWith('/sources')) { return response({ data: [{ id: 'version-a', original_name: 'synthetic.docx', document_code: 'TEST/SOP/001', revision: 'R00', version: 1 }] }); }
        if (path.endsWith('/publish')) {
            Object.assign(rows[0], { status: 'published', is_current: true, published_by: 5, published_at: '2026-10-28T10:30:00Z', download_url: '/templates/1/download?scope_type=site&company_id=4&site_id=7', download_filename: 'TEST-SOP-001-R00.docx' });
            history.push({ id: 1, key: 'publication:1', actor_id: 5, action: 'published', reason: JSON.parse(options.body).reason, created_at: rows[0].published_at });
            return response({ data: rows[0] });
        }
        if (path.endsWith('/retire')) {
            rows[0].status = 'retired';
            rows[0].retired_by = 5;
            rows[0].retired_at = '2026-10-28T11:00:00Z';
            rows[0].retirement_reason = JSON.parse(options.body).reason;
            delete rows[0].download_url;
            history.push({ id: 2, actor_id: 5, action: 'retired', reason: JSON.parse(options.body).reason, created_at: '2026-10-28T11:00:00Z' });
            return response({ data: rows[0] });
        }
        if (options.method === 'POST') { rows.push({ ...JSON.parse(options.body), id: 2, status: 'inactive' }); return response({ data: rows[1] }, 201); }
        if (path === '/templates') { return response({ data: rows, meta: { total: rows.length }, publication_enabled: false }); }
        return response({ data: rows.find(row => String(row.id) === path.split('/').at(-1)), history, publication_enabled: false });
    });
    vi.stubGlobal('fetch', fetch);
    return fetch;
}

async function render(currentScope = scope, language = 'en') {
    const wrapper = mount(TemplateCatalogue, {
        props: { scope: structuredClone(currentScope), endpoint: '/templates', csrfToken: 'sample-csrf' },
        attachTo: document.body,
        global: {
            plugins: [createLocalization(language)],
            stubs: { PdfPreviewDialog: true },
        },
    });
    await flushPromises();
    return wrapper;
}

function button(wrapper, label) {
    const found = wrapper.findAll('button').find(row => row.text() === label);
    expect(found, `Expected button "${label}"`).toBeDefined();
    return found;
}

it.each(['en', 'lo'])('shows an explicitly inactive catalogue without publication, download or permanent inline details in %s', async language => {
    server();
    const wrapper = await render(scope, language);
    const text = language === 'lo' ? lo : en;
    expect(wrapper.text()).toContain(text.templateInactiveNotice);
    expect(wrapper.text()).toContain(text['templateStatus-inactive']);
    expect(wrapper.find('a[download]').exists()).toBe(false);
    expect(wrapper.find('[data-template-details-modal]').exists()).toBe(false);
    expect(wrapper.find('#template-retire-reason').exists()).toBe(false);
    expect(wrapper.find('#template-publish-reason').exists()).toBe(false);
    expect(wrapper.find('script').exists()).toBe(false);
    expect(wrapper.text()).not.toMatch(/templateTitle|templateStatus-/);
});

it('creates an inactive candidate using an authorized source choice and exact scope with CSRF', async () => {
    const fetch = server();
    const wrapper = await render();
    await button(wrapper, en.templateCreate).trigger('click');
    await wrapper.get('#template-name-en').setValue('Synthetic candidate');
    await wrapper.get('#template-name-lo').setValue('ແບບທົດສອບ');
    await wrapper.get('#template-purpose').setValue('Synthetic purpose');
    await wrapper.get('[data-template-source-mode="controlled"]').trigger('click');
    await wrapper.get('#template-source-search').setValue('TEST/SOP');
    await button(wrapper, en.templateFindSource).trigger('click');
    await flushPromises();
    expect(wrapper.text()).toContain('TEST/SOP/001 · R00 · synthetic.docx');
    await wrapper.get('#template-source').setValue('version-a');
    await wrapper.find('form').trigger('submit');
    await flushPromises();
    const options = fetch.mock.calls.find(([, opts]) => opts.method === 'POST')[1];
    expect(options.headers['X-CSRF-TOKEN']).toBe('sample-csrf');
    expect(JSON.parse(options.body)).toMatchObject({ scope_type: 'site', company_id: 4, site_id: 7, name_en: 'Synthetic candidate', attachment_version_id: 'version-a' });
    expect(JSON.parse(options.body)).not.toHaveProperty('status');
    expect(wrapper.get('[data-template-details-modal]').text()).toContain(en.templateSourceReferenced);
});

it('opens details in a modal without permanent reason forms, confirms retirement via compact modal, and supports cancelling without mutation', async () => {
    const fetch = server();
    const wrapper = await render();
    await button(wrapper, en.rbacDetails).trigger('click');
    await flushPromises();

    const detailsModal = wrapper.get('[data-template-details-modal]');
    expect(detailsModal.text()).toContain('<script>Synthetic template</script>');
    expect(detailsModal.text()).toContain('XPPL / Head Office');
    expect(detailsModal.text()).toContain('DOCX · 2 KB');
    expect(wrapper.find('script').exists()).toBe(false);
    // No permanent inline retirement reason form inside details modal
    expect(wrapper.find('#template-retire-reason').exists()).toBe(false);

    // Clicking Retire opens compact confirmation modal; Cancel performs no mutation and returns to details
    await wrapper.get('[data-template-open-retire]').trigger('click');
    expect(wrapper.get('[data-template-action-modal="retire"]').text()).toContain(en.templateRetireConfirm);
    await wrapper.get('#template-retire-reason').setValue('Temporary text');
    await button(wrapper, en.uiCancel).trigger('click');
    expect(fetch.mock.calls.some(([url]) => url.includes('/retire'))).toBe(false);
    expect(wrapper.find('[data-template-details-modal]').exists()).toBe(true);

    // Re-open Retire modal and confirm retirement
    await wrapper.get('[data-template-open-retire]').trigger('click');
    await wrapper.get('#template-retire-reason').setValue('Candidate withdrawn');
    await wrapper.get('[data-template-action-modal="retire"] form').trigger('submit');
    await flushPromises();

    expect(JSON.parse(fetch.mock.calls.find(([url]) => url.includes('/retire'))[1].body)).toMatchObject({ reason: 'Candidate withdrawn', site_id: 7 });
    expect(wrapper.get('[data-template-activity-history]').text()).toContain(en['templateHistory-retired']);
    expect(wrapper.find('[data-template-open-retire]').exists()).toBe(false);
});

it('keeps a read-only viewer modal free of mutation controls and hides draft status filter', async () => {
    server();
    const wrapper = await render({ ...scope, permissions: ['templates.view'] });
    expect(wrapper.findAll('button').some(row => row.text() === en.templateCreate)).toBe(false);
    expect(wrapper.get('#template-filter-status').findAll('option').map(option => option.element.value)).not.toContain('inactive');
    await button(wrapper, en.rbacDetails).trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-template-details-modal]').exists()).toBe(true);
    expect(wrapper.find('form').exists()).toBe(false);
    expect(wrapper.find('[data-template-open-publish]').exists()).toBe(false);
    expect(wrapper.find('[data-template-open-retire]').exists()).toBe(false);
});

it('integrates with Administration for a site-scoped template manager', async () => {
    const fetch = vi.fn(async url => url.startsWith('/contexts') ? response({ data: [scope] }) : response({ data: [], meta: { total: 0 }, publication_enabled: false }));
    vi.stubGlobal('fetch', fetch);
    const wrapper = mount(AdministrationPage, { props: { endpoints: { contexts: '/contexts', templates: '/templates' }, csrfToken: 'sample-csrf' }, global: { plugins: [createLocalization()], stubs: { ConfirmDialog: true, PdfPreviewDialog: true } } });
    await flushPromises();
    await wrapper.get('[data-admin-shortcut="templates"]').trigger('click');
    await flushPromises();
    expect(wrapper.findComponent(TemplateCatalogue).exists()).toBe(true);
    expect(wrapper.text()).toContain(en.templateInactiveNotice);
    expect(fetch.mock.calls.some(([url]) => url.includes('/templates?') && url.includes('site_id=7'))).toBe(true);
});

it('clears confidential metadata and ignores a late response when scope changes or access is revoked', async () => {
    const fetch = server();
    const wrapper = await render();
    let resolve;
    fetch.mockImplementationOnce(() => new Promise(done => { resolve = done; }));
    await button(wrapper, en.rbacDetails).trigger('click');
    await wrapper.setProps({ scope: { ...scope, scope_key: 'site:8', site_id: 8 } });
    fetch.mockImplementationOnce(async () => response({ message: 'Forbidden' }, 403));
    resolve(response({ data: entry, history: [] }));
    await flushPromises();
    expect(wrapper.find('[data-template-details-modal]').exists()).toBe(false);
    await wrapper.setProps({ scope: { ...scope, scope_key: 'site:9', site_id: 9 } });
    await flushPromises();
    expect(wrapper.text()).not.toContain('<script>Synthetic template</script>');
    expect(wrapper.emitted('unauthorized')).toHaveLength(1);
});

it.each(['en', 'lo'])('publishes via compact reason confirmation modal and displays server download link and history in %s', async language => {
    const fetch = server();
    const wrapper = await render({ ...scope, can_publish_templates: true, permissions: [...scope.permissions, 'templates.publish'] }, language);
    const text = language === 'lo' ? lo : en;
    await button(wrapper, text.rbacDetails).trigger('click');
    await flushPromises();
    expect(wrapper.find('a[download]').exists()).toBe(false);
    expect(wrapper.find('#template-publish-reason').exists()).toBe(false);

    // Open Publish confirmation modal, cancel first to verify no mutation
    await wrapper.get('[data-template-open-publish]').trigger('click');
    expect(wrapper.get('[data-template-action-modal="publish"]').text()).toContain(text.templatePublishConfirm);
    await button(wrapper, text.uiCancel).trigger('click');
    expect(fetch.mock.calls.some(([url]) => url.includes('/publish'))).toBe(false);

    // Re-open Publish modal, submit reason
    await wrapper.get('[data-template-open-publish]').trigger('click');
    await wrapper.get('#template-publish-reason').setValue('<b>Approved source</b>');
    await wrapper.get('[data-template-action-modal="publish"] form').trigger('submit');
    await flushPromises();

    const [url, options] = fetch.mock.calls.find(([calledUrl]) => calledUrl.includes('/publish'));
    expect(url).toContain('site_id=7');
    expect(options.headers['X-CSRF-TOKEN']).toBe('sample-csrf');
    expect(JSON.parse(options.body)).toEqual({ scope_type: 'site', company_id: 4, site_id: 7, reason: '<b>Approved source</b>' });
    expect(wrapper.get('[data-template-details-modal] a[download]').attributes('href')).toBe('/templates/1/download?scope_type=site&company_id=4&site_id=7');
    expect(wrapper.get('[data-template-details-modal]').text()).toContain(text['templateStatus-published']);
    expect(wrapper.get('[data-template-activity-history]').text()).toContain(text['templateHistory-published']);
    expect(wrapper.find('b').exists()).toBe(false);
    expect(wrapper.find('[data-template-open-publish]').exists()).toBe(false);
});

it('keeps publication controls hidden without explicit publication permission', async () => {
    server();
    const wrapper = await render();
    await button(wrapper, en.rbacDetails).trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-template-open-publish]').exists()).toBe(false);
    expect(wrapper.find('a[download]').exists()).toBe(false);
});

it('retires a published entry without removing publication history or retaining a download link', async () => {
    server();
    const wrapper = await render({ ...scope, can_publish_templates: true, permissions: [...scope.permissions, 'templates.publish'] });
    await button(wrapper, en.rbacDetails).trigger('click');
    await flushPromises();
    await wrapper.get('[data-template-open-publish]').trigger('click');
    await wrapper.get('#template-publish-reason').setValue('Authorized publication');
    await wrapper.get('[data-template-action-modal="publish"] form').trigger('submit');
    await flushPromises();
    await wrapper.get('[data-template-open-retire]').trigger('click');
    await wrapper.get('#template-retire-reason').setValue('Withdraw template');
    await wrapper.get('[data-template-action-modal="retire"] form').trigger('submit');
    await flushPromises();
    expect(wrapper.find('[data-template-details-modal] a[download]').exists()).toBe(false);
    expect(wrapper.get('[data-template-activity-history]').text()).toContain(en['templateHistory-published']);
    expect(wrapper.get('[data-template-activity-history]').text()).toContain(en['templateHistory-retired']);
});

it('shows approval failures inside the publish confirmation modal without offering downloads', async () => {
    const fetch = server();
    const wrapper = await render({ ...scope, can_publish_templates: true, permissions: [...scope.permissions, 'templates.publish'] });
    await button(wrapper, en.rbacDetails).trigger('click');
    await flushPromises();
    await wrapper.get('[data-template-open-publish]').trigger('click');
    await wrapper.get('#template-publish-reason').setValue('Unapproved source');
    fetch.mockImplementationOnce(async () => response({ errors: { template: ['templateApprovalRequired'] } }, 422));
    await wrapper.get('[data-template-action-modal="publish"] form').trigger('submit');
    await flushPromises();
    expect(wrapper.get('[data-template-action-modal="publish"]').text()).toContain(en.templateApprovalRequired);
    expect(wrapper.find('a[download]').exists()).toBe(false);
});

it.each([false, true])('preserves other Administration tasks when template membership is refused (initial access %s)', async initiallyAllowed => {
    const current = { ...scope, can_access_templates: initiallyAllowed, permissions: ['templates.view', 'roles.view'] };
    const fetch = vi.fn(async url => url.startsWith('/contexts') ? response({ data: [current] })
        : url.startsWith('/templates') ? response({ message: 'rbacForbidden' }, 403) : response({ data: [], meta: { total: 0 } }));
    vi.stubGlobal('fetch', fetch);
    const language = initiallyAllowed ? 'lo' : 'en';
    const text = language === 'lo' ? lo : en;
    const wrapper = mount(AdministrationPage, { props: { endpoints: { contexts: '/contexts', roles: '/roles', permissions: '/permissions', templates: '/templates' }, csrfToken: 'csrf-test' }, global: { plugins: [createLocalization(language)] } });
    await flushPromises();
    expect(fetch.mock.calls.some(([url]) => url.startsWith('/templates'))).toBe(false);
    if (initiallyAllowed) {
        await wrapper.get('[data-admin-shortcut="templates"]').trigger('click');
        await flushPromises();
    }
    expect(wrapper.find('[data-admin-shortcut="templates"]').exists()).toBe(false);
    expect(wrapper.text()).toContain(text.adminTemplateScopeRestricted);
    await wrapper.get('[data-admin-shortcut="roles"]').trigger('click');
    expect(wrapper.get('[data-admin-tab="access"]').attributes('aria-pressed')).toBe('true');
    expect(wrapper.get('section[aria-labelledby="roles-heading"]').element.style.display).not.toBe('none');
    expect(fetch.mock.calls.filter(([url]) => url.startsWith('/templates'))).toHaveLength(initiallyAllowed ? 1 : 0);
});

it.each(['en', 'lo'])('opens PDF preview dialog with allowDownload=false for PDF templates, hides preview for Office files, and preserves filters on modal close in %s', async language => {
    const text = language === 'lo' ? lo : en;
    const currentRow = {
        id: 10,
        name_en: 'Letterhead Template',
        name_lo: 'ແບບຈົດໝາຍທາງການ',
        description_en: 'Official static template',
        description_lo: 'ແບບເອກະສານທາງການ',
        purpose: 'Letter',
        attachment_version_id: 'ver-10',
        status: 'published',
        is_current: true,
        is_superseded: false,
        previewable: false,
        published_by: 5,
        published_at: '2026-11-01T08:00:00Z',
        download_url: '/templates/10/download?scope_type=site&company_id=4&site_id=7',
        download_filename: 'XPPL-ADM-FRM-001-R01.xlsx',
        source: {
            source_type: 'controlled',
            document_code: 'XPPL-ADM-FRM-001',
            revision: 'R01',
            display_identifier: 'XPPL-ADM-FRM-001-R01',
            file_version: 1,
            original_name: 'letterhead.xlsx',
            format: 'XLSX',
            size: 16384,
            is_current_source: true,
            document_type: { name_en: 'Form', name_lo: 'ແບບຟອມ' },
            document_category: { name_en: 'Administration', name_lo: 'ບໍລິຫານ' },
        },
    };
    const supersededPdfRow = {
        id: 11,
        name_en: 'Old Letterhead Template',
        name_lo: 'ແບບຈົດໝາຍເກົ່າ',
        purpose: 'Letter',
        attachment_version_id: 'ver-11',
        status: 'published',
        is_current: false,
        is_superseded: true,
        previewable: true,
        preview_url: '/templates/11/preview?scope_type=site&company_id=4&site_id=7',
        published_by: 5,
        published_at: '2026-10-01T08:00:00Z',
        download_url: '/templates/11/download?scope_type=site&company_id=4&site_id=7',
        download_filename: 'XPPL-ADM-FRM-001-R00.pdf',
        source: {
            source_type: 'controlled',
            document_code: 'XPPL-ADM-FRM-001',
            revision: 'R00',
            display_identifier: 'XPPL-ADM-FRM-001-R00',
            file_version: 1,
            original_name: 'old-letterhead.pdf',
            format: 'PDF',
            size: 8192,
            is_current_source: false,
            document_type: { name_en: 'Form', name_lo: 'ແບບຟອມ' },
            document_category: { name_en: 'Administration', name_lo: 'ບໍລິຫານ' },
        },
    };
    const allRows = [currentRow, supersededPdfRow];
    const fetch = vi.fn(async url => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/templates/10') {
            return response({ data: currentRow, history: [] });
        }
        if (parsed.pathname === '/templates/11') {
            return response({
                data: supersededPdfRow,
                history: [{ id: 9, actor_id: 5, action: 'previewed', created_at: '2026-10-02T08:00:00Z' }],
            });
        }
        const status = parsed.searchParams.get('status');
        const filtered = status === 'current' ? [currentRow] : status === 'superseded' ? [supersededPdfRow] : allRows;
        return response({ data: filtered, meta: { total: filtered.length }, publication_enabled: true });
    });
    vi.stubGlobal('fetch', fetch);

    const wrapper = await render(scope, language);
    expect(wrapper.text()).toContain('XPPL-ADM-FRM-001-R01');
    expect(wrapper.text()).toContain('R01 · XLSX');
    expect(wrapper.text()).toContain(text['templateStatus-published']);
    expect(wrapper.text()).toContain(text['templateStatus-superseded']);
    const tableLinks = wrapper.findAll('table a[download]');
    expect(tableLinks).toHaveLength(1);
    expect(tableLinks[0].attributes('download')).toBe('XPPL-ADM-FRM-001-R01.xlsx');

    // Apply search filter, then open details for XLSX (no preview button) and close modal -> filters stay intact
    await wrapper.get('#template-filter-search').setValue('Letterhead');
    await button(wrapper, text.incomingApplyFilters).trigger('click');
    await flushPromises();

    const detailButtons = wrapper.findAll('button').filter(item => item.text() === text.rbacDetails);
    await detailButtons[0].trigger('click');
    await flushPromises();
    expect(wrapper.find('[data-template-preview]').exists()).toBe(false);
    expect(wrapper.get('[data-template-details-modal]').text()).toContain('XLSX · 16 KB');
    await wrapper.get('[data-modal-close]').trigger('click');
    expect(wrapper.find('[data-template-details-modal]').exists()).toBe(false);
    expect(wrapper.get('#template-filter-search').element.value).toBe('Letterhead');

    // Open superseded PDF row details -> displays warning, metadata, previewed activity, and opens PdfPreviewDialog with allowDownload=false
    const detailButtonsAfter = wrapper.findAll('button').filter(item => item.text() === text.rbacDetails);
    await detailButtonsAfter[1].trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-template-details-modal]').text()).toContain(text.templateSupersededWarning);
    expect(wrapper.get('[data-template-details-modal]').text()).toContain('old-letterhead.pdf');
    expect(wrapper.get('[data-template-details-modal]').text()).toContain('XPPL-ADM-FRM-001-R00.pdf');
    expect(wrapper.get('[data-template-details-modal]').text()).toContain('PDF · 8 KB');
    expect(wrapper.get('[data-template-activity-history]').text()).toContain(text['templateHistory-previewed']);

    await wrapper.get('[data-template-preview]').trigger('click');
    const preview = wrapper.findComponent(PdfPreviewDialog);
    expect(preview.exists()).toBe(true);
    expect(preview.props('url')).toBe('/templates/11/preview?scope_type=site&company_id=4&site_id=7');
    expect(preview.props('allowDownload')).toBe(false);

    // Close modal and verify status filter still works
    await wrapper.get('[data-modal-close]').trigger('click');
    await wrapper.get('#template-filter-status').setValue('current');
    await flushPromises();
    expect(fetch.mock.calls.some(([calledUrl]) => calledUrl.includes('status=current'))).toBe(true);
});

it.each(['en', 'lo'])('supports direct file upload via FileUploadInput, draft editing, direct publish modal, replacement versioning and collapsible version history in %s', async language => {
    const text = language === 'lo' ? lo : en;
    const v1 = {
        id: 20,
        name_en: 'Company Letterhead',
        name_lo: 'ຫົວຈົດໝາຍບໍລິສັດ',
        description_en: 'Standard letterhead',
        description_lo: 'ຫົວຈົດໝາຍມາດຕະຖານ',
        purpose: 'Letter',
        template_file_id: 'file-v1',
        attachment_version_id: null,
        version_number: 1,
        version_label: 'V1',
        source_type: 'direct',
        has_file: true,
        previewable: false,
        status: 'inactive',
        is_current: false,
        is_superseded: false,
        source: { source_type: 'direct', revision: 'V1', original_name: 'letterhead-v1.docx', format: 'DOCX', size: 4096, is_current_source: true },
    };
    const v2 = {
        ...v1,
        id: 21,
        template_file_id: 'file-v2',
        replaces_template_id: 20,
        version_number: 2,
        version_label: 'V2',
        status: 'inactive',
        source: { source_type: 'direct', revision: 'V2', original_name: 'letterhead-v2.docx', format: 'DOCX', size: 5120, is_current_source: true },
    };
    const rows = [structuredClone(v1)];
    const fetch = vi.fn(async (url, options = {}) => {
        const parsed = new URL(url, 'http://localhost');
        if (parsed.pathname === '/templates' && options.method === 'POST') {
            return response({ data: rows[0] }, 201);
        }
        if (parsed.pathname === '/templates/20' && options.method === 'POST') {
            rows[0].name_en = 'Updated Letterhead';
            rows[0].source.original_name = 'letterhead-edited.docx';
            return response({ data: rows[0] });
        }
        if (parsed.pathname === '/templates/20/publish') {
            Object.assign(rows[0], {
                status: 'published',
                is_current: true,
                published_by: 5,
                published_at: '2026-12-01T08:00:00Z',
                download_url: '/templates/20/download?scope_type=site&company_id=4&site_id=7',
                download_filename: 'Updated-Letterhead-V1.docx',
            });
            return response({ data: rows[0] });
        }
        if (parsed.pathname === '/templates/20/versions' && options.method === 'POST') {
            rows.unshift(structuredClone(v2));
            return response({ data: rows[0] }, 201);
        }
        if (parsed.pathname === '/templates/21') {
            return response({
                data: rows[0],
                versions: [rows[0], rows[1]],
                history: [{ id: 1, actor_id: 5, action: 'created', created_at: '2026-12-01T09:00:00Z' }],
            });
        }
        if (parsed.pathname === '/templates/20') {
            return response({
                data: rows.find(item => item.id === 20),
                versions: [rows.find(item => item.id === 20)],
                history: [{ id: 1, actor_id: 5, action: 'created', created_at: '2026-12-01T07:00:00Z' }],
            });
        }
        return response({ data: rows, meta: { total: rows.length }, publication_enabled: true });
    });
    vi.stubGlobal('fetch', fetch);

    const wrapper = await render({ ...scope, can_publish_templates: true, permissions: [...scope.permissions, 'templates.publish'] }, language);

    // 1. Add Template uses shared FileUploadInput (Browse Files -> selected file -> Clear -> reselect)
    await button(wrapper, text.templateCreate).trigger('click');
    expect(wrapper.get('[data-template-source-mode="upload"]').attributes('aria-pressed')).toBe('true');
    expect(wrapper.get('[data-file-upload-button]').text()).toContain(text.uiBrowseFiles);
    await wrapper.get('#template-name-en').setValue('Company Letterhead');
    await wrapper.get('#template-name-lo').setValue('ຫົວຈົດໝາຍບໍລິສັດ');
    await wrapper.get('#template-purpose').setValue('Letter');
    const fileInput = wrapper.get('#template-file-upload');
    const uploadFile = new File(['docx'], 'letterhead-v1.docx', { type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' });
    Object.defineProperty(fileInput.element, 'files', { value: [uploadFile], configurable: true });
    await fileInput.trigger('change');
    expect(wrapper.get('[data-file-upload-button]').text()).toContain(text.uiChangeFile);
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    const createCall = fetch.mock.calls.find(([calledUrl, opts]) => calledUrl.includes('/templates?') && opts?.method === 'POST');
    expect(createCall[1].body).toBeInstanceOf(FormData);
    expect(createCall[1].body.get('file')).toBe(uploadFile);

    // 2. Edit Draft updates metadata & file via FormData with _method=PATCH
    await button(wrapper, text.templateEditDraft).trigger('click');
    await wrapper.get('#template-name-en').setValue('Updated Letterhead');
    const editFileInput = wrapper.get('#template-file-upload');
    const editedFile = new File(['docx2'], 'letterhead-edited.docx', { type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' });
    Object.defineProperty(editFileInput.element, 'files', { value: [editedFile], configurable: true });
    await editFileInput.trigger('change');
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    const editCall = fetch.mock.calls.find(([calledUrl, opts]) => calledUrl.includes('/templates/20?') && opts?.method === 'POST');
    expect(editCall[1].body).toBeInstanceOf(FormData);
    expect(editCall[1].body.get('_method')).toBe('PATCH');
    expect(wrapper.get('[data-template-details-modal]').text()).toContain('letterhead-edited.docx');

    // 3. Publish V1 directly via compact confirmation modal (shows direct publish confirmation wording)
    await wrapper.get('[data-template-open-publish]').trigger('click');
    expect(wrapper.get('[data-template-action-modal="publish"]').text()).toContain(text.templatePublishDirectConfirm);
    await wrapper.get('#template-publish-reason').setValue('Approved V1');
    await wrapper.get('[data-template-action-modal="publish"] form').trigger('submit');
    await flushPromises();

    // 4. Replace File / New Version creates V2 draft and displays collapsible Version History (V2 + V1)
    await button(wrapper, text.templateReplaceVersion).trigger('click');
    const replaceInput = wrapper.get('#template-file-upload');
    const v2File = new File(['docx3'], 'letterhead-v2.docx', { type: 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' });
    Object.defineProperty(replaceInput.element, 'files', { value: [v2File], configurable: true });
    await replaceInput.trigger('change');
    await wrapper.find('form').trigger('submit');
    await flushPromises();

    const replaceCall = fetch.mock.calls.find(([calledUrl, opts]) => calledUrl.includes('/templates/20/versions') && opts?.method === 'POST');
    expect(replaceCall[1].body).toBeInstanceOf(FormData);
    const versionHistory = wrapper.get('[data-template-version-history]');
    expect(versionHistory.element.tagName).toBe('DETAILS');
    expect(versionHistory.text()).toContain(text.templateVersionHistory);
    expect(versionHistory.text()).toContain('V2');
    expect(versionHistory.text()).toContain('V1');
});
