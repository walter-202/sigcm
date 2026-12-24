<div
    x-data="{
        supported: typeof window !== 'undefined' && ('SpeechRecognition' in window || 'webkitSpeechRecognition' in window),
        listening: false,
        recognition: null,
        toggle() {
            if (! this.supported) { return; }
            if (this.listening && this.recognition) {
                this.recognition.stop();
                this.listening = false;
                return;
            }
            const SpeechRecognition = window.SpeechRecognition || window.webkitSpeechRecognition;
            this.recognition = new SpeechRecognition();
            this.recognition.lang = @js($locale ?? config('voice-form-fill.default_locale', 'es-BO'));
            this.recognition.continuous = true;
            this.recognition.interimResults = false;
            this.recognition.onresult = (event) => {
                let text = '';
                for (let i = event.resultIndex; i < event.results.length; i++) {
                    if (event.results[i].isFinal) {
                        text += event.results[i][0].transcript + ' ';
                    }
                }
                if (text.trim() !== '' && this.$refs.transcript) {
                    const current = this.$refs.transcript.value.trim();
                    this.$refs.transcript.value = (current ? current + ' ' : '') + text.trim();
                    this.$refs.transcript.dispatchEvent(new Event('input', { bubbles: true }));
                }
            };
            this.recognition.onend = () => { this.listening = false; };
            this.recognition.start();
            this.listening = true;
        }
    }"
    class="space-y-2"
>
    <div class="flex items-center justify-between gap-2">
        <button
            type="button"
            x-show="supported"
            x-on:click="toggle()"
            class="inline-flex items-center rounded-md px-3 py-1.5 text-sm font-medium border"
            x-text="listening ? 'Detener dictado' : 'Iniciar dictado'"
        ></button>
        <span class="text-xs opacity-75">{{ __('voice-form-fill::messages.review_notice') }}</span>
    </div>

    <textarea
        x-ref="transcript"
        rows="4"
        class="w-full rounded-md border p-2 text-sm"
        {{ $attributes }}
    ></textarea>
</div>
