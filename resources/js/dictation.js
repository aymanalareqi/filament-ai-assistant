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
        finalText: '',
        interim: '',
        get preview() { return [this.finalText, this.interim].filter(Boolean).join(' '); },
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

                session.onresult = ({ results }) => {
                    if (active !== session) return;
                    const finals = [];
                    const interim = [];
                    for (const result of Array.from(results)) {
                        const text = result[0].transcript.trim();
                        if (text) (result.isFinal ? finals : interim).push(text);
                    }
                    this.finalText = finals.join(' ');
                    this.interim = interim.join(' ');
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
                    if (active !== session) return;
                    const text = this.finalText;
                    this.reset();
                    const current = this.$el.closest('form')?.querySelector('textarea');
                    if (!text || !current?.isConnected || current.disabled || current.readOnly) return;
                    const separator = current.value && !/\s$/.test(current.value) ? ' ' : '';
                    const next = current.value + separator + text;
                    if (current.maxLength >= 0 && next.length > current.maxLength) {
                        this.status = 'limit';
                        return;
                    }
                    current.value = next;
                    current.dispatchEvent(new Event('input', { bubbles: true }));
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
            this.finalText = '';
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
