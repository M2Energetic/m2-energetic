<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Tests\Local\Unit\Service\Generation;

use Magento\Framework\HTTP\Client\Curl;
use Energetic\M2EnergeticCollector\Service\ScheduleGenerationCurlClient;
use PHPUnit\Framework\TestCase;

final class ScheduleGenerationCurlClientTest extends TestCase
{
    protected function setUp(): void
    {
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
        $this->runModernRuntimeTest();
    }

    public function testPostReturnsTheFinalStatusAfterAnInterimContinueResponse()
    {
        $this->runInterimContinueResponseTest();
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
        $stdoutPath = $serverDirectory . '/server.stdout.log';
        $stderrPath = $serverDirectory . '/server.stderr.log';

        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['file', $stdoutPath, 'a'],
            2 => ['file', $stderrPath, 'a'],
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
            $serverStatus = null;
            for ($attempt = 0; $attempt < 500; ++$attempt) {
                $connection = @fsockopen('127.0.0.1', $port, $errorCode, $errorMessage, 0.1);
                if (false !== $connection) {
                    fclose($connection);
                    $serverReady = true;
                    break;
                }
                $serverStatus = proc_get_status($process);
                if (false === $serverStatus['running']) {
                    break;
                }
                usleep(20000);
            }
            if (!$serverReady) {
                $serverStatus = proc_get_status($process);
                $stdout = is_file($stdoutPath) ? trim((string) file_get_contents($stdoutPath)) : '';
                $stderr = is_file($stderrPath) ? trim((string) file_get_contents($stderrPath)) : '';
                $this->fail(sprintf(
                    'Local HTTP server did not become ready within 10 seconds (running=%s, exit=%s, stdout=%s, stderr=%s).',
                    $serverStatus['running'] ? 'yes' : 'no',
                    $serverStatus['exitcode'],
                    '' === $stdout ? '[empty]' : $stdout,
                    '' === $stderr ? '[empty]' : $stderr
                ));
            }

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
            if (is_file($stdoutPath)) {
                unlink($stdoutPath);
            }
            if (is_file($stderrPath)) {
                unlink($stderrPath);
            }
            rmdir($serverDirectory);
        }
    }

    private function runInterimContinueResponseTest(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is required to verify HTTP 100 Continue handling.');
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);
        if (false === $socket) {
            $this->fail('Could not reserve a local HTTP port: ' . $errorMessage);
        }
        $address = stream_socket_get_name($socket, false);
        $port = (int) substr(strrchr($address, ':'), 1);
        $resultPath = sys_get_temp_dir() . '/energetic-curl-status-' . bin2hex(random_bytes(6));
        $payload = str_repeat('x', 1024 * 1024 + 1) . "schedule-zip\0binary\xffpayload";

        $pid = pcntl_fork();
        if (-1 === $pid) {
            fclose($socket);
            $this->fail('Could not fork the local HTTP fixture.');
        }
        if (0 === $pid) {
            fclose($socket);
            $client = new ScheduleGenerationCurlClient();
            $client->setOptions([
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP,
            ]);
            $client->setTimeout(3);
            $client->setHeaders(['Content-Type' => 'multipart/form-data; boundary=fixture-boundary']);
            $client->post('http://127.0.0.1:' . $port . '/', $payload);
            file_put_contents(
                $resultPath,
                json_encode([
                    'status' => $client->getStatus(),
                    'body' => base64_encode($payload),
                ])
            );
            exit(0);
        }

        $connection = stream_socket_accept($socket, 3);
        $this->assertNotFalse($connection, 'The local HTTP client did not connect.');
        stream_set_timeout($connection, 3);
        try {
            $requestHeaders = '';
            while (false !== ($line = fgets($connection))) {
                $requestHeaders .= $line;
                if ("\r\n" === $line) {
                    break;
                }
            }
            $this->assertTrue(false !== stripos($requestHeaders, "Expect: 100-continue\r\n"));
            $this->assertTrue((bool) preg_match('/^Content-Length:\\s*(\\d+)/mi', $requestHeaders, $matches));

            fwrite($connection, "HTTP/1.1 100 Continue\r\n\r\n");
            fflush($connection);
            $requestBody = '';
            $contentLength = (int) $matches[1];
            while (strlen($requestBody) < $contentLength) {
                $chunk = fread($connection, $contentLength - strlen($requestBody));
                if (false === $chunk || '' === $chunk) {
                    break;
                }
                $requestBody .= $chunk;
            }
            $this->assertSame($payload, $requestBody);
            fwrite($connection, "HTTP/1.1 204 No Content\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
            fflush($connection);
        } finally {
            fclose($connection);
            fclose($socket);
        }

        pcntl_waitpid($pid, $status);
        $this->assertTrue(pcntl_wifexited($status) && 0 === pcntl_wexitstatus($status));
        $result = json_decode((string) file_get_contents($resultPath), true);
        unlink($resultPath);
        $this->assertSame(204, $result['status']);
    }
}
