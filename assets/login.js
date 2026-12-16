const QR_REFRESH_MS = 1000;

const STATUS_PAUSE_MS = 250;

const OTHER_TAB_PAUSE_MS = 1000;

const IS_PHONE_OR_TABLET = /Android|iPhone|iPad|iPod/i.test(navigator.userAgent)
    || (/Macintosh/i.test(navigator.userAgent) && navigator.maxTouchPoints > 1);

const UNREACHABLE = { state: 'FAILED', message: 'The server could not be reached. Check your connection and try again.' };

const root = document.getElementById('smart-id-login');
if (root) {
    setUpLogin(root);
}

function setUpLogin(root) {
    const urls = {
        deviceLink: root.dataset.deviceLinkUrl,
        notification: root.dataset.notificationUrl,
        qrCode: root.dataset.qrCodeUrl,
        status: root.dataset.statusUrl,
        signedIn: root.dataset.signedInUrl,
    };
    const csrfToken = root.dataset.csrfToken;
    const find = (role) => root.querySelector(`[data-role="${role}"]`);

    const tabs = [...root.querySelectorAll('.login-tab')];
    const panels = { qr: root.querySelector('#panel-qr'), id: root.querySelector('#panel-id') };
    const qrImage = find('qr-image');
    const qrPlaceholder = find('qr-placeholder');
    const qrStatus = find('qr-status');
    const qrRetry = find('qr-retry');
    const qrIntro = find('qr-intro');
    const appLink = find('app-link');
    const appLinkBlock = find('app-link-block');
    const appLinkMissing = find('app-link-missing');
    const idForm = find('id-form');
    const idWaiting = find('id-waiting');
    const idStatus = find('id-status');
    const verificationCode = find('verification-code');
    const completeForm = find('complete-form');

    if (IS_PHONE_OR_TABLET) {
        tabs[0].textContent = 'Smart-ID app';
    }

    let attempt = 0;
    let qrTimer = null;

    function newAttempt() {
        clearInterval(qrTimer);
        qrTimer = null;

        return ++attempt;
    }

    async function request(url, options = {}) {
        try {
            const response = await fetch(url, {
                ...options,
                headers: { Accept: 'application/json', 'X-CSRF-Token': csrfToken },
                credentials: 'same-origin',
            });

            return await response.json();
        } catch {
            return UNREACHABLE;
        }
    }

    function setStatus(element, text, isError = false) {
        element.textContent = text;
        element.classList.toggle('is-error', isError);
    }

    async function startQrCode() {
        const mine = newAttempt();
        hideAppLink();
        qrImage.hidden = true;
        qrPlaceholder.hidden = false;
        qrPlaceholder.textContent = 'Preparing the QR code…';
        qrRetry.hidden = true;
        setStatus(qrStatus, '');

        const reply = await request(urls.deviceLink, { method: 'POST' });
        if (mine !== attempt) {
            return;
        }
        if (!reply.qrCode) {
            failQrCode(reply.message);

            return;
        }

        showQrCode(reply.qrCode);
        const hasAppLink = showAppLink(reply.appLink);
        setStatus(qrStatus, hasAppLink ? 'Waiting for you to confirm in the Smart-ID app…' : 'Waiting for you to scan the code…');

        qrTimer = setInterval(async () => {
            const fresh = await request(urls.qrCode);
            if (mine === attempt && fresh.qrCode) {
                showQrCode(fresh.qrCode);
            }
        }, QR_REFRESH_MS);

        waitUntilComplete(mine, failQrCode);
    }

    function showQrCode(dataUri) {
        qrImage.src = dataUri;
        qrImage.hidden = false;
        qrPlaceholder.hidden = true;
    }

    function showAppLink(link) {
        const usable = IS_PHONE_OR_TABLET && Boolean(link);
        if (usable) {
            appLink.href = link;
        }
        appLinkBlock.hidden = !usable;
        qrIntro.hidden = usable;
        if (appLinkMissing) {
            appLinkMissing.hidden = !IS_PHONE_OR_TABLET || usable;
        }

        return usable;
    }

    function hideAppLink() {
        appLink.removeAttribute('href');
        appLinkBlock.hidden = true;
        qrIntro.hidden = false;
    }

    function showConfirmedInApp() {
        clearInterval(qrTimer);
        qrTimer = null;
        hideAppLink();
        qrIntro.hidden = true;
        qrImage.hidden = true;
        qrPlaceholder.hidden = false;
        qrPlaceholder.textContent = 'Confirmed in the Smart-ID app.';
        qrRetry.hidden = false;
        setStatus(qrStatus, 'Signing you in, in the tab that the Smart-ID app opened…');
    }

    function failQrCode(message) {
        newAttempt();
        hideAppLink();
        qrImage.hidden = true;
        qrPlaceholder.hidden = false;
        qrPlaceholder.textContent = 'This QR code is no longer valid.';
        qrRetry.hidden = false;
        setStatus(qrStatus, message || 'Signing in with Smart-ID failed. Please try again.', true);
    }

    async function startNotification() {
        const mine = newAttempt();
        const submit = idForm.querySelector('button[type="submit"]');
        submit.disabled = true;
        setStatus(idStatus, 'Sending a notification to your phone…');

        const reply = await request(urls.notification, { method: 'POST', body: new FormData(idForm) });
        submit.disabled = false;
        if (mine !== attempt) {
            return;
        }
        if (!reply.verificationCode) {
            failNotification(reply.message);

            return;
        }

        verificationCode.textContent = reply.verificationCode;
        idForm.hidden = true;
        idWaiting.hidden = false;
        setStatus(idStatus, 'Waiting for you to confirm in the Smart-ID app…');

        waitUntilComplete(mine, failNotification);
    }

    function resetNotification() {
        newAttempt();
        idForm.hidden = false;
        idWaiting.hidden = true;
        verificationCode.textContent = '';
        setStatus(idStatus, '');
    }

    function failNotification(message) {
        resetNotification();
        setStatus(idStatus, message || 'Signing in with Smart-ID failed. Please try again.', true);
    }

    async function waitUntilComplete(mine, onFailure) {
        while (mine === attempt) {
            const reply = await request(urls.status);
            if (mine !== attempt) {
                return;
            }

            if ('COMPLETE' === reply.state) {
                newAttempt();
                completeForm.submit();

                return;
            }

            if ('CONFIRMED_IN_APP' === reply.state) {
                showConfirmedInApp();
                await new Promise((resolve) => setTimeout(resolve, OTHER_TAB_PAUSE_MS));

                continue;
            }

            if ('SIGNED_IN' === reply.state) {
                newAttempt();
                window.location.assign(urls.signedIn);

                return;
            }

            if ('RUNNING' !== reply.state) {
                onFailure(reply.message);

                return;
            }

            await new Promise((resolve) => setTimeout(resolve, STATUS_PAUSE_MS));
        }
    }

    function showFlow(flow) {
        for (const tab of tabs) {
            tab.setAttribute('aria-selected', String(tab.dataset.flow === flow));
        }
        panels.qr.hidden = 'qr' !== flow;
        panels.id.hidden = 'id' !== flow;

        if ('qr' === flow) {
            startQrCode();
        } else {
            resetNotification();
            idForm.querySelector('input').focus();
        }
    }

    for (const tab of tabs) {
        tab.addEventListener('click', () => showFlow(tab.dataset.flow));
    }
    qrRetry.addEventListener('click', startQrCode);
    appLink.addEventListener('click', () => {
        setStatus(qrStatus, 'Finish signing in in the Smart-ID app. It brings you back here when you are done.');
    });
    find('id-cancel').addEventListener('click', resetNotification);
    idForm.addEventListener('submit', (event) => {
        event.preventDefault();
        startNotification();
    });

    showFlow('qr');
}
