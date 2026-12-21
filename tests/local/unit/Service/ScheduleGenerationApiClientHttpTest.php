<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Tests\Local\Unit\Service\Generation;

use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2EnergeticCollector\Service\ScheduleGenerationApiClientHttp;
use Energetic\M2EnergeticCollector\Service\ScheduleGenerationTransportInterface;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ScheduleGenerationApiClientHttpTest extends TestCase
{
    public function testItUsesApiKeyForEnergeticApiAndDoesNotForwardItToS3()
    {
        $transport = new ScheduleGenerationTransportFake();
        $client = new ScheduleGenerationApiClientHttp($this->createConfigProvider('test-api-key'), $transport);
        $archivePath = $this->createArchiveFile();

        try {
            $job = $client->createScheduleJob('idempotency-test-1');
            $client->uploadSamplesArchive(
                'https://s3.eu-central-1.amazonaws.com/energetic-web-schedule-artifacts/upload',
                [
                    'key' => 'job/samples.zip',
                    'policy' => 'signed-policy',
                    'Content-Type' => 'application/zip',
                ],
                $archivePath
            );
        } finally {
            unlink($archivePath);
        }

        $this->assertSame('awaiting_upload', $job['status']);
        $this->assertSame('https://energetic.scors.net/api/schedules', $transport->requests[0]['url']);
        $this->assertSame('test-api-key', $transport->requests[0]['headers']['X-Energetic-Api-Key']);
        $this->assertSame('idempotency-test-1', $transport->requests[0]['headers']['Idempotency-Key']);
        $this->assertArrayNotHasKey('X-Energetic-Api-Key', $transport->requests[1]['headers']);
        $this->assertTrue(0 === strpos($transport->requests[1]['headers']['Content-Type'], 'multipart/form-data; boundary='));
        $this->assertTrue(false !== strpos($transport->requests[1]['body'], 'name="file"; filename="samples.zip"'));
        $this->assertTrue(false !== strpos($transport->requests[1]['body'], 'name="key"'));
        $this->assertTrue(false !== strpos($transport->requests[1]['body'], 'name="Content-Type"'));
    }

    public function testItRejectsNonS3UploadBeforeReadingTheArchive()
    {
        $transport = new ScheduleGenerationTransportFake();
        $config = $this->createConfigProvider('unused-test-key');
        $client = new ScheduleGenerationApiClientHttp($config, $transport);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Samples upload URL must use an AWS S3 HTTPS origin and POST method.');
        $client->uploadSamplesArchive('https://attacker.example.test/upload', ['key' => 'x'], '/missing.zip');
    }

    public function testItUsesBinaryPutForDevelopmentUploads()
    {
        $transport = new ScheduleGenerationTransportFake();
        $client = new ScheduleGenerationApiClientHttp($this->createConfigProvider('development-test-key'), $transport);
        $archivePath = $this->createArchiveFile();

        try {
            $client->uploadSamplesArchive(
                '/api/schedules/0123456789abcdef0123456789abcdef/upload',
                ['Content-Type' => 'application/zip'],
                $archivePath,
                'PUT'
            );
        } finally {
            unlink($archivePath);
        }

        $this->assertSame('PUT', $transport->requests[0]['method']);
        $this->assertSame('development-test-key', $transport->requests[0]['headers']['X-Energetic-Api-Key']);
        $this->assertSame('application/zip', $transport->requests[0]['headers']['Content-Type']);
        $this->assertSame('unit-archive-content', $transport->requests[0]['body']);
    }

    public function testItReturnsQueuedJobWhenDispatchWasNotConfirmed()
    {
        $transport = new ScheduleGenerationTransportFake();
        $transport->nextApiStatus = 503;
        $transport->nextApiBody = json_encode([
            'job_id' => '0123456789abcdef0123456789abcdef',
            'status' => 'queued',
            'message' => 'The job is queued, but dispatch has not been confirmed.',
        ]);
        $client = new ScheduleGenerationApiClientHttp($this->createConfigProvider('test-api-key'), $transport);

        $job = $client->completeScheduleJob('0123456789abcdef0123456789abcdef');

        $this->assertSame('queued', $job['status']);
        $this->assertTrue($job['_dispatch_pending']);
    }

    public function testItRejectsUnconfirmedDispatchResponseForAnotherJob()
    {
        $transport = new ScheduleGenerationTransportFake();
        $transport->nextApiStatus = 503;
        $transport->nextApiBody = json_encode([
            'job_id' => 'ffffffffffffffffffffffffffffffff',
            'status' => 'queued',
            'message' => 'The job is queued, but dispatch has not been confirmed.',
        ]);
        $client = new ScheduleGenerationApiClientHttp($this->createConfigProvider('test-api-key'), $transport);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The job is queued, but dispatch has not been confirmed.');
        $client->completeScheduleJob('0123456789abcdef0123456789abcdef');
    }

    public function testItIdentifiesInterimS3UploadResponseAsTheFailingOperation()
    {
        $transport = new ScheduleGenerationTransportFake();
        $transport->nextStatus = 100;
        $client = new ScheduleGenerationApiClientHttp($this->createConfigProvider('test-api-key'), $transport);
        $archivePath = $this->createArchiveFile();

        try {
            $client->uploadSamplesArchive(
                'https://s3.eu-central-1.amazonaws.com/energetic-web-schedule-artifacts/upload',
                ['key' => 'job/samples.zip', 'policy' => 'signed-policy'],
                $archivePath
            );
            $this->fail('Expected the interim S3 response to be rejected with an operation-specific error.');
        } catch (RuntimeException $exception) {
            $this->assertSame('S3 samples upload returned HTTP 100.', $exception->getMessage());
        } finally {
            unlink($archivePath);
        }
    }

    private function createConfigProvider($apiKey)
    {
        return new class($apiKey) extends ConfigProvider {
            private $apiKey;

            public function __construct($apiKey)
            {
                $this->apiKey = $apiKey;
            }

            public function getApiKey()
            {
                return $this->apiKey;
            }
        };
    }

    private function createArchiveFile()
    {
        $path = tempnam(sys_get_temp_dir(), 'samples-');
        file_put_contents($path, 'unit-archive-content');

        return $path;
    }
}

final class ScheduleGenerationTransportFake implements ScheduleGenerationTransportInterface
{
    public $requests = [];
    public $nextStatus;
    public $nextApiStatus;
    public $nextApiBody;
    private $headers = [];
    private $status = 200;
    private $body = '{}';

    public function setTimeout($timeout)
    {
    }

    public function setHeaders($headers)
    {
        $this->headers = $headers;
    }

    public function setOptions($options)
    {
    }

    public function post($url, $body)
    {
        $this->requests[] = [
            'method' => 'POST',
            'url' => $url,
            'headers' => $this->headers,
            'body' => $body,
        ];
        if (false !== strpos($url, 'energetic.scors.net')) {
            if (false !== strpos($url, '/complete') && null !== $this->nextApiStatus) {
                $this->status = $this->nextApiStatus;
                $this->body = $this->nextApiBody;
            } else {
                $this->status = 201;
                $this->body = json_encode([
                    'job_id' => '0123456789abcdef0123456789abcdef',
                    'status' => 'awaiting_upload',
                ]);
            }
        } else {
            $this->status = null === $this->nextStatus ? 204 : $this->nextStatus;
            $this->body = '';
        }
    }

    public function get($url)
    {
        $this->requests[] = [
            'method' => 'GET',
            'url' => $url,
            'headers' => $this->headers,
            'body' => '',
        ];
        $this->status = 200;
        $this->body = '{}';
    }

    public function put($url, $body)
    {
        $this->requests[] = [
            'method' => 'PUT',
            'url' => $url,
            'headers' => $this->headers,
            'body' => $body,
        ];
        $this->status = 204;
        $this->body = '';
    }

    public function setOption($key, $value)
    {
    }

    public function getStatus()
    {
        return $this->status;
    }

    public function getBody()
    {
        return $this->body;
    }
}
