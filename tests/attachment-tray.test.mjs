import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import vm from 'node:vm';

const source = readFileSync(new URL('../resources/js/attachment-tray.js', import.meta.url), 'utf8');

function fixture() {
    const navigations = [];
    const emitted = [];
    const listeners = {};
    const makeField = path => ({
        dataset: { assistantUpload: path },
        items: [],
        closest() { return this; },
    });
    const first = makeField('main_image');
    const gallery = makeField('attached_images');
    const form = {
        dataset: { reviewUrl: '/items/create?assistantDraft=original' },
        multipart: [],
        querySelectorAll(selector) {
            return selector === '[data-assistant-upload]' ? [first, gallery] : this.multipart.slice();
        },
        append(input) { this.multipart.push(input); },
        addEventListener(name, listener) { listeners[name] = listener; },
    };
    class DataTransfer {
        constructor() {
            this.files = [];
            this.items = { add: file => this.files.push(file) };
        }
    }
    const context = {
        window: { location: { assign: url => navigations.push(url) } },
        File, DataTransfer,
        Alpine: { $data: field => ({ pond: { getFiles: () => field.items } }) },
        document: { createElement: () => ({
            dataset: {},
            remove() { form.multipart.splice(form.multipart.indexOf(this), 1); },
        }) },
    };
    vm.runInNewContext(source, context);
    const tray = context.window.filamentAssistantAttachmentTray();
    tray.$el = form;
    tray.$dispatch = (name, state) => emitted.push([name, state]);
    tray.init();
    return {
        first, gallery, form, tray, navigations, emitted,
        trigger(name, field = first, detail = {}) {
            listeners['FilePond:' + name]({ target: field, detail });
        },
        submit() {
            const event = { currentTarget: form, prevented: false, preventDefault() { this.prevented = true; } };
            tray.prepare(event);
            return event.prevented;
        },
    };
}

const item = (name, status = 5) => ({ file: new File([name], name), status });

test('no files opens the original native draft without a multipart POST', () => {
    const f = fixture();
    assert.equal(f.submit(), true);
    assert.deepEqual(f.navigations, ['/items/create?assistantDraft=original']);
    assert.equal(f.form.multipart.length, 0);
});

test('files submit through the native multipart handoff in field and gallery order', () => {
    const f = fixture();
    f.first.items = [item('cover.png')];
    f.gallery.items = [item('second.png'), item('first.png')];
    f.trigger('updatefiles');
    assert.deepEqual(f.emitted.at(-1), ['fia-attachment-selection', true]);
    assert.equal(f.submit(), false);
    assert.deepEqual(f.navigations, []);
    assert.deepEqual(f.form.multipart.map(input => [input.name, input.files.map(file => file.name)]), [
        ['attachments[main_image][]', ['cover.png']],
        ['attachments[attached_images][]', ['second.png', 'first.png']],
    ]);
    assert.equal(f.submit(), false);
    assert.equal(f.form.multipart.length, 2);
});

test('a pending or failed upload never opens a plain draft or posts a partial set', () => {
    const f = fixture();
    f.first.items = [item('cover.png', 3)];
    f.gallery.items = [item('gallery.png')];
    f.trigger('addfilestart');
    assert.equal(f.submit(), true);
    assert.equal(f.tray.notice, 'pending');
    f.first.items[0].status = 6;
    f.trigger('processfile', f.first, { error: {} });
    assert.equal(f.submit(), true);
    assert.equal(f.tray.notice, 'failed');
    assert.deepEqual(f.navigations, []);
    assert.equal(f.form.multipart.length, 0);
    f.first.items[0].status = 5;
    f.trigger('processfile');
    assert.equal(f.submit(), false);
    assert.equal(f.tray.notice, '');
});

test('a rejected item absent from FilePond cannot silently become a plain review, but retry can recover', () => {
    const f = fixture();
    f.trigger('addfile', f.first, { error: {} });
    assert.equal(f.submit(), true);
    assert.equal(f.tray.notice, 'failed');
    assert.deepEqual(f.navigations, []);
    f.first.items = [item('retry.png')];
    f.trigger('addfilestart');
    f.trigger('processfile');
    assert.equal(f.submit(), false);
    assert.equal(f.form.multipart[0].files[0].name, 'retry.png');
});

test('explicit removal clears the failure and permits text-only review again', () => {
    const f = fixture();
    f.first.items = [item('cover.png', 8)];
    assert.equal(f.submit(), true);
    f.first.items = [];
    f.trigger('removefile');
    assert.deepEqual(f.emitted.at(-1), ['fia-attachment-selection', false]);
    assert.equal(f.submit(), true);
    assert.equal(f.tray.notice, '');
    assert.equal(f.navigations.length, 1);
});
