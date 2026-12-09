# OpenCMU for phpVMS v7

Milestone 1 opens a reporting session for a pilot's phpVMS bid, imports signed OUT reports from a saved Hoppie PEEK response, and displays them under **Admin → Add-ons → OpenCMU Dispatch**. The baseline is stock phpVMS **7.0.13**, commit `057a06b97e781460c5418a40dd6f8bc02f609b5d`. [phpVMS 7.0.13 source](https://github.com/phpvms/phpvms/tree/7.0.13)

## Documentation

- [Operator guide](docs/OPERATOR-GUIDE.md) covers installation, offline replay, and troubleshooting.
- [Development plan](docs/DEVELOPMENT-PLAN.md) covers the architecture, milestones, and CPX staging acceptance.

## Install

Copy this repository's `OpenCMU/` directory to `modules/OpenCMU/` in an installed phpVMS instance. The module uses phpVMS's existing dependencies. In the phpVMS `.env`, set:

```dotenv
OPENCMU_HOPPIE_STATION=DEMO-GND
OPENCMU_AIRLINE_ICAO=CPX
```

`DEMO-GND` is a synthetic example. Use the configured receiving callsign for the installation. `OPENCMU_AIRLINE_ICAO` optionally limits new sessions to flights whose native airline has that ICAO. Leave it empty to allow any native airline. Maintain the airline, schedules, fleets, ratings, and bids in phpVMS.

From the phpVMS root:

```sh
php artisan config:clear
php artisan route:clear
php artisan module:enable OpenCMU
php artisan module:migrate OpenCMU --force
php artisan route:list --path=opencmu
```

The module owns `opencmu_sessions` and `opencmu_events`. Back up those tables and the existing Laravel `APP_KEY` together because the key encrypts per-session signing keys. Serve the API over HTTPS. If TLS terminates at a proxy, block public HTTP for the API, overwrite forwarded protocol headers at the proxy, and prevent direct access to the backend. Configure request tracing and access logs to omit credential headers and the session response body.

The dispatch page lives at `/admin/opencmu/dispatch`. It uses the same native admin access check as the phpVMS admin panel. Visibility of the Add-ons link follows the native Add-ons menu permissions.

## Session API

Send `POST /api/opencmu/v1/sessions` over HTTPS with the pilot's phpVMS API key in `X-API-Key` and both `Content-Type` and `Accept` set to `application/json`. Example request body:

```json
{
  "request_id": "a09c02c9-cbe2-4936-9f1d-b91ca172a01d",
  "bid_id": 42,
  "aircraft_id": 18
}
```

Generate a lowercase UUIDv4 once per session-opening intent. Send the same ID and IDs on retries. The request ID is scoped to the authenticated pilot. A new session returns HTTP 201. A retry returns HTTP 200 with the original credentials and binding, including after native bid cleanup. Reusing an ID with a different bid or aircraft returns 409.

The server checks bid ownership and the active schedule. It uses phpVMS rank and type-rating eligibility, the schedule's allowed subfleets and native company fallback, active/parked aircraft, departure location when enabled, and native bid and SimBrief blocking settings. A bid with a specific aircraft requires that aircraft. The bid and its own unfiled SimBrief plan can already hold the aircraft. Opening a reporting session records the existing flight assignment for reporting.

The response contains `session_id` (opaque lowercase UUIDv4), `contract_version` (1), `flight_id`, `flight_ident`, `bid_id`, `aircraft_id`, `station`, and `signing_key` (64 lowercase hex characters encoding 32 random bytes). Keep the signing key in secure client storage. Each session uses its own key. Keep the receiving station configured while replaying captures for sessions opened against that station. Milestone 1 has no automatic session expiry or close operation so a saved capture can be replayed later.

## OUT wire format v1

Send one Hoppie `telex` to the station returned by the API. Its payload consists of exactly these US-ASCII bytes, with no spaces, line breaks, or trailing delimiter:

```text
OCMU1|<session UUIDv4>|<event UUIDv4>|OUT|<YYYY-MM-DDTHH:MM:SSZ>|<tag>
```

- Preserve the exact session ID issued by the server. Generate one lowercase event UUIDv4 when the simulator first observes OUT. Persist the UUID and observed timestamp with the report, and reuse both on delivery retries or future HTTPS backfill.
- Take the timestamp from simulator UTC at the OUT observation and format it with whole seconds and a literal `Z`. The receiver preserves its own receipt time independently.
- Hex-decode `signing_key` into 32 bytes. Calculate HMAC-SHA-256 over the bytes from `OCMU1` through the timestamp's `Z`, including the four separators. Append one `|` and the complete 32-byte digest as 64 lowercase hex characters. Send the tag only. The phpVMS API key, signing key, and any Hoppie logon code stay out of the TELEX payload.
- The signed session determines pilot, flight, route, and aircraft. Hoppie's relay message ID and sender are transport metadata. A sender change or a different relay ID leaves the signed event identity intact.

Complete synthetic PEEK example for the synthetic station `DEMO-GND`. The public **test-only** HMAC key is `000102030405060708090a0b0c0d0e0f101112131415161718191a1b1c1d1e1f`.

```text
ok {24680 DEMO123 telex {OCMU1|c228c45a-ff95-4c92-9865-784a4dbc3570|d79200d9-97b4-4fc2-b311-970574cedb69|OUT|2025-02-15T14:05:09Z|8eaa036deec5bfcc736c20d0d0f7a99b9cf92be34537949a27d9d0b65bd6e37d}}
```

Hoppie's protocol describes PEEK as returning messages addressed to the requesting callsign. Hoppie's PSX reference client documents the PEEK body as `ok` followed by `{relay-id sender type {payload}}` groups. The capture itself has no recipient field, so keep the requesting station with the capture. [Hoppie technical documentation](https://www.hoppie.nl/acars/system/tech.html) · [Hoppie PSX reference client and source download](https://www.hoppie.nl/psx/python/psx-acars.html)

## Replay a synthetic fixture

On a disposable phpVMS instance configured for `DEMO-GND`, open a session for an eligible test bid and save the session response JSON in a private file outside the web root. Set `OPENCMU_REPO` to the absolute path of this checkout and `SESSION_JSON` to that private file. From the phpVMS root:

```sh
php "$OPENCMU_REPO/tests/make-synthetic-peek.php" < "$SESSION_JSON" > storage/app/synthetic-peek.txt
php artisan opencmu:replay-peek storage/app/synthetic-peek.txt --station=DEMO-GND
php artisan opencmu:replay-peek storage/app/synthetic-peek.txt --station=DEMO-GND
```

The first replay reports `accepted=1 duplicate=0 rejected=0 ignored=0`. The second reports `accepted=0 duplicate=1 rejected=0 ignored=0`. The fixed [synthetic PEEK fixture](tests/fixtures/synthetic-peek.txt) is a known-answer test vector. The generator produces the same framing with credentials from the disposable session so the replay command can verify and store the event. Remove the private session-response file after generating the capture.

For a saved response, pass the station that requested it. The receiver accepts only the configured station and checks that it matches the reporting session. It accepts successful raw PEEK bodies up to 1 MiB. A malformed packet or rejected report makes the command exit 1 after processing the rest of the capture. Other packet kinds and ordinary TELEX are counted as ignored. A repeated signed payload is a no-op. A valid signature over a changed payload using the same session and event ID is rejected. The summary reports counts and contains no packet payloads or credentials.

## Automated verification

Run from this repository with Git, Composer 2, and PHP 8.2 or 8.3 with SQLite and the extensions required by the stock phpVMS lockfile:

```sh
./tests/run.sh
```

The runner clones the pinned tag into a temporary directory, installs locked dependencies, creates a SQLite database with the native migrations and seeders, enables and migrates OpenCMU, then runs the integration suite. It removes the disposable checkout and database on exit. The suite exercises native pilot authentication, bid and aircraft eligibility, session retries, signed OUT ingestion, replay and conflict behavior, malformed packet recovery, and admin permissions.

phpVMS remains authoritative for PIREPs and acceptance. This milestone uses offline Hoppie captures. Live polling, client changes, additional event types, HTTPS backfill, and final PIREP filing are follow-on work.
