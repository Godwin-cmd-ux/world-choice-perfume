import axios from 'axios';
window.axios = axios;

window.axios.defaults.headers.common['X-Requested-With'] = 'XMLHttpRequest';

// Keep AJAX calls on the same live CSRF token the rest of the page uses.
// Reading the meta tag per request (instead of once at page load) means a
// token refreshed after a sign-in or profile save is picked up automatically.
function wcpCsrfToken() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
}

window.wcpCsrfToken = wcpCsrfToken;

const initialToken = wcpCsrfToken();
if (initialToken) {
    window.axios.defaults.headers.common['X-CSRF-TOKEN'] = initialToken;
}

window.axios.interceptors.request.use(function (config) {
    const token = wcpCsrfToken();
    if (token) {
        config.headers = config.headers || {};
        config.headers['X-CSRF-TOKEN'] = token;
    }

    return config;
});
