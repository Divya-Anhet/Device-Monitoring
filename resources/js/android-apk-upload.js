const signatureStatus = {
    approved: 'Approved for this organization',
    not_approved: 'Not approved. Verify the fingerprint with the application owner or a trusted source before approval.',
    revoked: 'Revoked for this organization. Review the existing decision before requesting approval.',
    invalid_signature: 'Invalid signature',
    unable_to_verify: 'Unable to verify',
    unsupported: 'Unsupported signing configuration. A single current signer is required.',
};

const limitErrors = {
    application_file_limit: 'The selected APK exceeds the application file limit.',
    php_upload_max_filesize: 'PHP rejected the file at its upload_max_filesize limit.',
    php_post_max_size: 'PHP rejected the multipart request at its post_max_size limit.',
    multipart_form_limit: 'PHP rejected the file at the multipart form limit.',
};

function describeBytes(bytes) {
    const mib = new Intl.NumberFormat(undefined, { maximumFractionDigits: 2 }).format(bytes / 1048576);
    return mib + ' MiB (' + new Intl.NumberFormat().format(bytes) + ' bytes)';
}

function describeSizeLimit(selectedBytes, maximumBytes) {
    return 'Selected APK is ' + describeBytes(selectedBytes) + '. Dashboard maximum is ' + describeBytes(maximumBytes) + '.';
}

document.querySelectorAll('[data-apk-review]').forEach(section => {
    const form = section.querySelector('form');
    const file = form.elements.apk;
    const maxBytes = Number(form.dataset.apkMaxBytes);
    const name = form.elements.name;
    const metadata = form.querySelector('[data-apk-metadata]');
    const status = form.querySelector('[data-apk-status]');
    const retry = form.querySelector('[data-apk-retry]');
    const signerButton = form.querySelector('[data-apk-review-signer]');
    const submit = form.querySelector('[data-apk-submit]');
    const signerForm = document.querySelector('[data-apk-signer-form]');
    let review = null;
    let active = null;

    async function send(url, data, signal, apkBytes = null) {
        const response = await fetch(url, { method: 'POST', body: data, signal, headers: { Accept: 'application/json' } });
        const result = (response.headers.get('Content-Type')?.includes('application/json')
            ? await response.json().catch(() => null)
            : null) ?? {};
        if (!response.ok) {
            if (response.status === 413 && apkBytes !== null) {
                const maximum = Number.isSafeInteger(result.max_bytes) ? result.max_bytes : maxBytes;
                const reason = limitErrors[result.limit_stage] ??
                    'The server rejected the upload request (HTTP 413). Ask the administrator to check the proxy and PHP request limits.';
                throw new Error(reason + ' ' + describeSizeLimit(apkBytes, maximum));
            }
            const errors = Object.values(result.errors ?? {}).flat();
            const message = errors.join(' ') || result.message || 'The server could not complete the request.';
            throw new Error([signatureStatus[result.signer_status], message].filter(Boolean).join('. '));
        }
        return result;
    }

    function showMetadata(data) {
        const rows = [
            ['Application name', data.name + (data.name_is_fallback ? ' (package name fallback)' : '')],
            ['Package name', data.package_id],
            ['Version name', data.version_name],
            ['Version code', data.version_code],
            ['File size', new Intl.NumberFormat().format(data.size_bytes) + ' bytes'],
            ['Minimum SDK', data.min_sdk],
            ['Target SDK', data.target_sdk],
            ['APK SHA-256', data.sha256],
            ['Signing certificate SHA-256', data.signers.join(', ') || null],
            ['Signature verification', 'Verified'],
            ['Certificate approval', signatureStatus[data.signer_status]],
        ];
        metadata.replaceChildren(...rows.map(([label, value]) => {
            const row = document.createElement('div');
            const title = document.createElement('dt');
            const detail = document.createElement('dd');
            title.className = 'font-medium';
            detail.className = '[overflow-wrap:anywhere] text-slate-600';
            title.textContent = label;
            detail.textContent = value ?? 'Unavailable';
            row.append(title, detail);
            return row;
        }));
        metadata.hidden = false;
    }

    async function analyze() {
        active?.abort();
        review = null;
        metadata.hidden = true;
        name.closest('label').hidden = true;
        signerButton.hidden = true;
        submit.disabled = true;
        retry.disabled = true;
        status.textContent = '';
        if (!file.files.length) return;

        const selected = file.files[0];
        if (selected.size > maxBytes) {
            status.textContent = 'The selected APK is too large. ' + describeSizeLimit(selected.size, maxBytes);
            return;
        }

        const request = new AbortController();
        active = request;
        status.textContent = 'Analyzing APK and verifying its signature…';
        const data = new FormData();
        data.set('_token', form.elements._token.value);
        data.set('apk', selected);
        try {
            const result = await send(form.dataset.analyzeUrl, data, request.signal, selected.size);
            if (active !== request) return;
            review = result;
            showMetadata(review.metadata);
            status.textContent = 'APK analysis complete.';
            name.closest('label').hidden = !review.metadata.name_is_fallback;
            signerButton.hidden = !['not_approved', 'revoked'].includes(review.metadata.signer_status);
            submit.disabled = review.metadata.signer_status !== 'approved';
        } catch (error) {
            if (active === request) status.textContent = error.message;
        } finally {
            if (active === request) retry.disabled = false;
        }
    }

    file.addEventListener('change', () => {
        name.value = '';
        analyze();
    });
    retry.addEventListener('click', analyze);
    signerButton.addEventListener('click', () => {
        signerForm.elements.fingerprint.value = review.metadata.signers[0];
        signerForm.elements.reason.focus();
    });
    signerForm.addEventListener('submit', async event => {
        if (!review || signerForm.elements.fingerprint.value.trim().toLowerCase() !== review.metadata.signers[0]) return;

        event.preventDefault();
        const data = new FormData(signerForm, event.submitter);
        const feedback = signerForm.querySelector('[data-signer-feedback]');
        const buttons = signerForm.querySelectorAll('button');
        buttons.forEach(button => button.disabled = true);
        feedback.textContent = 'Saving certificate decision…';
        try {
            await send(signerForm.action, data);
            feedback.textContent = 'Certificate decision saved. Rechecking selected APK.';
            await analyze();
            feedback.textContent = 'Certificate decision saved. Review the updated APK status above.';
        } catch (error) {
            feedback.textContent = error.message;
        } finally {
            buttons.forEach(button => button.disabled = false);
        }
    });
    form.addEventListener('submit', async event => {
        event.preventDefault();
        if (submit.disabled || !review || !file.files.length) return;

        const selectedBytes = file.files[0].size;
        if (selectedBytes > maxBytes) {
            status.textContent = 'The selected APK is too large. ' + describeSizeLimit(selectedBytes, maxBytes);
            return;
        }

        const data = new FormData(form);
        data.set('review', review.review);
        if (!review.metadata.name_is_fallback) data.delete('name');
        submit.disabled = true;
        retry.disabled = true;
        file.disabled = true;
        status.textContent = 'Validating and uploading APK…';
        try {
            await send(form.action, data, undefined, selectedBytes);
            window.location.reload();
        } catch (error) {
            status.textContent = error.message;
            submit.disabled = false;
            retry.disabled = false;
            file.disabled = false;
        }
    });
});
