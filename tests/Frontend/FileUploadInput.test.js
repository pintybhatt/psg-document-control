import { afterEach, expect, it } from 'vitest';
import { enableAutoUnmount, mount } from '@vue/test-utils';
import { ref } from 'vue';
import FileUploadInput from '../../resources/js/components/ui/FileUploadInput.vue';
import { createLocalization } from '../../resources/js/localization/index.js';
import en from '../../resources/js/localization/en.js';
import lo from '../../resources/js/localization/lo.js';

enableAutoUnmount(afterEach);
afterEach(() => { document.body.replaceChildren(); localStorage.clear(); });

it.each(['en', 'lo'])('renders recognizable empty state, selected filename/size, change button and clear button in %s', async language => {
    const text = language === 'lo' ? lo : en;
    const selected = ref(null);
    const wrapper = mount({
        components: { FileUploadInput },
        setup() { return { selected }; },
        template: '<FileUploadInput id="sample-upload" v-model="selected" label="Upload Document" helper="Accepted formats: PDF" accept=".pdf,.docx" />',
    }, {
        attachTo: document.body,
        global: { plugins: [createLocalization(language)] },
    });

    // Before selection
    expect(wrapper.get('[data-file-upload-button]').text()).toContain(text.uiBrowseFiles);
    expect(wrapper.get('[data-file-upload-status]').text()).toContain(text.uiNoFileSelected);
    expect(wrapper.find('[data-file-upload-clear]').exists()).toBe(false);
    expect(wrapper.get('#sample-upload').attributes('accept')).toBe('.pdf,.docx');
    expect(wrapper.get('#sample-upload').attributes('required')).toBeUndefined();

    // After selecting a file with a long filename
    const longName = 'xppl-company-standard-letterhead-template-2026-official-final-edition.pdf';
    const file = new File([new Uint8Array(2048)], longName, { type: 'application/pdf' });
    const input = wrapper.get('#sample-upload');
    Object.defineProperty(input.element, 'files', { value: [file], configurable: true });
    await input.trigger('change');

    expect(selected.value).toBe(file);
    expect(wrapper.get('[data-file-upload-button]').text()).toContain(text.uiChangeFile);
    expect(wrapper.get('[data-file-upload-status]').text()).toContain(longName);
    expect(wrapper.get('[data-file-upload-size]').text()).toBe('2 KB');
    expect(wrapper.get('[data-file-upload-clear]').text()).toContain(text.uiClearFile);

    // Clear resets pending local selection
    await wrapper.get('[data-file-upload-clear]').trigger('click');
    expect(selected.value).toBeNull();
    expect(wrapper.get('[data-file-upload-button]').text()).toContain(text.uiBrowseFiles);
    expect(wrapper.get('[data-file-upload-status]').text()).toContain(text.uiNoFileSelected);
    expect(wrapper.find('[data-file-upload-clear]').exists()).toBe(false);
});

it('supports required, disabled and error states with proper accessibility attributes', () => {
    const file = new File(['abc'], 'sample.pdf', { type: 'application/pdf' });
    const wrapper = mount(FileUploadInput, {
        props: {
            id: 'required-upload',
            label: 'Attachment',
            helper: 'PDF only',
            error: 'Please select a valid PDF.',
            required: true,
            disabled: true,
            modelValue: file,
        },
        global: { plugins: [createLocalization('en')] },
    });

    const input = wrapper.get('#required-upload');
    expect(input.attributes('required')).toBeDefined();
    expect(input.attributes('disabled')).toBeDefined();
    expect(input.attributes('aria-invalid')).toBe('true');
    expect(input.attributes('aria-describedby')).toContain('required-upload-help');
    expect(input.attributes('aria-describedby')).toContain('required-upload-error');
    expect(wrapper.find('[data-file-upload-clear]').exists()).toBe(false);
    expect(wrapper.text()).toContain('Please select a valid PDF.');
});
