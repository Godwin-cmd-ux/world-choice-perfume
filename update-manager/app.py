"""World Choice Perfume — mobile release manager.

A password-protected administrator dashboard for the update system:

  * registers official versions by hand (never from commits);
  * reviews what GitHub Actions and EAS produced;
  * approves (publishes) or withdraws a release;
  * configures mandatory updates and the minimum supported version;
  * shows the build status, the release history and the audit trail.

Supabase/Postgres holds the registry and Laravel owns the APK binaries, but this
dashboard touches neither directly: every action goes through the authenticated
release API, which enforces the rules and writes the audit log. The bearer token
lives in `.streamlit/secrets.toml`, so no privileged credential is ever entered
into a browser or embedded in the page.

Run it from this directory:

    pip install -r requirements.txt
    streamlit run app.py
"""

from __future__ import annotations

import time
from typing import Any

import requests
import streamlit as st

from lib.api import ApiError, ReleaseApi
from lib import auth

st.set_page_config(
    page_title="World Choice Perfume — Release Manager",
    page_icon="🧴",
    layout="wide",
)

CHANNELS = ["production", "staging"]
RELEASE_TYPES = {"ota": "OTA (EAS Update)", "full_apk": "Full APK (installation)"}
STATUS_COLOURS = {
    "published": "green",
    "pending": "orange",
    "draft": "grey",
    "withdrawn": "red",
}


# ----------------------------------------------------------------------
# helpers
# ----------------------------------------------------------------------


def api_client() -> ReleaseApi | None:
    base_url = auth.setting("laravel", "base_url")
    token = auth.setting("laravel", "token")

    if not base_url or not token:
        st.error(
            "The release server is not configured. Set `[laravel] base_url` and `token` "
            "in update-manager/.streamlit/secrets.toml."
        )
        return None

    return ReleaseApi(base_url, token)


def safe(loader, default=None):
    """Run an API call, turning a refusal into an on-page error."""

    try:
        return loader()
    except ApiError as error:
        st.error(str(error))
        return default


def human_bytes(size: Any) -> str:
    try:
        value = int(size)
    except (TypeError, ValueError):
        return "—"

    if value <= 0:
        return "—"

    for unit in ("B", "KB", "MB", "GB"):
        if value < 1024 or unit == "GB":
            return f"{value:.1f} {unit}" if unit != "B" else f"{value} B"
        value /= 1024

    return f"{value:.1f} GB"


def when(value: Any) -> str:
    if not value:
        return "—"

    text = str(value).replace("T", " ").replace("Z", "")

    return text[:19]


def badge(status: str) -> str:
    colour = STATUS_COLOURS.get(status, "grey")

    return f":{colour}[**{status.upper()}**]"


def release_label(release: dict[str, Any]) -> str:
    return f"{release.get('version')} (build {release.get('build_number')}) — {release.get('release_type')} — {release.get('status')}"


def releases_table(releases: list[dict[str, Any]]) -> None:
    if not releases:
        st.info("Nothing to show yet.")
        return

    rows = [
        {
            "Version": release.get("version"),
            "Build": release.get("build_number"),
            "Type": "OTA" if release.get("release_type") == "ota" else "APK",
            "Channel": release.get("channel"),
            "Mandatory": "yes" if release.get("mandatory") else "no",
            "Min supported": release.get("minimum_supported_version") or "—",
            "Status": release.get("status"),
            "APK stored": "yes" if release.get("has_artifact") else "no",
            "Published": when(release.get("published_at")),
        }
        for release in releases
    ]

    st.dataframe(rows, use_container_width=True, hide_index=True)


def policy_form(api: ReleaseApi, release: dict[str, Any], key_prefix: str) -> None:
    """Edit the update policy of a release (allowed after publication too)."""

    with st.form(f"{key_prefix}-policy-{release['id']}"):
        col_a, col_b = st.columns(2)
        mandatory = col_a.checkbox("Mandatory update", value=bool(release.get("mandatory")))
        minimum = col_b.text_input(
            "Minimum supported version",
            value=release.get("minimum_supported_version") or "",
            help="An installation below this version must update.",
        )
        notes = st.text_area("Release notes", value=release.get("release_notes") or "", height=90)

        if st.form_submit_button("Save policy", type="primary"):
            payload = {
                "mandatory": mandatory,
                "minimum_supported_version": minimum.strip() or None,
                "release_notes": notes.strip(),
            }

            if safe(lambda: api.update(release["id"], payload)):
                st.success("Release policy updated.")
                st.rerun()


def publish_release(api: ReleaseApi, release: dict[str, Any]) -> None:
    if st.button("Approve & publish", key=f"publish-{release['id']}", type="primary"):
        result = safe(lambda: api.publish(release["id"]))

        if result:
            st.success(result.get("message", "Release published."))
            st.rerun()


def withdraw_release(api: ReleaseApi, release: dict[str, Any]) -> None:
    confirm = st.checkbox(
        "I understand users will stop receiving this release",
        key=f"confirm-withdraw-{release['id']}",
    )

    if st.button("Withdraw", key=f"withdraw-{release['id']}", disabled=not confirm):
        result = safe(lambda: api.withdraw(release["id"]))

        if result:
            st.success(result.get("message", "Release withdrawn."))
            st.rerun()


# ----------------------------------------------------------------------
# sections
# ----------------------------------------------------------------------


def section_overview(api: ReleaseApi) -> None:
    st.header("Overview")

    payload = safe(lambda: api.releases())
    if not payload:
        return

    releases = payload.get("releases") or []
    current = payload.get("current")
    counts = payload.get("counts") or {}

    col1, col2, col3, col4 = st.columns(4)
    col1.metric("Production version", (current or {}).get("version", "none"))
    col1.caption(f"build {(current or {}).get('build_number', '—')}")
    col2.metric("Pending approval", counts.get("pending", 0))
    col3.metric("Published", counts.get("published", 0))
    col4.metric("Withdrawn", counts.get("withdrawn", 0))

    if current:
        st.subheader("Current production release")
        st.markdown(
            f"{badge(current.get('status', ''))} **{current.get('version')}** "
            f"(build {current.get('build_number')}) — "
            f"{'OTA' if current.get('release_type') == 'ota' else 'Full APK'} — "
            f"published {when(current.get('published_at'))}"
        )
        if current.get("release_notes"):
            st.caption(current["release_notes"])
    else:
        st.warning("Nothing is published on production yet. The app receives no update prompt until a release is published.")

    pending = [release for release in releases if release.get("status") == "pending"]

    if pending:
        st.subheader("Waiting for your approval")
        releases_table(pending)
        st.caption("Open *Pending releases* to review and publish.")

    st.subheader("What an installed app would be told")
    col_a, col_b = st.columns(2)
    check_version = col_a.text_input("Installed version", value=(current or {}).get("version", "1.0.0"))
    check_build = col_b.number_input("Installed build number", min_value=0, value=int((current or {}).get("build_number") or 1))

    if st.button("Preview the update decision"):
        manifest = api.public_manifest(check_version.strip(), int(check_build) or None)
        decision = manifest.get("decision", "unknown")
        st.json({key: manifest.get(key) for key in (
            "decision", "version", "build_number", "release_type", "mandatory",
            "eas_update_id", "apk_sha256", "requires_intermediate_install", "message",
        )})
        st.caption({
            "no_update": "That installation is up to date.",
            "ota_update": "It receives an in-app OTA update.",
            "full_installation": "It must install a new APK.",
            "incompatible_or_unsupported": "No compatible path — the APK is required.",
        }.get(decision, ""))


def section_current(api: ReleaseApi) -> None:
    st.header("Current production version")

    payload = safe(lambda: api.latest_published("production"))
    if not payload:
        return

    current = payload.get("release")

    if not current:
        st.info(payload.get("message", "Nothing published yet."))
        return

    col1, col2 = st.columns(2)
    col1.metric("Version", current.get("version"))
    col2.metric("Android build number", current.get("build_number"))
    st.json(current)


def section_register(api: ReleaseApi) -> None:
    st.header("Register a new version")
    st.caption(
        "You assign the version. Nothing in this system derives a version from commits. "
        "A full APK needs a build number higher than the last APK; an OTA targets an "
        "existing APK build number."
    )

    with st.form("register"):
        col1, col2, col3 = st.columns(3)
        version = col1.text_input("Official version", placeholder="1.0.1")
        build_number = col2.number_input("Android build number (versionCode)", min_value=1, step=1, value=1)
        release_type = col3.selectbox("Release type", options=list(RELEASE_TYPES), format_func=lambda key: RELEASE_TYPES[key])

        col4, col5, col6 = st.columns(3)
        channel = col4.selectbox("Channel", CHANNELS)
        mandatory = col5.checkbox("Mandatory update")
        minimum = col6.text_input("Minimum supported version", placeholder="1.0.0")

        release_notes = st.text_area("Release notes", height=100)

        st.markdown("**Technical references** (pre-filled by the CI workflows)")
        col7, col8, col9 = st.columns(3)
        runtime_fingerprint = col7.text_input("Expo runtime fingerprint")
        eas_update_id = col8.text_input("EAS update reference")
        git_sha = col9.text_input("Git commit SHA")

        submitted = st.form_submit_button("Register version", type="primary")

    if not submitted:
        return

    payload = {
        "version": version.strip(),
        "build_number": int(build_number),
        "release_type": release_type,
        "channel": channel,
        "mandatory": bool(mandatory),
        "minimum_supported_version": minimum.strip() or None,
        "release_notes": release_notes.strip() or None,
        "runtime_fingerprint": runtime_fingerprint.strip() or None,
        "eas_update_id": eas_update_id.strip() or None,
        "git_commit_sha": git_sha.strip() or None,
    }

    result = safe(lambda: api.register(payload))

    if result:
        st.success(result.get("message", "Version registered."))
        st.caption("It is not visible to users until you publish it.")


def section_pending(api: ReleaseApi) -> None:
    st.header("Pending releases")

    payload = safe(lambda: api.releases(status="pending"))
    if not payload:
        return

    releases = payload.get("releases") or []

    if not releases:
        st.info("No release is waiting for approval.")
        return

    for release in releases:
        with st.expander(release_label(release), expanded=True):
            col1, col2, col3 = st.columns(3)
            col1.write(f"**Channel** {release.get('channel')}")
            col2.write(f"**Git commit** {release.get('git_commit_sha') or '—'}")
            col3.write(f"**Runtime fingerprint** {release.get('runtime_fingerprint') or '—'}")

            if release.get("release_type") == "ota":
                st.write(f"**EAS update** {release.get('eas_update_id') or 'missing — cannot be published'}")
            else:
                st.write(
                    f"**APK** {human_bytes(release.get('apk_file_size'))} · "
                    f"sha256 `{release.get('apk_sha256') or 'missing'}` · "
                    f"package `{release.get('apk_package_name') or '—'}` · "
                    f"versionCode `{release.get('apk_version_code') or '—'}`"
                )

            if release.get("release_notes"):
                st.caption(release["release_notes"])

            policy_form(api, release, "pending")
            publish_release(api, release)
            st.divider()
            withdraw_release(api, release)


def section_published(api: ReleaseApi) -> None:
    st.header("Published releases")

    payload = safe(lambda: api.releases(status="published"))
    if not payload:
        return

    releases = payload.get("releases") or []
    releases_table(releases)

    for release in releases:
        with st.expander(release_label(release)):
            policy_form(api, release, "published")
            st.divider()
            withdraw_release(api, release)


def ota_section(api: ReleaseApi, release_type: str) -> None:
    title = "OTA management" if release_type == "ota" else "APK management"
    st.header(title)

    payload = safe(lambda: api.releases())
    if not payload:
        return

    releases = [r for r in payload.get("releases") or [] if r.get("release_type") == release_type]
    releases_table(releases)

    if release_type == "ota":
        st.caption(
            "An OTA is delivered only when the installed runtime fingerprint matches. "
            "If the fingerprint moved, the change needs a new APK instead."
        )
        return

    st.subheader("Attach an APK to a registered version")
    st.caption(
        "The server inspects the file: package id, versionCode, size and — when pinned — the "
        "signing certificate. A build for another app, or one built with a different "
        "versionCode, is refused and nothing is stored."
    )

    candidates = [r for r in releases if not r.get("has_artifact") and r.get("status") != "withdrawn"]

    if not candidates:
        st.info("Every registered APK release already has its binary stored.")
        return

    choice = st.selectbox("Release", candidates, format_func=release_label)
    uploaded = st.file_uploader("APK file", type=["apk"])

    if uploaded is not None and st.button("Upload and verify", type="primary"):
        result = safe(
            lambda: api.upload_apk(
                uploaded.name,
                uploaded.getvalue(),
                choice["version"],
                int(choice["build_number"]),
                choice.get("channel") or "production",
                choice.get("release_notes") or "",
                choice.get("runtime_fingerprint") or "",
                choice.get("git_commit_sha") or "",
            )
        )

        if result:
            st.success(result.get("message", "APK stored."))
            st.rerun()


def section_mandatory(api: ReleaseApi) -> None:
    st.header("Mandatory update configuration")
    st.caption(
        "A mandatory release cannot be dismissed: the app hides Later, blocks the Android "
        "back button and sends the user to an authorized screen from any other route. "
        "Publish deliberately — there is no bypass."
    )

    payload = safe(lambda: api.releases())
    if not payload:
        return

    releases = [r for r in payload.get("releases") or [] if r.get("status") in {"published", "pending"}]

    if not releases:
        st.info("Register a release first.")
        return

    choice = st.selectbox("Release", releases, format_func=release_label)
    mandatory = st.checkbox("This release is mandatory", value=bool(choice.get("mandatory")))

    if st.button("Save mandatory policy", type="primary"):
        result = safe(lambda: api.update(choice["id"], {"mandatory": mandatory}))

        if result:
            st.success("Mandatory policy saved.")
            st.rerun()


def section_minimum(api: ReleaseApi) -> None:
    st.header("Minimum supported version")
    st.caption(
        "Installations below this version must update, even when the newer release is "
        "optional. Leave it empty to keep the update optional."
    )

    payload = safe(lambda: api.releases())
    if not payload:
        return

    releases = [r for r in payload.get("releases") or [] if r.get("status") in {"published", "pending"}]

    if not releases:
        st.info("Register a release first.")
        return

    choice = st.selectbox("Release", releases, format_func=release_label, key="minimum-release")
    minimum = st.text_input("Minimum supported version", value=choice.get("minimum_supported_version") or "")

    if st.button("Save minimum version", type="primary"):
        result = safe(lambda: api.update(choice["id"], {"minimum_supported_version": minimum.strip() or None}))

        if result:
            st.success("Minimum supported version saved.")
            st.rerun()


def section_builds() -> None:
    st.header("GitHub build status")

    repo = auth.setting("github", "repo")
    token = auth.setting("github", "token")

    if not repo or not token:
        st.info(
            "Set `[github] repo` and `token` in secrets.toml to see workflow runs here. "
            "The token only needs Actions: read."
        )
        return

    try:
        response = requests.get(
            f"https://api.github.com/repos/{repo}/actions/runs",
            headers={"Accept": "application/vnd.github+json", "Authorization": f"Bearer {token}"},
            params={"per_page": 20},
            timeout=20,
        )
        response.raise_for_status()
        runs = response.json().get("workflow_runs", [])
    except requests.RequestException as error:
        st.error(f"Could not read the workflow runs: {error}")
        return

    if not runs:
        st.info("No workflow runs yet.")
        return

    rows = [
        {
            "Workflow": run.get("name"),
            "Branch": run.get("head_branch"),
            "Status": run.get("status"),
            "Conclusion": run.get("conclusion") or "—",
            "Started": when(run.get("created_at")),
            "Run": run.get("html_url"),
        }
        for run in runs
    ]

    st.dataframe(rows, use_container_width=True, hide_index=True)


def section_history(api: ReleaseApi) -> None:
    st.header("Release history")

    payload = safe(lambda: api.releases())
    if not payload:
        return

    releases = sorted(
        payload.get("releases") or [],
        key=lambda release: (release.get("build_number") or 0, release.get("created_at") or ""),
        reverse=True,
    )
    releases_table(releases)


def section_audit(api: ReleaseApi) -> None:
    st.header("Audit logs")

    limit = st.slider("Entries", min_value=10, max_value=200, value=50, step=10)
    logs = safe(lambda: api.audit_logs(limit), default=[])

    if not logs:
        st.info("No release activity has been recorded yet.")
        return

    rows = [
        {
            "When": when(log.get("created_at")),
            "Action": log.get("action"),
            "Version": log.get("version"),
            "Actor": log.get("actor"),
            "Actor type": log.get("actor_type"),
            "Details": str(log.get("details") or ""),
            "IP": log.get("ip_address"),
        }
        for log in logs
    ]

    st.dataframe(rows, use_container_width=True, hide_index=True)


def section_connection(api: ReleaseApi) -> None:
    st.header("Server connection status")

    base_url = auth.setting("laravel", "base_url")
    started = time.time()

    try:
        payload = api.releases(channel="production")
        latency = int((time.time() - started) * 1000)

        st.success(f"Connected to {base_url} in {latency} ms")
        st.write(f"**Package identifier:** `{payload.get('package_name', '—')}`")
        st.write(f"**Default channel:** `{payload.get('default_channel', '—')}`")
        st.write(f"**Releases known:** {len(payload.get('releases') or [])}")
    except ApiError as error:
        st.error(f"The release server could not be reached: {error}")
        st.caption("Check `[laravel] base_url`, the token, and that Laravel is serving /api.")

    st.subheader("This dashboard")
    meta = auth.secret_metadata()
    st.write(f"**Administrator:** {meta['username']}")
    st.write(
        "**Password storage:** "
        + ("sha256 hash (good)" if meta["hashed"] else "plain text in secrets.toml (move to password_sha256)")
    )
    st.caption("The bearer token is read from secrets.toml and never displayed.")


# ----------------------------------------------------------------------
# main
# ----------------------------------------------------------------------


def main() -> None:
    base_url = auth.setting("laravel", "base_url") or "not configured"
    auth.require_login(base_url)

    api = api_client()

    if api is None:
        st.stop()

    auth.render_account_box()

    sections = {
        "Overview": lambda: section_overview(api),
        "Current production version": lambda: section_current(api),
        "Register new version": lambda: section_register(api),
        "Pending releases": lambda: section_pending(api),
        "Published releases": lambda: section_published(api),
        "OTA management": lambda: ota_section(api, "ota"),
        "APK management": lambda: ota_section(api, "full_apk"),
        "Mandatory update configuration": lambda: section_mandatory(api),
        "Minimum supported version": lambda: section_minimum(api),
        "GitHub build status": section_builds,
        "Release history": lambda: section_history(api),
        "Audit logs": lambda: section_audit(api),
        "Server connection status": lambda: section_connection(api),
    }

    with st.sidebar:
        st.title("Release manager")
        st.caption("World Choice Perfume · Android")
        choice = st.radio("Section", list(sections), label_visibility="collapsed")
        st.divider()
        st.caption("OTA updates and APK releases are separate decisions: a native change can only be delivered by a new APK.")

    sections[choice]()

    st.divider()
    st.caption("World Choice Perfume · mobile release manager · versions are assigned by hand, never from commits")


if __name__ == "__main__":
    main()
