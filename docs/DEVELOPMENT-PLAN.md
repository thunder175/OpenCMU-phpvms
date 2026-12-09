# OpenCMU for phpVMS

## Development plan

OpenCMU for phpVMS gives virtual-airline staff a dispatch timeline driven by aircraft reports. CPX is the first staging airline. OpenCMU observes simulator activity, the phpVMS module associates those observations with a native flight assignment, and phpVMS owns the native PIREP and acceptance workflow.

The compatibility baseline is **stock phpVMS 7.0.13**. The module installs alongside phpVMS and owns its session and event tables. Airline identifiers, company stations and credentials come from deployment configuration. Simulator observations retain their source and time. The reporting feature requires explicit pilot opt-in.

## Where the project stands

| Work | Status | Evidence or acceptance |
| --- | --- | --- |
| Native phpVMS interoperability proof | Verified in a separate development harness | A synthetic flight was prefiled, updated and filed through native APIs. The pending PIREP appeared in the pilot’s listing and detail page. |
| Milestone 1 ground module | Implemented and verified offline | Authenticated session, signed OUT replay, deduplication and staff-only dispatch. The reported stock phpVMS run passed 9 tests with 63 assertions. |
| Milestone 2A airborne OUT reporting | Next | The OpenCMU client creates the signed packet and phpVMS replays that exact packet offline. |
| Live Hoppie, full flight events and native filing | Planned | Each phase has its own acceptance gate below. |

The original proof tested phpVMS’s native PIREP flow. Milestone 1 tested the new module’s dispatch flow. The milestone’s implemented wire contract is **OCMU1 v1**. Use the current module README as the source for endpoint names and wire bytes. [Module source and wire contract](https://github.com/thunder175/OpenCMU-phpvms/blob/main/README.md)

## System responsibilities

| Component | Responsibility |
| --- | --- |
| OpenCMU cockpit client | Select the pilot’s assignment, open a reporting session, observe simulator events and persist the event identity and original observation before sending. |
| Hoppie company link | Carry the operational downlinks addressed to the airline’s configured receiving station. |
| OpenCMU-phpvms | Validate the signed session binding, deduplicate event delivery, and display the dispatch timeline. Later phases add live receiving and HTTPS backfill. |
| phpVMS | Own pilot and bid identity, aircraft policies, the native PIREP lifecycle and acceptance. |

```mermaid
flowchart TD
    A["OpenCMU cockpit client"] -->|"Open session over HTTPS"| B["phpVMS reporting module"]
    A -->|"Signed company reports"| C["Hoppie company station"]
    C -->|"Saved PEEK in Milestone 1"| D["Ground replay"]
    D -->|"Verify and store"| B
    B -->|"Show events"| E["Staff dispatch view"]
    A -.->|"Planned HTTPS backfill and filing"| B
    B -.->|"Planned native submission"| F["phpVMS PIREP workflow"]
```

The current release models the Hoppie leg with a saved response. The airborne client and future live receiver must be verified separately. Direct HTTPS backfill gives the final report a recovery path during a company-link outage.

## Shared contract and recovery rules

- **Session identity.** Starting a reporting session uses an authenticated pilot and an existing bid and aircraft. Persist the session-opening request UUID before the first request. Retrying the same request returns the same session. Pin the flight assignment on the server.
- **Event identity.** Assign the event UUID once and keep the same UUID and observed UTC across transport retries, application restarts and future HTTPS backfill. Deduplicate by session and event ID. Identical data replay as a duplicate. Conflicting data for the same key are rejected.
- **Authenticity and time.** The v1 OUT packet is exact ASCII, authenticated with a per-session HMAC key. The signed session binds it to the flight. The callsign and relay ID give dispatch useful transport metadata. Capture simulator occurrence time separately from server receipt time. Use an established simulator date and time before emitting a UTC timestamp.
- **Provenance.** The offline fixture has explicit synthetic origin. The future cockpit adapter should carry the relevant validity and provenance from OpenCMU’s telemetry snapshots. Pause, replay, stale samples and simulator context changes require an explicit handling rule before automatic events are enabled.
- **Native authority.** Run native eligibility and filing checks through phpVMS. Preserve its accept/reject policy. Keep core files and schema unchanged. Operate only on module-owned metadata and use native services or APIs for native PIREP changes.

## Milestones and exit criteria

### 2A · Client-generated OUT, offline

Work in the OpenCMU client repository. Reuse the implemented OCMU1 signing contract and its known-answer example. Add an opt-in reporting profile and durable request and event identity. Use a synthetic simulator observation and an injected transport to emit one OUT report.

**Exit criterion.** A packet produced by the actual OpenCMU client is wrapped in a saved PEEK response and replayed through stock phpVMS with the module installed. The staff view shows one OUT event on the correct flight after two replays. Verify the same event survives a client restart without changing its UUID or timestamp.

### 2B · Live company downlink in CPX staging

Confirm the staging phpVMS version and airline policies, then configure a staging pilot, bid, aircraft and company station. Add an opt-in receiver for the live Hoppie leg. Keep retrieval cadence consistent with Hoppie’s guidance and carry the receiving station with the input. Retain offline replay for diagnosis.

**Exit criterion.** One real OpenCMU downlink appears in the CPX staging dispatch view with the correct assignment and observed UTC. Repeated retrieval produces one event. Restart the receiver and verify it can recover a previously unseen report within the relay’s retention window. [Hoppie protocol guidance](https://www.hoppie.nl/acars/system/tech.html)

### 3 · Gate-to-gate reporting and HTTPS backfill

Define a compatible contract for OFF, ON and IN. Validate automatic event detection using recorded telemetry and a representative X-Plane aircraft. Add low-rate position and fuel reports after verifying their units, provenance and usefulness to dispatch. Add a direct HTTPS route for missing events using the same session and event identities.

**Exit criterion.** One staging flight records four coherent OOOI events. Interrupt the receiver mid-flight and replay the missing events via HTTPS. The completed timeline has one entry per event, including when a late Hoppie copy arrives. Exercise stale data, pause, replay and aircraft or simulator context changes.

### 4 · Native PIREP completion

Map the completed session to one native PIREP. Verify required distance and flight time, and use actual OUT/IN timestamps from the event record. The earlier proof found that stock 7.0.13 accepts `block_time` in request validation although the clean schema lacks that column. Use native block timestamps on that baseline. Handle repeated filing, cancellation, and uncertain results after a timeout or restart using durable receipts and native reconciliation.

**Exit criterion.** One staging flight appears in the pilot’s native PIREP list and staff review flow under the expected policy. Repeat the filing request and verify that the same native PIREP is retained. Confirm behavior under the deployment database and native listeners before enabling broader access.

## Release boundaries

The first public-ready release should include installation and upgrade instructions, supported phpVMS versions, the exact configuration keys, test fixtures and a troubleshooting guide. CPX staging can confirm airline-specific policies before production deployment. Keep offline tests runnable without pilot credentials or a live Hoppie account.
