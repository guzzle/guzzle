<?php

declare(strict_types=1);

namespace GuzzleHttp\Tests\Handler;

/**
 * Starts tls-http-server.php for the handler TLS tests.
 */
trait TlsHttpServerFixtureTrait
{
    private function skipIfTlsHttpServerIsUnavailable(): void
    {
        if (\DIRECTORY_SEPARATOR === '\\') {
            self::markTestSkipped('The TLS server fixture requires a POSIX environment.');
        }
        if (!\function_exists('proc_open')) {
            self::markTestSkipped('The TLS server fixture requires proc_open().');
        }
        if (!\filter_var(\ini_get('allow_url_fopen'), \FILTER_VALIDATE_BOOLEAN)) {
            self::markTestSkipped('The TLS server fixture requires allow_url_fopen.');
        }
    }

    /**
     * @return array{0: string, 1: string, 2: resource, 3: array<int, resource>}
     */
    private function startTlsHttpServer(?string $mode = null, ?string $groups = null): array
    {
        $certificate = LoopbackTlsSession::createSelfSignedCertificate();
        $command = [\PHP_BINARY, __DIR__.'/tls-http-server.php', $certificate];
        if ($mode !== null) {
            $command[] = $mode;
        }

        $environment = null;
        if ($groups !== null) {
            // PHP cannot restrict the groups of a TLS server, but OpenSSL
            // reads them from the configuration file named in its environment.
            \file_put_contents($certificate.'.cnf', "openssl_conf = init\n[init]\nssl_conf = ssl\n[ssl]\nsystem_default = tls\n[tls]\nGroups = $groups\n");
            $environment = ['OPENSSL_CONF' => $certificate.'.cnf'] + \getenv();
        }

        $process = \proc_open(
            $command,
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment
        );
        if (!\is_resource($process)) {
            @\unlink($certificate);
            @\unlink($certificate.'.cnf');
            self::fail('Unable to start the TLS server fixture.');
        }

        \stream_set_blocking($pipes[1], false);
        \stream_set_blocking($pipes[2], false);
        $output = '';
        $lineEnd = false;
        $deadline = \microtime(true) + 10;
        while (\microtime(true) < $deadline) {
            $chunk = \fread($pipes[1], 8192);
            if ($chunk !== false) {
                $output .= $chunk;
                $lineEnd = \strpos($output, "\n");
                if ($lineEnd !== false) {
                    break;
                }
            }

            $status = \proc_get_status($process);
            if (!$status['running']) {
                break;
            }

            \usleep(1000);
        }

        $address = $lineEnd === false
            ? ''
            : \trim(\substr($output, 0, $lineEnd), " \r\n");
        if ($address === '') {
            $error = \trim((string) \stream_get_contents($pipes[2]), " \r\n");
            $this->stopTlsHttpServer($process, $pipes, $certificate);

            self::fail('The TLS server fixture did not report an address'.($error !== '' ? ': '.\json_encode($error) : '.'));
        }

        return [$address, $certificate, $process, $pipes];
    }

    /**
     * @param resource             $process
     * @param array<int, resource> $pipes
     */
    private function stopTlsHttpServer($process, array $pipes, string $certificate): void
    {
        \proc_terminate($process);
        foreach ($pipes as $pipe) {
            \fclose($pipe);
        }
        \proc_close($process);
        @\unlink($certificate);
        @\unlink($certificate.'.cnf');
    }
}
