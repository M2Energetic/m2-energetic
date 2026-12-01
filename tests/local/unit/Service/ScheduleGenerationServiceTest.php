<?php

declare(strict_types=1);

namespace PCODE\M2EnergeticCollector\Tests\Local\Unit\Service\Generation;

use Magento\Framework\App\Filesystem\DirectoryList;
use PCODE\M2Energetic\Provider\ConfigProvider;
use PCODE\M2EnergeticCollector\Service\ScheduleGenerationApiClient;
use PCODE\M2EnergeticCollector\Service\ScheduleGenerationService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ScheduleGenerationServiceTest extends TestCase
{
    public function testItUploadsSamplesWaitsForCompletionAndInstallsSchedules()
    {
        $root = $this->createTempDirectory();
        $this->createSamples($root);
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->once())->method('createScheduleJob')->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef',
            'status' => 'awaiting_upload',
            'upload_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/upload',
            'upload_method' => 'POST',
            'upload_fields' => ['key' => 'job/samples.zip'],
        ]);
        $api->expects($this->once())
            ->method('uploadSamplesArchive')
            ->with(
                'https://s3.eu-central-1.amazonaws.com/bucket/upload',
                ['key' => 'job/samples.zip'],
                $this->callback(function ($path) {
                    $archive = new \ZipArchive();
                    $opened = true === $archive->open($path);
                    $contents = $opened ? $archive->getFromName('catalog_product_view/simple/guest.yaml') : false;
                    if ($opened) {
                        $archive->close();
                    }

                    return 'queries: []' === $contents;
                })
            );
        $api->expects($this->once())->method('completeScheduleJob')->with('0123456789abcdef0123456789abcdef');
        $api->expects($this->exactly(2))->method('getScheduleJob')->willReturnOnConsecutiveCalls(
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'queued'],
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'completed']
        );
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['action/cold/guest.yaml' => 'schedule: generated']);
            }
        );

        $result = $this->createService($root, $api)->generate(null, 0, 3);

        $this->assertSame('completed', $result['status']);
        $this->assertSame(
            'schedule: generated',
            file_get_contents($root . '/var/energetic/schedules/custom/action/cold/guest.yaml')
        );
    }

    public function testItResumesExistingJobWithoutCreatingASecondChargeableJob()
    {
        $root = $this->createTempDirectory();
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->never())->method('createScheduleJob');
        $api->expects($this->never())->method('uploadSamplesArchive');
        $api->expects($this->never())->method('completeScheduleJob');
        $api->expects($this->once())->method('getScheduleJob')->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'completed',
        ]);
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['resumed.yaml' => 'schedule: resumed']);
            }
        );

        $result = $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef', 0, 1);

        $this->assertSame('completed', $result['status']);
        $this->assertSame('schedule: resumed', file_get_contents($root . '/var/energetic/schedules/custom/resumed.yaml'));
    }

    public function testItRejectsTraversalInScheduleArchive()
    {
        $root = $this->createTempDirectory();
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->once())->method('getScheduleJob')->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'completed',
        ]);
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(function ($url, $path) {
            $this->createZip($path, ['../../outside.yaml' => 'bad']);
        });

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsafe schedule archive entry path.');
        $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef', 0, 1);
    }

    private function createService($root, ScheduleGenerationApiClient $api)
    {
        $directoryList = $this->createMock(DirectoryList::class);
        $directoryList->method('getPath')->with(DirectoryList::VAR_DIR)->willReturn($root . '/var');
        $config = $this->createMock(ConfigProvider::class);
        $config->expects($this->once())->method('getScheduleGenerationApiKey')->willReturn('unit-api-key');

        return new ScheduleGenerationService($directoryList, $config, $api);
    }

    private function createTempDirectory()
    {
        $root = sys_get_temp_dir() . '/m2-energetic-generation-' . bin2hex(random_bytes(6));
        mkdir($root, 0775, true);

        return $root;
    }

    private function createSamples($root)
    {
        $directory = $root . '/var/energetic/samples/catalog_product_view/simple';
        mkdir($directory, 0775, true);
        file_put_contents($directory . '/guest.yaml', 'queries: []');
    }

    private function createZip($path, array $entries)
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            mkdir($directory, 0775, true);
        }
        $archive = new \ZipArchive();
        $archive->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $contents) {
            $archive->addFromString($name, $contents);
        }
        $archive->close();
    }
}
