<?php

declare(strict_types=1);

namespace Energetic\M2EnergeticCollector\Tests\Local\Unit\Service\Generation;

use Magento\Framework\App\Filesystem\DirectoryList;
use Energetic\M2Energetic\Provider\ConfigProvider;
use Energetic\M2EnergeticCollector\Service\ScheduleGenerationApiClient;
use Energetic\M2EnergeticCollector\Service\ScheduleGenerationService;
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
                    $containsMetadata = $opened
                        && false !== $archive->locateName('catalog_product_view/samples.txt');
                    $metadataTables = $opened ? $archive->getFromName('metadata_tables.yaml') : false;
                    $sampleEntryCount = 0;
                    if ($opened) {
                        for ($index = 0; $index < $archive->numFiles; ++$index) {
                            $entryName = $archive->getNameIndex($index);
                            if (false !== preg_match('/\\.(yaml|yml)$/i', $entryName)
                                && 'metadata_tables.yaml' !== strtolower(basename($entryName))
                            ) {
                                ++$sampleEntryCount;
                            }
                        }
                    }
                    if ($opened) {
                        $archive->close();
                    }

                    return 'queries: []' === $contents
                        && !$containsMetadata
                        && 'tables: []' === $metadataTables
                        && 1 === $sampleEntryCount;
                })
            );
        $api->expects($this->once())->method('completeScheduleJob')->with(
            '0123456789abcdef0123456789abcdef'
        )->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef',
            'status' => 'queued',
        ]);
        $api->expects($this->exactly(2))->method('getScheduleJob')->willReturnOnConsecutiveCalls(
            [
                'job_id' => '0123456789abcdef0123456789abcdef',
                'status' => 'running',
                'progress' => [
                    'phase' => 'processing_samples',
                    'completed' => 1,
                    'total' => 1,
                    'last_completed_item' => 'catalog_product_view/simple/guest.yaml',
                ],
            ],
            [
                'job_id' => '0123456789abcdef0123456789abcdef',
                'status' => 'completed',
            ]
        );
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['action/cold/guest.yaml' => 'schedule: generated']);
            }
        );
        $progressUpdates = [];
        $result = $this->createService($root, $api)->generate(
            null,
            function (array $progress) use (&$progressUpdates) {
                $progressUpdates[] = $progress;
            }
        );

        $this->assertSame('completed', $result['status']);
        $phases = array_column($progressUpdates, 'phase');
        $jobCreatedIndex = array_search('schedule_job_created', $phases, true);
        $sampleProgressIndex = array_search('processing_samples', $phases, true);
        $this->assertSame('compressing_samples', $progressUpdates[0]['phase']);
        $this->assertTrue(false !== $jobCreatedIndex, var_export($progressUpdates, true));
        $this->assertSame(
            '0123456789abcdef0123456789abcdef',
            $progressUpdates[$jobCreatedIndex]['job_id']
        );
        $this->assertTrue(
            $jobCreatedIndex < array_search('uploading_samples', $phases, true),
            var_export($progressUpdates, true)
        );
        $this->assertTrue(in_array('uploading_samples', $phases, true));
        $this->assertTrue(false !== $sampleProgressIndex, var_export($progressUpdates, true));
        $this->assertSame(1, $progressUpdates[$sampleProgressIndex]['completed']);
        $this->assertSame(1, $progressUpdates[$sampleProgressIndex]['total']);
        $this->assertSame(
            'catalog_product_view/simple/guest.yaml',
            $progressUpdates[$sampleProgressIndex]['last_completed_item']
        );
        $this->assertSame(
            'schedule: generated',
            file_get_contents($root . '/var/energetic/schedules/custom/action/cold/guest.yaml')
        );
        $this->assertFalse(is_dir($root . '/var/energetic/schedule-generation'));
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

        $result = $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef');

        $this->assertSame('completed', $result['status']);
        $this->assertSame('schedule: resumed', file_get_contents($root . '/var/energetic/schedules/custom/resumed.yaml'));
    }

    public function testItRequiresChargeApprovalBeforeCompletingAnUnchargedResumedJob()
    {
        $root = $this->createTempDirectory();
        $jobId = '0123456789abcdef0123456789abcdef';
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->never())->method('createScheduleJob');
        $api->expects($this->never())->method('uploadSamplesArchive');
        $api->expects($this->never())->method('completeScheduleJob');
        $api->expects($this->once())->method('getScheduleJob')->willReturn([
            'job_id' => $jobId,
            'status' => 'awaiting_upload',
            'charged' => false,
        ]);
        $api->expects($this->never())->method('getScheduleResult');
        $api->expects($this->never())->method('downloadScheduleResult');
        $approvalCount = 0;
        $confirmCharge = function () use (&$approvalCount) {
            ++$approvalCount;

            return false;
        };

        try {
            $this->createService($root, $api)->generate($jobId, null, $confirmCharge);
            throw new RuntimeException('Expected an unapproved resumed charge to be rejected.');
        } catch (RuntimeException $exception) {
            if (false === strpos($exception->getMessage(), 'Charge was not approved; the job was not submitted.')) {
                throw $exception;
            }
        }

        if (1 !== $approvalCount) {
            throw new RuntimeException('Charge approval callback was not invoked exactly once.');
        }
    }

    public function testItCompletesAnUnchargedResumedJobAfterChargeApproval()
    {
        $root = $this->createTempDirectory();
        $jobId = '0123456789abcdef0123456789abcdef';
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->never())->method('createScheduleJob');
        $api->expects($this->never())->method('uploadSamplesArchive');
        $api->expects($this->once())->method('completeScheduleJob')->with($jobId)->willReturn([
            'job_id' => $jobId,
            'status' => 'running',
        ]);
        $api->expects($this->exactly(2))->method('getScheduleJob')->willReturnOnConsecutiveCalls(
            [
                'job_id' => $jobId,
                'status' => 'awaiting_upload',
                'charged' => false,
            ],
            [
                'job_id' => $jobId,
                'status' => 'completed',
            ]
        );
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['resumed.yaml' => 'schedule: resumed']);
            }
        );
        $approvalCount = 0;
        $confirmCharge = function () use (&$approvalCount) {
            ++$approvalCount;

            return true;
        };

        $result = $this->createService($root, $api)->generate($jobId, null, $confirmCharge);

        $this->assertSame(1, $approvalCount);
        $this->assertSame('completed', $result['status']);
        $this->assertSame('schedule: resumed', file_get_contents($root . '/var/energetic/schedules/custom/resumed.yaml'));
    }

    public function testItRemovesStaleEmptyTemporaryDirectoriesAfterACommandFinishes()
    {
        $root = $this->createTempDirectory();
        $temporaryBase = $root . '/var/energetic/schedule-generation';
        mkdir($temporaryBase . '/stale-invocation/nested/leaf', 0775, true);
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->once())->method('getScheduleJob')->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef',
            'status' => 'completed',
        ]);
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['resumed.yaml' => 'schedule: resumed']);
            }
        );

        $result = $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef');

        $this->assertSame('completed', $result['status']);
        $this->assertFalse(is_dir($temporaryBase));
    }

    public function testCleanupPreservesAnOverlappingInvocationAndRemovesItWhenItFinishes()
    {
        $root = $this->createTempDirectory();
        $temporaryBase = $root . '/var/energetic/schedule-generation';
        mkdir($temporaryBase . '/stale-invocation/nested/leaf', 0775, true);
        $jobId = '0123456789abcdef0123456789abcdef';

        $innerApi = $this->createMock(ScheduleGenerationApiClient::class);
        $innerApi->expects($this->once())->method('getScheduleJob')->willReturn([
            'job_id' => $jobId,
            'status' => 'completed',
        ]);
        $innerApi->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/inner-result',
        ]);
        $innerApi->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['inner.yaml' => 'schedule: inner']);
            }
        );
        $innerService = $this->createService($root, $innerApi);

        $outerApi = $this->createMock(ScheduleGenerationApiClient::class);
        $outerApi->expects($this->once())->method('getScheduleJob')->willReturn([
            'job_id' => $jobId,
            'status' => 'completed',
        ]);
        $outerApi->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/outer-result',
        ]);
        $outerApi->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) use ($innerService, $jobId, $temporaryBase) {
                $innerService->generate($jobId);
                $this->assertTrue(is_dir($temporaryBase));
                $this->assertFalse(is_dir($temporaryBase . '/stale-invocation'));
                $this->createZip($path, ['outer.yaml' => 'schedule: outer']);
            }
        );

        $result = $this->createService($root, $outerApi)->generate($jobId);

        $this->assertSame('completed', $result['status']);
        $this->assertFalse(is_dir($temporaryBase));
    }

    public function testItKeepsPollingWhenRedispatchCannotBeConfirmed()
    {
        $root = $this->createTempDirectory();
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->never())->method('createScheduleJob');
        $api->expects($this->never())->method('uploadSamplesArchive');
        $api->expects($this->once())->method('completeScheduleJob')->with(
            '0123456789abcdef0123456789abcdef'
        )->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef',
            'status' => 'queued',
            '_dispatch_pending' => true,
        ]);
        $api->expects($this->exactly(4))->method('getScheduleJob')->willReturnOnConsecutiveCalls(
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'queued'],
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'queued'],
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'queued'],
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'completed']
        );
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['resumed.yaml' => 'schedule: resumed']);
            }
        );

        $result = $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef');

        $this->assertSame('completed', $result['status']);
        $this->assertSame('schedule: resumed', file_get_contents($root . '/var/energetic/schedules/custom/resumed.yaml'));
    }

    public function testItRedispatchesTheSameQueuedJobWhenResumingWithoutCreatingOrChargingAgain()
    {
        $root = $this->createTempDirectory();
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->never())->method('createScheduleJob');
        $api->expects($this->never())->method('uploadSamplesArchive');
        $api->expects($this->once())->method('completeScheduleJob')->with(
            '0123456789abcdef0123456789abcdef'
        )->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef',
            'status' => 'queued',
        ]);
        $api->expects($this->exactly(2))->method('getScheduleJob')->willReturnOnConsecutiveCalls(
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'queued'],
            ['job_id' => '0123456789abcdef0123456789abcdef', 'status' => 'completed']
        );
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['resumed.yaml' => 'schedule: resumed']);
            }
        );

        $result = $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef');

        $this->assertSame('completed', $result['status']);
    }

    public function testItKeepsPollingAnUnchangedQueuedJob()
    {
        $root = $this->createTempDirectory();
        $api = $this->createMock(ScheduleGenerationApiClient::class);
        $api->expects($this->exactly(3))->method('getScheduleJob')->willReturnOnConsecutiveCalls(
            [
                'job_id' => '0123456789abcdef0123456789abcdef',
                'status' => 'queued',
                'updated_at' => '2026-12-01 16:20:51.593502',
            ],
            [
                'job_id' => '0123456789abcdef0123456789abcdef',
                'status' => 'queued',
                'updated_at' => '2026-12-01 16:20:51.593502',
            ],
            [
                'job_id' => '0123456789abcdef0123456789abcdef',
                'status' => 'completed',
            ]
        );
        $api->expects($this->once())->method('completeScheduleJob')->willReturn([
            'job_id' => '0123456789abcdef0123456789abcdef',
            'status' => 'queued',
            'updated_at' => '2026-12-01 16:20:51.593502',
        ]);
        $api->expects($this->once())->method('getScheduleResult')->willReturn([
            'download_url' => 'https://s3.eu-central-1.amazonaws.com/bucket/result',
        ]);
        $api->expects($this->once())->method('downloadScheduleResult')->willReturnCallback(
            function ($url, $path) {
                $this->createZip($path, ['resumed.yaml' => 'schedule: resumed']);
            }
        );

        $result = $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef');

        $this->assertSame('completed', $result['status']);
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

        try {
            $this->createService($root, $api)->generate('0123456789abcdef0123456789abcdef');
            $this->fail('Expected unsafe schedule archive entry to be rejected.');
        } catch (RuntimeException $exception) {
            $this->assertTrue(false !== strpos($exception->getMessage(), 'Unsafe schedule archive entry path.'));
        }

        $this->assertFalse(is_dir($root . '/var/energetic/schedule-generation'));
    }

    private function createService($root, ScheduleGenerationApiClient $api)
    {
        $directoryList = $this->createMock(DirectoryList::class);
        $directoryList->method('getPath')->with(DirectoryList::VAR_DIR)->willReturn($root . '/var');
        $config = $this->createMock(ConfigProvider::class);
        $config->expects($this->once())->method('getApiKey')->willReturn('unit-api-key');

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
        file_put_contents(
            $root . '/var/energetic/samples/catalog_product_view/samples.txt',
            'product_types: simple'
        );
        file_put_contents(
            $root . '/var/energetic/samples/metadata_tables.yaml',
            'tables: []'
        );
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
