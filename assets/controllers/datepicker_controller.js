// SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
//
// SPDX-License-Identifier: AGPL-3.0-or-later

/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import 'litepicker';

export default class extends Controller {
    static targets = ['input'];
    static values = {
        format: { type: String, default: 'YYYY-MM-DD' },
        lang: { type: String, default: 'de' },
    };

    connect() {
        this.picker = new window.Litepicker({
            element: this.inputTarget,
            format: this.formatValue,
            lang: this.langValue,
            resetButton: true,
            autoApply: true,
        });

        // Litepicker listens to 'change' on its own input and emits 'selected' again;
        // without the guard the forwarded event loops until the call stack overflows (#346).
        let dispatching = false;
        const dispatchChange = () => {
            if (dispatching) {
                return;
            }
            dispatching = true;
            try {
                this.inputTarget.dispatchEvent(new Event('change', { bubbles: true }));
            } finally {
                dispatching = false;
            }
        };
        this.picker.on('selected', dispatchChange);
        this.picker.on('clear:selection', dispatchChange);
    }

    disconnect() {
        this.picker?.destroy();
    }
}
