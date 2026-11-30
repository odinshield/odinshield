// SPDX-FileCopyrightText: 2026 André Gommlich, www.odinshield.net
//
// SPDX-License-Identifier: AGPL-3.0-or-later

import { Controller } from '@hotwired/stimulus';

// A help link may point at a collapsed FAQ <details> (#304). The browser scrolls to it but
// leaves it closed, so the answer stays hidden — open it on arrival and on later hash changes.
export default class extends Controller {
    connect() {
        this.openTarget = this.openTarget.bind(this);
        window.addEventListener('hashchange', this.openTarget);
        this.openTarget();
    }

    disconnect() {
        window.removeEventListener('hashchange', this.openTarget);
    }

    openTarget() {
        const id = decodeURIComponent(window.location.hash.slice(1));
        if (!id) return;

        const target = document.getElementById(id);
        if (!(target instanceof HTMLDetailsElement)) return;

        target.open = true;
        target.scrollIntoView();
    }
}
