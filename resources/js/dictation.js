// The native recognizer stays outside Alpine's reactive proxy.
window.filamentAssistantDictation = function (language = 'ar-YE') {
    const Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    let active = null;
    let disclosed = false;

    return {
        supported: typeof Recognition === 'function',
        language: ['ar-YE', 'ar-SA'].includes(language) ? language : 'ar-YE',
        disclosing: false,
        listening: false,
        stopping: false,
        interim: '',
        status: '',

        displayText(message) {
            const draft = message ?? '';
            return draft + (draft && this.interim && !/\s$/.test(draft) ? ' ' : '') + this.interim;
        },

        toggle() {
            if (active) {
                if (!this.stopping) {
                    this.stopping = true;
                    try { active.stop(); } catch { this.cancel(); }
                }
                return;
            }

            const input = this.$el.closest('form').querySelector('textarea');
            if (!this.supported || !input || input.disabled || input.readOnly) return;

            if (!disclosed) {
                this.disclosing = !this.disclosing;
                return;
            }

            this.status = '';
            try {
                const session = new Recognition();
                active = session;
                this.listening = true;
                session.lang = this.language;
                session.continuous = true;
                session.interimResults = true;

                // Final results form an immutable prefix of each session's cumulative list.
                let committed = 0;
                session.onresult = ({ results }) => {
                    if (active !== session) return;
                    const current = this.$el.closest('form')?.querySelector('textarea');
                    if (!current?.isConnected || current.disabled || current.readOnly) {
                        this.cancel();
                        return;
                    }
                    const pending = [];
                    let lastPromoted = null;
                    for (let index = committed; index < results.length; index++) {
                        const result = results[index];
                        const text = result[0].transcript.trim();
                        if (!result.isFinal) {
                            if (text) pending.push(text);
                            continue;
                        }
                        committed = index + 1;
                        if (!text) continue;
                        lastPromoted = text;
                        const end = current.value.length;
                        const addition = (end && !/\s$/.test(current.value) ? ' ' : '') + text;
                        if (current.maxLength >= 0 && end + addition.length > current.maxLength) {
                            this.cancel();
                            this.status = 'limit';
                            return;
                        }
                        const atEnd = current.selectionStart === end && current.selectionEnd === end;
                        current.setRangeText(addition, end, end, atEnd ? 'end' : 'preserve');
                        current.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                    // Some engines echo the promoted phrase in the same update. Hide only
                    // that exact visual echo. A later result index can still finalize a repetition.
                    if (lastPromoted !== null && pending[0] === lastPromoted) pending.shift();
                    this.interim = pending.join(' ');
                };
                session.onerror = ({ error }) => {
                    if (active !== session) return;
                    this.cancel();
                    this.status = ({
                        'not-allowed': 'permission', 'service-not-allowed': 'permission',
                        'audio-capture': 'microphone', 'no-speech': 'silent',
                        'network': 'network', 'language-not-supported': 'languageError',
                    })[error] || 'failed';
                };
                session.onend = () => {
                    if (active === session) this.reset();
                };
                session.start();
            } catch {
                this.cancel();
                this.status = 'failed';
            }
        },

        acceptDisclosure() {
            if (!this.disclosing) return;
            this.disclosing = false;
            disclosed = true;
            this.toggle();
        },

        dismissDisclosure() { this.disclosing = false; },

        reset() {
            active = null;
            this.listening = false;
            this.stopping = false;
            this.interim = '';
        },

        cancel() {
            const previous = active;
            this.dismissDisclosure();
            this.reset();
            this.status = '';
            if (previous) {
                try { previous.abort(); } catch { /* Already disconnected. */ }
            }
        },

        destroy() { this.cancel(); },
    };
};
