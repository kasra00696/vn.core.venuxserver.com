const probe = document.getElementById('probe');
const registered = JSON.parse(document.getElementById('registered-callbacks').textContent);
const result = document.getElementById('probe-result');
const useRegisteredUrl = () => {
    probe.elements.callback.value = registered[probe.elements.service.value]?.[0] || '';
};
probe.elements.service.addEventListener('change',useRegisteredUrl);
useRegisteredUrl();
probe.addEventListener('submit',async event => {
    event.preventDefault();
    const id = probe.elements.service.value;
    const url = probe.elements.callback.value;
    if (!registered[id]?.includes(url)) {
        result.textContent = 'نشانی با فهرست مجاز این سرویس تطابق ندارد.';
        return;
    }
    const verifier = Array.from(crypto.getRandomValues(new Uint8Array(32)),
        byte => byte.toString(16).padStart(2,'0')).join('');
    if (!crypto.subtle) {
        result.textContent = 'برای اجرای آزمایش از HTTPS استفاده کنید.';
        return;
    }
    const digest = await crypto.subtle.digest('SHA-256',new TextEncoder().encode(verifier));
    const challenge = btoa(String.fromCharCode(...new Uint8Array(digest)))
        .replaceAll('+','-').replaceAll('/','_').replaceAll('=','');
    document.cookie = 'vn_probe=1; Path=/control; Secure; SameSite=Lax';
    const cookies = document.cookie.split('; ').includes('vn_probe=1');
    document.cookie = 'vn_probe=; Path=/control; Secure; Max-Age=0';
    result.textContent = 'نشانی معتبر · کوکی پنل '+(cookies?'فعال':'مسدود')+' · S256 '+challenge;
});
