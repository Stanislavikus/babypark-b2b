# BabyPark B2B-SEO — R1 access and secret-exposure triage (2026-12-06)

**Status:** SECURITY TRIAGE / RESEARCH INPUT. **Not owner approval to rotate credentials, copy live secrets, execute tests, disable timers or deploy.** No credentials, account identifiers, source-code key locations or secret-bearing logs are included in this document.

## Source and verification level

- Sonnet R1 report provided by owner: https://claude.ai/artifact/EHHdSvVncFZ5gjgSFhMwF1. Its full text was not accessible to the independent GPT reviewer through the public browsing tool; reported secret findings and 312-file hash equivalence require source evidence reviewed without exposing credential values.
- GPT independent **read-only** check through the authorized Remote Desktop Commander on the legacy SEO host, 2026-12-06:
  - legacy source directory and preservation archive exist (archive contents/hash were **not** independently rechecked in this pass);
  - approximately 1,967 MiB physical RAM; approx. 669 MiB available at inspection;
  - four enabled scheduled Google Drive triggers exist, and their service currently has `Result=exit-code` / `ActiveState=failed`; expected entrypoint script missing. No timer/unit modifications.
- GPT separate **read-only** rehearsal inspection: `babypark-catalog-rehearsal-fra1` has ~3,915 MiB RAM, ~2,785 MiB available and ~15 GiB free disk, Docker available. **This is capacity observation, NOT safe-to-run proof**; resource sharing, isolation, process, network and secrets still require validation.

## P0: reported credentials exposed in legacy source/tool output

Sonnet reports credential material in legacy code and account material inadvertently emitted by a read-only tool. **Treat affected active credentials as potentially exposed.** Avoid reproducing their literal values or secret-bearing file paths in PRs/chats. Required owner/provider-controlled response:

1. Revoke/rotate active DataForSEO login or API password and OpenAI API credentials, after preserving non-secret audit evidence.
2. Determine which Google service-account keys are real/active, revoke and rotate those keys, disable unnecessary accounts where appropriate; do not assume placeholders imply an active credential.
3. Check provider access/usage and billing records for anomalous activity, especially recently triggered paid requests.
4. Reconfigure later runtime with standard secret management; scan and **sanitize** any external/rehearsal copy, including test fixtures, config files, logs, repository history or generated reports.
5. Any secrets accidentally committed to a remote repository require revocation even after the code is edited; deleting a line does not erase historical exposure.

**Do not store actual secrets, tokens, private keys or literal credential paths in this evidence note.** Not every report of exposure establishes external exfiltration; response is precautionary.

## P0: paid external calls hidden in legacy tests (Sonnet reported)

- A `test_*.py` or `pytest` invocation is NOT a free regression by default; Sonnet found test paths with live provider HTTP requests.
- Until a sandboxed network-denied harness and explicit mocks are verified, **do not execute** legacy test suite or generators.
- Golden fixtures must use synthetic inputs and redacted provider responses (if licensed); CI must hard-block outbound paid provider calls absent an explicit owner-approved bounded exception.

## Timer decision — OPEN, no changes

- Existing four Google Drive timers schedule a service whose expected script is absent; the service is currently failed.
- **Recommendation:** after checking whether another operation depends on the timers and recording pre-change unit states, explicitly approve disabling **only the four timer units** via a bounded maintenance task. Preserve unit definitions, backups and re-enable procedure, record no unintended effects. This is separate from SEO engine audit and from changes to Cloudflare/AWS/Image paths.
- Do not silently restore a different entrypoint or patch code to make the failing jobs run; that could invoke paid APIs or destructive image operations.

## Isolated clean copy — recommendation, not GO

- Recommended next research stage is a **secrets-sanitized, read-only snapshot** copied to a dedicated directory or isolated container on rehearsal, with original tree + archive unchanged.
- Prefer documented exclusion/parameterization of active credentials and tests with live network calls. **Do not copy raw active secret-bearing files** to rehearsal; ensure embedded literals in source/test files are neutralized in the derived copy and proven with safe scanning **without echoing matched values**.
- Freeze source manifest hashes and backup separately before transformations; sanitized copy will intentionally have distinct hashes, record an explicit derivation manifest.
- Deny outbound network while running tests, and prevent any access to production DB/services. Check resource isolation and local docker safety before any execution.
- Once source audit/copy passes, trace exact five modes, ten bucket dependencies, prompts and two independent legacy layers; produce KEEP/ADAPT/ARCHIVE/DEFER and golden fixtures. Do not delete source on legacy host.

## Owner decisions pending

1. Owner-controlled credential rotation and provider billing audit: recommended promptly.
2. GO/no-GO to prepare a **sanitized rehearsal copy** for read-only/offline analysis; no live tests/paid calls until separate explicit authorization.
3. GO/no-GO to disable four failing timers, after narrow dependency/pre-change evidence and rollback plan.

Further research and triage live in Draft PR #312. This note contains no `[Resolved]` product decision and authorizes no server modifications.
