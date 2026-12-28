# Security Policy

## Supported Versions

Security fixes are applied to the active development line only.

| Version | Supported |
| --- | --- |
| `main` | Yes |
| older tags/branches | No |

## Reporting a Vulnerability

Please do not open public GitHub issues for sensitive vulnerabilities.

Report security issues privately through GitHub's private vulnerability reporting (the repository's
**Security** tab, **Report a vulnerability**), with:

- clear description of the issue
- impact and attack scenario
- steps to reproduce
- affected versions/commits

## Scope Notes

When reporting security issues, include whether the issue affects:

- the authentication method and JWT acceptance
- password export (hashes must never be logged or exposed)
- the Keycloak events route and its signature check
- secrets or tokens in logs, exceptions or published config
- dependency or supply-chain concerns
