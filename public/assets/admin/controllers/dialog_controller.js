import { Controller } from '../vendor/stimulus.js';

export default class extends Controller {
    static targets = ['dialog', 'content'];

    async open(event) {
        if (!this.dialogTarget.showModal) return;
        event.preventDefault();
        event.stopPropagation();
        const link = event.currentTarget;
        try {
            const response = await fetch(link.dataset.panelUrl, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error('Unable to load');
            this.contentTarget.innerHTML = await response.text();
            this.dialogTarget.showModal();
            this.contentTarget.querySelector('[data-dialog-close]')?.focus();
        } catch (_) {
            window.location.assign(link.href);
        }
    }

    close() { this.dialogTarget.close(); }

    async confirm(event) {
        event.preventDefault();
        event.stopPropagation();
        const link = event.currentTarget;
        try {
            const response = await fetch(link.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
            if (!response.ok) throw new Error('Unable to load');
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const content = page.querySelector('article.content') || page.querySelector('main');
            if (!content) throw new Error('Missing content');
            content.querySelectorAll('form:not([action]), form[action=""]').forEach(form => { form.action = link.href; });
            this.contentTarget.replaceChildren(content);
            const heading = this.contentTarget.querySelector('h1, h2');
            if (heading) heading.id = 'ad4-dialog-title';
            this.contentTarget.querySelector('input, button, a')?.focus();
        } catch (_) {
            window.location.assign(link.href);
        }
    }
}
