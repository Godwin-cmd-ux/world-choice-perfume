"""Authenticated client for the Laravel mobile-release service.

The dashboard never talks to the database directly. Every read and write goes
through the release API, which holds the rules (semantic versions, increasing
build numbers, no downgrades, publication only by a human) and the audit trail.
That keeps one source of truth: a release registered here is exactly the release
the app's update check will see.

Credentials: the `MOBILE_RELEASE_ADMIN_TOKEN` bearer token, configured in
`.streamlit/secrets.toml` — never in code, never in the repository.
"""

from __future__ import annotations

from dataclasses import dataclass
from typing import Any

import requests


@dataclass
class ApiError(Exception):
    """A refusal from the release API, with field errors when Laravel sent them."""

    status: int
    message: str
    fields: dict[str, str]

    def __str__(self) -> str:  # pragma: no cover - display only
        if self.fields:
            details = "; ".join(f"{key}: {value}" for key, value in self.fields.items())
            return f"{self.message} ({details})"
        return self.message


class ReleaseApi:
    def __init__(self, base_url: str, token: str, timeout: int = 30) -> None:
        self.base_url = base_url.rstrip("/")
        self.token = token
        self.timeout = timeout

    # ------------------------------------------------------------------
    # transport
    # ------------------------------------------------------------------

    def _request(self, method: str, path: str, **kwargs: Any) -> Any:
        url = f"{self.base_url}{path}"
        headers = {
            "Accept": "application/json",
            "Authorization": f"Bearer {self.token}",
        }

        try:
            response = requests.request(
                method,
                url,
                headers=headers,
                timeout=self.timeout,
                **kwargs,
            )
        except requests.RequestException as error:
            raise ApiError(0, f"Could not reach the release server: {error}", {}) from error

        if response.status_code == 204:
            return {}

        try:
            payload = response.json()
        except ValueError:
            payload = {}

        if response.ok:
            return payload

        fields: dict[str, str] = {}

        if isinstance(payload, dict) and isinstance(payload.get("errors"), dict):
            for key, value in payload["errors"].items():
                if isinstance(value, list) and value:
                    fields[str(key)] = str(value[0])
                elif isinstance(value, str):
                    fields[str(key)] = value

        message = ""
        if isinstance(payload, dict):
            message = str(payload.get("message") or "").strip()

        if not message:
            message = f"The release server answered {response.status_code}."

        raise ApiError(response.status_code, message, fields)

    # ------------------------------------------------------------------
    # reads
    # ------------------------------------------------------------------

    def releases(self, channel: str | None = None, status: str | None = None) -> dict[str, Any]:
        params: dict[str, str] = {}
        if channel:
            params["channel"] = channel
        if status:
            params["status"] = status

        return self._request("GET", "/admin/mobile-releases", params=params)

    def release(self, release_id: str) -> dict[str, Any]:
        return self._request("GET", f"/admin/mobile-releases/{release_id}")

    def audit_logs(self, limit: int = 100) -> list[dict[str, Any]]:
        payload = self._request("GET", "/admin/mobile-releases/audit-logs", params={"limit": limit})
        logs = payload.get("logs") if isinstance(payload, dict) else None
        return logs if isinstance(logs, list) else []

    def latest_published(self, channel: str = "production") -> dict[str, Any]:
        return self._request(
            "GET",
            "/admin/mobile-releases/latest-published",
            params={"channel": channel},
        )

    def public_manifest(self, version: str, build_number: int | None) -> dict[str, Any]:
        """What the installed app would receive — the dashboard's preview."""

        params: dict[str, str] = {"version": version}
        if build_number:
            params["build_number"] = str(build_number)

        response = requests.get(
            f"{self.base_url}/mobile-releases/latest",
            params=params,
            headers={"Accept": "application/json"},
            timeout=self.timeout,
        )

        try:
            return response.json()
        except ValueError:
            return {"decision": "unknown", "message": "The manifest could not be read."}

    # ------------------------------------------------------------------
    # writes
    # ------------------------------------------------------------------

    def register(self, payload: dict[str, Any]) -> dict[str, Any]:
        return self._request("POST", "/admin/mobile-releases", json=payload)

    def update(self, release_id: str, payload: dict[str, Any]) -> dict[str, Any]:
        return self._request("PUT", f"/admin/mobile-releases/{release_id}", json=payload)

    def publish(self, release_id: str) -> dict[str, Any]:
        return self._request("POST", f"/admin/mobile-releases/{release_id}/publish")

    def withdraw(self, release_id: str) -> dict[str, Any]:
        return self._request("POST", f"/admin/mobile-releases/{release_id}/withdraw")

    def upload_apk(
        self,
        file_name: str,
        file_bytes: bytes,
        version: str,
        build_number: int,
        channel: str,
        release_notes: str = "",
        runtime_fingerprint: str = "",
        git_commit_sha: str = "",
    ) -> dict[str, Any]:
        """Upload an APK the same way CI does — Laravel inspects it server-side."""

        files = {
            "apk": (file_name, file_bytes, "application/vnd.android.package-archive"),
        }
        data = {
            "version": version,
            "build_number": str(build_number),
            "channel": channel,
            "release_notes": release_notes,
            "runtime_fingerprint": runtime_fingerprint,
            "git_commit_sha": git_commit_sha,
        }

        return self._request("POST", "/admin/mobile-releases/upload-artifact", files=files, data=data)
