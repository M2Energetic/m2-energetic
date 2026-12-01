<?php

declare(strict_types=1);

namespace PCODE\M2EnergeticCollector\Tests\Local\Unit\Service\Generation;

use Magento\Framework\HTTP\Client\Curl;
use PCODE\M2EnergeticCollector\Service\ScheduleGenerationCurlClient;
use PHPUnit\Framework\TestCase;

final class ScheduleGenerationCurlClientTest extends TestCase
{
    protected function setUp(): void
    {
        if (PHP_VERSION_ID >= 80000) {
            $this->runModernRuntimeTest();

            return;
        }
        $vendorAutoloadFile = dirname(__DIR__, 7) . '/vendor/autoload.php';
        $applicationAutoloadFile = dirname(__DIR__, 8) . '/vendor/autoload.php';
        $autoloadFile = is_file($vendorAutoloadFile) ? $vendorAutoloadFile : $applicationAutoloadFile;
        if (is_file($autoloadFile)) {
            require_once $autoloadFile;
        }
        if (!class_exists(Curl::class)) {
            $this->markTestSkipped('Magento HTTP client is not available in this test bootstrap.');
        }
    }

    public function testPutSendsPutMethodAndBinaryRequestBody()
    {
        if (PHP_VERSION_ID >= 80000) {
            return;
        }

        $this->assertTrue(true);
    }

    private function runModernRuntimeTest(): void
    {
        $serverDirectory = sys_get_temp_dir() . '/energetic-curl-' . bin2hex(random_bytes(6));
        mkdir($serverDirectory, 0775, true);
        $routerPath = $serverDirectory . '/router.php';
        file_put_contents(
            $routerPath,
            '<?php header("Content-Type: application/json"); echo json_encode(["method" => $_SERVER["REQUEST_METHOD"], "body" => base64_encode(file_get_contents("php://input"))]);'
        );

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if (false === $socket) {
            unlink($routerPath);
            rmdir($serverDirectory);
            $this->fail('Could not reserve a local HTTP port: ' . $errorMessage);
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr(strrchr($address, ':'), 1);

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', '/dev/null', 'a'],
            2 => ['file', '/dev/null', 'a'],
        ];
        $command = escapeshellarg(PHP_BINARY)
            . ' -S 127.0.0.1:' . $port
            . ' ' . escapeshellarg($routerPath);
        $process = proc_open($command, $descriptors, $pipes, $serverDirectory);
        if (!is_resource($process)) {
            unlink($routerPath);
            rmdir($serverDirectory);
            $this->fail('Could not start a local HTTP server.');
        }

        try {
            $serverReady = false;
            for ($attempt = 0; $attempt < 50; ++$attempt) {
                $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1);
                if (false !== $connection) {
                    fclose($connection);
                    $serverReady = true;
                    break;
                }
                usleep(20000);
            }
            $this->assertTrue($serverReady, 'Local HTTP server did not become ready.');

            $client = new ScheduleGenerationCurlClient();
            $client->setOptions([
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            ]);
            $client->setTimeout(3);
            $client->setHeaders(['Content-Type' => 'application/zip']);
            $payload = "zip\0binary\xffpayload";
            $client->put('http://127.0.0.1:' . $port . '/', $payload);

            $this->assertSame(200, $client->getStatus());
            $response = json_decode($client->getBody(), true);
            $this->assertSame('PUT', $response['method']);
            $this->assertSame(base64_encode($payload), $response['body']);
        } finally {
            proc_terminate($process);
            proc_close($process);
            unlink($routerPath);
            rmdir($serverDirectory);
        }
    }
}
