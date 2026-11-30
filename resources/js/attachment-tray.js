// FilePond retains the browser File even after Livewire finishes its temporary upload.
// Submit only those Files through the authenticated multipart endpoint, never storage paths.
window.filamentAssistantAttachmentTray = function () {
    return {
        invalid: false,

        prepare(event) {
            const form = event.currentTarget;
            const selected = [];
            const processingComplete = 5; // FilePond FileStatus.PROCESSING_COMPLETE
            this.invalid = false;

            for (const field of form.querySelectorAll('[data-assistant-upload]')) {
                const pond = Alpine.$data(field).pond;
                const transfer = new DataTransfer();
                for (const item of pond?.getFiles() ?? []) {
                    if (item.status !== processingComplete || !(item.file instanceof File)) {
                        this.invalid = true;
                        event.preventDefault();
                        return;
                    }
                    transfer.items.add(item.file);
                }
                if (transfer.files.length) selected.push([field.dataset.assistantUpload, transfer.files]);
            }

            if (!selected.length) {
                this.invalid = true;
                event.preventDefault();
                return;
            }

            form.querySelectorAll('[data-assistant-multipart]').forEach(input => input.remove());
            for (const [path, files] of selected) {
                const input = document.createElement('input');
                input.type = 'file';
                input.multiple = true;
                input.hidden = true;
                input.name = 'attachments[' + path + '][]';
                input.files = files;
                input.dataset.assistantMultipart = '';
                form.append(input);
            }
        },
    };
};
