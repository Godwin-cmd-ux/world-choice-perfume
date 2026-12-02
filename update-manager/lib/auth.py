"""Administrator sign-in for the release dashboard.

The password is never written into source, and it is never compared in plain
text when a hash is configured:

    [admin]
    password_sha256 = "<sha256 hex of the password>"

Generate the hash with:

    python -c "import hashlib,getpass;print(hashlib.sha256(getpass.getpass().encode()).hexdigest())"

A plain `password` value is still accepted for a first local run, but the
dashboard warns about it, and production must use the hash (or, better, an
environment variable supplied by the host).

Failed attempts are throttled per session: after MAX_ATTEMPTS the form locks for
LOCK_SECONDS. Signing out clears the session state, and the session itself is
tied to Streamlit's session — no cookie, token or password is ever stored in the
browser.
"""

from __future__ import annotations

import hashlib
import hmac
import os
import time
from typing import Any

import streamlit as st

MAX_ATTEMPTS = 5
LOCK_SECONDS = 300
SESSION_KEY = "wcp_release_admin"
ATTEMPTS_KEY = "wcp_release_attempts"
LOCKED_UNTIL_KEY = "wcp_release_locked_until"


def setting(section: str, key: str) -> str:
    try:
        value = st.secrets[section][key]
    except Exception:  # noqa: BLE001 - Streamlit raises its own error types
        value = None

    if value in (None, ""):
        value = os.environ.get(f"{section.upper()}_{key.upper()}", "")

    return str(value or "")


def configured_username() -> str:
    return setting("admin", "username") or "admin"


def _password_ok(candidate: str) -> bool:
    hashed = setting("admin", "password_sha256")
    plain = setting("admin", "password")

    if hashed:
        digest = hashlib.sha256(candidate.encode("utf-8")).hexdigest()
        return hmac.compare_digest(digest, hashed.strip().lower())

    if plain:
        return hmac.compare_digest(candidate, plain)

    return False


def credentials_configured() -> bool:
    return bool(setting("admin", "password_sha256") or setting("admin", "password"))


def is_authenticated() -> bool:
    return bool(st.session_state.get(SESSION_KEY))


def sign_out() -> None:
    for key in (SESSION_KEY, ATTEMPTS_KEY, LOCKED_UNTIL_KEY):
        st.session_state.pop(key, None)


def _locked_for() -> int:
    until = float(st.session_state.get(LOCKED_UNTIL_KEY) or 0)
    remaining = int(until - time.time())
    return max(0, remaining)


def require_login(api_base: str) -> None:
    """Render the sign-in form and stop the script until authenticated."""

    if is_authenticated():
        return

    st.title("World Choice Perfume")
    st.caption("Mobile release manager")

    if not credentials_configured():
        st.error(
            "No administrator password is configured. Add `[admin] password_sha256` "
            "to update-manager/.streamlit/secrets.toml (see secrets.example.toml)."
        )
        st.stop()

    remaining = _locked_for()

    if remaining > 0:
        st.warning(f"Too many failed attempts. Try again in {remaining} seconds.")
        st.stop()

    with st.form("login"):
        username = st.text_input("Username", value=configured_username())
        password = st.text_input("Password", type="password")
        submitted = st.form_submit_button("Sign in", type="primary")

    if not submitted:
        st.caption(f"Server: {api_base}")
        st.stop()

    if hmac.compare_digest(username.strip(), configured_username()) and _password_ok(password):
        st.session_state[SESSION_KEY] = username.strip()
        st.session_state[ATTEMPTS_KEY] = 0
        st.rerun()

    attempts = int(st.session_state.get(ATTEMPTS_KEY) or 0) + 1
    st.session_state[ATTEMPTS_KEY] = attempts

    if attempts >= MAX_ATTEMPTS:
        st.session_state[LOCKED_UNTIL_KEY] = time.time() + LOCK_SECONDS
        st.session_state[ATTEMPTS_KEY] = 0
        st.error("Too many failed attempts. Sign-in is locked for five minutes.")
    else:
        st.error(f"Those credentials are not valid. {MAX_ATTEMPTS - attempts} attempt(s) left.")

    st.stop()


def render_account_box() -> None:  # pragma: no cover - UI only
    with st.sidebar:
        st.caption(f"Signed in as **{st.session_state.get(SESSION_KEY, 'admin')}**")
        if st.button("Sign out", use_container_width=True):
            sign_out()
            st.rerun()


def secret_metadata() -> dict[str, Any]:
    """Non-secret description of where the credentials came from (for the UI)."""

    return {
        "username": configured_username(),
        "hashed": bool(setting("admin", "password_sha256")),
        "plain": not bool(setting("admin", "password_sha256")) and bool(setting("admin", "password")),
    }
