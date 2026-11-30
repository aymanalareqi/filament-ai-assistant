// FilePond retains each original browser File after Livewire's temporary upload.
// Only submit those Files through the authenticated multipart endpoint, never storage paths.
window.filamentAssistantAttachmentTray = function () {
    const complete = 5; // FilePond FileStatus.PROCESSING_COMPLETE
    const errors = [6, 8, 10]; // PROCESSING_ERROR, LOAD_ERROR, PROCESSING_REVERT_ERROR
    const rejected = new Set();

    return {
        notice: '',

        init() {
            const form = this.$el;
            for (const name of ['initfile', 'addfilestart', 'addfile', 'removefile', 'updatefiles', 'processfilestart', 'processfile', 'processfileabort', 'processfilerevert', 'error', 'warning']) {
                form.addEventListener('FilePond:' + name, event => {
                    const field = event.target.closest('[data-assistant-upload]');
                    if (!field) return;
                    if (['addfilestart', 'removefile'].includes(name)) rejected.delete(field);
                    if (name === 'error' || name === 'warning' || event.detail?.error) rejected.add(field);
                    // A successful retry may complete without another addfilestart.
                    if (name === 'processfile' && !event.detail?.error) rejected.delete(field);
                    const state = this.inspect(form);
                    this.notice = state.problem;
                    this.$dispatch('fia-attachment-selection', state.selected.length > 0 || !!state.problem);
                });
            }
        },

        inspect(form) {
            const selected = [];
            let problem = '';
            for (const field of form.querySelectorAll('[data-assistant-upload]')) {
                const items = Alpine.$data(field).pond?.getFiles() ?? [];
                if (rejected.has(field) || items.some(item => errors.includes(item.status))) {
                    problem = 'failed';
                    continue;
                }
                if (items.some(item => item.status !== complete || !(item.file instanceof File))) {
                    if (!problem) problem = 'pending';
                    continue;
                }
                if (items.length) selected.push([field.dataset.assistantUpload, items.map(item => item.file)]);
            }
            return { selected, problem };
        },

        prepare(event) {
            const form = event.currentTarget;
            const { selected, problem } = this.inspect(form);
            this.notice = problem;

            if (problem) {
                event.preventDefault();
                return;
            }
            if (!selected.length) {
                event.preventDefault();
                window.location.assign(form.dataset.reviewUrl);
                return;
            }

            form.querySelectorAll('[data-assistant-multipart]').forEach(input => input.remove());
            for (const [path, files] of selected) {
                const transfer = new DataTransfer();
                for (const file of files) transfer.items.add(file);
                const input = document.createElement('input');
                input.type = 'file';
                input.multiple = true;
                input.hidden = true;
                input.name = 'attachments[' + path + '][]';
                input.files = transfer.files;
                input.dataset.assistantMultipart = '';
                form.append(input);
            }
        },
    };
};
