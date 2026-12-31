# 0079 - Endpoint agent release signing and hardware-backed device keys

Status: proposed
Date: 2026-12-31

## Context

ADR 0076 puts Authenticode/code-signing and a native Windows service package on
the release gate before broad endpoint rollout. ADR 0077 stores the hybrid
Ed25519 + ML-DSA-65 device key in Windows DPAPI or a mode-0600 file for the
pilot. That is appropriate for a pilot but not the production target: a stolen
file or user-profile copy should not yield long-lived device private keys, and
an unsigned agent update path would give an attacker who can replace the
binary the same privileges as the agent.

## Decision

### Release signing (all platforms)

1. **Windows:** sign `opengrc-agent.exe` and the MSI/EXE installer with an
   Authenticode certificate from a publicly trusted CA (EV or OV with a
   hardware/HSM-backed private key; cloud signing is acceptable if the CA
   supports it). Use SHA-256, RFC 3161 timestamping, and verify with
   `signtool verify /pa /all` in CI. The signing key never enters the repo,
   build image or ordinary backup; it stays in the CA's hardware token/HSM
   or managed signing service under a named release owner.
2. **macOS:** sign the signed `.pkg` with a Developer ID Installer certificate
   and the agent binary with Developer ID Application, enable hardened runtime,
   submit with `notarytool`, staple the ticket, and verify with
   `spctl --assess` and `pkgutil --check-signature`.
3. **Linux:** build `.deb`/`.rpm` packages and publish them through a signed
   apt/dnf repository (offline-held GPG repository key, rotated on schedule);
   record package SHA-256 values and the repository signature in the release
   manifest.
4. **Release manifest and SBOM:** every release records tag/commit, build
   inputs, SHA-256 of each artefact, CycloneDX/SPDX SBOM, signing certificate
   fingerprint/identity, timestamp and verification results. Agents and
   operators pin the expected publisher/signature; unsigned pilot builds are
   allowed only for explicit lab assets and are labelled as such.

### Hardware-backed device keys (production target)

Keep the existing `DeviceKeyStore` boundary and replace the pilot file/DPAPI
implementation with platform keystores:

- **Windows:** generate/seal the Ed25519 and ML-DSA-65 private key seeds with
  TPM 2.0-backed CNG/DPAPI-NG (or TPM sealed blob) under the device account,
  requiring user/device presence; store only a sealed blob plus public keys
  on disk. Signing uses a CNG/TPM-backed key handle where the algorithm is
  available; otherwise unseal the seed into memory for the single signature
  operation and zeroise it.
- **macOS:** keep the device key seeds in Keychain protected by a
  Secure-Enclave-backed wrapping key; require user presence for release/unseal.
  The SE key itself is used to protect the seed rather than pretending the SE
  natively signs ML-DSA.
- **Linux:** seal the device key seeds with a TPM 2.0 sealed blob (PCR policy
  bound to the boot state where available), falling back to kernel keyring or
  mode-0600 only for pilot devices.
- **Enrollment:** the public keys and `key_id` are pinned at enrollment; a
  device key rotation is an explicit re-enrollment or signed rotation event.
  Private keys are never exported in plaintext, logged, included in evidence,
  or sent to OpenGRC.

### Custody and verification

- Signing keys are owned by a named role, stored offline or in HSM, with
  documented recovery/rotation and revocation steps; key compromise triggers
  an agent update-signing revocation notice and a new pinned publisher key.
- The release gate rejects an unsigned/unverifiable package for production
  distribution and records the verification result as build evidence.
- The current pilot DPAPI/mode-0600 implementation remains explicitly
  documented until these controls are implemented; this ADR does not claim
  production code-signing or TPM/Secure Enclave protection is already active.

## Consequences

- Production rollout requires certificate procurement, signing-service/HSM
  access and a CI release job; these are operator/vendor steps, not code-only
  changes.
- A stolen device profile no longer directly exposes reusable device keys once
  hardware-backed storage is migrated; revocation remains the immediate
  containment control.
- The current agent wire contract is unchanged: `alg`, public keys, nonce
  binding and hybrid signatures already support this migration.

## References

- ADR 0076 endpoint management agent, ADR 0077 endpoint authorization/PQC
  credentials, `docs/integrations/endpoint-agent.md`
- NIST SP 800-53 Rev. 5 SI-7, SC-12, SC-13, IA-5; NIST CSF 2.0 PR.PS/PR.DS
- Microsoft Authenticode and TPM 2.0 CNG documentation; Apple Developer ID,
  notarization and Secure Enclave documentation
