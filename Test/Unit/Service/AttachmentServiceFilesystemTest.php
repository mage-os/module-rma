<?php

declare(strict_types=1);

namespace MageOS\RMA\Test\Unit\Service;

use MageOS\RMA\Api\AttachmentRepositoryInterface;
use MageOS\RMA\Api\Data\AttachmentInterface;
use MageOS\RMA\Api\Data\AttachmentInterfaceFactory;
use MageOS\RMA\Helper\ModuleConfig;
use MageOS\RMA\Model\ResourceModel\Attachment\CollectionFactory as AttachmentCollectionFactory;
use MageOS\RMA\Service\AttachmentService;
use Magento\Framework\File\Mime;
use Magento\Framework\Filesystem;
use Magento\Framework\Filesystem\Directory\WriteFactory;
use Magento\Framework\Filesystem\DriverPool;
use Magento\Framework\Serialize\Serializer\Json as JsonSerializer;
use Magento\MediaStorage\Model\File\UploaderFactory;
use PHPUnit\Framework\TestCase;

/**
 * The temporary folder against a directory instance created by Magento's own factory, on real files.
 *
 * A mocked directory cannot show what the instance does on its own: it validates every path it
 * returns (a ".htaccess" in the folder throws), and delete() on a folder removes its contents.
 */
class AttachmentServiceFilesystemTest extends TestCase
{
    private const MAX_FILES = 2;

    private string $root;
    private string $tmp;
    private AttachmentService $service;

    protected function setUp(): void
    {
        $this->root = realpath(sys_get_temp_dir()) . '/mageos-rma-' . bin2hex(random_bytes(8));
        $this->tmp = $this->root . '/' . AttachmentService::BASE_TMP_PATH;
        mkdir($this->tmp, 0775, true);

        $filesystem = $this->createMock(Filesystem::class);
        $filesystem->method('getDirectoryWrite')
            ->willReturn((new WriteFactory(new DriverPool()))->create($this->root));
        $attachmentFactory = $this->createMock(AttachmentInterfaceFactory::class);
        $attachmentFactory->method('create')
            ->willReturnCallback(fn () => $this->createMock(AttachmentInterface::class));

        $this->service = new AttachmentService(
            $filesystem,
            $this->createMock(UploaderFactory::class),
            $this->createConfiguredMock(ModuleConfig::class, ['getMaxAttachmentFiles' => self::MAX_FILES]),
            $attachmentFactory,
            $this->createMock(AttachmentRepositoryInterface::class),
            $this->createMock(AttachmentCollectionFactory::class),
            $this->createConfiguredMock(Mime::class, ['getMimeType' => 'application/pdf']),
            $this->createMock(JsonSerializer::class)
        );
    }

    protected function tearDown(): void
    {
        $this->remove($this->root);
    }

    public function testCleanTmpDeletesTheExpiredUploadNextToAnHtaccessFile(): void
    {
        $expired = time() - AttachmentService::TMP_FILE_LIFETIME - 3600;
        $old = $this->upload('a', 'pdf', $expired);
        $fresh = $this->upload('b', 'pdf', time() - 60);
        $htaccess = $this->file('.htaccess', $expired);
        $named = $this->file('victim-invoice.pdf', $expired);
        $backup = $this->file(str_repeat('d', 32) . '.pdf.bak', $expired);
        $folder = $this->folder(str_repeat('c', 32) . '.dir', $expired);

        $this->assertSame(1, $this->service->cleanTmp());

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($fresh);
        $this->assertFileExists($htaccess);
        $this->assertFileExists($named);
        $this->assertFileExists($backup);
        $this->assertFileExists($folder . '/keep.txt');
        $this->assertSame(0, $this->service->cleanTmp());
    }

    public function testMoveFromTmpAndSaveLeavesAFolderPastTheLimitAlone(): void
    {
        $first = $this->upload('a', 'pdf', time());
        $second = $this->upload('b', 'pdf', time());
        $surplus = $this->upload('e', 'pdf', time());
        $folder = $this->folder(str_repeat('c', 32) . '.dir', time());

        $saved = $this->service->moveFromTmpAndSave(7, [
            ['file' => basename($first), 'name' => 'label.pdf'],
            ['file' => basename($second), 'name' => 'packaging.pdf'],
            ['file' => basename($surplus), 'name' => 'third.pdf'],
            ['file' => basename($folder), 'name' => 'folder.pdf'],
        ]);

        $this->assertCount(self::MAX_FILES, $saved);
        $this->assertFileExists($this->root . '/' . AttachmentService::BASE_PATH . '/7/' . basename($first));
        $this->assertFileExists($this->root . '/' . AttachmentService::BASE_PATH . '/7/' . basename($second));
        $this->assertFileDoesNotExist($surplus);
        $this->assertFileExists($folder . '/keep.txt');
    }

    public function testMoveFromTmpAndSaveKeepsTheAttachmentsWhenMagentoRejectsASurplusName(): void
    {
        $first = $this->upload('a', 'pdf', time());
        $second = $this->upload('b', 'pdf', time());

        // A token-shaped name that Magento's deny list refuses; no such file has to exist.
        $saved = $this->service->moveFromTmpAndSave(7, [
            ['file' => basename($first), 'name' => 'label.pdf'],
            ['file' => basename($second), 'name' => 'packaging.pdf'],
            ['file' => str_repeat('f', 32) . '.htaccess', 'name' => 'third.pdf'],
        ]);

        $this->assertCount(self::MAX_FILES, $saved);
        $this->assertFileExists($this->root . '/' . AttachmentService::BASE_PATH . '/7/' . basename($first));
        $this->assertFileExists($this->root . '/' . AttachmentService::BASE_PATH . '/7/' . basename($second));
    }

    public function testMoveFromTmpAndSaveSkipsANameMagentoRejectsWithinTheLimit(): void
    {
        $upload = $this->upload('a', 'pdf', time());

        // Within the limit this time, and ahead of the real upload; no such file has to exist.
        $saved = $this->service->moveFromTmpAndSave(7, [
            ['file' => str_repeat('f', 32) . '.htaccess', 'name' => 'first.pdf'],
            ['file' => basename($upload), 'name' => 'label.pdf'],
        ]);

        $this->assertCount(1, $saved);
        $this->assertFileExists($this->root . '/' . AttachmentService::BASE_PATH . '/7/' . basename($upload));
    }

    public function testMoveFromTmpAndSaveLeavesATokenNamedFileMagentoRejectsInPlace(): void
    {
        $upload = $this->upload('a', 'pdf', time());
        // Not an upload (the extension is never allowed), but it matches the token pattern.
        $rejected = $this->file(str_repeat('f', 32) . '.htaccess', time());

        $saved = $this->service->moveFromTmpAndSave(7, [
            ['file' => basename($upload), 'name' => 'label.pdf'],
            ['file' => basename($rejected), 'name' => 'second.pdf'],
        ]);

        $this->assertCount(1, $saved);
        $this->assertFileExists($this->root . '/' . AttachmentService::BASE_PATH . '/7/' . basename($upload));
        $this->assertFileExists($rejected);
        $this->assertFileDoesNotExist($this->root . '/' . AttachmentService::BASE_PATH . '/7/' . basename($rejected));
    }

    public function testCleanTmpDeletesTheExpiredUploadNextToATokenNamedFileMagentoRejects(): void
    {
        $expired = time() - AttachmentService::TMP_FILE_LIFETIME - 3600;
        $old = $this->upload('a', 'pdf', $expired);
        // Not an upload (the extension is never allowed), but it matches the token pattern.
        $rejected = $this->file(str_repeat('f', 32) . '.htaccess', $expired);

        $this->assertSame(1, $this->service->cleanTmp());

        $this->assertFileDoesNotExist($old);
        $this->assertFileExists($rejected);
    }

    private function upload(string $char, string $extension, int $mtime): string
    {
        return $this->file(str_repeat($char, 32) . '.' . $extension, $mtime);
    }

    private function file(string $name, int $mtime): string
    {
        $path = $this->tmp . '/' . $name;
        file_put_contents($path, 'x');
        touch($path, $mtime);

        return $path;
    }

    private function folder(string $name, int $mtime): string
    {
        $path = $this->tmp . '/' . $name;
        mkdir($path);
        file_put_contents($path . '/keep.txt', 'x');
        touch($path, $mtime);

        return $path;
    }

    private function remove(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (array_diff(scandir($path), ['.', '..']) as $entry) {
                $this->remove($path . '/' . $entry);
            }
            rmdir($path);

            return;
        }

        unlink($path);
    }
}
