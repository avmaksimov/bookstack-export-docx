@if(\DocxExport\Registry::binary() !== null)
<div data-docx-export>
    <template>
        <li><a href="#" role="menuitem" class="label-item"><span>{{ \DocxExport\Registry::text('docx') }}</span><span>.docx</span></a></li>
    </template>
    <form method="POST" action="{{ $entity->getUrl('/export/docx') }}" hidden>@csrf</form>
    <div data-docx-progress class="text-small text-muted" role="status" aria-live="polite" hidden>
        <progress style="width: 100%;" aria-label="{{ \DocxExport\Registry::text('generating') }}"></progress>
        <span>{{ \DocxExport\Registry::text('generating') }}</span>
    </div>
    <p data-docx-error class="text-small" role="alert" data-default="{{ \DocxExport\Registry::text('export_failed') }}" data-busy="{{ \DocxExport\Registry::text('busy') }}" data-timeout="{{ \DocxExport\Registry::text('timeout') }}" hidden>{{ \DocxExport\Registry::text('export_failed') }}</p>
</div>
<script nonce="{{ $cspNonce ?? '' }}">
(() => {
    'use strict';
    const root = document.currentScript.previousElementSibling;
    const menu = document.querySelector('#export-menu [role="menu"]');
    if (!menu) return;
    const item = root.querySelector('template').content.firstElementChild.cloneNode(true);
    const trigger = item.querySelector('a');
    const form = root.querySelector('form');
    const progress = root.querySelector('[data-docx-progress]');
    const error = root.querySelector('[data-docx-error]');
    menu.append(item);
    let busy = false;
    trigger.addEventListener('click', async event => {
        event.preventDefault();
        if (busy) return;
        busy = true;
        error.hidden = true;
        error.textContent = error.dataset.default;
        progress.hidden = false;
        trigger.setAttribute('aria-disabled', 'true');
        const toggle = document.querySelector('#export-menu button[aria-expanded="true"]');
        if (toggle) toggle.click();
        const cursor = document.body.style.cursor;
        document.body.style.cursor = 'wait';
        let objectUrl;
        try {
            const response = await fetch(form.action, {
                method: 'POST', body: new FormData(form), credentials: 'same-origin', redirect: 'error'
            });
            if (!response.ok) {
                if (response.status === 429) error.textContent = error.dataset.busy;
                if (response.status === 504) error.textContent = error.dataset.timeout;
                throw new Error('Export failed');
            }
            const blob = await response.blob();
            const signature = new Uint8Array(await blob.slice(0, 4).arrayBuffer());
            if (signature.length !== 4 || signature[0] !== 80 || signature[1] !== 75 || signature[2] !== 3 || signature[3] !== 4) {
                throw new Error('Unexpected export response');
            }
            const disposition = response.headers.get('Content-Disposition') || '';
            let filename = 'document.docx';
            const encoded = disposition.match(/filename\*=UTF-8''([^;]+)/i);
            const plain = disposition.match(/filename="([^"]+)"|filename=([^;]+)/i);
            if (encoded) {
                try { filename = decodeURIComponent(encoded[1]); } catch (_) {}
            } else if (plain) {
                filename = (plain[1] || plain[2]).trim();
            }
            filename = filename.replace(/[\\/\x00-\x1f\x7f]/g, '_');
            objectUrl = URL.createObjectURL(blob);
            const link = document.createElement('a');
            link.href = objectUrl;
            link.download = filename;
            document.body.append(link);
            try { link.click(); } finally { link.remove(); }
        } catch (_) {
            error.hidden = false;
        } finally {
            if (objectUrl) setTimeout(() => URL.revokeObjectURL(objectUrl), 60000);
            document.body.style.cursor = cursor;
            trigger.removeAttribute('aria-disabled');
            progress.hidden = true;
            busy = false;
        }
    });
})();
</script>
@endif
