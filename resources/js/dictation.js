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
                let committed = 0;

                session.onresult = ({ results }) => {
                    if (active !== session) return;
                    if (!input.isConnected || input.disabled || input.readOnly) {
                        this.cancel();
                        return;
                    }
                    const pending = [];
                    for (let i = committed; i < results.length; i++) {
                        const text = results[i][0].transcript.trim();
                        if (!results[i].isFinal) {
                            pending.push(text);
                            continue;
                        }
                        committed = i + 1;
                        if (!text) continue;
                        const separator = input.value && !/\s$/.test(input.value) ? ' ' : '';
                        const next = input.value + separator + text;
                        if (input.maxLength >= 0 && next.length > input.maxLength) {
                            this.cancel();
                            this.status = 'limit';
                            return;
                        }
                        input.value = next;
                        input.dispatchEvent(new Event('input', { bubbles: true }));
                    }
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
