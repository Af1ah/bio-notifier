# Local Matrix troubleshooting

Open the ESP dashboard and select **Troubleshooting**. The local tools work without the Biomatrix backend or a USB connection.

- **Check device** checks the selected TCP port (HTTP 80 or HTTPS 443), then requests `/home.html` for Matrix or `/` for Hikvision. HTTPS diagnostics verify certificates; a reachable self-signed device can therefore report a TLS verification failure. It reports HTTP status, Matrix identification, absolute redirects, elapsed time and errors. Checks run in the background, one at a time, with a five-second minimum interval.
- **Restart forwarding** closes existing relay sessions and enables forwarding again. It preserves the selected device, Wi-Fi settings and cloud identity.
- **Pause forwarding** closes relay sessions while leaving the dashboard available. Open device also enables forwarding after validating its selected target.
- **Stop scan** cancels the current discovery run.
- **Download report** exports reset reason, current network/target information, forwarding counters, memory, last device-check results and the last 24 events. Events cover the current boot only. Passwords, cookies, request bodies and Matrix response bodies are excluded.

**Open device** validates the device and selected protocol, confirms that forwarding is ready, then navigates this tab to the ESP's port `8080`. Select Matrix for `/home.html`, or Hikvision for `/`. HTTP uses `http://`; HTTPS uses `https://` on the same forwarding port. It does not depend on popup permission. Use Back to return to the dashboard. Failures expose a Troubleshoot connection button.

The event report distinguishes Wi-Fi loss, scan progress, target guards, device-check failures and forwarding socket errors. TCP availability alone does not prove that all authenticated Matrix pages work. Matrix can return absolute redirects; the device check flags these rather than rewriting arbitrary device HTML or JavaScript.

Blue means Wi-Fi setup/connecting, green means router Wi-Fi connected, purple flashing means discovery, and cyan flashing means an open forwarding session. Cyan does not prove that HTTP requests succeeded.

For USB logs without an intentional monitor startup reset:

```sh
idf.py -C /home/aflah/projects/biomatrix/firmware/MatrixBridge -p /dev/ttyUSB0 monitor --no-reset
```

The console uses 115200 baud. Only one serial monitor can own the port. The device IP, HTTP/HTTPS selection and Matrix/Hikvision profile are saved together in NVS and restored after restart. Manual device addresses support .1–254 on the router /24 or Matrix factory subnets; discovery remains bounded to .1–50. Self-targets, network/broadcast addresses and non-web ports remain blocked.

## Validation on 2026-10-15

The native ESP-IDF build and flash passed. Launch regression tests cover popup-independent navigation, port preservation, failed checks, target mismatch, invalid input and duplicate clicks. Device API tests passed for authentication, self-target rejection, check rate limiting, native Matrix HTTP detection, pause/restart/cancel and bounded event reports. The real Matrix at `192.168.1.14` returned HTTP 200 to the ESP's native check.

Browser UI verification was blocked by the browser tool's local-page policy. Source and device API tests do not establish that the actual browser click or all authenticated Matrix pages were verified.

## Hikvision HTTPS update — 4 November 2026

The former manual-IP guard rejected `192.168.29.130` because it permitted only .1–50. The original forwarding path also forced TCP 80 and the Matrix-specific `/home.html` page. The updated controls retain all three device settings and tunnel HTTPS bytes without terminating TLS or changing device authentication.

Verified on the attached ESP: `.130`, HTTPS/443 and the Hikvision profile survived reboot; direct-device and forwarded TLS presented the same certificate fingerprint. The device uses a self-signed certificate, so browser/API clients need explicit device certificate trust. Do not disable browser security protections as a recovery step. The ESP's native HTTPS diagnostic reports the validation failure; TCP reachability and certificate trust are separate results.

Approved cloud targets now support Matrix/Hikvision on HTTP 80 or HTTPS 443. Existing signed bridge pairing and tenant checks are retained. The gateway separates cached endpoints by port and uses HTTPS plus certificate verification for HTTPS browser upstreams. A self-signed device certificate must be trusted by the gateway and valid for the target IP before cloud browser proxying can succeed. No certificate verification bypass was added. The existing vendor SDK's certificate policy was not changed by the routing update.

The freshly erased ESP was unpaired during this verification. Authenticated Hikvision ISAPI operations and end-to-end cloud device access were not tested. No door, enrollment or user changes were sent to the Hikvision device.
