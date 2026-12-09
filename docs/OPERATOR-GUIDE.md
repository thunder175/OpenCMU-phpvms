# OpenCMU for phpVMS

## Operator guide · Milestone 1

OpenCMU-phpvms is a phpVMS v7 add-on for virtual-airline dispatch. It binds a pilot’s reporting session to an existing bid and aircraft, verifies signed reports from a saved Hoppie PEEK response, and shows verified OUT events in the phpVMS admin panel. OUT is the simulated off-block event.

| In Milestone 1 | What it does |
| --- | --- |
| Reporting session | Authenticates the pilot using a native phpVMS API key. Resolves the bid, flight and aircraft on the server and issues a session-specific signing key. |
| Ground replay | Imports an addressed, saved PEEK response from disk. Checks the station, session, signature and event ID. |
| Dispatch | Shows the reported flight, route, aircraft and observed OUT time under **Admin → Add-ons → OpenCMU Dispatch**. |
| Audit | Preserves simulator UTC and server receipt time independently. Identical signed reports replay as duplicates, even if relay metadata changes. |

An open reporting session records an existing assignment for reporting. The current milestone ends at the dispatch timeline. Live Hoppie polling, automated cockpit reporting, OFF/ON/IN, and PIREP filing are future milestones. The current implementation and test baseline are documented in the [repository README](https://github.com/thunder175/OpenCMU-phpvms/blob/main/README.md).

## 1. Install on a disposable phpVMS instance

Use an installed **phpVMS 7.0.13** test instance with a disposable database. The reported module integration run used PHP 8.2 and SQLite. The module uses the host’s phpVMS dependencies. Clone or extract the OpenCMU-phpvms repository separately, then copy its top-level `OpenCMU/` directory into `modules/` so the installed path is `modules/OpenCMU/`.

In the phpVMS `.env`, add the following for a synthetic CPX test. Set the ICAO to match the native airline used by your test flight, or leave it empty to allow any native airline.

```dotenv
OPENCMU_HOPPIE_STATION=DEMO-GND
OPENCMU_AIRLINE_ICAO=CPX
```

Run from the phpVMS root:

```sh
php artisan config:clear
php artisan route:clear
php artisan module:enable OpenCMU
php artisan module:migrate OpenCMU --force
php artisan route:list --path=opencmu
```

Use HTTPS for the session API. Back up the module’s `opencmu_sessions` and `opencmu_events` tables with the Laravel `APP_KEY` required to decrypt the stored session-signing keys. Keep the API key and session response out of tracing and access logs. The current milestone has no automatic session expiry or close operation, which allows old fixture captures to be replayed while the session still exists.

## 2. Open a reporting session

In the disposable instance, set up a test pilot, an active scheduled flight, the pilot’s own bid, and a parked, active aircraft eligible for that flight. If the bid reserves a tail, use that tail’s native aircraft ID. Native rank, type rating, schedule/subfleet, departure-location, bid and SimBrief rules can affect eligibility.

From Bash, in the phpVMS root, update the checkout path, HTTPS URL and numeric values below for your test data. Use the test pilot’s API key when prompted. The command writes the session response outside the web root and sends the credential through curl’s standard input.

```bash
export OPENCMU_REPO=/absolute/path/to/OpenCMU-phpvms
PHPVMS_URL=https://phpvms-test.example
BID_ID=42
AIRCRAFT_ID=18
REQUEST_ID="$(php -r '$b=random_bytes(16); $b[6]=chr((ord($b[6])&15)|64); $b[8]=chr((ord($b[8])&63)|128); echo vsprintf("%s%s-%s-%s-%s-%s%s%s", str_split(bin2hex($b), 4));')"

open_opencmu_session() (
  umask 077
  read -rs -p "Test pilot API key: " PILOT_API_KEY
  printf '\n' >&2
  printf 'X-API-Key: %s\n' "$PILOT_API_KEY" |
    curl --silent --show-error --fail --header @- \
      --header 'Accept: application/json' \
      --header 'Content-Type: application/json' \
      --data "{\"request_id\":\"$REQUEST_ID\",\"bid_id\":$BID_ID,\"aircraft_id\":$AIRCRAFT_ID}" \
      "${PHPVMS_URL%/}/api/opencmu/v1/sessions"
)

# Run from the phpVMS root. Keep this private file outside its web root.
export SESSION_JSON="$(mktemp)"
open_opencmu_session > "$SESSION_JSON"
```

A new session returns HTTP 201. A retry with the same request UUID, bid and aircraft returns the same session with HTTP 200. If the request is interrupted, rerun only `open_opencmu_session > "$SESSION_JSON"` in the same shell to retain the request UUID. Reusing the UUID with a different bid or aircraft returns 409. The JSON includes the session ID, flight and aircraft binding, station and signing key. Keep the full response private.

## 3. Replay an OUT report twice

Use the module’s fixture generator to sign the report with the disposable session’s key. The fixed fixture in the repo is a known-answer signing test. This generator produces a fixture for the session you opened.

```bash
mkdir -p storage/app
php "$OPENCMU_REPO/tests/make-synthetic-peek.php" \
  < "$SESSION_JSON" > storage/app/synthetic-peek.txt &&
  php artisan opencmu:replay-peek storage/app/synthetic-peek.txt --station=DEMO-GND &&
  php artisan opencmu:replay-peek storage/app/synthetic-peek.txt --station=DEMO-GND
```

| Run | Expected result on a fresh test session |
| --- | --- |
| First | `accepted=1 duplicate=0 rejected=0 ignored=0` |
| Second | `accepted=0 duplicate=1 rejected=0 ignored=0` |

Sign in as staff and open **Admin → Add-ons → OpenCMU Dispatch**, or go to `/admin/opencmu/dispatch`. Verify one OUT row for the selected flight and aircraft. The generator uses **2025-02-15 14:05:09 UTC** as the simulator observation. After generating the fixture, remove the private session-response JSON.

```bash
rm -f -- "$SESSION_JSON"
unset SESSION_JSON
```

## 4. Diagnose a failed replay

| Symptom | Check |
| --- | --- |
| Routes or dispatch page are missing | Verify the module lives at `modules/OpenCMU/`, is enabled, and appears in `php artisan route:list --path=opencmu`. The menu link follows native Add-ons visibility. |
| Session creation fails | Check HTTPS, the test pilot’s key, bid ownership, active schedule, aircraft eligibility, and the optional airline ICAO filter. Use the original request UUID and identical input for a retry. |
| `rejected` increases | Confirm the capture’s requesting station matches both config and the session. Regenerate from the correct session. A changed payload with an existing session/event ID is a conflict, even with a valid signature. |
| `ignored` increases | Ordinary TELEX and other packet kinds can coexist with signed OpenCMU reports. Check that the file contains a raw PEEK response with an `OCMU1` TELEX payload. |
| Replay exits 1 after processing packets | A malformed or rejected packet can set the exit status even if another packet was accepted. Read the counts and check the dispatch page before retrying. |

### Run the regression suite

From the **OpenCMU-phpvms checkout**, run the repository’s test runner. It uses Git, Composer 2, PHP with SQLite and the phpVMS extensions. Setup fetches the upstream tag and dependencies, then tests against a temporary phpVMS installation.

```bash
bash ./tests/run.sh
```

The reported Milestone 1 run passed **9 tests and 63 assertions**. It covered pilot authentication, native bid and aircraft eligibility, session retries, signed ingestion, duplicate and conflicting reports, malformed packet recovery, and staff access. [Test runner](https://github.com/thunder175/OpenCMU-phpvms/blob/main/tests/run.sh)
