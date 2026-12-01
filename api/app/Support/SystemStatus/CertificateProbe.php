<?php
/**
 * @file CertificateProbe.php
 * @path app/Support/SystemStatus/CertificateProbe.php
 * @project JS web-platform
 * @author JS
 * @created 2026
 * @description Reads when the TLS certificate of a host expires (CertificateCheck): opens a TLS
 *   connection with SNI, takes the certificate the server presents and closes the connection -
 *   nothing is sent. The certificate is read without verifying the chain, so an expired or
 *   invalid certificate is still reported with its date (the check judges it).
 * @note Replaced by a fake in the tests (bound in the container).
 * @dependencies ext-openssl
 */

namespace App\Support\SystemStatus;

class CertificateProbe
{
    /**
     * @description Expiry of the certificate the host presents.
     * @param string $host Host name (also the SNI name).
     * @param int $port TLS port.
     * @param float $timeout Connection timeout in seconds.
     * @return int|null Unix time of the end of validity; null = no connection or no certificate.
     */
    public function expiresAt(string $host, int $port, float $timeout): ?int
    {
        $context = stream_context_create(['ssl' => [
            'capture_peer_cert' => true,
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'SNI_enabled'       => true,
            'peer_name'         => $host,
        ]]);
        $client = @stream_socket_client("ssl://{$host}:{$port}", $errorCode, $errorText, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($client === false) {
            return null;
        }
        $certificate = stream_context_get_params($client)['options']['ssl']['peer_certificate'] ?? null;
        fclose($client);
        $info = $certificate ? openssl_x509_parse($certificate) : false;

        return is_array($info) && isset($info['validTo_time_t']) ? (int) $info['validTo_time_t'] : null;
    }
}
