<?php

namespace App\Services;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\Exceptions\ConnectingToBrokerFailedException;
use PhpMqtt\Client\MqttClient;
use Throwable;

class MqttConnectionTester
{
    /** Batas tunggu pesan uji kembali dari broker (detik). */
    private const ROUND_TRIP_TIMEOUT = 8.0;

    /**
     * Uji koneksi broker MQTT: connect, subscribe topic uji, publish, lalu
     * tunggu pesan yang di-echo balik oleh broker ke subscription sendiri.
     *
     * @return array{ok: bool, latency_ms: ?int, message: string}
     */
    public function test(): array
    {
        $host = (string) config('services.mqtt.host');
        $username = (string) config('services.mqtt.username');
        $password = (string) config('services.mqtt.password');
        if ($host === '' || $username === '' || $password === '') {
            return ['ok' => false, 'latency_ms' => null, 'message' => 'MQTT belum dikonfigurasi — isi host, username, dan password di halaman Pengaturan.'];
        }

        $topic = sprintf('%s/web-test/%s', rtrim((string) config('services.mqtt.base_topic', 'banana'), '/'), bin2hex(random_bytes(4)));

        $suffix = strtolower((string) preg_replace('/[^a-zA-Z0-9-]+/', '-', gethostname().'-'.getmypid().'-'.bin2hex(random_bytes(3))));
        $clientId = rtrim((string) config('services.mqtt.client_id'), '-').'-test-'.$suffix;
        $mqtt = new MqttClient($host, (int) config('services.mqtt.port'), $clientId);
        $settings = (new ConnectionSettings)
            ->setUsername($username)
            ->setPassword($password)
            ->setUseTls((bool) config('services.mqtt.tls', true))
            ->setTlsVerifyPeer(true)
            ->setTlsVerifyPeerName(true)
            ->setTlsSelfSignedAllowed(false)
            ->setConnectTimeout(10)
            ->setSocketTimeout(10)
            ->setKeepAliveInterval(15);

        try {
            $mqtt->connect($settings, true);

            $received = false;
            $mqtt->subscribe($topic, function () use (&$received): void {
                $received = true;
            }, MqttClient::QOS_AT_LEAST_ONCE);

            $sentAt = microtime(true);
            $mqtt->publish($topic, 'bananasense-web-test', MqttClient::QOS_AT_LEAST_ONCE, false);

            $deadline = $sentAt + self::ROUND_TRIP_TIMEOUT;
            while (!$received && microtime(true) < $deadline) {
                $mqtt->loopOnce($sentAt, true);
            }

            if (!$received) {
                return ['ok' => false, 'latency_ms' => null, 'message' => sprintf('Terhubung ke broker, tetapi pesan uji tidak kembali dalam %d detik.', (int) self::ROUND_TRIP_TIMEOUT)];
            }

            $latencyMs = (int) round((microtime(true) - $sentAt) * 1000);

            return ['ok' => true, 'latency_ms' => $latencyMs, 'message' => "Koneksi berhasil — pesan uji kembali dalam {$latencyMs} ms."];
        } catch (ConnectingToBrokerFailedException $exception) {
            return ['ok' => false, 'latency_ms' => null, 'message' => $this->describeConnectFailure($exception)];
        } catch (Throwable $exception) {
            return ['ok' => false, 'latency_ms' => null, 'message' => 'Koneksi gagal: '.$exception->getMessage()];
        } finally {
            if ($mqtt->isConnected()) {
                try {
                    $mqtt->disconnect();
                } catch (Throwable) {
                    // Koneksi uji ditutup paksa; hasil tes tetap dilaporkan.
                }
            }
        }
    }

    /**
     * Terjemahan kode kegagalan connect (getCode(), karena CONNACK error
     * tidak mengisi connectionErrorCode) ke pesan yang bisa ditindaklanjuti.
     */
    private function describeConnectFailure(ConnectingToBrokerFailedException $exception): string
    {
        return match ($exception->getCode()) {
            5, 6 => 'Kredensial MQTT ditolak broker — periksa username dan password di halaman Pengaturan.',
            2000 => 'Handshake TLS gagal — pastikan port dan pengaturan TLS cocok (8883 dengan TLS, 1883 tanpa TLS).',
            4 => 'Broker menolak koneksi (sedang tidak tersedia).',
            2 => 'Broker menolak versi protokol MQTT.',
            3 => 'Client ID ditolak broker.',
            default => 'Broker tidak dapat dijangkau — periksa host dan port di halaman Pengaturan.',
        };
    }
}
