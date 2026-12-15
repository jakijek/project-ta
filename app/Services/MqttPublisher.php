<?php

namespace App\Services;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use RuntimeException;

class MqttPublisher
{
    /**
     * Publish satu payload JSON ke broker MQTT.
     *
     * @param  bool  $retained  true untuk pesan yang harus diterima perangkat
     *                          walau sedang offline (mis. config); false untuk
     *                          pesan sekali-kirim (mis. command capture).
     */
    public function publish(string $topic, array $payload, bool $retained = false): void
    {
        $host = (string) config('services.mqtt.host');
        $username = (string) config('services.mqtt.username');
        $password = (string) config('services.mqtt.password');
        if ($host === '' || $username === '' || $password === '') {
            throw new RuntimeException('MQTT is not configured.');
        }

        $suffix = strtolower((string) preg_replace('/[^a-zA-Z0-9-]+/', '-', gethostname().'-'.getmypid().'-'.bin2hex(random_bytes(3))));
        $clientId = rtrim((string) config('services.mqtt.client_id'), '-').'-publisher-'.$suffix;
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
            $mqtt->publish($topic, json_encode($payload, JSON_THROW_ON_ERROR), MqttClient::QOS_AT_LEAST_ONCE, $retained);
            $mqtt->loop(true, true, 10);
        } finally {
            if ($mqtt->isConnected()) {
                $mqtt->disconnect();
            }
        }
    }
}
