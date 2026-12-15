<?php

declare(strict_types=1);

namespace MageOS\RMA\Test\Unit\Service;

use MageOS\RMA\Api\AttachmentRepositoryInterface;
use MageOS\RMA\Api\Data\AttachmentInterface;
use MageOS\RMA\Api\Data\AttachmentInterfaceFactory;
use MageOS\RMA\Helper\ModuleConfig;
use MageOS\RMA\Model\ResourceModel\Attachment\CollectionFactory as AttachmentCollectionFactory;
use MageOS\RMA\Service\AttachmentService;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\File\Mime;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteInterface;
use Magento\Framework\Filesystem\DriverInterface;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\MediaStorage\Model\File\UploaderFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class AttachmentServiceTest extends TestCase
{
    private WriteInterface&MockObject $varDirectory;
    private AttachmentRepositoryInterface&MockObject $attachmentRepository;
    private AttachmentService $service;

    protected function setUp(): void
    {
        $this->varDirectory = $this->createMock(WriteInterface::class);
        $this->attachmentRepository = $this->createMock(AttachmentRepositoryInterface::class);
        $moduleConfig = $this->createMock(ModuleConfig::class);
        $moduleConfig->method('getMaxAttachmentFiles')->willReturn(5);
        $attachmentFactory = $this->createMock(AttachmentInterfaceFactory::class);
        $attachmentFactory->method('create')
            ->willReturnCallback(fn () => $this->createMock(AttachmentInterface::class));

        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')->willReturn($this->varDirectory);

        $this->service = new AttachmentService(
            $filesystem,
            $this->createMock(UploaderFactory::class),
            $moduleConfig,
            $attachmentFactory,
            $this->attachmentRepository,
            $this->createMock(AttachmentCollectionFactory::class),
            $this->createConfiguredMock(Mime::class, ['getMimeType' => 'application/pdf']),
            $this->createMock(JsonSerializer::class)
        );
    }

    // -------------------------------------------------------------------------
    // getAbsolutePath — path traversal guard
    // -------------------------------------------------------------------------

    public function testGetAbsolutePathReturnsResolvedPathForValidFile(): void
    {
        $attachment = $this->createMock(AttachmentInterface::class);
        $attachment->method('getFilePath')->willReturn('rma/attachments/42/receipt.pdf');

        $this->varDirectory->method('getAbsolutePath')
            ->willReturnMap([
                ['rma/attachments/42/receipt.pdf', '/var/www/html/var/rma/attachments/42/receipt.pdf'],
                [AttachmentService::BASE_PATH,      '/var/www/html/var/rma/attachments'],
            ]);

        $result = $this->service->getAbsolutePath($attachment);

        $this->assertSame('/var/www/html/var/rma/attachments/42/receipt.pdf', $result);
    }

    public function testGetAbsolutePathThrowsOnPathTraversalAttempt(): void
    {
        $this->expectException(LocalizedException::class);

        $attachment = $this->createMock(AttachmentInterface::class);
        $attachment->method('getFilePath')->willReturn('rma/attachments/../../etc/passwd');

        $this->varDirectory->method('getAbsolutePath')
            ->willReturnMap([
                ['rma/attachments/../../etc/passwd', '/var/www/html/var/etc/passwd'],
                [AttachmentService::BASE_PATH,        '/var/www/html/var/rma/attachments'],
            ]);

        $this->service->getAbsolutePath($attachment);
    }

    public function testGetAbsolutePathThrowsWhenPathIsOutsideBaseDir(): void
    {
        $this->expectException(LocalizedException::class);

        $attachment = $this->createMock(AttachmentInterface::class);
        $attachment->method('getFilePath')->willReturn('rma/tmp/malicious.php');

        $this->varDirectory->method('getAbsolutePath')
            ->willReturnMap([
                ['rma/tmp/malicious.php',      '/var/www/html/var/rma/tmp/malicious.php'],
                [AttachmentService::BASE_PATH,  '/var/www/html/var/rma/attachments'],
            ]);

        $this->service->getAbsolutePath($attachment);
    }

    public function testGetAbsolutePathThrowsWhenPathMatchesPrefixButIsNotChild(): void
    {
        $this->expectException(LocalizedException::class);

        // Without the trailing-slash guard, str_starts_with('/var/.../rma/attachments-evil/...', '/var/.../rma/attachments')
        // would return TRUE and allow the path through. The fix normalises basePath to end with '/'.
        $attachment = $this->createMock(AttachmentInterface::class);
        $attachment->method('getFilePath')->willReturn('rma/attachments-evil/file.php');

        $this->varDirectory->method('getAbsolutePath')
            ->willReturnMap([
                ['rma/attachments-evil/file.php', '/var/www/html/var/rma/attachments-evil/file.php'],
                [AttachmentService::BASE_PATH,     '/var/www/html/var/rma/attachments'],
            ]);

        $this->service->getAbsolutePath($attachment);
    }

    // -------------------------------------------------------------------------
    // formatFileSize
    // -------------------------------------------------------------------------

    #[DataProvider('fileSizeProvider')]
    public function testFormatFileSize(int $bytes, string $expected): void
    {
        $this->assertSame($expected, $this->service->formatFileSize($bytes));
    }

    public static function fileSizeProvider(): array
    {
        return [
            'bytes'      => [512,           '512 B'],
            'exactly 1KB'=> [1024,          '1 KB'],
            'kilobytes'  => [2048,          '2 KB'],
            'megabytes'  => [1048576,       '1 MB'],
            'fractional' => [1572864,       '1.5 MB'],
            'zero bytes' => [0,             '0 B'],
        ];
    }

    // -------------------------------------------------------------------------
    // moveFromTmpAndSave — temp file claim and overwrite guards
    // -------------------------------------------------------------------------

    public static function unclaimableTmpFileProvider(): array
    {
        return [
            'original filename'  => ['victim-invoice.pdf'],
            'path traversal'     => ['../attachments/1/' . str_repeat('a', 32) . '.pdf'],
            'uppercase token'    => [str_repeat('A', 32) . '.pdf'],
            'short token'        => [str_repeat('a', 31) . '.pdf'],
            'missing extension'  => [str_repeat('a', 32)],
            'trailing newline'   => [str_repeat('a', 32) . ".pdf\n"],
        ];
    }

    #[DataProvider('unclaimableTmpFileProvider')]
    public function testMoveFromTmpAndSaveIgnoresNonTokenFileNames(string $file): void
    {
        $this->varDirectory->method('isExist')->willReturn(true);
        $this->varDirectory->expects($this->never())->method('renameFile');
        $this->attachmentRepository->expects($this->never())->method('save');

        $this->assertSame([], $this->service->moveFromTmpAndSave(1, [['file' => $file, 'name' => 'x.pdf']]));
    }

    public function testMoveFromTmpAndSaveMovesTokenFile(): void
    {
        $token = str_repeat('a', 32) . '.pdf';
        $this->varDirectory->method('isExist')->willReturnMap([
            [AttachmentService::BASE_TMP_PATH . '/' . $token, true],
            [AttachmentService::BASE_PATH . '/7/' . $token, false],
        ]);
        $this->varDirectory->expects($this->once())
            ->method('renameFile')
            ->with(AttachmentService::BASE_TMP_PATH . '/' . $token, AttachmentService::BASE_PATH . '/7/' . $token);
        $this->attachmentRepository->expects($this->once())->method('save');

        $this->assertCount(1, $this->service->moveFromTmpAndSave(7, [['file' => $token, 'name' => 'x.pdf']]));
    }

    public function testMoveFromTmpAndSaveNeverOverwritesExistingAttachment(): void
    {
        $token = str_repeat('a', 32) . '.pdf';
        $this->varDirectory->method('isExist')->willReturn(true);
        $this->varDirectory->expects($this->never())->method('renameFile');
        $this->attachmentRepository->expects($this->never())->method('save');

        $this->assertSame([], $this->service->moveFromTmpAndSave(7, [['file' => $token, 'name' => 'x.pdf']]));
    }

    // -------------------------------------------------------------------------
    // temporary folder — nothing is left behind
    // -------------------------------------------------------------------------

    public function testMoveFromTmpAndSaveDeletesTheFilesPastTheLimit(): void
    {
        $tokens = array_map(fn (int $i) => str_repeat((string)$i, 32) . '.pdf', range(1, 7));
        $inTmp = array_fill_keys(array_map(fn (string $t) => AttachmentService::BASE_TMP_PATH . '/' . $t, $tokens), true);
        $this->varDirectory->method('isExist')->willReturnCallback(fn (string $path) => isset($inTmp[$path]));
        $this->varDirectory->method('isFile')->willReturnCallback(fn (string $path) => isset($inTmp[$path]));
        $this->varDirectory->expects($this->exactly(5))->method('renameFile');
        $deleted = [];
        $this->varDirectory->method('delete')->willReturnCallback(function (string $path) use (&$deleted) {
            $deleted[] = $path;

            return true;
        });

        $saved = $this->service->moveFromTmpAndSave(7, array_map(fn (string $t) => ['file' => $t, 'name' => 'x.pdf'], $tokens));

        $this->assertCount(5, $saved);
        $this->assertSame(
            [AttachmentService::BASE_TMP_PATH . '/' . $tokens[5], AttachmentService::BASE_TMP_PATH . '/' . $tokens[6]],
            $deleted
        );
    }

    public function testMoveFromTmpAndSaveNeverDeletesByANameThatIsNotAToken(): void
    {
        $files = array_map(fn (int $i) => ['file' => str_repeat((string)$i, 32) . '.pdf', 'name' => 'x.pdf'], range(1, 5));
        $files[] = ['file' => '../attachments/1/' . str_repeat('a', 32) . '.pdf', 'name' => 'x.pdf'];
        $files[] = ['file' => 'victim-invoice.pdf', 'name' => 'x.pdf'];
        $this->varDirectory->method('isExist')->willReturn(false);
        $this->varDirectory->method('isFile')->willReturn(true);
        $this->varDirectory->expects($this->never())->method('delete');

        $this->service->moveFromTmpAndSave(7, $files);
    }

    public function testMoveFromTmpAndSaveSkipsMalformedEntriesPastTheLimit(): void
    {
        $tokens = array_map(fn (int $i) => str_repeat((string)$i, 32) . '.pdf', range(1, 5));
        $inTmp = array_fill_keys(array_map(fn (string $t) => AttachmentService::BASE_TMP_PATH . '/' . $t, $tokens), true);
        $files = array_map(fn (string $t) => ['file' => $t, 'name' => 'x.pdf'], $tokens);
        $files[] = ['file' => [], 'name' => 'x.pdf'];
        $files[] = ['file' => null];
        $files[] = ['name' => 'x.pdf'];
        $files[] = 'not-an-entry';
        $this->varDirectory->method('isExist')->willReturnCallback(fn (string $path) => isset($inTmp[$path]));
        $this->varDirectory->method('isFile')->willReturn(true);
        $this->varDirectory->expects($this->never())->method('delete');

        // Magento turns a warning into an exception; after the files have moved that rolls the
        // request back and leaves them without database rows.
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        }, E_WARNING);
        try {
            $saved = $this->service->moveFromTmpAndSave(7, $files);
        } finally {
            restore_error_handler();
        }

        $this->assertCount(5, $saved);
    }

    public function testMoveFromTmpAndSaveNeverDeletesAFolderPastTheLimit(): void
    {
        $files = array_map(fn (int $i) => ['file' => str_repeat((string)$i, 32) . '.pdf', 'name' => 'x.pdf'], range(1, 5));
        $files[] = ['file' => str_repeat('f', 32) . '.dir', 'name' => 'x.pdf'];
        // A folder exists, but it is not a file.
        $this->varDirectory->method('isExist')->willReturn(true);
        $this->varDirectory->method('isFile')->willReturn(false);
        $this->varDirectory->expects($this->never())->method('delete');

        $this->service->moveFromTmpAndSave(7, $files);
    }

    public function testCleanTmpDeletesOnlyTheUploadsThatWaitedLongerThanTheLifetime(): void
    {
        $old = AttachmentService::BASE_TMP_PATH . '/' . str_repeat('a', 32) . '.pdf';
        $fresh = AttachmentService::BASE_TMP_PATH . '/' . str_repeat('b', 32) . '.pdf';
        $gone = AttachmentService::BASE_TMP_PATH . '/' . str_repeat('c', 32) . '.pdf';
        // Matches the listing pattern, not the token: an old file that must stay.
        $foreign = AttachmentService::BASE_TMP_PATH . '/' . str_repeat('d', 32) . '.pdf.bak';
        $root = '/var/www/var/';
        $driver = $this->createMock(DriverInterface::class);
        $driver->method('search')
            ->with(str_repeat('[a-f0-9]', 32) . '.*', $root . AttachmentService::BASE_TMP_PATH)
            ->willReturn([$root . $old, $root . $fresh, $root . $gone, $root . $foreign]);
        $this->varDirectory->method('isExist')->willReturn(true);
        $this->varDirectory->expects($this->never())->method('read');
        $this->varDirectory->expects($this->never())->method('search');
        $this->varDirectory->method('getDriver')->willReturn($driver);
        $this->varDirectory->method('getAbsolutePath')->willReturnCallback(fn (string $path) => $root . $path);
        $this->varDirectory->method('isFile')->willReturn(true);
        $this->varDirectory->method('stat')->willReturnCallback(fn (string $path) => match ($path) {
            $old => ['mtime' => time() - AttachmentService::TMP_FILE_LIFETIME - 60],
            $fresh => ['mtime' => time() - 60],
            default => throw new FileSystemException(__('The file is gone.')),
        });
        $this->varDirectory->expects($this->once())->method('delete')->with($old);

        $this->assertSame(1, $this->service->cleanTmp());
    }

    public function testCleanTmpDoesNothingWithoutTheFolder(): void
    {
        $this->varDirectory->method('isExist')->willReturn(false);
        $this->varDirectory->expects($this->never())->method('getDriver');

        $this->assertSame(0, $this->service->cleanTmp());
    }
}
