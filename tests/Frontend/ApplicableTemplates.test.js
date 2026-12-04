import { afterEach, expect, it, vi } from 'vitest';
import { enableAutoUnmount, flushPromises, mount } from '@vue/test-utils';
import ApplicableTemplates from '../../resources/js/components/ApplicableTemplates.vue';
import PdfPreviewDialog from '../../resources/js/components/ui/PdfPreviewDialog.vue';
import OutgoingCorrespondence from '../../resources/js/components/OutgoingCorrespondence.vue';
import ControlledDocuments from '../../resources/js/components/ControlledDocuments.vue';
import { createLocalization } from '../../resources/js/localization/index.js';
import en from '../../resources/js/localization/en.js';
import lo from '../../resources/js/localization/lo.js';

enableAutoUnmount(afterEach);
afterEach(() => { document.body.replaceChildren(); localStorage.clear(); vi.unstubAllGlobals(); });

const ok = data => ({ ok: true, status: 200, json: async () => structuredClone(data) });

it('stays hidden and makes no API request when the user lacks template access or endpoint', async () => {
    const fetch = vi.fn();
    vi.stubGlobal('fetch', fetch);

    const noAccess = mount(ApplicableTemplates, {
        props: { endpoint: '/api/v1/document-templates', scope: { company_id: 1, site_id: 2, can_access_templates: false }, csrfToken: 'csrf' },
        global: { plugins: [createLocalization('en')] },
    });
    expect(noAccess.find('[data-applicable-templates]').exists()).toBe(false);

    const noEndpoint = mount(ApplicableTemplates, {
        props: { endpoint: '', scope: { company_id: 1, site_id: 2, can_access_templates: true }, csrfToken: 'csrf' },
        global: { plugins: [createLocalization('en')] },
    });
    expect(noEndpoint.find('[data-applicable-templates]').exists()).toBe(false);
    expect(fetch).not.toHaveBeenCalled();
});

it.each(['en', 'lo'])('lazily loads only current published templates on expand with authorized download links in %s', async language => {
    const text = language === 'lo' ? lo : en;
    const fetch = vi.fn(async () => ok({
        data: [
            {
                id: 1,
                name_en: 'Official Letter Template',
                name_lo: 'ແບບຈົດໝາຍທາງການ',
                purpose: 'Letter',
                status: 'published',
                is_current: true,
                is_superseded: false,
                download_url: '/api/v1/document-templates/1/download?scope_type=site&company_id=1&site_id=2',
                download_filename: 'XPPL-ADM-FRM-001-R00.docx',
                source: { document_code: 'XPPL-ADM-FRM-001', display_identifier: 'XPPL-ADM-FRM-001-R00', revision: 'R00', file_version: 1, format: 'DOCX' },
            },
            {
                id: 3,
                name_en: 'Direct Letterhead',
                name_lo: 'ຫົວຈົດໝາຍໂດຍກົງ',
                purpose: 'Letter',
                version_number: 2,
                version_label: 'V2',
                source_type: 'direct',
                status: 'published',
                is_current: true,
                is_superseded: false,
                download_url: '/api/v1/document-templates/3/download?scope_type=site&company_id=1&site_id=2',
                download_filename: 'Direct-Letterhead-V2.docx',
                source: { source_type: 'direct', document_code: null, display_identifier: null, revision: 'V2', file_version: 2, format: 'DOCX' },
            },
            {
                id: 2,
                name_en: 'Superseded Template',
                name_lo: 'ແບບເກົ່າ',
                purpose: 'Letter',
                status: 'published',
                is_current: false,
                is_superseded: true,
                download_url: '/api/v1/document-templates/2/download?scope_type=site&company_id=1&site_id=2',
                download_filename: 'XPPL-ADM-FRM-001-R00.docx',
                source: { document_code: 'XPPL-ADM-FRM-001', display_identifier: 'XPPL-ADM-FRM-001-R00', revision: 'R00', file_version: 1, format: 'DOCX' },
            },
        ],
        meta: { total: 2 },
    }));
    vi.stubGlobal('fetch', fetch);

    const wrapper = mount(ApplicableTemplates, {
        props: { endpoint: '/api/v1/document-templates', scope: { company_id: 1, site_id: 2, can_access_templates: true }, csrfToken: 'csrf' },
        global: { plugins: [createLocalization(language)] },
    });

    expect(fetch).not.toHaveBeenCalled();
    const details = wrapper.get('[data-applicable-templates]');
    expect(details.text()).toContain(text.templateApplicableTitle);

    details.element.open = true;
    await details.trigger('toggle');
    await flushPromises();

    expect(fetch).toHaveBeenCalledTimes(1);
    expect(fetch.mock.calls[0][0]).toContain('status=current');
    expect(wrapper.text()).toContain(language === 'lo' ? 'ແບບຈົດໝາຍທາງການ' : 'Official Letter Template');
    expect(wrapper.text()).toContain(language === 'lo' ? 'ຫົວຈົດໝາຍໂດຍກົງ' : 'Direct Letterhead');
    expect(wrapper.text()).toContain('V2 · DOCX');
    expect(wrapper.text()).not.toContain('Superseded Template');
    const links = wrapper.findAll('a[download]');
    expect(links).toHaveLength(2);
    expect(links[0].attributes('href')).toContain('/api/v1/document-templates/1/download');
    expect(links[0].attributes('download')).toBe('XPPL-ADM-FRM-001-R00.docx');
    expect(links[1].attributes('href')).toContain('/api/v1/document-templates/3/download');
    expect(links[1].attributes('download')).toBe('Direct-Letterhead-V2.docx');
});

it('integrates optionally in Outgoing draft preparation without requiring template selection', async () => {
    const scope = {
        key: '2:site',
        company_id: 1,
        site_id: 2,
        department_id: null,
        permissions: ['outgoing.drafts.manage', 'documents.attachments.manage'],
        can_access_templates: true,
    };
    const fetch = vi.fn(async url => {
        if (url.includes('/lookups')) {
            return ok({ data: [{ id: 1, code: 'LTR', name_en: 'Letter', name_lo: 'ຈົດໝາຍ', category: { id: 1, name_en: 'General', name_lo: 'ທົ່ວໄປ' } }], automatic_numbering: false });
        }
        if (url.includes('/document-templates')) {
            return ok({ data: [], meta: { total: 0 } });
        }
        return ok({ data: [], meta: { total: 0 } });
    });
    vi.stubGlobal('fetch', fetch);

    const wrapper = mount(OutgoingCorrespondence, {
        props: { scope, endpoint: '/api/v1/outgoing-correspondence', templatesEndpoint: '/api/v1/document-templates', csrfToken: 'csrf' },
        global: { plugins: [createLocalization('en')], stubs: { ConfirmDialog: true } },
    });
    await flushPromises();

    const createButton = wrapper.findAll('button').find(btn => btn.text() === en.outgoingCreate);
    await createButton.trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-applicable-templates]').exists()).toBe(true);
    expect(fetch.mock.calls.some(([url]) => url.includes('/document-templates'))).toBe(false);
});

it('integrates optionally in Controlled Documents draft preparation without requiring template selection', async () => {
    const scope = {
        key: '2:site',
        company_id: 1,
        site_id: 2,
        department_id: null,
        permissions: ['controlled.drafts.manage', 'documents.attachments.manage'],
        can_access_templates: true,
    };
    const fetch = vi.fn(async url => {
        if (url.includes('/lookups')) {
            return ok({ data: [{ id: 1, name_en: 'SOP', name_lo: 'ຄູ່ມື', category: { id: 1, name_en: 'Operations', name_lo: 'ການດຳເນີນງານ' }, automatic_numbering: null }], people: [{ id: 5, name: 'Custodian' }], automatic_numbering: false, default_custodian_id: 5 });
        }
        return ok({ data: [], meta: { total: 0 } });
    });
    vi.stubGlobal('fetch', fetch);

    const wrapper = mount(ControlledDocuments, {
        props: { scope, endpoint: '/api/v1/controlled-documents', templatesEndpoint: '/api/v1/document-templates', csrfToken: 'csrf' },
        global: { plugins: [createLocalization('en')] },
    });
    await flushPromises();

    const createButton = wrapper.findAll('button').find(btn => btn.text() === en.controlledCreate);
    await createButton.trigger('click');
    await flushPromises();

    expect(wrapper.find('[data-applicable-templates]').exists()).toBe(true);
    expect(fetch.mock.calls.some(([url]) => url.includes('/document-templates'))).toBe(false);
});

it('supports department-scoped users with PDF preview (allowDownload=false) and download without management controls', async () => {
    const fetch = vi.fn(async () => ok({
        data: [
            {
                id: 5,
                name_en: 'Department Memo PDF',
                name_lo: 'ແບບບັນທຶກ PDF',
                purpose: 'Memo',
                version_number: 1,
                version_label: 'V1',
                source_type: 'direct',
                status: 'published',
                is_current: true,
                is_superseded: false,
                previewable: true,
                preview_url: '/api/v1/document-templates/5/preview?scope_type=site&company_id=1&site_id=2',
                download_url: '/api/v1/document-templates/5/download?scope_type=site&company_id=1&site_id=2',
                download_filename: 'Department-Memo-PDF-V1.pdf',
                source: { source_type: 'direct', revision: 'V1', format: 'PDF', size: 4096 },
            },
        ],
        meta: { total: 1 },
    }));
    vi.stubGlobal('fetch', fetch);

    const wrapper = mount(ApplicableTemplates, {
        props: {
            endpoint: '/api/v1/document-templates',
            scope: { key: '2:12', company_id: 1, site_id: 2, department_id: 12, permissions: ['outgoing.drafts.manage', 'templates.view'], can_access_templates: true },
            csrfToken: 'csrf',
        },
        global: { plugins: [createLocalization('en')], stubs: { PdfPreviewDialog: true } },
    });

    const details = wrapper.get('[data-applicable-templates]');
    details.element.open = true;
    await details.trigger('toggle');
    await flushPromises();

    expect(wrapper.text()).toContain('Department Memo PDF');
    await wrapper.get('[data-applicable-template-preview]').trigger('click');
    const dialog = wrapper.findComponent(PdfPreviewDialog);
    expect(dialog.exists()).toBe(true);
    expect(dialog.props('url')).toContain('/api/v1/document-templates/5/preview');
    expect(dialog.props('allowDownload')).toBe(false);
    expect(wrapper.get('a[download]').attributes('href')).toContain('/api/v1/document-templates/5/download');
});
