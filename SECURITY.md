# Security Policy

## Supported versions

Security fixes are released for the latest `1.x` version.

## Reporting a vulnerability

Please do not open a public issue, discussion or pull request for a security problem.

Report it privately through GitHub: open the repository's **Security** tab and choose
**Report a vulnerability** (GitHub private vulnerability reporting). If that option is not available,
email `s.a.mahmoudzadeh@gmail.com` with the subject `[SECURITY] laravel-log-center`. Include:

- the package version, PHP version and Laravel version;
- which part is affected (a transport, masking, the log viewer, the incoming endpoint);
- steps to reproduce, or a proof of concept;
- what an attacker gains.

Expect an acknowledgement within 7 days and an assessment within 14 days. Please allow up to 90 days
for a fix before disclosing the issue publicly.

Reporters are credited in the changelog when a fix is released, unless they prefer not to be.

## Security notes for users

**Log viewer** (`LOGCENTER_VIEWER_ENABLED`, off by default)

- It shows raw log contents: stack traces, request data, user identifiers. Access needs the `auth`
  middleware and the `viewLogCenter` gate; without the gate it only opens in the `local` environment.
- Only files inside `viewer.paths` are served, and inside a directory only `*.log` files. Keep
  `viewer.paths` pointed at log directories.
- Source previews (`LOGCENTER_VIEWER_CODE_SNIPPETS`) read PHP files inside `base_path()` and follow
  `APP_DEBUG` by default. Keep them off in production.
- Live tail polls by default. The optional SSE mode holds one PHP worker per open stream; its
  simultaneous streams are capped (`LOGCENTER_VIEWER_LIVE_MAX_CONNECTIONS`).
- The parse cache in `storage/framework/cache/logcenter` holds the same data as the log files.
  Protect it the same way.

**Incoming endpoint** (`LOGCENTER_INCOMING_ENABLED`, off by default)

- Protected by a shared token, compared in constant time, and rate-limited. Use a long random token,
  serve it over HTTPS only, and rotate it if it leaks.
- Anyone with the token can post messages to your chat and choose their Telegram topic and
  fingerprint. Give the token only to systems you trust.

**Secret masking**

- Masking is by key name and by `key=value` patterns in text, plus passwords in URLs. It cannot
  recognize a secret that has no key next to it. Review what your application logs.
- Logs are sent to third-party services (Telegram, Bale, Mattermost, your webhook). Treat those
  chats and endpoints as holding production data.

**Credentials**

- Bot tokens and webhook URLs belong in `.env`, never in a committed config file. They are removed
  from error messages before those reach events, the failure channel or the `failed_jobs` table.
