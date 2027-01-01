# 0082 - Trusted-LAN sign-in convenience with notification-code step-up

Status: accepted
Date: 2027-01-01

## Context

The operator works from the local LAN (`172.16.16.0/24`) every day and should
not have to fetch an authenticator code for every sign-in to OpenGRC or the
apps behind Authentik while on that LAN. At the same time, the estate holds
admin sessions, GRC evidence and identity data, and a password-only path from
outside the LAN (or after repeated failed attempts) is not acceptable. The
existing SWOCTS ntfy server (`notify.swocts.com`, topic `koski-alerts`) already
delivers scheduled Reporting digests to the operator's phone, so it is the
natural second channel for a short-lived verification code.

Threat model:

- **Asset:** OpenGRC admin sessions, Authentik SSO sessions, GRC data and the
  estate applications behind SSO.
- **Actor:** a user on the local LAN; a remote attacker holding a stolen
  password; a LAN-adjacent attacker trying to spoof proxy headers.
- **Realistic path:** password-only login from outside the LAN, repeated
  failed password attempts, or a spoofed `X-Forwarded-For`/`X-Real-IP` header
  trying to claim a local address.
- **Control:** trust only a request whose full known address chain is in the
  configured LAN CIDRs; escalate when outside the LAN or when recent failed
  logins exceed the threshold; require a hashed, single-use, expiring
  6-digit code delivered to the existing SWOCTS ntfy topic (or an
  authenticated email fallback); leave the authenticator/recovery path
  working; fail closed to the authenticator if code delivery fails.
- **Test:** OpenGRC feature tests cover the LAN bypass, external step-up,
  recent-failure step-up, spoofed `X-Forwarded-For`, missing publisher
  fail-closed, wrong/reused code and successful code verification; Authentik
  policy evaluation covers local, external and spoofed chains; the SMTP-to-ntfy
  relay was exercised with a real SMTP delivery; `wazuh`/auth logs are checked
  for codes and tokens.

## Decision

1. **OpenGRC local-LAN exemption.** A user with confirmed two-factor
   authentication who signs in from a request whose `REMOTE_ADDR`,
   `X-Forwarded-For` and `X-Real-IP` addresses are all inside
   `AUTH_TRUSTED_LAN_CIDRS` (default `127.0.0.0/8,::1/128,172.16.16.0/24`)
   and who has no recent failed-login risk signal does not have to enter the
   Breezy authenticator challenge. The session is marked valid and
   `mfa_verified_at` is recorded as usual. The exemption is implemented in the
   custom `TwoFactorChallenge` page and is controlled by
   `AUTH_TRUSTED_LAN_ENABLED`. `opengrc.swocts.com` is also bound to
   sentinel-edge (`127.0.0.1:8447`, PROXY v1 from HAProxy) so NPM receives
   the real client address in `X-Real-IP`/`X-Forwarded-For` instead of the
   NPM Docker gateway; sentinel-edge strips client-supplied forwarding headers
   before replacing them.
2. **Risk-based step-up.** A non-LAN request, a spoofed/foreign proxy hop, or
   at least `AUTH_RISK_FAILED_LOGIN_THRESHOLD` (default 3) failed logins in the
   last `AUTH_RISK_FAILED_LOGIN_WINDOW_SECONDS` (default 600) forces a
   one-time 6-digit code. The code is generated with `random_int`, stored only
   as an HMAC in cache for `AUTH_STEP_UP_CODE_TTL_SECONDS` (default 300), is
   single-use, rate-limits resend attempts and has a small attempt limit. It is
   sent to `AUTH_NOTIFY_URL`/`AUTH_NOTIFY_TOPIC` with the write-only publisher
   token in `AUTH_NOTIFY_TOKEN`; a real non-log mailer is a fallback. If no
   channel is configured or delivery fails, the page stays on the authenticator
   or recovery-code path and says the code could not be sent. Codes and tokens
   never enter logs or reports.
3. **Authentik local-LAN exemption.** The default authentication flow's
   `AuthenticatorValidateStage` policy skips MFA validation when the pending
   user is an allowlisted human operator (`rob@swocts.com`,
   `admin@swocts.com`), every known client/proxy hop is on the trusted LAN,
   and there were fewer than 3 failed logins for that account (or 5 for the
   client IP) in the last 10 minutes. External, spoofed and high-failure
   sign-ins still run the validation stage.
4. **Authentik risk validation uses notification code.** The validation stage
   accepts the email OTP device class. An `AuthenticatorEmailStage` points at
   the local SMTP-to-ntfy relay (`172.16.16.88:2526`, peer-restricted to the
   Authentik host), which forwards the rendered Authentik OTP email to the
   same ntfy topic. Email devices were created for `swocts` and `akadmin`; TOTP
   remains in the database as a rollback but is not accepted by the current
   stage class list.
5. **ADR exception.** This deliberately weakens the "MFA for privileged roles"
   default for local-LAN requests only, under the controls and tests above.
   It does not change the privileged-account enrolment requirement in
   `RequireTwoFactorAuthentication` or `opengrc:doctor`.

## Consequences

- Local LAN sign-in to OpenGRC and Authentik-backed apps is password-only in
  normal operation, as requested.
- A stolen password used from outside the LAN triggers a code to the
  operator's notification channel; an attacker would also need that channel.
- Local LAN is still a trust boundary: someone with a LAN device and the
  password can sign in without the authenticator. Keep the LAN CIDR narrow and
  do not add untrusted networks (guest Wi-Fi, public VPN exit, ZTNA egress)
  without a new decision.
- The notification code depends on the SWOCTS ntfy service and publisher token;
  if those are unavailable, sign-in falls back to an enrolled authenticator or
  recovery code.
- The admin panel, vendor portal and app panel share the Breezy session and
  branding fixes; the custom challenge page is used by both app and admin
  panels.
- Rollback: set `AUTH_TRUSTED_LAN_ENABLED=false` to restore the normal
  OpenGRC challenge everywhere; in Authentik restore the previous policy
  expression backup and `device_classes` list from
  `~/authentik/authentik-db-before-lan-mfa-20270101.sql.gz` (or set
  `device_classes` back to include `totp` and remove the email device). Stop
  and remove the `swocts-auth-email-relay` container if the relay is no longer
  wanted.

## References

- `config/auth_security.php`, `app/Services/Auth/LoginRiskService.php`,
  `app/Services/Auth/StepUpCodeService.php`,
  `app/Filament/Auth/TwoFactorChallenge.php`,
  `app/Listeners/RecordFailedLoginRisk.php`
- `docs/operations/authentik-sso.md`
- `docs/security/network-access-rules.md`
- ADR 0005 security defaults, ADR 0047 access rules
