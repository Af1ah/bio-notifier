# Attendance interval helper

Build from this directory with Go 1.22 or later.

```sh
go test ./...
go build -trimpath -o /absolute/path/attendance-intervals .
```

Set `ATTENDANCE_INTERVAL_BINARY` to the absolute path of the deployed executable, owned by the deployment user and readable and executable by PHP workers. Refresh Laravel's configuration cache and restart queue workers after changing the setting. If neither the gateway nor the local helper is configured, all calculations use PHP.

The optional helper combines overlapping intervals on days with 256 to 8,192 intervals, including manual attendance intervals and those derived from approved employee portal punches. It receives timestamps alone and does not access the database, network, or photos. PHP continues to apply clock direction, shift and overnight windows, breaks, holidays, leave and approval rules, overtime, and payroll safeguards. Existing portal photo validation remains independent. PHP also handles normal-size workloads, subsecond timestamps, mixed timezones, and failures of the helper.

For an installation with the Go device gateway, set `ATTENDANCE_GATEWAY_CONNECTION_ID` to an enabled gateway connection after the gateway supports attendance interval merging. The gateway takes precedence over the local executable. PHP handles recalculation if that gateway is unavailable, busy, or returns invalid data.
