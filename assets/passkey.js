(() => {
    if (!window.PublicKeyCredential || !PublicKeyCredential.parseCreationOptionsFromJSON ||
        !PublicKeyCredential.parseRequestOptionsFromJSON) return;
    const encode = bytes => btoa(String.fromCharCode(...new Uint8Array(bytes)));
    for (const button of document.querySelectorAll('[data-passkey]')) {
        button.hidden = false;
        button.addEventListener('click', async () => {
            const form = button.form;
            const mode = button.dataset.passkey;
            const output = form.querySelector('[role=status]');
            const data = new FormData();
            data.set('mode',mode);
            data.set('csrf_token',form.elements.csrf_token.value);
            async function send() {
                const response = await fetch('/api/passkey.php',{method:'POST',body:data});
                const reply = await response.json();
                if (!reply.success) throw new Error(reply.message);
                return reply.options;
            }
            button.disabled = true;
            try {
                if (mode !== 'remove') {
                    const options = await send();
                    const key = mode === 'create'
                        ? await navigator.credentials.create({publicKey:PublicKeyCredential.parseCreationOptionsFromJSON(options)})
                        : await navigator.credentials.get({publicKey:PublicKeyCredential.parseRequestOptionsFromJSON(options)});
                    data.set('rawId',encode(key.rawId));
                    for (const field of ['clientDataJSON','attestationObject','authenticatorData','signature']) {
                        if (key.response[field]) data.set(field,encode(key.response[field]));
                    }
                }
                if (mode !== 'get') data.set('password',form.elements.password.value);
                data.set('otp',form.elements.otp?.value || '');
                await send();
                location.reload();
            } catch (error) {
                output.textContent = error instanceof DOMException ? 'درخواست کلید عبور لغو شد.' : error.message;
            } finally {
                button.disabled = false;
            }
        });
    }
})();
