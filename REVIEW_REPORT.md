# Laravel Log Center: Security, Scale and Documentation Review

Branch: `claude/gifted-bell-hdyuyr` (commit "Harden masking, viewer and ingress; add circuit breaker; update docs")
Result: 367 tests / 1059 assertions pass. Pint and `composer validate --strict` are clean.

## Scope

Reviewed all of `src/`, `config/`, `routes/`, the viewer template, CI, `composer.json` and every Markdown document. Baseline before changes: 346 tests passing.

## Security findings and fixes

| # | Problem | Fix |
|---|---|---|
| 1 | **Secret masking could be bypassed.** An unclosed quote plus backslashes, or a very long quoted value after a sensitive key, made the masking regex fail; the whole message or trace was then sent unmasked (reproduced: `api_key=sk-live-...` reached the transport). | The pattern uses possessive quantifiers and cannot backtrack. An unclosed quote masks the rest of its line. A failed `preg_*` call falls back to a simpler pattern and then to the replacement string, never to the original text. |
| 2 | Passwords inside URLs (`mysql://user:pass@host`, `redis://:pw@host`) were not masked. | Always masked, whatever the key list. |
| 3 | Default mask keys missed common names. | Added `apikey`, `private_key`, `credential`, `passwd`, `cookie`, `card_number`, `cvv`. |
| 4 | **Live tail could load a whole log into memory.** `tail` and `tail/poll` skip `viewer.max_file_size`, and `offset=0` read the file to its end. | One call reads at most the newest 2 MB and returns `"skipped": true` when older entries were left out. |
| 5 | The viewer `file` parameter accepted stream wrappers (`ftp://`, `phar://`, `php://`) and null bytes (a 500 error). | Rejected before any filesystem call; answers 404. |
| 6 | Viewer pages had no cache or framing headers, though they contain log data and the URL holds the file path and search term. | `Cache-Control: no-store`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy: no-referrer`. |
| 7 | The incoming endpoint returned the provider's error text (for example "Telegram token or chat ID is not configured") to the remote client. | Returns `Failed to dispatch log.` only. Details stay in the failure channel. `trace` limited to 65,536 characters, `tags` to 20. |

## Scale findings and fixes

- **No protection against a dead destination.** Every log waited the driver timeout (5 s by default); in a synchronous setup that is added to each failing request, and with the queue it holds a worker per attempt. Added a **circuit breaker**: after 5 retryable failures (timeout, HTTP 429, 5xx) of one driver within 60 seconds, sends to it are skipped for 60 seconds. The fallback driver still runs, 4xx and configuration errors never pause a driver, and a cache outage means "keep sending". Settings: `LOGCENTER_CIRCUIT_BREAKER_ENABLED`, `_THRESHOLD`, `_COOLDOWN`, `_STORE`. `logcenter:test-log` resets it; `LogCenter::fake()` turns it off.
- **Unbounded payload size.** Messages and traces are cut at 64 KB before masking; a request body over 32 KB is replaced by an `_omitted` note. This bounds queue job size, `failed_jobs` rows and webhook bodies.
- **Viewer memory.** A search walked every listed file and kept all parsed entries. Now one parsed file is held at a time.

## Documentation findings and fixes

- The README linked to a security policy that did not exist. Added `SECURITY.md` (private reporting, notes for the viewer, ingress, masking and credentials).
- README: new Circuit Breaker section, masking table with limits, ingress notes (token, limits, response codes, routing trust), viewer headers and tail limit, and a "Running at Scale" checklist.
- `AI_MANIFEST.md`: removed two stale "known gaps" (handler constructor, mojibake), added the missing config keys and environment variables (fallback, suppression, queue tries, circuit breaker), corrected the test count, documented the masking and size-cap rules.
- `ARCHITECTURE.md`: the sequence diagram said the factory applies masking; masking is done by the dispatcher. Rule 2 now matches the real failure path (`FailureLog::write()`). Added rules for fail-closed masking and bounded reads.
- `CONTEXT.md`, `llms.txt`, `CHANGELOG.md` updated. `composer.json` links now point to `nabafzar/laravel-log-center`.

## Tests added (21)

Masking bypass (unclosed quote, huge value, in trace), URL passwords, regex characters in the replacement, length caps, default keys; tail cap and wrapper/null-byte paths; viewer headers; ingress error hiding and limits; request body cap; the circuit breaker (open, fallback, cooldown, 4xx, disabled, cache outage, reset, fake).

## Decisions for the owner

1. `composer.json` links were changed from `saMahmoudzadeh/...` to `nabafzar/...`. Revert if the former is canonical.
2. `SECURITY.md` points to GitHub private vulnerability reporting. Enable it in the repository settings or provide a contact.
3. The circuit breaker is on by default. Set the default to off if you prefer opt-in.

## Not fixed (documented)

- The digest reads every log file (up to 100 MB each) into memory in one run.
- Each open Live view holds a PHP worker for up to 90 seconds.
- Suppression is not atomic (`has()` then `put()`), so concurrent workers can each send the first occurrence.
- `.gitignore` lists `AGENTS.md`, `AI_MANIFEST.md` and `llms.txt` as never reaching master, but they are tracked (excluded from the Packagist zip only).
- No end-to-end test through a real `logging.channels` entry.
