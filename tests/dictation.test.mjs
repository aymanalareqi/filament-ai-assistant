import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../resources/js/dictation.js', import.meta.url), 'utf8');

function composer(api = 'SpeechRecognition', language) {
    const sessions = [];
    class Recognition {
        constructor() { sessions.push(this); }
        start() {}
        stop() { this.stopped = true; }
        abort() { this.aborted = true; }
    }
    const window = api ? { [api]: Recognition } : {};
    runInNewContext(source, { window, Event });
    const events = [];
    const input = {
        isConnected: true, value: 'Draft', maxLength: 2000,
        setRangeText(text, start, end, mode) {
            assert.equal(start, this.value.length);
            assert.equal(end, start);
            this.value += text;
            this.selectionMode = mode;
        },
        dispatchEvent(event) { events.push(event.type); },
    };
    const state = window.filamentAssistantDictation(language);
    state.$el = { closest: () => ({ querySelector: () => input }) };
    return { state, sessions, input, events };
}

function phrase(transcript, isFinal) {
    return { 0: { transcript }, isFinal };
}

for (const api of ['SpeechRecognition', 'webkitSpeechRecognition']) {
    test(api + ' commits each final once while preserving manual edits and late stop results', () => {
        const { state, sessions, input, events } = composer(api, 'ar-SA');
        state.toggle();
        state.acceptDisclosure();
        const [session] = sessions;
        assert.equal(session.lang, 'ar-SA');
        session.onresult({ results: [phrase('أهلاً', false)] });
        assert.equal(input.value, 'Draft');
        assert.equal(state.interim, 'أهلاً');
        input.value = 'Manual edit';
        const first = phrase('أهلاً', true);
        session.onresult({ results: [first] });
        assert.equal(input.value, 'Manual edit أهلاً');
        assert.equal(state.interim, '');
        input.value = 'Revised by hand';
        session.onresult({ results: [first, phrase('غير نهائي', false)] });
        assert.equal(input.value, 'Revised by hand');
        input.value += ' again';
        state.toggle();
        assert.equal(session.stopped, true);
        session.onresult({ results: [first, phrase('وسهلاً', true)] });
        assert.deepEqual(events, ['input', 'input']);
        session.onend();
        session.onend();
        assert.equal(state.interim, '');
        assert.equal(input.value, 'Revised by hand again وسهلاً');
        assert.equal(state.listening, false);
        assert.deepEqual(events, ['input', 'input']);
    });
}

test('cancellation ignores late results even after a new start', () => {
    const { state, sessions, input, events } = composer();
    state.toggle();
    state.acceptDisclosure();
    assert.equal(sessions[0].lang, 'ar-YE');
    sessions[0].onresult({ results: [phrase('discard me', false)] });
    state.cancel();
    state.toggle();
    state.acceptDisclosure();
    sessions[0].onresult({ results: [phrase('late', true)] });
    sessions[0].onend();
    assert.equal(input.value, 'Draft');
    assert.equal(state.listening, true);
    state.destroy();
    assert.ok(sessions.every(session => session.aborted));
    assert.deepEqual(events, []);
});

test('unsupported API and permission denial leave typing available', () => {
    const unsupported = composer(null);
    unsupported.state.toggle();
    assert.equal(unsupported.state.supported, false);
    assert.equal(unsupported.sessions.length, 0);

    const { state, sessions, input, events } = composer();
    state.toggle();
    state.acceptDisclosure();
    sessions[0].onerror({ error: 'not-allowed' });
    assert.equal(state.status, 'permission');
    assert.equal(state.listening, false);
    assert.equal(input.value, 'Draft');
    assert.deepEqual(events, []);
});

test('a phrase exceeding the existing message limit preserves the full draft', () => {
    const { state, sessions, input, events } = composer();
    input.maxLength = 6;
    state.toggle();
    state.acceptDisclosure();
    sessions[0].onresult({ results: [phrase('too long', true)] });
    sessions[0].onend();
    assert.equal(state.status, 'limit');
    assert.equal(input.value, 'Draft');
    assert.deepEqual(events, []);
});

test('privacy notice does not start a microphone until confirmed, invalid locales fall back', () => {
    const { state, sessions } = composer('SpeechRecognition', 'invalid');
    state.toggle();
    assert.equal(state.disclosing, true);
    assert.equal(sessions.length, 0);
    state.cancel();
    state.acceptDisclosure();
    assert.equal(sessions.length, 0);
    state.toggle();
    state.acceptDisclosure();
    assert.equal(sessions[0].lang, 'ar-YE');
});

test('natural end uses the latest editable textarea and drops remaining interim speech', () => {
    const { state, sessions, input, events } = composer();
    state.toggle();
    state.acceptDisclosure();
    const [session] = sessions;
    session.onresult({ results: [phrase('long tentative', false), phrase('tail', false)] });
    assert.equal(state.interim, 'long tentative tail');
    session.onresult({ results: [phrase('short', false)] });
    assert.equal(state.interim, 'short');
    session.onresult({ results: [] });
    assert.equal(state.interim, '');
    assert.equal(input.value, 'Draft');
    assert.deepEqual(events, []);
    const replacement = { ...input, value: 'Latest draft' };
    state.$el.closest = () => ({ querySelector: () => replacement });
    session.onresult({ results: [phrase('final', true), phrase('unfinished', false)] });
    assert.equal(replacement.value, 'Latest draft final');
    assert.equal(state.interim, 'unfinished');
    session.onend();
    assert.equal(state.interim, '');
    assert.equal(input.value, 'Draft');
    assert.deepEqual(events, ['input']);
});

test('readonly composer and error discard pending finals', () => {
    for (const cause of ['readonly', 'error']) {
        const { state, sessions, input, events } = composer();
        state.toggle();
        state.acceptDisclosure();
        sessions[0].onresult({ results: [phrase('pending', false)] });
        if (cause === 'readonly') input.readOnly = true;
        else sessions[0].onerror({ error: 'network' });
        sessions[0].onresult({ results: [phrase('pending', true)] });
        sessions[0].onend();
        assert.equal(input.value, 'Draft');
        assert.equal(state.interim, '');
        assert.deepEqual(events, []);
    }
});

test('sending during recognition uses only the latest typed and finalized value', () => {
    const { state, sessions, input, events } = composer();
    let model = input.value;
    input.dispatchEvent = event => {
        events.push(event.type);
        model = input.value;
    };
    state.toggle();
    state.acceptDisclosure();
    const [session] = sessions;
    input.selectionStart = 0;
    input.selectionEnd = 2;
    session.onresult({ results: [phrase('confirmed', true), phrase('tentative', false)] });
    assert.equal(input.selectionMode, 'preserve');
    assert.equal(model, 'Draft confirmed');
    assert.equal(state.interim, 'tentative');
    state.cancel(); // The composer's send handler cancels recognition before sending.
    session.onresult({ results: [phrase('confirmed', true), phrase('late', true)] });
    session.onend();
    assert.equal(model, 'Draft confirmed');
    assert.equal(state.interim, '');
    assert.deepEqual(events, ['input']);
});

test('promotion paints identical tentative speech once and preserves a genuinely repeated final', () => {
    const { state, sessions, input, events } = composer();
    input.value = '';
    state.toggle();
    state.acceptDisclosure();
    const emit = (...results) => sessions[0].onresult({ results });
    emit(phrase('مرحبا', false));
    assert.equal(state.displayText(input.value), 'مرحبا');
    assert.equal(input.value, '');
    emit(phrase('مرحبا', true), phrase('مرحبا', false));
    assert.equal(state.interim, '');
    assert.equal(input.value, 'مرحبا');
    // A stale revision at an already committed index cannot change the displayed text.
    emit(phrase('مرحبا ب', false));
    assert.equal(state.displayText(input.value), 'مرحبا');
    emit(phrase('مرحبا', true), phrase('مرحبا بكم', false));
    assert.equal(state.displayText(input.value), 'مرحبا مرحبا بكم');
    emit(phrase('مرحبا', true), phrase('مرحبا', true));
    assert.equal(input.value, 'مرحبا مرحبا');
    assert.deepEqual(events, ['input', 'input']);
});
