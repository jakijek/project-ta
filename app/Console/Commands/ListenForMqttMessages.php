<?php

namespace App\Console\Commands;

use App\Services\MqttMessageRouter;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;
use Throwable;

#[Signature('mqtt:listen')]
#[Description('Listen for validated BananaSense device messages over MQTT')]
class ListenForMqttMessages extends Command
{
    private bool $running = true;

    public function handle(MqttMessageRouter $router): int
    {
        $host = (string) config('services.mqtt.host');
        $username = (string) config('services.mqtt.username');
        $password = (string) config('services.mqtt.password');
        if ($host === '' || $username === '' || $password === '') {
            $this->error('MQTT is not configured. Set MQTT_HOST, MQTT_USERNAME, and MQTT_PASSWORD.');

            return self::FAILURE;
        }

        $suffix = strtolower((string) preg_replace('/[^a-zA-Z0-9-]+/', '-', gethostname().'-'.getmypid()));
        $clientId = rtrim((string) config('services.mqtt.client_id'), '-').'-'.$suffix;
        $mqtt = new MqttClient($host, (int) config('services.mqtt.port'), $clientId);
        $base = trim((string) config('services.mqtt.base_topic', 'banana'), '/');

        $settings = (new ConnectionSettings)
            ->setUsername($username)
            ->setPassword($password)
            ->setUseTls((bool) config('services.mqtt.tls', true))
            ->setTlsVerifyPeer(true)
            ->setTlsVerifyPeerName(true)
            ->setTlsSelfSignedAllowed(false)
            ->setConnectTimeout(10)
            ->setSocketTimeout(10)
            ->setKeepAliveInterval(15)
            ->setReconnectAutomatically(true)
            ->setMaxReconnectAttempts(5)
            ->setDelayBetweenReconnectAttempts(2000);

        $subscribe = function (MqttClient $client) use ($base, $router): void {
            foreach (['telemetry', 'status', 'event'] as $channel) {
                $client->subscribe("{$base}/+/{$channel}", function (string $topic, string $message) use ($router): void {
                    try {
                        $router->handle($topic, $message);
                    } catch (Throwable $exception) {
                        Log::warning('Rejected MQTT device message.', [
                            'topic' => $topic,
                            'error_type' => $exception::class,
                            'error' => $exception->getMessage(),
                        ]);
                    }
                }, MqttClient::QOS_AT_LEAST_ONCE);
            }
        };

        $mqtt->registerConnectedEventHandler(function (MqttClient $client, bool $reconnected) use ($subscribe): void {
            if ($reconnected) {
                $subscribe($client);
                Log::info('MQTT listener reconnected and subscriptions restored.');
            }
        });

        if (function_exists('sapi_windows_set_ctrl_handler') && ! function_exists('pcntl_async_signals')) {
            sapi_windows_set_ctrl_handler(function (int $event): bool {
                $this->running = false;

                return true;
            });
        }

        if (function_exists('pcntl_async_signals')) {
            pcntl_async_signals(true);
            pcntl_signal(SIGINT, function () use ($mqtt): void {
                $this->running = false;
                $mqtt->interrupt();
            });
            pcntl_signal(SIGTERM, function () use ($mqtt): void {
                $this->running = false;
                $mqtt->interrupt();
            });
        }

        try {
            do {
                try {
                    $mqtt->connect($settings, false);
                    $subscribe($mqtt);
                    $this->info("MQTT listener connected as {$clientId}.");
                    $mqtt->loop(true);
                } catch (Throwable $exception) {
                    $this->warn('MQTT listener dropped: '.$exception->getMessage());
                    Log::warning('MQTT listener dropped, retrying.', [
                        'error_type' => $exception::class,
                        'error' => $exception->getMessage(),
                    ]);
                } finally {
                    if ($mqtt->isConnected()) {
                        $mqtt->disconnect();
                    }
                }

                if (! $this->running) {
                    break;
                }

                sleep(5);
            } while (true);
        } catch (Throwable $exception) {
            Log::error('MQTT listener stopped.', ['error_type' => $exception::class, 'error' => $exception->getMessage()]);
            $this->error('MQTT listener stopped: '.$exception->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
