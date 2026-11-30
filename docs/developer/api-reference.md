# API and integration reference

This reference covers the HTTP endpoints defined by Bio-Notifier and the contracts it uses with the device gateway, Frappe HR, and Google Drive. Attendance and leave forms use authenticated Filament/Livewire sessions. The form fields documented below are application inputs, not standalone REST endpoints.

For JSON integrations send `Content-Type: application/json` and `Accept: application/json`. Keep PINs as strings so leading zeroes survive. Use the credentials issued for the relevant integration. A successful ingestion response means the batch was accepted for processing. Check the tenant's Attendance Logs and queue/receipt status to verify application.

## HTTP endpoints

| Method and path | Authentication | Parameters and result |
| --- | --- | --- |
| `GET /api/user` | Sanctum | No arguments. Returns the authenticated user. |
| `POST /api/desktop-connector/punches` | `X-API-Key`, 64 lowercase hex characters, Desktop Connector organisation | Registered `serial`, batch `id`, and `punches`. Returns JSON `{"accepted":true,"id":"<batch UUID>"}` with 202. Limited to 90 requests/minute. |
| `POST /api/ebio/webhook/{token}` | 64 lowercase hex characters in path, enabled eBio integration | One vendor log object or an array. Accepts the vendor encrypted envelope where configured. Returns plain text `Success` with 200. Limited to 120 requests/minute. |
| `POST /api/internal/v1/device-events` | Dedicated gateway events bearer token | Device event envelope and type-specific data. Returns JSON `{"accepted":true,"id":"<event UUID>"}` with 202. |
| `GET /{tenant}/punch-photos/{punch}` | Tenant session with photo access | `punch` is a numeric portal punch ID. Returns private JPEG. Managers using ESS are scoped to their own and eligible team records. HR/admin use management access. |
| `POST /{tenant}/admin/organisation-settings/backups/download` | Organisation admin session and CSRF | No body parameters. Downloads the current tenant SQL dump. Failures redirect to Backups. |
| `POST /{tenant}/admin/organisation-settings/backups/google/connect` | Organisation admin session and CSRF | No body parameters. Redirects to Google's consent screen, or returns 503 if OAuth is unavailable. Limited to 10 requests/minute. |
| `GET /oauth/google-drive/callback` | Single-use OAuth state and originating tenant session cookie | `state` is the 64-character challenge, valid for 10 minutes. `code` is the Google authorisation code (up to 4,096 characters). Redirects to Backups. Limited to 30 requests/minute. |
| `POST /master/organisations/{organisation}/quick-login` | Master admin session and CSRF | `organisation` is the organisation route key. Returns a redirect to the five-minute, signed, single-use grant. |
| `GET /{tenant}/impersonate` | Laravel signature and issued grant | `grant`, `expires`, `signature` are supplied together by the issuer. Consumes the grant and redirects to tenant administration. |
| `GET /magic-login` | Encrypted payload and matching domain tenant | Legacy browser flow. The `payload` contains the tenant ID and expiry timestamp. |

Both the eBio and desktop intake routes, and the two master login flows and legacy domain login, are conditional on Laravel's local desktop mode being off. Web routes are browser contracts.

## Attendance ingestion parameters

### Desktop Connector

| Field | Type and constraints |
| --- | --- |
| `id` | Required UUID generated once per batch. Reuse it on retry with the same punches, in the same order. |
| `serial` | Required registered device serial, 1–64 letters, digits, underscores or hyphens. |
| `punches` | Required list of 1–250 objects. Max request body 1 MiB. |
| `punches[].pin` | Required string up to 100 characters. |
| `punches[].at` | Required timestamp with seconds and numerical UTC offset, such as `2026-11-26T08:15:00+05:30`. |
| `punches[].status`, `punches[].verify` | Required integers, both 0–255. Use the terminal's status and verification values. |
| `punches[].work_code` | Optional nullable integer. |

Example batch body:

```json
{
  "id": "6c164c46-6d2a-43a0-b01a-59c36ef00317",
  "serial": "DEMO-01",
  "punches": [
    {"pin": "0042", "at": "2026-11-26T08:15:00+05:30", "status": 0, "verify": 1}
  ]
}
```

A reused UUID with changed content returns 409. Check the configured integration, key and serial on 401/422. A non-JSON request returns 415. Split oversized batches after 413. Retry a temporarily full queue (503) with the same UUID and body.

### eBio Webhook

Each record requires `EmployeeCode` (string up to 100 characters) and `LogDate` (parseable date/time). Optional fields include `SerialNumber` and `DeviceName` (255 characters each), `Direction` and `VerificationType` (100 each), and integer `WorkCode`. Numeric `StatusCode` and `VerifyCode` may also be supplied by the connector; use vendor values. Prefer an unambiguous timestamp with an offset. Provide the registered serial when the vendor supports it. The encrypted envelope is `{"data":"<vendor base64 ciphertext>"}` and uses the organisation's vendor AES configuration. Batches are limited to 1,000 records and 1 MiB. Identical normalised batches are deduplicated. Invalid tokens return 403, invalid payloads return 422, and a full backlog returns 503. Treat the URL as a credential when sharing logs or screenshots.

### Gateway event delivery

The envelope requires `id` (UUID), `serial` (same safe serial format as above), `binding_version` (integer ≥1), `kind` (table below), and a parseable `received_at` timestamp. `source_ip` is an optional IP address. The receiver verifies the gateway connection and activated binding against the registered device and organisation. The cap is 1 MiB. Retry identical **raw JSON bytes** for the same UUID. A changed body or different gateway for that UUID returns 409. Other errors include 401 (credential), 413 (size), 422 (fields or binding), and 503 (queue capacity).

| Kind | Additional fields |
| --- | --- |
| `attendance` | `punches`, 1–1,000 objects. Same timestamp, status and verify constraints as Desktop Connector. PIN max 64, optional `work_code` 0–255. |
| `users` | `users`, 0–1,000 objects. `pin` max 64, optional `name` max 255 and `card` max 64. Optional `access` contains string values for `Expires`, `StartDatetime`, `EndDatetime`, `VaildCount` or `ValidCount`, `Grp`, and `TZ` when observed. |
| `biometrics` | `biometrics`, 1–100 objects. Each requires `pin`, `type` (`finger` or `face`), `slot` (string max 4), and `tmp` (template string). Optional `size`, `valid`, `bio_type`, `index`, `major_ver`, `minor_ver`, `format`, `duress` (`0`/`1`) and `representation` (`legacy_fp`, `legacy_face`, `unified`). |
| `biometric_photos` | `photos`, 1–10 objects, each with `pin` and encoded `content`. |
| `heartbeat` | Envelope only. |
| `device_info` | `device_info` object. Supported keys include `model`, `platform`, `firmware_version`, `push_version`, `device_type`, `serial`, device counters/capacities, algorithm versions, `ip_address`, `mac_address`, `work_code`, and `lock_count`. Values are strings up to 255 characters. |
| `command_result` | `command_id` (UUID), `command_state` (`delivered`, `awaiting_data`, `acknowledged`, `failed`, `expired`, `outcome_unknown`, `cancelled`), nullable integer `return_code` and optional `error_code` (max 64). |
| `access_groups`, `access_periods` | `access_records`, 1–1,000 objects. Group fields are `number`, `Verify`, `ValidHoliday`, `TZ`. Period fields are `number` and start/end strings for `Sun`, `Mon`, `Tues`, `Wed`, `Thurs`, `Fri`, `Sat`, such as `MonStart` and `MonEnd`. Device access validation applies. |

See [API routes](../../routes/api.php), [eBio and Desktop validator](../../app/Http/Controllers/EbioWebhookController.php), and [gateway event validator](../../app/Http/Controllers/GatewayEventController.php).

## Device and gateway APIs

| Surface | Contract |
| --- | --- |
| ADMS/iClock on the Go gateway | Terminals use `GET/POST /iclock/cdata` (handshake/upload), `GET /iclock/getrequest` (poll commands), `POST /iclock/devicecmd` (command response), and supported `/iclock/registry` handshake variants. The serial identifies the registered device. Attendance uploads use the terminal's PIN, local time, status, verification mode and work code. |
| `PUT /v1/bindings/{serial}` on gateway management | Laravel sends `serial`, `organisation_id`, `device_id`, `version`, `enabled`, `source_cidr`, `timezone` and `capabilities`. The response must contain `accepted: true`. |
| `POST /v1/commands` on gateway management | Laravel sends command UUID `id`, `serial`, `binding_version`, named `operation`, optional command UUID `depends_on`, JSON object `parameters` (use `{}` when empty), and UTC `expires_at`. Acceptance includes matching `id`, `wire_id`, and `state`. |
| `POST /v1/commands/{id}/resolve` on gateway management | Internal resolution request for an existing UUID. The application uses it to reconcile an uncertain submission. |

Management calls use their own gateway bearer token and configured management origin. Gateway management and device event APIs are service-to-service boundaries. The separate Go gateway checkout defines the complete device-side wire contract. ADMS attendance uses the terminal serial and the `ATTLOG` table. The device stamp (`ATTLOGStamp` or legacy `Stamp`) is an opaque cursor, independent of punch date and user validity. The documented gateway implementation accepts ATTLOG frames of up to 10,000 records within 1 MiB and forwards events of up to 500 punches. See [device upload and stamp handling](adms-stamps-history-and-clear-2026-10-20.md).

Routine named commands include `info`, `check`, `query_users`, `log`, and `sync_time`. The tenant starts these from Devices or Run command. PIN-targeted readback uses `query_users` with a `pin` parameter. Roster, credential and access updates use their typed actions. The available operations depend on the binding and device profile. See [named operations](../../app/Services/Devices/Gateway/GatewayCommands.php).

Laravel normally gives gateway command submissions a 15-minute deadline. That deadline governs pending work in the gateway and is independent of the user's access dates.

### Support by transport and profile

| Device or transport | Supported path and qualification |
| --- | --- |
| Registered HTTP ADMS/iClock | Attendance through the Go gateway. Commands require an enabled, synchronised binding with the named capability. Basic device info, connection check, roster reads and user/RFID updates have broader profile support than biometric and access writes. |
| Vendor eBioServer | Uses the eBio integration and its webhook/SOAP workflows. Available functions depend on the vendor installation. |
| Desktop Connector | For companies using the desktop integration. The connector posts attendance to Laravel with an organisation key and registered serial. |
| Legacy fingerprint profile | Includes F22/ZMM220, K90/ZLM60 and recognised related models such as F18, F19, F21, K14/K20/K30/K40/K50, IN01 and TX628. Fingerprint transfer still depends on compatible algorithms. Date/time expiry is restricted to explicitly verified serials. |
| Legacy face profile | Recognised iFace/uFace devices. Uses legacy face templates when compatible. |
| Visible-light face profile | Uses the visible-light template/photo path. Expiration and access-group writes have separate firmware and binding gates. |
| Magnum exact profile | Observed model `X 2008`, platform `ZMM510_TFT`, firmware `ZMM510-NF24VB-Ver2.2.1` qualifies for the application's access-operation gate. Physical evidence differs by expiration mode, as detailed below. |
| Unknown device | Start with registration, metadata, roster and attendance verification. Biometric template and access-write capabilities require recognised or specifically qualified profiles. |

A device's brand or model name alone cannot establish credential format compatibility. Check firmware, reported profile, enrolled credential type, and binding capabilities. See [profile policy](../../app/Services/Devices/DeviceProfilePolicy.php), [employee biometrics](../employee-biometrics.md) and [device times and command status](../device-time-and-command-status.md).

### Device user expiration and entry allowances

Use **Devices → Device users → Expiration rule** and choose a user already read from the selected device. The gateway operation is `set_user_validity`; its parameters contain `pin` (safe string, 1–64 characters) and `mode`. The allowable fields are:

| Mode | Required fields beyond PIN and mode | Meaning |
| --- | --- | --- |
| `none` | None | Request no native expiration. Verify native mode before assuming a former restriction cleared. |
| `dates` | `from`, `until` | Local terminal date `YYYY-MM-DD` or verified date/time `YYYY-MM-DDTHH:mm:ss`. The end must be on or after the start. Legacy queued `period` is normalised to `dates`. |
| `entries` | `entries` | A fresh allowance as a decimal string from `"1"` through `"65535"`. |
| `both` | `from`, `until`, `entries` | Date window and entry allowance together. |

Example operation parameters: `{"pin":"0042","mode":"dates","from":"2026-12-01","until":"2026-12-31"}`. Send only fields used by the selected mode. Optional internal `dialect`/`source_event` fields are reserved for the compatibility comparisons in the linked engineering notes.

The entry value is a **requested allowance**, while the terminal's returned counter is an observed remaining balance. The application neither replenishes it per punch nor treats it as days or attendance-log count. The terminal's **Daily time periods**, clock, and expired-user policy also affect the result. Set the right terminal clock and verify the user's access period before testing validity. Check whether the firmware retains or clears expired users and their records before testing exhaustion.

The normal UI uses a stable request UUID and schedules a targeted roster readback after the write. Acknowledgement means the terminal accepted the command. **Synced** requires readback of the mode and applicable fields. Missing mode/count results in **Verify on terminal**; compare the native screen and test a real verification attempt. An acknowledged write can still leave the original restriction active.

- The exact Magnum test confirmed date-only before-start rejection. Inclusive end-date behaviour and entry-count enforcement were not qualified. Acknowledged **None** writes did not clear a physically observed Entries restriction in the documented pilot.
- The physical F22 test qualified date/time mode for the tested serial. `DEVICE_VERIFIED_DATE_EXPIRATION_SERIALS` is an empty-by-default allowlist used in both Laravel and the Go gateway. These devices allow date-only writes through this gate. The separate `DEVICE_USER_EXPIRATION_ENABLED` switch and binding capability still apply.
- Access group and daily period writes use a separate feature gate. Changing expiration does not change those settings, employment dates, or payroll shift rules.

Full evidence and vendor dialect details are in [Device-user expiration](device-user-expiration-2026-10-28.md). See [parameter validation](../../app/Services/Devices/DeviceAccessValidity.php) and [command gating](../../app/Services/Devices/Gateway/GatewayCommands.php).

### Daily access periods and groups

These operations control terminal access separately from user expiration. Query operations use an empty parameters object. `set_access_period` requires `number` and all seven `Start`/`End` pairs in 24-hour `HHmm`. `set_access_group` takes `number`, `Verify` (decimal string 0–65535), `ValidHoliday` (`"0"` or `"1"`), and `TZ` in `1;slot1;slot2;slot3` form. At least one slot is nonzero. `set_user_access_group` takes `pin` and group `number`, plus optional personal periods `period1`, `period2`, `period3` as a complete set with at least one nonzero value. Group and period numbers are decimal strings from `"1"` to `"65535"`; zero is the unused period placeholder. See [device access groups](device-access-groups-2026-10-28.md) and [validation](../../app/Services/Devices/DeviceAccessSettings.php).

## Manual attendance, leave and recalculation

| Workflow | Fields and rules |
| --- | --- |
| ESS Manual punch | `kind` (`in`/`out`), `request_id` UUID, required JPEG data URL `photo`, optional `note` up to 500 characters, and optional `location_id`. GPS stays required: `latitude` −90…90, `longitude` −180…180, `accuracy` >0 in metres, `captured_at` in epoch milliseconds within two minutes of server time. If geofencing is enabled and a site is selected, it must be active and distance plus reported accuracy must fit the configured radius. |
| Manual entry or correction | `user_id`, tenant `work_date` (`YYYY-MM-DD`), `entry_mode` (`manual` or `correction`), `in_time` and `out_time` (`HH:mm`), and `reason` up to 2,000 characters. The service resolves the applicable shift, including overnight checkout. For explicit correction proposals the service also accepts `attendance_occurrence_id`, paired `proposed_in_at`/`proposed_out_at` in increasing order, or `proposed_status` (`present`, `half_day`, `absent`, `off`, `holiday`). |
| Leave entry | `user_id`, `leave_type_id`, `leave_date`, `duration` (`full`/`half`), `state` (`pending`, `approved`, `rejected`, `cancelled`), optional nonnegative `deduction_override_minor` and optional `notes` up to 1,000 characters. Employee requests start pending. The application checks employment dates, policy, available credits, duplicate dates and closed payroll periods. Holidays and rostered off days do not consume managed leave. |
| Attendance recalculation | `php artisan attendance:recalculate <tenant-id-or-shortname> <from> <to> [--user=<tenant-user-id> ...]`. Use inclusive `YYYY-MM-DD` work dates with `to >= from`. Use the tenant attendance action or the documented nightly runner for scheduled work. |

ESS uses the logged-in employee and server punch time. Reusing a request UUID returns the prior submission. New submissions for that employee within one minute are rejected, and attempts are rate limited. Manual punches enter review before becoming attendance evidence. Department managers review eligible team records only. Their own records remain with HR/admin. Photos are private and the configured Go photo validator runs separately from recalculation. Corrections preserve original punches. See [employee portal](employee-portal.md), [nightly runner](nightly-attendance-runner.md) and [attendance entry service](../../app/Services/Attendance/AttendanceEntryService.php).

### Leave rule dates and credit expiry

Leave policy revision dates select which policy applies on the work/leave date. A credit lot's `available_on` and `expires_on` are inclusive application dates. A lot expiring December 31 is eligible on December 31 and ineligible on January 1. Eligible balances are allocated in earliest-expiry order. A release can restore units to the original lot and does not extend its expiry.

| Leave rule | Fields and interpretation |
| --- | --- |
| Carry disabled | Credit expires at its accrual period end. |
| Relative expiry | `expiry_months` is 0–24. With carry enabled it expires at the end of the month reached by adding those months to the accrual period end. |
| Fixed annual cutoff | `annual_cutoff_date` sets recurring month/day via `fixed_expiry_month` and `fixed_expiry_day`. The cutoff rolls into the next year if it precedes the accrual period end. Impossible days are clamped to month end. |
| Reset dates | `reset_dates` entries contain a `date`. Expiry is the day before the next recurring reset strictly after the credit becomes available. |
| Compensatory credit | `comp_expiry_mode` is `days` or `work_month_end`. The former adds `comp_expiry_days` (0–730) to availability. The latter uses the month end of the compensatory work date. |
| Reviewed opening credit | Supply paid leave type, positive `units` (half-days), `available_on`, `expires_on` on or after availability, a reason and an idempotency request key. |
| Expiring-soon warning | `expiry_warning_days` is 0–365 and defaults to 30. It changes the warning window. |

A regular credit lot also remains subject to the applicable caps and carry rules. Policy changes and historic balances should be checked against the individual lot ledger. See [leave settings](../client/leave-settings.md), [leave implementation](leave-system.md) and [carry-forward detail](../leave-carry-forward-plan.md).

### Optional Go attendance helper

`ATTENDANCE_INTERVAL_BINARY` points PHP at a trusted executable built from the local Go module. It merges overlapping/touching intervals for large sets of 256–8,192 pairs. It receives only whole-second timestamps through stdin and returns endpoint indexes. The merged pairs can include device, approved ESS and manual attendance intervals. PHP retains the original work-date boundaries, break and leave rules, overtime calculations, approvals, audit history and payroll safeguards. Smaller workloads and helper failures use PHP. The helper is off by default and requires no database migration. The isolated 1,024-interval benchmark measured roughly 84 ms in PHP and 19 ms via Go for merging alone. See [build and configuration](../../tools/attendance-intervals/README.md).

## Frappe HR integration

Bio-Notifier sends `POST /api/method/hrms.hr.doctype.employee_checkin.employee_checkin.add_log_based_on_employee_field` to the configured HTTPS Frappe site with `Authorization: token <api_key>:<api_secret>`. The connection check calls `GET /api/method/frappe.auth.get_logged_user`.

| Sent field | Meaning |
| --- | --- |
| `employee_field_value` | The string PIN. Map it to Attendance Device ID in Frappe HR. |
| `timestamp` | Punch wall time as `YYYY-MM-DD HH:mm:ss.ffffff`. Align the Frappe site's interpretation with the organisation's attendance timezone. |
| `device_id` | Source device identifier serialised as a string. |
| `log_type` | `IN` for statuses 0/3/4 and `OUT` for 1/2/5. May be omitted for unknown direction or when the original eBio record lacked direction. |

Use the Integration page for connection verification, historical queuing and resend. Historical input `from` and `to` are inclusive `YYYY-MM-DD`, with `to >= from`. Each historical request queues up to 5,000 logs without an existing delivery record. Check delivery outcomes before retrying. The sender verifies returned check-in details and recognises Frappe's duplicate timestamp response. See [sender implementation](../../app/Services/Integrations/FrappeCheckins.php) and [Frappe’s biometric integration guide](https://docs.frappe.io/hr/integrating-frappe-hr-with-biometric-attendance-devices).

## SQL backups and Google Drive

Manual download uses `pg_dump` for PostgreSQL and `sqlite3` for file-backed SQLite. In-memory SQLite databases cannot be exported through this flow. In Backups, connect a Google account before setting a schedule. The schedule uses frequency `daily`, `weekly`, or `monthly`, and a local backup time in the tenant timezone. Weekly runs use Monday and monthly runs use the first day. The stored next run is UTC. Google authorisation uses PKCE and the short-lived state described above. Review the status on the Backups page to verify transfer. See the [dump implementation](../../app/Services/Tenancy/TenantSqlBackup.php), [Google Drive callback](../../app/Http/Controllers/ConnectOrganisationGoogleDrive.php) and [schedule calculation](../../app/Services/Backups/BackupSchedule.php).
