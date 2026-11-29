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
    test(api + ' preserves typing and commits each final phrase once', () => {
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
        input.value += ' again';
        state.toggle();
        assert.equal(session.stopped, true);
        session.onresult({ results: [first, phrase('وسهلاً', true)] });
        session.onend();
        assert.equal(input.value, 'Manual edit أهلاً again وسهلاً');
        assert.equal(state.listening, false);
        assert.deepEqual(events, ['input', 'input']);
    });
}

test('cancellation ignores late results even after a new start', () => {
    const { state, sessions, input, events } = composer();
    state.toggle();
    state.acceptDisclosure();
    assert.equal(sessions[0].lang, 'ar-YE');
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
