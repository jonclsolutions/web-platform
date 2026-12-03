<?php
/**
 * @file security_monitoring.php
 * @path config/security_monitoring.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Settings of the security monitoring that are not in its admin page (issue #84):
 *   how long a sample of a request (CoreSecurityEvent::payloadSample()) is kept. The retention of
 *   the events themselves is set in the admin (core_security_settings.retention_days).
 * @dependencies none
 */

return [
    // Days a sample of a request is kept (counted from the first request of its event); a confirmed
    // attack keeps it as evidence. Never longer than the event itself.
    'payload_retention_days' => max(1, (int) env('SECURITY_PAYLOAD_RETENTION_DAYS', 30)),
];
